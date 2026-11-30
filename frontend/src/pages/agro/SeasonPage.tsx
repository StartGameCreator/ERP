import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { addPlanting, agroProducts, cancelOperation, dateBR, getSeason, KINDS, listFarms, num, recordOperation, updateSeason } from '../../features/agro/api'
import type { OperationKind, SeasonDetail } from '../../features/agro/api'
import { toApiError } from '../../lib/api'
import { formatCents, parseMoney } from '../../lib/money'
import { useDebounced } from '../../lib/useDebounced'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const dec = (v: string) => Number(v.replace(/\./g, '').replace(',', '.'))
const today = () => new Date().toISOString().slice(0, 10)

/** Indicador do resultado (um número em destaque, com o rótulo). */
function Stat({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="rounded-card border border-line p-3">
      <p className="text-xs text-muted">{label}</p>
      <p className="text-xl font-semibold tabular-nums">{value}</p>
      {hint && <p className="text-xs text-muted">{hint}</p>}
    </div>
  )
}

/** Uma linha de insumo: busca o produto (com saldo na fazenda) e a quantidade. */
function InputRow({ farmId, index, value, onChange, onRemove }: {
  farmId: string; index: number; value: { product_id: string; quantity: string }; onChange: (v: { product_id: string; quantity: string }) => void; onRemove: () => void
}) {
  const [q, setQ] = useState('')
  const term = useDebounced(q, 300)
  const products = useQuery({ queryKey: ['agro', 'products', term, farmId], queryFn: () => agroProducts(term, farmId) })
  return (
    <li className="grid items-end gap-2 sm:grid-cols-[1fr_2fr_8rem_auto]">
      <TextField label={`Buscar insumo ${index + 1}`} value={q} onChange={(e) => setQ(e.target.value)} />
      <SelectField label={`Insumo ${index + 1}`} value={value.product_id} onChange={(e) => onChange({ ...value, product_id: e.target.value })}
        options={[{ value: '', label: 'Escolha' }, ...(products.data ?? []).map((p) => ({ value: p.id, label: `${p.name}${p.unit ? ` (${p.unit})` : ''}${p.stock !== null ? ` · saldo ${num(p.stock, 3)}` : ''}` }))]} />
      <TextField label="Quantidade" inputMode="decimal" value={value.quantity} onChange={(e) => onChange({ ...value, quantity: e.target.value })} />
      <Button size="sm" variant="ghost" onClick={onRemove}>Remover</Button>
    </li>
  )
}

/** Lançar operação do caderno de campo num talhão da safra. */
function OperationForm({ season, farmId, onSaved }: { season: SeasonDetail; farmId: string; onSaved: (s: SeasonDetail) => void }) {
  const [planting, setPlanting] = useState(season.plantings[0]?.id ?? '')
  const [kind, setKind] = useState<OperationKind>('fertilizing')
  const [f, setF] = useState(() => ({ date: today(), area: '', service: '', safety: '', harvested: '', operator: '', agronomist: '', notes: '', override: '' }))
  const [inputs, setInputs] = useState<Array<{ product_id: string; quantity: string }>>([])
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const save = useMutation({
    mutationFn: () => recordOperation(planting, {
      kind, performed_on: f.date, area_ha: f.area ? dec(f.area) : undefined, service_cost_cents: parseMoney(f.service) ?? 0,
      safety_interval_days: kind === 'spraying' && f.safety !== '' ? Number(f.safety) : undefined, harvested_quantity: kind === 'harvest' ? dec(f.harvested) : undefined,
      operator: f.operator || undefined, agronomist: f.agronomist || undefined, notes: f.notes || undefined, override_reason: kind === 'harvest' && f.override ? f.override : undefined,
      inputs: inputs.filter((i) => i.product_id && dec(i.quantity) > 0).map((i) => ({ product_id: i.product_id, quantity: dec(i.quantity) })),
    }),
    onSuccess: (s) => { onSaved(s); setInputs([]); setF((x) => ({ ...x, area: '', service: '', safety: '', harvested: '', notes: '', override: '' })); toast.success(`${KINDS[kind]} lançada`) },
    onError: fail('Não foi possível lançar'),
  })
  if (season.plantings.length === 0) return <p className="text-sm text-muted">Inclua os talhões plantados primeiro.</p>
  return (
    <div className="flex flex-col gap-3">
      <div className="grid gap-3 sm:grid-cols-4">
        <SelectField label="Talhão" value={planting} onChange={(e) => setPlanting(e.target.value)} options={season.plantings.map((p) => ({ value: p.id, label: `${p.field} (${num(p.area_ha)} ha)` }))} />
        <SelectField label="Operação" value={kind} onChange={(e) => setKind(e.target.value as OperationKind)} options={Object.entries(KINDS).map(([value, label]) => ({ value, label }))} />
        <TextField label="Data" type="date" value={f.date} onChange={set('date')} />
        <TextField label="Área (ha; vazio = todo o talhão)" inputMode="decimal" value={f.area} onChange={set('area')} />
        <TextField label="Custo de serviço (R$)" inputMode="decimal" value={f.service} onChange={set('service')} />
        <TextField label="Operador / máquina" value={f.operator} onChange={set('operator')} />
        {kind === 'spraying' && <TextField label="Carência (dias)" inputMode="numeric" value={f.safety} onChange={set('safety')} />}
        {kind === 'spraying' && <TextField label="Responsável técnico" value={f.agronomist} onChange={set('agronomist')} />}
        {kind === 'harvest' && <TextField label={`Colhido (${season.product.unit ?? 'un'})`} inputMode="decimal" value={f.harvested} onChange={set('harvested')} />}
        {kind === 'harvest' && <TextField label="Justificativa (se dentro da carência)" value={f.override} onChange={set('override')} />}
      </div>
      {kind !== 'harvest' && (
        <ul aria-label="Insumos" className="flex flex-col gap-2">
          {inputs.map((input, i) => (
            <InputRow key={i} farmId={farmId} index={i} value={input} onChange={(v) => setInputs((l) => l.map((x, j) => (j === i ? v : x)))} onRemove={() => setInputs((l) => l.filter((_, j) => j !== i))} />
          ))}
          <li><Button size="sm" onClick={() => setInputs((l) => [...l, { product_id: '', quantity: '' }])}>+ Insumo (baixa do estoque)</Button></li>
        </ul>
      )}
      <TextField label="Observações" value={f.notes} onChange={set('notes')} />
      <div><Button variant="primary" disabled={!planting || !f.date} loading={save.isPending} onClick={() => save.mutate()}>Lançar</Button></div>
    </div>
  )
}

/** Safra: resultado, talhões plantados e caderno de campo (com estorno). */
export default function SeasonPage() {
  const { id = '' } = useParams()
  const client = useQueryClient()
  const season = useQuery({ queryKey: ['agro', 'season', id], queryFn: () => getSeason(id) })
  const farms = useQuery({ queryKey: ['agro', 'farms'], queryFn: listFarms })
  const [p, setP] = useState({ field: '', area: '', variety: '', planted: '' })
  const put = (s: SeasonDetail) => client.setQueryData(['agro', 'season', id], s)
  const plant = useMutation({
    mutationFn: () => addPlanting(id, { field_id: p.field, area_ha: dec(p.area), variety: p.variety || undefined, planted_on: p.planted || undefined }),
    onSuccess: (s) => { put(s); setP({ field: '', area: '', variety: '', planted: '' }) }, onError: fail('Não foi possível incluir o talhão'),
  })
  const cancel = useMutation({ mutationFn: (v: { id: string; reason: string }) => cancelOperation(v.id, v.reason), onSuccess: (s) => { put(s); toast.success('Operação estornada') }, onError: fail('Não foi possível estornar') })
  const status = useMutation({ mutationFn: (next: 'active' | 'closed') => updateSeason(id, { status: next }), onSuccess: put, onError: fail('Não foi possível salvar') })
  if (season.isLoading) return <LoadingState />
  if (season.isError || !season.data) return <ErrorState onRetry={() => void season.refetch()} />
  const s = season.data
  const sum = s.summary
  const farm = farms.data?.find((x) => x.id === s.farm_id)
  const used = new Set(s.plantings.map((x) => x.field_id))
  const free = (farm?.fields ?? []).filter((x) => x.active && !used.has(x.id))
  const open = s.status === 'active'
  const unit = s.product.unit ?? 'un'

  return (
    <>
      <PageHeader title={s.name} description={`${s.crop} · ${farm?.name ?? ''} · desde ${dateBR(s.starts_on)} · produto: ${s.product.name ?? ''}`}
        breadcrumbs={[{ label: 'Safras', to: '/agro/seasons' }, { label: s.name }]}
        actions={<Button variant={open ? 'ghost' : 'primary'} loading={status.isPending} onClick={() => status.mutate(open ? 'closed' : 'active')}>{open ? 'Encerrar safra' : 'Reabrir safra'}</Button>} />
      <section aria-label="Resultado da safra" className="mb-6 grid gap-3 sm:grid-cols-3 xl:grid-cols-6">
        <Stat label="Área plantada" value={`${num(sum.area_ha)} ha`} />
        <Stat label="Custo total" value={formatCents(sum.total_cost_cents)} hint={`insumos ${formatCents(sum.inputs_cost_cents)} · serviços ${formatCents(sum.services_cost_cents)}`} />
        <Stat label="Custo por ha" value={formatCents(sum.cost_per_ha_cents)} />
        <Stat label="Colhido" value={`${num(sum.harvested_quantity, 3)} ${unit}`} />
        <Stat label={`Produtividade (${unit}/ha)`} value={num(sum.yield_per_ha)} hint={sum.target_yield ? `meta ${num(sum.target_yield)}` : undefined} />
        <Stat label={`Custo por ${unit}`} value={sum.cost_per_unit_cents !== null ? formatCents(sum.cost_per_unit_cents) : '—'} />
      </section>
      <div className="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <div className="flex flex-col gap-6">
          {open && <Section title="Lançar no caderno de campo">{farm && <OperationForm season={s} farmId={farm.id} onSaved={put} />}</Section>}
          <Section title="Caderno de campo">
            {s.operations.length === 0 ? <p className="text-sm text-muted">Nenhuma operação.</p> : (
              <ol aria-label="Caderno de campo" className="flex flex-col gap-2">
                {s.operations.map((o) => (
                  <li key={o.id} className={`flex flex-col gap-1 rounded-card border border-line p-3 text-sm ${o.canceled_at ? 'opacity-60' : ''}`}>
                    <div className="flex flex-wrap items-center gap-2">
                      <Badge tone={o.kind === 'harvest' ? 'success' : o.kind === 'spraying' ? 'warning' : 'neutral'}>{o.kind_label}</Badge>
                      <span>{dateBR(o.performed_on)} · {s.plantings.find((x) => x.id === o.planting_id)?.field} · {num(o.area_ha)} ha</span>
                      {o.service_cost_cents > 0 && <span className="text-muted">serviço {formatCents(o.service_cost_cents)}</span>}
                      {o.canceled_at && <Badge tone="danger">Estornada: {o.cancel_reason}</Badge>}
                      {open && !o.canceled_at && (
                        <Button size="sm" variant="ghost" className="ml-auto" onClick={() => { const reason = window.prompt('Motivo do estorno:'); if (reason && reason.trim().length >= 3) cancel.mutate({ id: o.id, reason: reason.trim() }) }}>Estornar</Button>
                      )}
                    </div>
                    {o.inputs.length > 0 && <p className="text-muted">{o.inputs.map((i) => `${i.product}: ${num(i.quantity, 3)} ${i.unit ?? ''}`).join(' · ')}</p>}
                    {o.harvested_quantity && <p>Colhido: <strong>{num(o.harvested_quantity, 3)} {unit}</strong></p>}
                    {o.safe_from && <p className="text-xs">Carência até {dateBR(o.safe_from)}{o.agronomist ? ` · ${o.agronomist}` : ''}</p>}
                    {o.notes && <p className="whitespace-pre-wrap text-xs text-muted">{o.notes}</p>}
                  </li>
                ))}
              </ol>
            )}
          </Section>
        </div>
        <Section title="Talhões plantados">
          <div className="flex flex-col gap-3 text-sm">
            <ul aria-label="Talhões plantados" className="flex flex-col gap-1">
              {sum.plantings.map((x) => (
                <li key={x.planting_id} className="flex flex-wrap justify-between gap-2"><span><strong>{x.field}</strong> · {num(x.area_ha)} ha</span>
                  <span className="text-muted">{formatCents(x.total_cost_cents)} · {num(x.yield_per_ha)} {unit}/ha</span></li>
              ))}
            </ul>
            {open && free.length > 0 && (
              <div className="grid gap-2">
                <SelectField label="Incluir talhão" value={p.field} onChange={(e) => setP({ ...p, field: e.target.value, area: free.find((x) => x.id === e.target.value)?.area_ha.replace('.', ',') ?? '' })}
                  options={[{ value: '', label: 'Escolha' }, ...free.map((x) => ({ value: x.id, label: `${x.name} (${num(x.area_ha)} ha)` }))]} />
                {p.field && (
                  <>
                    <TextField label="Área plantada (ha)" inputMode="decimal" value={p.area} onChange={(e) => setP({ ...p, area: e.target.value })} />
                    <TextField label="Cultivar" value={p.variety} onChange={(e) => setP({ ...p, variety: e.target.value })} />
                    <TextField label="Data do plantio" type="date" value={p.planted} onChange={(e) => setP({ ...p, planted: e.target.value })} />
                    <Button variant="primary" disabled={!(dec(p.area) > 0)} loading={plant.isPending} onClick={() => plant.mutate()}>Incluir</Button>
                  </>
                )}
              </div>
            )}
          </div>
        </Section>
      </div>
    </>
  )
}
