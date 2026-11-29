import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { assessmentHistory, closeAssessment, getAssessment, getMonthlyInputs, reopenAssessment, saveMonthlyInputs } from '../../features/fiscal/api'
import type { AssessmentItem, MonthlyInput, SimplesAnnexLine } from '../../features/fiscal/api'
import { LalurSection } from '../../features/fiscal/LalurSection'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const previousMonth = () => {
  const d = new Date()
  d.setDate(1)
  d.setMonth(d.getMonth() - 1)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}
const monthLabel = (p: string) => p.split('-').reverse().join('/')
const date = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR')
const pct = (v: string | number) => `${Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 4 })}%`
const money = (v: unknown) => formatCents(Number(v ?? 0))
const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const RBT12_METHOD: Record<string, string> = { sum: 'soma dos 12 meses anteriores', first_month: 'mês de início: receita do mês × 12' }

function Facts({ items }: { items: Array<[string, string, string?]> }) {
  return (
    <dl className="grid gap-3 text-sm sm:grid-cols-4">
      {items.map(([label, value, hint]) => (
        <div key={label}><dt className="text-xs text-muted">{label}</dt><dd className="font-semibold">{value}</dd>{hint && <dd className="text-xs text-muted">{hint}</dd>}</div>
      ))}
    </dl>
  )
}

/** Detalhe próprio de cada tipo de apuração. */
function Details({ a }: { a: AssessmentItem }) {
  const d = a.details
  if (a.kind === 'simples') {
    const method = String(d.rbt12_method ?? '')
    return (
      <div className="flex flex-col gap-3">
        <Facts items={[
          ['RBT12', money(d.rbt12_cents), RBT12_METHOD[method] ?? `média de ${method.replace(/\D/g, '')} meses × 12 (início de atividade)`],
          ['Receita bruta do mês', money(d.revenue_cents), Number(d.returns_cents) > 0 ? `já descontadas devoluções de ${money(d.returns_cents)}` : undefined],
          ...(d.r_factor ? [['Fator "r"', pct(Number(d.r_factor) * 100)] as [string, string]] : []),
        ]} />
        <table className="w-full text-left text-sm">
          <caption className="sr-only">DAS por anexo</caption>
          <thead className="text-xs text-muted"><tr><th scope="col">Anexo</th><th scope="col">Faixa</th><th scope="col">Nominal</th><th scope="col">Efetiva</th><th scope="col">Receita</th><th scope="col">Com ST</th><th scope="col" className="text-right">DAS</th></tr></thead>
          <tbody>
            {((d.annexes ?? []) as SimplesAnnexLine[]).map((l) => (
              <tr key={l.annex} className="border-t border-line">
                <td>{l.annex} — {l.annex_name}</td><td>{l.bracket}ª</td><td>{pct(l.nominal_rate)}</td><td>{pct(l.effective_rate)}</td>
                <td>{formatCents(l.revenue_cents)}</td><td>{formatCents(l.st_substituted_cents)}</td><td className="text-right font-medium">{formatCents(l.das_cents)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    )
  }
  if (a.kind === 'mei') {
    const c = (d.components ?? {}) as Record<string, number>
    const usage = Math.min(Number(d.limit_usage_pct ?? 0), 130)
    return (
      <div className="flex flex-col gap-3 text-sm">
        <Facts items={[['INSS (5% do salário mínimo)', money(c.inss_cents)], ['ICMS', money(c.icms_cents)], ['ISS', money(c.iss_cents)], ['Receita do mês', money(d.revenue_cents)]]} />
        <p>Faturamento no ano: <strong>{money(d.year_revenue_cents)}</strong> de {money(d.limit_cents)} ({Number(d.limit_usage_pct ?? 0).toLocaleString('pt-BR')}%)</p>
        <div className="h-3 w-full overflow-hidden rounded-full bg-surface-2" role="progressbar" aria-label="Uso do limite do MEI" aria-valuenow={Number(d.limit_usage_pct ?? 0)} aria-valuemin={0} aria-valuemax={100}>
          <div className={`h-full ${d.limit_status === 'ok' ? 'bg-success' : d.limit_status === 'warning' ? 'bg-warning' : 'bg-danger'}`} style={{ width: `${(usage / 130) * 100}%` }} />
        </div>
      </div>
    )
  }
  if (a.kind === 'icms') {
    return <Facts items={[
      ['Débitos (vendas)', money(d.debits_cents)], ['Créditos (entradas)', money(d.inbound_credits_cents)], ['Estorno de devoluções', money(d.returns_credits_cents)], ['CIAP (ativo)', money(d.ciap_credits_cents)],
      ['Saldo credor anterior', money(d.previous_balance_cents)], ['ICMS próprio a pagar', money(d.own_due_cents)], ['Saldo credor para o próximo mês', money(d.credit_balance_next_cents)], ['FCP', money(d.fcp_cents)],
    ]} />
  }
  if (a.kind === 'pis_cofins' && d.regime === 'non_cumulative') {
    const line = (tax: 'pis' | 'cofins') => d[tax] as Record<string, number>
    return (
      <table className="w-full text-left text-sm">
        <caption className="sr-only">PIS e COFINS não cumulativos</caption>
        <thead className="text-xs text-muted"><tr><th scope="col" /><th scope="col">Débitos</th><th scope="col">Créditos aproveitados</th><th scope="col">Devoluções</th><th scope="col">Saldo anterior</th><th scope="col">A pagar</th><th scope="col">Saldo para o próximo mês</th></tr></thead>
        <tbody>
          {(['pis', 'cofins'] as const).map((t) => (
            <tr key={t} className="border-t border-line">
              <th scope="row">{t.toUpperCase()}</th><td>{money(line(t).debits_cents)}</td><td>{money(line(t).usable_credits_cents)}</td><td>{money(line(t).returns_credits_cents)}</td>
              <td>{money(line(t).previous_balance_cents)}</td><td className="font-medium">{money(line(t).due_cents)}</td><td>{money(line(t).credit_balance_next_cents)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    )
  }
  if (a.kind === 'pis_cofins') {
    return <Facts items={[['Receita bruta do mês', money(d.revenue_cents)], ['Base (sem ICMS, se Tema 69)', money(d.base_cents)], ['PIS', money(d.pis_cents)], ['COFINS', money(d.cofins_cents)]]} />
  }
  if (a.kind === 'ipi') {
    return <Facts items={[['Débitos (saídas)', money(d.debits_cents)], ['Créditos (entradas)', money(d.credits_cents)], ['Devoluções', money(d.returns_credits_cents)], ['Saldo anterior', money(d.previous_balance_cents)], ['Saldo para o próximo mês', money(d.credit_balance_next_cents)]]} />
  }
  if (a.kind === 'irpj_csll_estimate') {
    const r = (d.revenue_estimate ?? {}) as Record<string, number>
    const adj = d.annual_adjustment as Record<string, number | string> | undefined
    return <Facts items={[
      ['Método', d.method === 'balance' ? 'Balancete de suspensão/redução' : 'Receita bruta'],
      ['Estimativa pela receita (IRPJ + adicional / CSLL)', `${money(r.irpj_cents + r.irpj_additional_cents)} / ${money(r.csll_cents)}`],
      ['IRPJ do mês', money(d.irpj_due_cents)], ['CSLL do mês', money(d.csll_due_cents)],
      ...(adj ? [['Ajuste anual (prévia) IRPJ / CSLL', `${money(adj.irpj_cents)} / ${money(adj.csll_cents)}`, `vence ${date(String(adj.due_date))}`] as [string, string, string]] : []),
    ]} />
  }
  if (d.method === 'quarterly') {
    const ir = d.irpj_result as Record<string, number>
    const cs = d.csll_result as Record<string, number>
    const before = d.part_b_before as Record<string, number>
    const next = d.part_b_next as Record<string, number>
    return (
      <table className="w-full text-left text-sm">
        <caption className="sr-only">LALUR e LACS do trimestre</caption>
        <thead className="text-xs text-muted"><tr><th scope="col" /><th scope="col">Lucro ajustado</th><th scope="col">Parte B antes</th><th scope="col">Compensado (até 30%)</th><th scope="col">Base tributável</th><th scope="col">Imposto</th><th scope="col">Parte B depois</th></tr></thead>
        <tbody>
          <tr className="border-t border-line"><th scope="row">IRPJ (LALUR)</th><td>{money(ir.adjusted_cents)}</td><td>{money(before.irpj)}</td><td>{money(ir.compensated_cents)}</td><td>{money(ir.taxable_cents)}</td><td>{money(d.irpj_cents)} + {money(d.irpj_additional_cents)}</td><td>{money(next.irpj)}</td></tr>
          <tr className="border-t border-line"><th scope="row">CSLL (LACS)</th><td>{money(cs.adjusted_cents)}</td><td>{money(before.csll)}</td><td>{money(cs.compensated_cents)}</td><td>{money(cs.taxable_cents)}</td><td>{money(d.csll_cents)}</td><td>{money(next.csll)}</td></tr>
        </tbody>
      </table>
    )
  }
  const p = (d.presumption ?? {}) as Record<string, string>
  return <Facts items={[
    ['Receita de mercadorias', money(d.goods_revenue_cents)], ['Receita de serviços', money(d.services_revenue_cents)], ['Outras receitas', money(d.other_revenue_cents)],
    ['Presunção IRPJ / CSLL', `${pct(p.goods_irpj ?? 0)} / ${pct(p.goods_csll ?? 0)} (mercadorias)`],
    ['Base do IRPJ', money(d.irpj_base_cents)], ['IRPJ 15% + adicional', `${money(d.irpj_cents)} + ${money(d.irpj_additional_cents)}`], ['Base da CSLL', money(d.csll_base_cents)], ['CSLL 9%', money(d.csll_cents)],
  ]} />
}

function AssessmentCard({ a, period, canManage, onReopen }: { a: AssessmentItem; period: string; canManage: boolean; onReopen: (id: string) => void }) {
  const client = useQueryClient()
  const [confirm, setConfirm] = useState(false)
  const close = useMutation({
    mutationFn: () => closeAssessment({ period, kind: a.kind, branch_id: a.branch?.id ?? null }),
    onSuccess: () => { setConfirm(false); void client.invalidateQueries({ queryKey: ['assessments'] }); toast.success('Apuração fechada', 'As guias foram lançadas no contas a pagar.') },
    onError: (e) => { setConfirm(false); fail('Não foi possível fechar')(e) },
  })
  return (
    <Section
      title={a.label}
      actions={a.closed ? (
        <span className="flex items-center gap-2"><Badge tone="success">Fechada</Badge>{canManage && <Button size="sm" aria-label={`Reabrir ${a.label}`} onClick={() => onReopen(a.closed!.id)}>Reabrir</Button>}</span>
      ) : canManage ? <Button variant="primary" aria-label={`Fechar ${a.label}`} disabled={a.errors.length > 0} onClick={() => setConfirm(true)}>Fechar</Button> : <Badge tone="warning">Prévia</Badge>}
    >
      <div className="flex flex-col gap-4">
        <dl className="flex flex-wrap gap-6">
          <div><dt className="text-xs text-muted">A pagar</dt><dd className="text-2xl font-bold" data-testid={`amount-${a.kind}`}>{formatCents(a.amount_cents)}</dd></div>
          <div><dt className="text-xs text-muted">Vencimento</dt><dd className="text-lg">{date(a.due_date)}</dd></div>
        </dl>
        {a.errors.length > 0 && <ul role="alert" className="list-disc rounded-ctl bg-danger-soft p-3 pl-8 text-sm">{a.errors.map((e) => <li key={e}>{e}</li>)}</ul>}
        {a.warnings.length > 0 && <ul role="status" className="list-disc rounded-ctl bg-warning-soft p-3 pl-8 text-sm">{a.warnings.map((w) => <li key={w}>{w}</li>)}</ul>}
        <Details a={a} />
        {a.guides.length > 0 && (
          <table className="w-full text-left text-sm">
            <caption className="sr-only">Guias de {a.label}</caption>
            <thead className="text-xs text-muted"><tr><th scope="col">Guia</th><th scope="col">Código</th><th scope="col">Vencimento</th><th scope="col" className="text-right">Valor</th></tr></thead>
            <tbody>{a.guides.map((g) => <tr key={g.code} className="border-t border-line"><td>{g.label}</td><td>{g.code}</td><td>{date(g.due_date)}</td><td className="text-right font-medium">{formatCents(g.amount_cents)}</td></tr>)}</tbody>
          </table>
        )}
        <p className="text-xs text-muted">Fonte: {a.legal_act}. Conferir com o contador; a guia é emitida no portal do fisco.</p>
      </div>
      <ConfirmationDialog open={confirm} title={`Fechar ${a.label}`} confirmLabel="Fechar apuração" loading={close.isPending}
        description={`O resultado de ${monthLabel(period)} será gravado, as guias entram no contas a pagar e o mês fica travado para novos faturamentos e entradas.`}
        onConfirm={() => close.mutate()} onCancel={() => setConfirm(false)} />
    </Section>
  )
}

function MonthlyInputs({ canManage }: { canManage: boolean }) {
  const client = useQueryClient()
  const inputs = useQuery({ queryKey: ['assessments', 'inputs'], queryFn: getMonthlyInputs })
  type Field = 'external_revenue_cents' | 'payroll_cents' | 'other_revenue_cents'
  const [draft, setDraft] = useState<Record<string, Partial<Record<Field, string>>>>({})
  const value = (m: MonthlyInput, k: Field) => draft[m.period]?.[k] ?? centsToField(m[k] || null)
  const set = (m: MonthlyInput, k: Field, v: string) => setDraft((d) => ({ ...d, [m.period]: { ...d[m.period], [k]: v } }))
  const save = useMutation({
    mutationFn: () => saveMonthlyInputs((inputs.data ?? []).map((m) => ({ period: m.period, external_revenue_cents: parseMoney(value(m, 'external_revenue_cents')) || 0,
      payroll_cents: parseMoney(value(m, 'payroll_cents')) || 0, other_revenue_cents: parseMoney(value(m, 'other_revenue_cents')) || 0 }))),
    onSuccess: () => { setDraft({}); void client.invalidateQueries({ queryKey: ['assessments'] }); toast.success('Valores salvos') },
    onError: fail('Não foi possível salvar'),
  })
  if (!inputs.data) return null
  const cell = (m: MonthlyInput, k: Field, label: string) => (
    <td className="py-1"><input aria-label={`${label} de ${monthLabel(m.period)}`} inputMode="decimal" disabled={!canManage} className="h-8 w-32 rounded-ctl border border-line bg-surface px-2 text-right" value={value(m, k)} onChange={(e) => set(m, k, e.target.value)} /></td>
  )
  return (
    <div className="flex flex-col gap-3 overflow-x-auto">
      <table className="w-full min-w-[34rem] text-left text-sm">
        <caption className="sr-only">Valores informados por mês</caption>
        <thead className="text-xs text-muted"><tr><th scope="col">Mês</th><th scope="col">Receita fora do sistema</th><th scope="col">Folha de salários</th><th scope="col">Outras receitas</th></tr></thead>
        <tbody>
          {inputs.data.map((m) => (
            <tr key={m.period} className="border-t border-line">
              <td className="py-1">{monthLabel(m.period)}</td>{cell(m, 'external_revenue_cents', 'Receita')}{cell(m, 'payroll_cents', 'Folha')}{cell(m, 'other_revenue_cents', 'Outras receitas')}
            </tr>
          ))}
        </tbody>
      </table>
      {canManage && <div><Button variant="primary" disabled={Object.keys(draft).length === 0} loading={save.isPending} onClick={() => save.mutate()}>Salvar valores</Button></div>}
    </div>
  )
}

/** Apurações do mês: DAS (Simples/MEI) ou, no Presumido, ICMS por filial, PIS/COFINS e IRPJ/CSLL trimestral. */
export default function AssessmentsPage() {
  const canManage = can(useAuthStore((s) => s.user), 'fiscal.manage')
  const client = useQueryClient()
  const [period, setPeriod] = useState(previousMonth)
  const [reopening, setReopening] = useState<string | null>(null)
  const [reason, setReason] = useState('')
  const preview = useQuery({ queryKey: ['assessments', 'preview', period], queryFn: () => getAssessment(period), retry: false })
  const history = useQuery({ queryKey: ['assessments', 'history'], queryFn: assessmentHistory })
  const reopen = useMutation({
    mutationFn: () => reopenAssessment(reopening!, reason),
    onSuccess: () => { setReopening(null); setReason(''); void client.invalidateQueries({ queryKey: ['assessments'] }); toast.success('Apuração reaberta') },
    onError: fail('Não foi possível reabrir'),
  })

  return (
    <>
      <PageHeader title="Apurações" description="Quanto pagar no mês. Feche cada apuração para lançar as guias no contas a pagar e travar o período." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Apurações' }]} />
      <div className="flex max-w-5xl flex-col gap-6">
        <div className="max-w-xs"><TextField label="Mês" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></div>
        {preview.isLoading && <LoadingState />}
        {preview.isError && <ErrorState message={Object.values(toApiError(preview.error).details).flat()[0] ?? toApiError(preview.error).message} />}
        {preview.data?.assessments.map((a) => (
          <AssessmentCard key={`${a.kind}-${a.branch?.id ?? ''}`} a={a} period={period} canManage={canManage} onReopen={setReopening} />
        ))}
        {preview.data?.regime === 'real' && <LalurSection key={period.slice(0, 4)} period={period} canManage={canManage} />}
        <Section title="Valores informados por mês" description="Receita de meses antes de usar o sistema (RBT12 do Simples), folha de salários (fator &quot;r&quot;) e outras receitas — financeiras, aluguéis, ganhos — que entram 100% no IRPJ/CSLL do Presumido.">
          <MonthlyInputs canManage={canManage} />
        </Section>
        {(history.data?.length ?? 0) > 0 && (
          <Section title="Histórico">
            <ul aria-label="Apurações fechadas" className="flex flex-col gap-1 text-sm">
              {history.data!.map((h) => (
                <li key={h.id} className="flex flex-wrap items-center gap-2">
                  <span className="font-medium">{h.kind.toUpperCase().replace('_', '/')} {h.period_label}</span> · {formatCents(h.amount_cents)} · vence {date(h.due_date)}
                  <Badge tone={h.status === 'closed' ? 'success' : 'neutral'}>{h.status === 'closed' ? 'Fechada' : 'Reaberta'}</Badge>
                  {h.reopen_reason && <span className="text-xs text-muted">motivo: {h.reopen_reason}</span>}
                </li>
              ))}
            </ul>
          </Section>
        )}
      </div>
      <Modal open={reopening !== null} onClose={() => setReopening(null)} title="Reabrir apuração"
        footer={<><Button onClick={() => setReopening(null)}>Cancelar</Button><Button variant="primary" disabled={reason.trim().length < 10} loading={reopen.isPending} onClick={() => reopen.mutate()}>Reabrir</Button></>}>
        <p className="mb-3 text-sm">As guias em aberto serão canceladas e o mês volta a aceitar alterações. Fica registrado na auditoria.</p>
        <TextField label="Motivo" value={reason} onChange={(e) => setReason(e.target.value)} hint="Mínimo de 10 caracteres" />
      </Modal>
    </>
  )
}
