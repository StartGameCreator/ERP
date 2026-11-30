import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { listServices } from '../../features/agenda/api'
import type { AgendaService } from '../../features/agenda/api'
import {
  createBatch, createInsurer, createPlan, downloadBatch, getBatch, listBatches, listClaims, listInsurers, saveInsurerPrices, settleBatch, updateInsurer, updatePlan,
} from '../../features/clinic/api'
import type { ClaimBatch, Insurer } from '../../features/clinic/api'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('pt-BR')

/** Tabela do convênio: valor pago pela operadora, coparticipação do paciente e código TUSS por procedimento. */
function PriceTable({ insurer, services, onSaved }: { insurer: Insurer; services: AgendaService[]; onSaved: (i: Insurer) => void }) {
  const [rows, setRows] = useState(() => Object.fromEntries(insurer.prices.map((p) => [p.product_id, { price: centsToField(p.price_cents), copay: centsToField(p.copay_cents), tuss: p.tuss_code ?? '' }])))
  const save = useMutation({
    mutationFn: () => saveInsurerPrices(insurer.id, Object.entries(rows).filter(([, r]) => r.price.trim() !== '').map(([product_id, r]) => ({
      product_id, price_cents: parseMoney(r.price) ?? 0, copay_cents: parseMoney(r.copay) ?? 0, tuss_code: r.tuss.trim() || null,
    }))),
    onSuccess: (i) => { onSaved(i); toast.success('Tabela salva') }, onError: fail('Não foi possível salvar a tabela'),
  })
  if (services.length === 0) return <p className="text-sm text-muted">Cadastre os procedimentos em Produtos (tipo serviço).</p>
  return (
    <div className="flex flex-col gap-2">
      <table className="text-sm">
        <thead><tr className="text-left text-xs text-muted"><th className="py-1">Procedimento</th><th>Valor do convênio</th><th>Coparticipação</th><th>TUSS</th></tr></thead>
        <tbody>
          {services.map((s) => {
            const r = rows[s.id] ?? { price: '', copay: '', tuss: '' }
            const set = (k: keyof typeof r) => (e: { target: { value: string } }) => setRows((m) => ({ ...m, [s.id]: { ...r, [k]: e.target.value } }))
            return (
              <tr key={s.id}>
                <td className="py-1 pr-2">{s.name} <span className="text-xs text-muted">(particular {formatCents(s.price_cents)})</span></td>
                <td className="pr-1"><input aria-label={`${s.name}: valor do convênio`} inputMode="decimal" placeholder="não atende" value={r.price} onChange={set('price')} className="w-28 rounded-ctl border border-line bg-surface px-2 py-1" /></td>
                <td className="pr-1"><input aria-label={`${s.name}: coparticipação`} inputMode="decimal" value={r.copay} onChange={set('copay')} className="w-24 rounded-ctl border border-line bg-surface px-2 py-1" /></td>
                <td><input aria-label={`${s.name}: código TUSS`} inputMode="numeric" maxLength={8} value={r.tuss} onChange={set('tuss')} className="w-28 rounded-ctl border border-line bg-surface px-2 py-1" /></td>
              </tr>
            )
          })}
        </tbody>
      </table>
      <div><Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Salvar tabela</Button></div>
    </div>
  )
}

function InsurerEditor({ insurer, services, onSaved }: { insurer: Insurer; services: AgendaService[]; onSaved: (i: Insurer) => void }) {
  const [plan, setPlan] = useState('')
  const [days, setDays] = useState(String(insurer.payment_days))
  const addPlan = useMutation({ mutationFn: () => createPlan(insurer.id, plan.trim()), onSuccess: (i) => { onSaved(i); setPlan('') }, onError: fail('Não foi possível criar o plano') })
  const togglePlan = useMutation({ mutationFn: (v: { id: string; active: boolean }) => updatePlan(v.id, { active: v.active }), onSuccess: onSaved, onError: fail('Não foi possível salvar') })
  const edit = useMutation({ mutationFn: (input: Parameters<typeof updateInsurer>[1]) => updateInsurer(insurer.id, input), onSuccess: (i) => { onSaved(i); toast.success('Operadora salva') }, onError: fail('Não foi possível salvar') })
  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-wrap items-end gap-3">
        <TextField label="Prazo de pagamento (dias)" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} />
        <Button onClick={() => edit.mutate({ payment_days: Number(days) || 0 })}>Salvar prazo</Button>
        <CheckboxField label="Ativa" checked={insurer.active} onChange={(e) => edit.mutate({ active: e.target.checked })} />
      </div>
      <div>
        <h3 className="mb-2 text-sm font-semibold">Planos</h3>
        <ul aria-label="Planos" className="mb-2 flex flex-wrap gap-2">
          {insurer.plans.map((p) => (
            <li key={p.id}><button type="button" onClick={() => togglePlan.mutate({ id: p.id, active: !p.active })} aria-label={`Plano ${p.name}: ${p.active ? 'desativar' : 'ativar'}`}
              className="rounded-ctl border border-line px-3 py-1 text-sm hover:bg-surface-2">{p.name} {!p.active && <Badge tone="neutral">inativo</Badge>}</button></li>
          ))}
        </ul>
        <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); if (plan.trim().length >= 2) addPlan.mutate() }}>
          <TextField label="Novo plano" value={plan} onChange={(e) => setPlan(e.target.value)} />
          <Button type="submit" disabled={plan.trim().length < 2} loading={addPlan.isPending}>Adicionar</Button>
        </form>
      </div>
      <div><h3 className="mb-2 text-sm font-semibold">Tabela de procedimentos</h3><PriceTable key={insurer.id} insurer={insurer} services={services} onSaved={onSaved} /></div>
    </div>
  )
}

/** Retorno do lote: quanto foi pago por guia; o que faltar é glosa e precisa de motivo. */
function BatchDetail({ batchId, onClose }: { batchId: string; onClose: () => void }) {
  const client = useQueryClient()
  const batch = useQuery({ queryKey: ['clinic', 'batch', batchId], queryFn: () => getBatch(batchId) })
  const [paid, setPaid] = useState<Record<string, { value: string; reason: string }>>({})
  const settle = useMutation({
    mutationFn: (b: ClaimBatch) => settleBatch(b.id, (b.claims ?? []).map((c) => {
      const v = paid[c.id]
      return { id: c.id, paid_cents: v ? parseMoney(v.value) ?? 0 : c.amount_cents, denial_reason: v?.reason || undefined }
    })),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['clinic'] }); toast.success('Retorno registrado') }, onError: fail('Não foi possível registrar o retorno'),
  })
  if (batch.isLoading) return <LoadingState />
  if (batch.isError || !batch.data) return <ErrorState onRetry={() => void batch.refetch()} />
  const b = batch.data
  const open = b.status === 'sent'
  return (
    <Section title={`Lote ${b.number} — ${b.insurer ?? ''}`} description={`Enviado em ${day(b.sent_at)} · ${formatCents(b.total_cents)}${open ? '' : ` · pago ${formatCents(b.paid_cents)} · glosa ${formatCents(b.denied_cents)}`}`}>
      <div className="flex flex-col gap-3">
        <table className="text-sm">
          <thead><tr className="text-left text-xs text-muted"><th className="py-1">Data</th><th>Paciente</th><th>Procedimento</th><th>Valor</th><th>{open ? 'Pago' : 'Situação'}</th>{open && <th>Motivo da glosa</th>}</tr></thead>
          <tbody>
            {(b.claims ?? []).map((c) => {
              const v = paid[c.id] ?? { value: centsToField(c.amount_cents), reason: '' }
              return (
                <tr key={c.id}>
                  <td className="py-1 pr-2">{day(c.service_date)}</td><td className="pr-2">{c.patient}</td><td className="pr-2">{c.procedure}</td><td className="pr-2">{formatCents(c.amount_cents)}</td>
                  {open ? (
                    <>
                      <td className="pr-1"><input aria-label={`Pago: ${c.patient} ${c.procedure}`} inputMode="decimal" value={v.value} onChange={(e) => setPaid((m) => ({ ...m, [c.id]: { ...v, value: e.target.value } }))} className="w-24 rounded-ctl border border-line bg-surface px-2 py-1" /></td>
                      <td><input aria-label={`Motivo: ${c.patient} ${c.procedure}`} value={v.reason} onChange={(e) => setPaid((m) => ({ ...m, [c.id]: { ...v, reason: e.target.value } }))} className="w-full rounded-ctl border border-line bg-surface px-2 py-1" /></td>
                    </>
                  ) : <td><Badge tone={c.status === 'paid' ? 'success' : c.status === 'denied' ? 'danger' : 'warning'}>{c.status_label}</Badge>{c.denial_reason && <span className="ml-1 text-xs text-muted">{c.denial_reason}</span>}</td>}
                </tr>
              )
            })}
          </tbody>
        </table>
        <div className="flex flex-wrap gap-2">
          {open && <Button variant="primary" loading={settle.isPending} onClick={() => settle.mutate(b)}>Registrar retorno</Button>}
          <Button onClick={() => void downloadBatch(b).catch(fail('Não foi possível baixar'))}>Baixar planilha</Button>
          <Button variant="ghost" onClick={onClose}>Fechar</Button>
        </div>
      </div>
    </Section>
  )
}

/** Faturamento: guias a enviar por operadora, fechar lote (vira título a receber) e retorno dos lotes. */
function Billing({ insurers }: { insurers: Insurer[] }) {
  const client = useQueryClient()
  const pending = useQuery({ queryKey: ['clinic', 'claims', 'pending'], queryFn: () => listClaims({ status: 'pending' }) })
  const batches = useQuery({ queryKey: ['clinic', 'batches'], queryFn: listBatches })
  const [openId, setOpenId] = useState<string | null>(null)
  const close = useMutation({
    mutationFn: (insurerId: string) => createBatch(insurerId),
    onSuccess: (b) => { void client.invalidateQueries({ queryKey: ['clinic'] }); setOpenId(b.id); toast.success(`Lote ${b.number} fechado`, 'Título a receber lançado no financeiro.') },
    onError: fail('Não foi possível fechar o lote'),
  })
  const byInsurer = insurers.map((i) => ({ insurer: i, claims: (pending.data ?? []).filter((c) => c.insurer_id === i.id) })).filter((x) => x.claims.length > 0)
  return (
    <div className="flex flex-col gap-6">
      <Section title="Guias a enviar">
        {pending.isLoading ? <LoadingState /> : byInsurer.length === 0 ? <p className="text-sm text-muted">Nenhuma guia a enviar.</p> : (
          <ul className="flex flex-col gap-2 text-sm">
            {byInsurer.map(({ insurer, claims }) => (
              <li key={insurer.id} className="flex flex-wrap items-center gap-3">
                <strong>{insurer.name}</strong><span>{claims.length} guia(s) · {formatCents(claims.reduce((s, c) => s + c.amount_cents, 0))}</span>
                <Button size="sm" variant="primary" loading={close.isPending && close.variables === insurer.id} onClick={() => close.mutate(insurer.id)}>Fechar lote</Button>
              </li>
            ))}
          </ul>
        )}
      </Section>
      <Section title="Lotes">
        {(batches.data ?? []).length === 0 ? <p className="text-sm text-muted">Nenhum lote.</p> : (
          <ul aria-label="Lotes" className="flex flex-col divide-y divide-line text-sm">
            {batches.data!.map((b) => (
              <li key={b.id} className="flex flex-wrap items-center gap-3 py-2">
                <strong>Lote {b.number}</strong><span>{b.insurer}</span><span>{formatCents(b.total_cents)}</span>
                <Badge tone={b.status === 'sent' ? 'warning' : 'success'}>{b.status === 'sent' ? 'Aguardando retorno' : `Pago ${formatCents(b.paid_cents)}`}</Badge>
                <Button size="sm" onClick={() => setOpenId(b.id)}>Abrir</Button>
              </li>
            ))}
          </ul>
        )}
      </Section>
      {openId && <BatchDetail key={openId} batchId={openId} onClose={() => setOpenId(null)} />}
    </div>
  )
}

/** Convênios: operadoras (planos e tabela de procedimentos) e faturamento (guias, lotes e retorno). */
export default function InsurancePage() {
  const client = useQueryClient()
  const insurers = useQuery({ queryKey: ['clinic', 'insurers'], queryFn: listInsurers })
  const services = useQuery({ queryKey: ['agenda', 'services'], queryFn: listServices })
  const [tab, setTab] = useState<'insurers' | 'billing'>('insurers')
  const [selectedId, setSelectedId] = useState('')
  const [f, setF] = useState({ name: '', ans: '', document: '' })
  const selected = insurers.data?.find((i) => i.id === selectedId) ?? insurers.data?.[0]
  const put = (i: Insurer) => client.setQueryData<Insurer[]>(['clinic', 'insurers'], (list) => list?.map((x) => (x.id === i.id ? i : x)))
  const create = useMutation({
    mutationFn: () => createInsurer({ name: f.name.trim(), ans_code: f.ans.trim() || undefined, document: f.document.trim() || undefined }),
    onSuccess: (i) => { void client.invalidateQueries({ queryKey: ['clinic', 'insurers'] }); setSelectedId(i.id); setF({ name: '', ans: '', document: '' }); toast.success('Operadora cadastrada') },
    onError: fail('Não foi possível cadastrar'),
  })
  return (
    <>
      <PageHeader title="Convênios" description="Operadoras, tabela de procedimentos e faturamento das guias." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Convênios' }]} />
      <div role="tablist" className="mb-4 flex gap-2">
        <Button role="tab" aria-selected={tab === 'insurers'} variant={tab === 'insurers' ? 'primary' : 'secondary'} onClick={() => setTab('insurers')}>Operadoras</Button>
        <Button role="tab" aria-selected={tab === 'billing'} variant={tab === 'billing' ? 'primary' : 'secondary'} onClick={() => setTab('billing')}>Faturamento</Button>
      </div>
      {insurers.isLoading ? <LoadingState /> : insurers.isError ? <ErrorState onRetry={() => void insurers.refetch()} /> : tab === 'billing' ? <Billing insurers={insurers.data ?? []} /> : (
        <div className="flex max-w-5xl flex-col gap-6">
          <Section title="Operadoras">
            <div className="flex flex-col gap-3">
              <form className="grid items-end gap-2 sm:grid-cols-4" onSubmit={(e) => { e.preventDefault(); if (f.name.trim().length >= 2) create.mutate() }}>
                <TextField label="Nova operadora" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} />
                <TextField label="Registro ANS" inputMode="numeric" maxLength={6} value={f.ans} onChange={(e) => setF({ ...f, ans: e.target.value })} />
                <TextField label="CNPJ" inputMode="numeric" value={f.document} onChange={(e) => setF({ ...f, document: e.target.value })} />
                <Button type="submit" variant="primary" disabled={f.name.trim().length < 2} loading={create.isPending}>Cadastrar</Button>
              </form>
              {(insurers.data ?? []).length > 0 && (
                <div className="w-64"><SelectField label="Operadora" value={selected?.id ?? ''} onChange={(e) => setSelectedId(e.target.value)}
                  options={insurers.data!.map((i) => ({ value: i.id, label: `${i.name}${i.active ? '' : ' (inativa)'}` }))} /></div>
              )}
            </div>
          </Section>
          {selected && <Section key={selected.id} title={selected.name} description={selected.ans_code ? `Registro ANS ${selected.ans_code}` : undefined}><InsurerEditor insurer={selected} services={services.data ?? []} onSaved={put} /></Section>}
        </div>
      )}
    </>
  )
}
