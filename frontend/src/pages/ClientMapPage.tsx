import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../components/ui/Badge'
import { PageHeader } from '../components/ui/PageHeader'
import { Section } from '../components/ui/Section'
import { ErrorState, LoadingState } from '../components/ui/States'
import { getClientMap } from '../features/tenancy/api'
import type { ClientMap, ClientMapKind } from '../features/tenancy/api'
import { useAuthStore } from '../stores/authStore'

/** Malha do IBGE (estados simplificados em SVG + sedes dos municípios), a mesma base do mapa da loja. */
interface Geography {
  states: Array<{ uf: string; outline: string; bounds: [number, number, number, number] }>
  cities: Array<[uf: string, name: string, lat: number, lng: number]>
}
/** Mesma projeção usada para gerar os contornos: x = (lng + 74,5) × 14; y = (6,5 − lat) × 16. */
const project = (lat: number, lng: number): [number, number] => [(lng + 74.5) * 14, (6.5 - lat) * 16]
const normalize = (v: string) => v.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()

const UF_NAMES: Record<string, string> = {
  AC: 'Acre', AL: 'Alagoas', AP: 'Amapá', AM: 'Amazonas', BA: 'Bahia', CE: 'Ceará', DF: 'Distrito Federal', ES: 'Espírito Santo', GO: 'Goiás',
  MA: 'Maranhão', MT: 'Mato Grosso', MS: 'Mato Grosso do Sul', MG: 'Minas Gerais', PA: 'Pará', PB: 'Paraíba', PR: 'Paraná', PE: 'Pernambuco',
  PI: 'Piauí', RJ: 'Rio de Janeiro', RN: 'Rio Grande do Norte', RS: 'Rio Grande do Sul', RO: 'Rondônia', RR: 'Roraima', SC: 'Santa Catarina',
  SP: 'São Paulo', SE: 'Sergipe', TO: 'Tocantins',
}
/** Escala sequencial de 5 faixas (variáveis do tema: no claro, mais = mais escuro; no escuro, mais = mais claro). Zero = superfície. */
const RAMP = [1, 2, 3, 4, 5].map((i) => `var(--seq-${i})`)

const TABS: Array<{ kind: ClientMapKind; label: string; noun: [string, string] }> = [
  { kind: 'resellers', label: 'Revendedores', noun: ['revendedor', 'revendedores'] },
  { kind: 'tenants', label: 'Empresas (lojistas)', noun: ['empresa', 'empresas'] },
]

/** Faixas: divide de 1 até o máximo em até 5 intervalos inteiros. */
function bins(max: number): Array<[number, number]> {
  const steps = Math.min(5, Math.max(1, max))
  const size = Math.ceil(max / steps)
  return Array.from({ length: steps }, (_, i) => [i * size + 1, Math.min(max, (i + 1) * size)] as [number, number]).filter(([a, b]) => a <= b)
}

/**
 * Mapa do Brasil: estados coloridos pela quantidade (escala de um tom) e um círculo em cada cidade com cadastro,
 * na sede do município, com área proporcional à quantidade. Clicar num estado aproxima o mapa nele.
 */
function BrazilMap({ geography, data, noun, selected, onSelect }: { geography: Geography; data: ClientMap; noun: [string, string]; selected: string | null; onSelect: (uf: string | null) => void }) {
  const counts = Object.fromEntries(data.by_uf.map((u) => [u.uf, u.count]))
  const max = Math.max(0, ...data.by_uf.map((u) => u.count))
  const ranges = bins(max)
  const step = (n: number) => ranges.findIndex(([a, b]) => n >= a && n <= b)
  const label = (n: number) => `${n} ${n === 1 ? noun[0] : noun[1]}`
  const seats = new Map(geography.cities.map(([uf, name, lat, lng]) => [`${uf}:${normalize(name)}`, project(lat, lng)]))
  const pins = data.by_city.map((c) => ({ ...c, point: seats.get(`${c.uf}:${normalize(c.city)}`) })).filter((c) => c.point !== undefined)
  const largest = Math.max(1, ...pins.map((p) => p.count))
  const bounds = geography.states.find((st) => st.uf === selected)?.bounds
  const pad = 14
  const viewBox = bounds ? `${bounds[0] - pad} ${bounds[1] - pad} ${bounds[2] - bounds[0] + 2 * pad} ${bounds[3] - bounds[1] + 2 * pad}` : '0 0 650 668'
  // Ao aproximar num estado, círculos e textos encolhem junto para não cobrir o mapa.
  const zoom = bounds ? Math.min(1, Math.max(0.22, (bounds[3] - bounds[1] + 2 * pad) / 668)) : 1
  const choose = (uf: string) => onSelect(selected === uf ? null : uf)
  return (
    <div className="flex flex-col gap-3">
      <svg role="group" aria-label={`Mapa do Brasil: ${noun[1]} por estado e cidade`} viewBox={viewBox} className="w-full rounded-card border border-line bg-surface-2" style={{ maxHeight: 520 }}>
        {geography.states.map((st) => {
          const n = counts[st.uf] ?? 0
          const s = n > 0 ? step(n) : -1
          return (
            <path key={st.uf} d={st.outline} fillRule="evenodd" role="button" tabIndex={0} aria-label={`${UF_NAMES[st.uf] ?? st.uf}: ${label(n)}`} aria-pressed={selected === st.uf}
              fill={s >= 0 ? RAMP[s] : 'var(--surface)'} stroke={selected === st.uf ? 'var(--fg)' : 'var(--line)'} strokeWidth={selected === st.uf ? 2 : 1}
              vectorEffect="non-scaling-stroke" className="cursor-pointer outline-none focus-visible:stroke-[var(--fg)]"
              onClick={() => choose(st.uf)} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(st.uf) } }}>
              <title>{`${UF_NAMES[st.uf] ?? st.uf}: ${label(n)}`}</title>
            </path>
          )
        })}
        {pins.sort((a, b) => b.count - a.count).map((p) => (
          <circle key={`${p.uf}-${p.city}`} cx={p.point![0]} cy={p.point![1]} r={(3.5 + Math.sqrt(p.count / largest) * 9) * zoom}
            fill="var(--map-pin)" fillOpacity={0.9} stroke="var(--surface)" strokeWidth={2} vectorEffect="non-scaling-stroke" pointerEvents="none">
            <title>{`${p.city} (${p.uf}): ${label(p.count)}`}</title>
          </circle>
        ))}
      </svg>
      <ul aria-label="Legenda" className="flex flex-wrap items-center gap-3 text-xs text-muted">
        <li className="flex items-center gap-1"><span className="inline-block h-3 w-3 rounded-sm border border-line bg-surface" />nenhum</li>
        {ranges.map(([a, b], i) => (
          <li key={a} className="flex items-center gap-1"><span className="inline-block h-3 w-3 rounded-sm" style={{ background: RAMP[i] }} />{a === b ? a : `${a}–${b}`}</li>
        ))}
        <li className="flex items-center gap-1"><span className="inline-block h-3 w-3 rounded-full" style={{ background: 'var(--map-pin)' }} />cidade com cadastro (tamanho = quantidade)</li>
      </ul>
      <p className="text-xs text-muted">Base cartográfica e sedes municipais do <a className="underline" href="https://www.ibge.gov.br/geociencias/organizacao-do-territorio.html" target="_blank" rel="noreferrer">IBGE</a>.</p>
    </div>
  )
}

function MapTab({ kind, noun }: { kind: ClientMapKind; noun: [string, string] }) {
  const query = useQuery({ queryKey: ['client-map', kind], queryFn: () => getClientMap(kind) })
  const geography = useQuery({ queryKey: ['geography', 'brasil-ibge'], queryFn: loadGeography, staleTime: Infinity })
  const [selected, setSelected] = useState<string | null>(null)
  if (query.isLoading || geography.isLoading) return <LoadingState />
  if (query.isError || !query.data || geography.isError || !geography.data) return <ErrorState onRetry={() => { void query.refetch(); void geography.refetch() }} />
  const data = query.data
  const cities = data.by_city.filter((c) => selected === null || c.uf === selected)
  const items = data.items.filter((i) => selected === null || i.uf === selected)
  return (
    <div className="flex flex-col gap-6">
      <dl aria-label="Resumo" className="grid gap-3 sm:grid-cols-4">
        {[[`Total de ${noun[1]}`, data.total], ['Com localização', data.located], ['Estados com cadastro', data.by_uf.length], ['Sem localização', data.without_location]].map(([label, value]) => (
          <div key={label} className="rounded-card border border-line bg-surface p-4"><dt className="text-xs text-muted">{label}</dt><dd className="text-2xl font-semibold">{value}</dd></div>
        ))}
      </dl>
      <div className="grid gap-6 xl:grid-cols-[minmax(0,1.4fr)_1fr]">
        <Section title={selected ? UF_NAMES[selected] : 'Por estado e cidade'} description="Clique num estado para aproximar e ver as cidades e os cadastros dele.">
          <BrazilMap geography={geography.data} data={data} noun={noun} selected={selected} onSelect={setSelected} />
        </Section>
        <Section title={selected ? `Cidades — ${UF_NAMES[selected]}` : 'Cidades com mais cadastros'} actions={selected ? <button type="button" className="text-sm underline" onClick={() => setSelected(null)}>Ver todos os estados</button> : undefined}>
          {cities.length === 0 ? <p className="text-sm text-muted">Nenhum cadastro {selected ? 'neste estado' : 'com localização'}.</p> : (
            <table className="w-full text-left text-sm">
              <caption className="sr-only">{`${noun[1]} por cidade`}</caption>
              <thead className="text-xs text-muted"><tr><th scope="col">Cidade</th><th scope="col">UF</th><th scope="col" className="text-right">Quantidade</th></tr></thead>
              <tbody>
                {cities.slice(0, selected ? undefined : 10).map((c) => (
                  <tr key={`${c.uf}-${c.city_ibge}`} className="border-t border-line"><td>{c.city}</td><td>{c.uf}</td><td className="text-right font-medium">{c.count}</td></tr>
                ))}
              </tbody>
            </table>
          )}
        </Section>
      </div>
      <Section title={selected ? `${noun[1][0].toUpperCase()}${noun[1].slice(1)} em ${UF_NAMES[selected]}` : `Todos os ${noun[1]}`} description={data.without_location > 0 && !selected ? `${data.without_location} sem localização: complete o cadastro (UF e município${kind === 'tenants' ? ' da filial matriz' : ''}).` : undefined}>
        <table className="w-full text-left text-sm">
          <caption className="sr-only">{`Lista de ${noun[1]}`}</caption>
          <thead className="text-xs text-muted"><tr><th scope="col">Nome</th><th scope="col">Cidade</th><th scope="col">UF</th><th scope="col">Situação</th><th scope="col">Detalhe</th></tr></thead>
          <tbody>
            {items.map((i) => (
              <tr key={i.id} className="border-t border-line">
                <td className="font-medium">{i.name}</td><td>{i.city ?? '—'}</td><td>{i.uf ?? <Badge tone="warning">Sem localização</Badge>}</td>
                <td><Badge tone={i.status === 'active' ? 'success' : 'neutral'}>{i.status === 'active' ? 'Ativo' : 'Suspenso'}</Badge></td><td className="text-muted">{i.detail ?? ''}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </Section>
    </div>
  )
}

/** Carrega a malha do IBGE (arquivo estático em /public, ~250 KB, guardado em cache). */
async function loadGeography(): Promise<Geography> {
  const response = await fetch('/mapa-brasil-ibge.json')
  if (!response.ok) throw new Error('Mapa indisponível')
  return (await response.json()) as Geography
}

/** Mapa de clientes do painel: revendedores (só a plataforma) e empresas (lojistas), por estado e cidade. */
export default function ClientMapPage() {
  const user = useAuthStore((s) => s.user)
  const platform = user?.tenant_id === null && user?.reseller_id === null
  const tabs = TABS.filter((t) => platform || t.kind === 'tenants')
  const [active, setActive] = useState<ClientMapKind>(tabs[0].kind)
  const current = tabs.find((t) => t.kind === active) ?? tabs[0]
  return (
    <>
      <PageHeader title="Mapa de clientes" description="Onde estão os seus revendedores e as empresas que usam o sistema." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Mapa de clientes' }]} />
      <div role="tablist" aria-label="Tipo de cadastro" className="mb-6 flex gap-2 border-b border-line">
        {tabs.map((t) => (
          <button key={t.kind} type="button" role="tab" id={`tab-${t.kind}`} aria-selected={t.kind === current.kind} aria-controls={`panel-${t.kind}`}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-medium ${t.kind === current.kind ? 'border-accent text-fg' : 'border-transparent text-muted hover:text-fg'}`}
            onClick={() => setActive(t.kind)}>{t.label}</button>
        ))}
      </div>
      <div role="tabpanel" id={`panel-${current.kind}`} aria-labelledby={`tab-${current.kind}`}>
        <MapTab key={current.kind} kind={current.kind} noun={current.noun} />
      </div>
    </>
  )
}
