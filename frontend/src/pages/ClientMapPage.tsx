import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../components/ui/Badge'
import { PageHeader } from '../components/ui/PageHeader'
import { Section } from '../components/ui/Section'
import { ErrorState, LoadingState } from '../components/ui/States'
import { getClientMap } from '../features/tenancy/api'
import type { ClientMap, ClientMapKind } from '../features/tenancy/api'
import { useAuthStore } from '../stores/authStore'

/**
 * Brasil em grade: cada UF é um quadrado na posição geográfica aproximada (coluna, linha). Sem desenho de fronteiras,
 * cada estado tem o mesmo tamanho — a cor (e o número escrito) mostram a quantidade, não a área.
 */
const GRID: Record<string, [number, number]> = {
  RR: [1, 0], AP: [2, 0],
  AC: [0, 1], AM: [1, 1], PA: [2, 1], MA: [3, 1], CE: [4, 1], RN: [5, 1],
  RO: [1, 2], MT: [2, 2], TO: [3, 2], PI: [4, 2], PB: [5, 2],
  MS: [1, 3], GO: [2, 3], DF: [3, 3], BA: [4, 3], PE: [5, 3],
  SP: [1, 4], MG: [2, 4], ES: [3, 4], SE: [4, 4], AL: [5, 4],
  PR: [1, 5], RJ: [2, 5],
  SC: [1, 6],
  RS: [1, 7],
}
const UF_NAMES: Record<string, string> = {
  AC: 'Acre', AL: 'Alagoas', AP: 'Amapá', AM: 'Amazonas', BA: 'Bahia', CE: 'Ceará', DF: 'Distrito Federal', ES: 'Espírito Santo', GO: 'Goiás',
  MA: 'Maranhão', MT: 'Mato Grosso', MS: 'Mato Grosso do Sul', MG: 'Minas Gerais', PA: 'Pará', PB: 'Paraíba', PR: 'Paraná', PE: 'Pernambuco',
  PI: 'Piauí', RJ: 'Rio de Janeiro', RN: 'Rio Grande do Norte', RS: 'Rio Grande do Sul', RO: 'Rondônia', RR: 'Roraima', SC: 'Santa Catarina',
  SP: 'São Paulo', SE: 'Sergipe', TO: 'Tocantins',
}
/** Escala sequencial de 5 faixas (variáveis do tema: no claro, mais = mais escuro; no escuro, mais = mais claro). Zero = superfície. */
const RAMP = [1, 2, 3, 4, 5].map((i) => `var(--seq-${i})`)
const INK_ON_RAMP = [1, 2, 3, 4, 5].map((i) => `var(--seq-ink-${i})`)
const TILE = 52
const GAP = 4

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

function BrazilGrid({ data, noun, selected, onSelect }: { data: ClientMap; noun: [string, string]; selected: string | null; onSelect: (uf: string | null) => void }) {
  const counts = Object.fromEntries(data.by_uf.map((u) => [u.uf, u.count]))
  const max = Math.max(0, ...data.by_uf.map((u) => u.count))
  const ranges = bins(max)
  const step = (n: number) => ranges.findIndex(([a, b]) => n >= a && n <= b)
  const label = (n: number) => `${n} ${n === 1 ? noun[0] : noun[1]}`
  return (
    <div className="flex flex-col gap-3">
      <svg role="group" aria-label={`Mapa do Brasil: ${noun[1]} por estado`} viewBox={`0 0 ${6 * (TILE + GAP)} ${8 * (TILE + GAP)}`} className="w-full max-w-sm">
        {Object.entries(GRID).map(([uf, [col, row]]) => {
          const n = counts[uf] ?? 0
          const s = n > 0 ? step(n) : -1
          const x = col * (TILE + GAP)
          const y = row * (TILE + GAP)
          return (
            <g key={uf} role="button" tabIndex={0} aria-label={`${UF_NAMES[uf]}: ${label(n)}`} aria-pressed={selected === uf} className="cursor-pointer outline-none focus-visible:[&>rect]:stroke-[3]"
              onClick={() => onSelect(selected === uf ? null : uf)} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onSelect(selected === uf ? null : uf) } }}>
              <title>{`${UF_NAMES[uf]}: ${label(n)}`}</title>
              <rect x={x} y={y} width={TILE} height={TILE} rx={4} fill={s >= 0 ? RAMP[s] : 'var(--surface-2, #f1f1f1)'}
                stroke={selected === uf ? 'var(--fg, #111)' : 'var(--line, #d4d4d4)'} strokeWidth={selected === uf ? 2.5 : 1} />
              <text x={x + TILE / 2} y={y + 21} textAnchor="middle" fontSize="13" fontWeight="600" fill={s >= 0 ? INK_ON_RAMP[s] : 'var(--muted, #6b6b6b)'}>{uf}</text>
              <text x={x + TILE / 2} y={y + 39} textAnchor="middle" fontSize="12" fill={s >= 0 ? INK_ON_RAMP[s] : 'var(--muted, #6b6b6b)'}>{n}</text>
            </g>
          )
        })}
      </svg>
      <ul aria-label="Legenda" className="flex flex-wrap items-center gap-3 text-xs text-muted">
        <li className="flex items-center gap-1"><span className="inline-block h-3 w-3 rounded-sm border border-line bg-surface-2" />nenhum</li>
        {ranges.map(([a, b], i) => (
          <li key={a} className="flex items-center gap-1"><span className="inline-block h-3 w-3 rounded-sm" style={{ background: RAMP[i] }} />{a === b ? a : `${a}–${b}`}</li>
        ))}
      </ul>
    </div>
  )
}

function MapTab({ kind, noun }: { kind: ClientMapKind; noun: [string, string] }) {
  const query = useQuery({ queryKey: ['client-map', kind], queryFn: () => getClientMap(kind) })
  const [selected, setSelected] = useState<string | null>(null)
  if (query.isLoading) return <LoadingState />
  if (query.isError || !query.data) return <ErrorState onRetry={() => void query.refetch()} />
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
      <div className="grid gap-6 lg:grid-cols-[minmax(0,24rem)_1fr]">
        <Section title="Por estado" description="Clique num estado para ver as cidades e os cadastros dele.">
          <BrazilGrid data={data} noun={noun} selected={selected} onSelect={setSelected} />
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
