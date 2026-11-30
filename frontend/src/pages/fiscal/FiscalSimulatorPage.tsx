import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import type { ReactNode } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { listOperations, simulate, TAX_NAMES } from '../../features/fiscal/api'
import type { Determination, RuleInfo } from '../../features/fiscal/api'
import { listPeople, listProducts } from '../../features/masterdata/api'
import { listBranches } from '../../features/tenancy/api'
import { toApiError } from '../../lib/api'
import { formatCents, parseMoney } from '../../lib/money'
import { useDebounced } from '../../lib/useDebounced'

const pct = (v: string | null | undefined) => (v === null || v === undefined ? '—' : `${Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 4 })}%`)
const MATCHED: Record<string, string> = {
  operation_kind: 'tipo de operação', operation_id: 'natureza', issuer_regime: 'regime', uf_origin: 'UF de origem', uf_destination: 'UF de destino',
  scope: 'âmbito', recipient_type: 'destinatário', final_consumer: 'consumidor final', ncm_prefix: 'NCM', cest: 'CEST',
  product_origin: 'origem', item_nature: 'natureza do item', product_id: 'produto',
}

/** "Por quê": regra escolhida, nível, condições que a tornaram a mais específica, fonte legal e conferência. */
function Why({ rule }: { rule: RuleInfo | null | undefined }) {
  if (!rule) return null
  return (
    <div className="mt-2 border-t border-line pt-2 text-xs text-muted">
      <p>
        Regra <strong className="text-fg">{rule.name}</strong> · <Badge tone={rule.source === 'company' ? 'accent' : 'neutral'}>{rule.source === 'company' ? 'Empresa' : 'Plataforma'}</Badge>{' '}
        <Badge tone={rule.validated ? 'success' : 'warning'}>{rule.validated ? 'Conferida' : 'A conferir'}</Badge>
      </p>
      <p>Mais específica entre {rule.candidates} aplicáveis — condições: {rule.matched.length ? rule.matched.map((m) => MATCHED[m] ?? m).join(', ') : 'nenhuma (regra geral)'}.</p>
      {rule.legal_act && <p>Fonte: {rule.legal_act}</p>}
    </div>
  )
}

function Card({ title, children, rule }: { title: string; children: ReactNode; rule?: RuleInfo | null }) {
  return (
    <section aria-label={title} className="rounded-lg border border-line bg-surface p-4">
      <h3 className="mb-2 text-sm font-semibold">{title}</h3>
      <div className="text-sm">{children}</div>
      <Why rule={rule} />
    </section>
  )
}

function Result({ r }: { r: Determination }) {
  return (
    <div className="flex flex-col gap-4">
      {r.errors.length > 0 && (
        <div role="alert" className="rounded-lg bg-danger-soft p-3 text-sm">
          <p className="mb-1 font-medium">Falta configurar</p>
          <ul className="list-disc pl-5">{r.errors.map((e) => <li key={e}>{e}</li>)}</ul>
        </div>
      )}
      {r.warnings.length > 0 && (
        <div role="status" className="rounded-lg bg-warning-soft p-3 text-sm">
          <ul className="list-disc pl-5">{r.warnings.map((w) => <li key={w}>{w}</li>)}</ul>
        </div>
      )}
      <p className="text-sm text-muted">
        {r.context.operation.name} · {r.context.uf_origin} → {r.context.uf_destination} ({r.context.scope === 'state' ? 'interna' : 'interestadual'}) · regime {r.context.regime} (CRT {r.context.crt}) ·{' '}
        {r.context.recipient_type === 'contributor' ? 'contribuinte' : r.context.recipient_type === 'exempt' ? 'isento' : 'não contribuinte'}{r.context.final_consumer ? ', consumidor final' : ''}
      </p>
      <div className="grid gap-4 md:grid-cols-2">
        {r.cfop && <Card title="CFOP" rule={r.cfop.rule}><p><strong>{r.cfop.code}</strong> — {r.cfop.description}</p><p className="text-xs text-muted">{r.cfop.reason}</p></Card>}
        {r.icms && (
          <Card title="ICMS" rule={r.icms.rule}>
            <p><strong>{r.icms.code_type.toUpperCase()} {r.icms.code}</strong> — {r.icms.description}</p>
            <p>Alíquota {pct(r.icms.rate)}{r.icms.taxed ? '' : ' (sem destaque do ICMS próprio)'}{r.icms.base_reduction_pct ? ` · redução da base ${pct(r.icms.base_reduction_pct)}` : ''}{r.icms.fcp_rate ? ` · FCP ${pct(r.icms.fcp_rate)}` : ''}</p>
            {r.icms.reason_code_changed && <p className="text-xs text-muted">{r.icms.reason_code_changed}</p>}
          </Card>
        )}
        {r.icms_st && (
          <Card title="ICMS-ST" rule={r.icms_st.rule}>
            <p>MVA {pct(r.icms_st.mva_pct)}{r.icms_st.mva_adjusted ? ` → ajustada ${pct(r.icms_st.mva_adjusted_pct)}` : ''}</p>
            <p>Interna do destino {pct(r.icms_st.internal_rate)} · interestadual {pct(r.icms_st.interstate_rate)}</p>
          </Card>
        )}
        {r.difal && (
          <Card title="DIFAL">
            <p>{pct(r.difal.destination_rate)} (destino) − {pct(r.difal.interstate_rate)} (interestadual) · recolhe o {r.difal.payer === 'sender' ? 'remetente' : 'destinatário'}</p>
            <p className="text-xs text-muted">{r.difal.legal_act}</p>
          </Card>
        )}
        {r.pis_cofins && <Card title="PIS/COFINS" rule={r.pis_cofins.rule}><p>CST <strong>{r.pis_cofins.cst}</strong> · PIS {pct(r.pis_cofins.pis_rate)} · COFINS {pct(r.pis_cofins.cofins_rate)}</p></Card>}
        {r.ipi && <Card title="IPI" rule={r.ipi.rule}><p>CST <strong>{r.ipi.cst}</strong> · {pct(r.ipi.rate)}</p></Card>}
        {r.ibs_cbs && <Card title="CBS/IBS" rule={r.ibs_cbs.rule}><p>CST {r.ibs_cbs.cst} · cClassTrib {r.ibs_cbs.class_trib}</p><p>CBS {pct(r.ibs_cbs.cbs_rate)} · IBS UF {pct(r.ibs_cbs.ibs_uf_rate)} · IBS município {pct(r.ibs_cbs.ibs_mun_rate)}</p></Card>}
      </div>
    </div>
  )
}

/** Simulador: qual a tributação de um item numa operação, e por quê. */
export default function FiscalSimulatorPage() {
  const [operationId, setOperationId] = useState('')
  const [branchId, setBranchId] = useState('')
  const [productId, setProductId] = useState('')
  const [personId, setPersonId] = useState('')
  const [destinationBranchId, setDestinationBranchId] = useState('')
  const [date, setDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [quantity, setQuantity] = useState('')
  const [price, setPrice] = useState('')
  const [productSearch, setProductSearch] = useState('')
  const [personSearch, setPersonSearch] = useState('')
  const productQ = useDebounced(productSearch)
  const personQ = useDebounced(personSearch)

  const operations = useQuery({ queryKey: ['fiscal', 'operations'], queryFn: listOperations })
  const branches = useQuery({ queryKey: ['branches', 'all'], queryFn: () => listBranches({ per_page: 100 }) })
  const products = useQuery({ queryKey: ['products', 'simulator', productQ], queryFn: () => listProducts({ q: productQ || undefined, type: 'product', per_page: 50 }) })
  const people = useQuery({ queryKey: ['people', 'simulator', personQ], queryFn: () => listPeople({ q: personQ || undefined }) })
  const operation = operations.data?.operations.find((o) => o.id === operationId)
  const isTransfer = operation?.kind === 'transfer'
  const run = useMutation({
    mutationFn: () => simulate({
      operation_id: operationId, branch_id: branchId, product_id: productId, date,
      ...(isTransfer ? { destination_branch_id: destinationBranchId } : { person_id: personId }),
      ...(quantity.trim() && price.trim() ? { quantity: quantity.replace(',', '.'), unit_price_cents: parseMoney(price) ?? 0 } : {}),
    }),
  })
  const error = run.error ? toApiError(run.error) : null
  const ready = operationId && branchId && productId && (isTransfer ? destinationBranchId : personId)
  const pick = (label: string) => [{ value: '', label }]

  return (
    <>
      <PageHeader title="Simulador fiscal" description="Escolha a operação, a filial, o produto e o destinatário: o sistema mostra a tributação e qual regra decidiu cada tributo." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Simulador' }]} />
      <div className="flex max-w-5xl flex-col gap-6">
        <Section title="Operação">
          <form noValidate className="grid gap-4 sm:grid-cols-3" onSubmit={(e) => { e.preventDefault(); run.mutate() }}>
            <SelectField label="Natureza da operação" value={operationId} onChange={(e) => setOperationId(e.target.value)} options={[...pick('Selecione'), ...(operations.data?.operations ?? []).filter((o) => o.active).map((o) => ({ value: o.id, label: o.name }))]} />
            <SelectField label="Filial emitente" value={branchId} onChange={(e) => setBranchId(e.target.value)} options={[...pick('Selecione'), ...(branches.data?.rows ?? []).map((b) => ({ value: b.id, label: `${b.name}${b.uf ? ` (${b.uf})` : ''}` }))]} />
            <TextField label="Data" type="date" value={date} onChange={(e) => setDate(e.target.value)} />
            <TextField label="Buscar produto" value={productSearch} onChange={(e) => setProductSearch(e.target.value)} />
            <div className="sm:col-span-2">
              <SelectField label="Produto" value={productId} onChange={(e) => setProductId(e.target.value)} options={[...pick('Selecione'), ...(products.data?.rows ?? []).map((p) => ({ value: p.id, label: `${p.code} – ${p.name}${p.ncm ? ` · NCM ${p.ncm}` : ''}` }))]} />
            </div>
            {isTransfer ? (
              <div className="sm:col-span-3">
                <SelectField label="Filial de destino" value={destinationBranchId} onChange={(e) => setDestinationBranchId(e.target.value)} options={[...pick('Selecione'), ...(branches.data?.rows ?? []).filter((b) => b.id !== branchId).map((b) => ({ value: b.id, label: `${b.name}${b.uf ? ` (${b.uf})` : ''}` }))]} />
              </div>
            ) : (
              <>
                <TextField label="Buscar destinatário" value={personSearch} onChange={(e) => setPersonSearch(e.target.value)} />
                <div className="sm:col-span-2">
                  <SelectField label="Destinatário" value={personId} onChange={(e) => setPersonId(e.target.value)} options={[...pick('Selecione'), ...(people.data?.rows ?? []).map((p) => ({ value: p.id, label: `${p.name}${p.state ? ` (${p.state})` : ''}` }))]} />
                </div>
              </>
            )}
            <TextField label="Quantidade (opcional)" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
            <TextField label="Preço unitário em R$ (opcional)" inputMode="decimal" value={price} onChange={(e) => setPrice(e.target.value)} />
            <p className="self-end text-xs text-muted">Com quantidade e preço, o simulador calcula também os valores.</p>
            <div className="sm:col-span-3"><Button type="submit" variant="primary" disabled={!ready} loading={run.isPending}>Simular</Button></div>
          </form>
        </Section>
        {error && (
          <div role="alert" className="rounded-lg bg-danger-soft p-3 text-sm">
            <p className="font-medium">{error.message}</p>
            <ul className="list-disc pl-5">{Object.values(error.details).flat().map((m) => <li key={m}>{m}</li>)}</ul>
          </div>
        )}
        {run.data && <Section title="Tributação"><Result r={run.data} /></Section>}
        {run.data?.calculation && (
          <Section title="Valores">
            {run.data.calculation.errors.length > 0 && <ul role="alert" className="mb-2 list-disc pl-5 text-sm text-danger">{run.data.calculation.errors.map((e) => <li key={e}>{e}</li>)}</ul>}
            <table className="w-full text-left text-sm">
              <caption className="sr-only">Valores calculados</caption>
              <thead className="text-xs text-muted"><tr><th scope="col">Tributo</th><th scope="col">CST</th><th scope="col">Base</th><th scope="col">Alíquota</th><th scope="col" className="text-right">Valor</th></tr></thead>
              <tbody>
                {run.data.calculation.rows.map((t) => (
                  <tr key={t.tax}><td>{TAX_NAMES[t.tax] ?? t.tax}</td><td>{t.code ?? '—'}</td><td>{formatCents(t.base_cents)}</td><td>{pct(t.rate)}</td><td className="text-right">{formatCents(t.amount_cents)}</td></tr>
                ))}
              </tbody>
            </table>
            <p className="mt-2 text-sm">Somado ao total (ST + FCP-ST + IPI): <strong data-testid="added">{formatCents(run.data.calculation.added_cents)}</strong></p>
            <details className="mt-2"><summary className="cursor-pointer text-xs text-muted">Memória de cálculo</summary>
              <ol className="mt-1 list-decimal pl-5 text-xs">{run.data.calculation.memory.map((m) => <li key={m}>{m}</li>)}</ol>
            </details>
          </Section>
        )}
      </div>
    </>
  )
}
