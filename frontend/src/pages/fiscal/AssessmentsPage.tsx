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
import type { Assessment, MonthlyInput } from '../../features/fiscal/api'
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
const pct = (v: string) => `${Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 4 })}%`
const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const RBT12_METHOD: Record<string, string> = { sum: 'soma dos 12 meses anteriores', first_month: 'mês de início: receita do mês × 12' }

function SimplesDetail({ a }: { a: Assessment }) {
  return (
    <div className="flex flex-col gap-4">
      <dl className="grid gap-3 text-sm sm:grid-cols-4">
        <div><dt className="text-xs text-muted">RBT12</dt><dd className="font-semibold">{formatCents(a.rbt12_cents ?? 0)}</dd>
          <dd className="text-xs text-muted">{RBT12_METHOD[a.rbt12_method ?? ''] ?? `média de ${a.rbt12_method?.replace(/\D/g, '')} meses × 12 (início de atividade)`}</dd></div>
        <div><dt className="text-xs text-muted">Receita bruta do mês</dt><dd className="font-semibold">{formatCents(a.revenue_cents)}</dd>
          {a.returns_cents > 0 && <dd className="text-xs text-muted">já descontadas devoluções de {formatCents(a.returns_cents)}</dd>}</div>
        {a.r_factor && <div><dt className="text-xs text-muted">Fator "r"</dt><dd>{pct(String(Number(a.r_factor) * 100))}</dd></div>}
      </dl>
      <table className="w-full text-left text-sm">
        <caption className="sr-only">DAS por anexo</caption>
        <thead className="text-xs text-muted"><tr><th scope="col">Anexo</th><th scope="col">Faixa</th><th scope="col">Nominal</th><th scope="col">Efetiva</th><th scope="col">Receita</th><th scope="col">Com ST</th><th scope="col" className="text-right">DAS</th></tr></thead>
        <tbody>
          {(a.annexes ?? []).map((l) => (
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

function MeiDetail({ a }: { a: Assessment }) {
  const usage = Math.min(a.limit_usage_pct ?? 0, 130)
  return (
    <div className="flex flex-col gap-4 text-sm">
      <dl className="grid gap-3 sm:grid-cols-4">
        <div><dt className="text-xs text-muted">INSS (5% do salário mínimo)</dt><dd>{formatCents(a.components?.inss_cents ?? 0)}</dd></div>
        <div><dt className="text-xs text-muted">ICMS</dt><dd>{formatCents(a.components?.icms_cents ?? 0)}</dd></div>
        <div><dt className="text-xs text-muted">ISS</dt><dd>{formatCents(a.components?.iss_cents ?? 0)}</dd></div>
        <div><dt className="text-xs text-muted">Receita do mês</dt><dd>{formatCents(a.revenue_cents)}</dd></div>
      </dl>
      <div>
        <p className="mb-1">Faturamento no ano: <strong>{formatCents(a.year_revenue_cents ?? 0)}</strong> de {formatCents(a.limit_cents ?? 0)} ({(a.limit_usage_pct ?? 0).toLocaleString('pt-BR')}%)</p>
        <div className="h-3 w-full overflow-hidden rounded-full bg-surface-2" role="progressbar" aria-label="Uso do limite do MEI" aria-valuenow={a.limit_usage_pct} aria-valuemin={0} aria-valuemax={100}>
          <div className={`h-full ${a.limit_status === 'ok' ? 'bg-success' : a.limit_status === 'warning' ? 'bg-warning' : 'bg-danger'}`} style={{ width: `${(usage / 130) * 100}%` }} />
        </div>
      </div>
    </div>
  )
}

function MonthlyInputs({ canManage }: { canManage: boolean }) {
  const client = useQueryClient()
  const inputs = useQuery({ queryKey: ['assessments', 'inputs'], queryFn: getMonthlyInputs })
  const [draft, setDraft] = useState<Record<string, { revenue: string; payroll: string }>>({})
  const value = (m: MonthlyInput, k: 'revenue' | 'payroll') => draft[m.period]?.[k] ?? centsToField((k === 'revenue' ? m.external_revenue_cents : m.payroll_cents) || null)
  const set = (m: MonthlyInput, k: 'revenue' | 'payroll', v: string) => setDraft((d) => ({ ...d, [m.period]: { revenue: value(m, 'revenue'), payroll: value(m, 'payroll'), [k]: v } }))
  const save = useMutation({
    mutationFn: () => saveMonthlyInputs((inputs.data ?? []).map((m) => ({ period: m.period, external_revenue_cents: parseMoney(value(m, 'revenue')) || 0, payroll_cents: parseMoney(value(m, 'payroll')) || 0 }))),
    onSuccess: () => { setDraft({}); void client.invalidateQueries({ queryKey: ['assessments'] }); toast.success('Valores salvos') },
    onError: fail('Não foi possível salvar'),
  })
  if (!inputs.data) return null
  return (
    <div className="flex flex-col gap-3">
      <table className="w-full text-left text-sm">
        <caption className="sr-only">Receita fora do sistema e folha por mês</caption>
        <thead className="text-xs text-muted"><tr><th scope="col">Mês</th><th scope="col">Receita fora do sistema (R$)</th><th scope="col">Folha de salários (R$)</th></tr></thead>
        <tbody>
          {inputs.data.map((m) => (
            <tr key={m.period} className="border-t border-line">
              <td className="py-1">{monthLabel(m.period)}</td>
              <td className="py-1"><input aria-label={`Receita de ${monthLabel(m.period)}`} inputMode="decimal" disabled={!canManage} className="h-8 w-36 rounded-ctl border border-line bg-surface px-2 text-right" value={value(m, 'revenue')} onChange={(e) => set(m, 'revenue', e.target.value)} /></td>
              <td className="py-1"><input aria-label={`Folha de ${monthLabel(m.period)}`} inputMode="decimal" disabled={!canManage} className="h-8 w-36 rounded-ctl border border-line bg-surface px-2 text-right" value={value(m, 'payroll')} onChange={(e) => set(m, 'payroll', e.target.value)} /></td>
            </tr>
          ))}
        </tbody>
      </table>
      {canManage && <div><Button variant="primary" disabled={Object.keys(draft).length === 0} loading={save.isPending} onClick={() => save.mutate()}>Salvar valores</Button></div>}
    </div>
  )
}

/** Apurações mensais: Simples Nacional (DAS por anexo) e MEI (DAS fixo e limite). */
export default function AssessmentsPage() {
  const canManage = can(useAuthStore((s) => s.user), 'fiscal.manage')
  const client = useQueryClient()
  const [period, setPeriod] = useState(previousMonth)
  const [confirmClose, setConfirmClose] = useState(false)
  const [reopening, setReopening] = useState<string | null>(null)
  const [reason, setReason] = useState('')
  const assessment = useQuery({ queryKey: ['assessments', 'preview', period], queryFn: () => getAssessment(period), retry: false })
  const history = useQuery({ queryKey: ['assessments', 'history'], queryFn: assessmentHistory })
  const refresh = () => void client.invalidateQueries({ queryKey: ['assessments'] })
  const close = useMutation({ mutationFn: () => closeAssessment(period), onSuccess: () => { setConfirmClose(false); refresh(); toast.success('Apuração fechada', 'A guia foi lançada no contas a pagar.') }, onError: (e) => { setConfirmClose(false); fail('Não foi possível fechar')(e) } })
  const reopen = useMutation({ mutationFn: () => reopenAssessment(reopening!, reason), onSuccess: () => { setReopening(null); setReason(''); refresh(); toast.success('Apuração reaberta') }, onError: fail('Não foi possível reabrir') })
  const a = assessment.data

  return (
    <>
      <PageHeader title="Apurações" description="Quanto pagar no mês. Feche o mês para gerar a guia no contas a pagar e travar o período." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Apurações' }]} />
      <div className="flex max-w-5xl flex-col gap-6">
        <div className="max-w-xs"><TextField label="Mês" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></div>
        {assessment.isLoading && <LoadingState />}
        {assessment.isError && <ErrorState message={Object.values(toApiError(assessment.error).details).flat()[0] ?? toApiError(assessment.error).message} />}
        {a && (
          <Section
            title={`${a.kind === 'mei' ? 'DAS-MEI' : 'DAS — Simples Nacional'} de ${monthLabel(a.period)}`}
            actions={a.closed ? (
              <span className="flex items-center gap-2"><Badge tone="success">Fechada</Badge>{canManage && <Button size="sm" onClick={() => setReopening(a.closed!.id)}>Reabrir</Button>}</span>
            ) : canManage ? <Button variant="primary" disabled={a.errors.length > 0} onClick={() => setConfirmClose(true)}>Fechar apuração</Button> : <Badge tone="warning">Prévia</Badge>}
          >
            <div className="flex flex-col gap-4">
              <dl className="flex flex-wrap gap-6">
                <div><dt className="text-xs text-muted">A pagar</dt><dd className="text-2xl font-bold" data-testid="amount">{formatCents(a.amount_cents)}</dd></div>
                <div><dt className="text-xs text-muted">Vencimento</dt><dd className="text-lg">{date(a.due_date)}</dd></div>
              </dl>
              {a.errors.length > 0 && <ul role="alert" className="list-disc rounded-ctl bg-danger-soft p-3 pl-8 text-sm">{a.errors.map((e) => <li key={e}>{e}</li>)}</ul>}
              {a.warnings.length > 0 && <ul role="status" className="list-disc rounded-ctl bg-warning-soft p-3 pl-8 text-sm">{a.warnings.map((w) => <li key={w}>{w}</li>)}</ul>}
              {a.kind === 'simples' ? <SimplesDetail a={a} /> : <MeiDetail a={a} />}
              <p className="text-xs text-muted">Valores calculados pelas tabelas da LC 123/2006 — conferir com o contador. A guia (DAS) é emitida no portal do Simples Nacional.</p>
            </div>
          </Section>
        )}
        <Section title="Receitas anteriores e folha" description="Para o RBT12: receita bruta de meses em que a empresa ainda não usava o sistema. Para o fator &quot;r&quot; (serviços): folha de salários com encargos.">
          <MonthlyInputs canManage={canManage} />
        </Section>
        {(history.data?.length ?? 0) > 0 && (
          <Section title="Histórico">
            <ul aria-label="Apurações fechadas" className="flex flex-col gap-1 text-sm">
              {history.data!.map((h) => (
                <li key={h.id} className="flex flex-wrap items-center gap-2">
                  <span className="font-medium">{h.kind === 'mei' ? 'DAS-MEI' : 'DAS'} {h.period_label}</span> · {formatCents(h.amount_cents)} · vence {date(h.due_date)}
                  <Badge tone={h.status === 'closed' ? 'success' : 'neutral'}>{h.status === 'closed' ? 'Fechada' : 'Reaberta'}</Badge>
                  {h.reopen_reason && <span className="text-xs text-muted">motivo: {h.reopen_reason}</span>}
                </li>
              ))}
            </ul>
          </Section>
        )}
      </div>
      <ConfirmationDialog open={confirmClose} title="Fechar apuração" confirmLabel="Fechar apuração" loading={close.isPending}
        description={`O resultado de ${monthLabel(period)} será gravado, a guia entra no contas a pagar e o mês fica travado para novos faturamentos e entradas.`}
        onConfirm={() => close.mutate()} onCancel={() => setConfirmClose(false)} />
      <Modal open={reopening !== null} onClose={() => setReopening(null)} title="Reabrir apuração"
        footer={<><Button onClick={() => setReopening(null)}>Cancelar</Button><Button variant="primary" disabled={reason.trim().length < 10} loading={reopen.isPending} onClick={() => reopen.mutate()}>Reabrir</Button></>}>
        <p className="mb-3 text-sm">A guia em aberto será cancelada e o mês volta a aceitar alterações. Fica registrado na auditoria.</p>
        <TextField label="Motivo" value={reason} onChange={(e) => setReason(e.target.value)} hint="Mínimo de 10 caracteres" />
      </Modal>
    </>
  )
}
