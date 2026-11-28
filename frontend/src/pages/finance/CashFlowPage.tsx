import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { DashboardCard } from '../../components/ui/DashboardCard'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { getCashFlow, today } from '../../features/finance/api'
import { toApiError } from '../../lib/api'
import { cn } from '../../lib/cn'
import { formatCents } from '../../lib/money'
import { ArrowDownCircle, ArrowUpCircle, Scale } from 'lucide-react'

const plusDays = (iso: string, days: number) => {
  const d = new Date(`${iso}T12:00:00`)
  d.setDate(d.getDate() + days)
  return d.toISOString().slice(0, 10)
}
const label = (period: string, group: string) =>
  group === 'month' ? new Date(`${period}-15T12:00:00`).toLocaleDateString('pt-BR', { month: 'long', year: 'numeric' }) : new Date(`${period}T12:00:00`).toLocaleDateString('pt-BR')

/** Fluxo de caixa: realizado + previsto (títulos em aberto) e saldo projetado por período. */
export default function CashFlowPage() {
  const [from, setFrom] = useState(today())
  const [to, setTo] = useState(plusDays(today(), 90))
  const [group, setGroup] = useState('month')
  const query = useQuery({ queryKey: ['finance', 'cash-flow', from, to, group], queryFn: () => getCashFlow({ from, to, group }), enabled: from <= to })
  const d = query.data

  return (
    <>
      <PageHeader title="Fluxo de caixa" description="Entradas e saídas realizadas (lançamentos) e previstas (títulos em aberto pelo vencimento), com o saldo projetado." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Financeiro' }, { label: 'Fluxo de caixa' }]} />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="w-44"><TextField label="De" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div className="w-44"><TextField label="Até" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <div className="w-40"><SelectField label="Agrupar por" value={group} onChange={(e) => setGroup(e.target.value)} options={[{ value: 'day', label: 'Dia' }, { value: 'week', label: 'Semana' }, { value: 'month', label: 'Mês' }]} /></div>
      </div>
      {query.isPending ? <LoadingState label="Calculando…" /> : query.isError ? <ErrorState message={toApiError(query.error).message} onRetry={() => void query.refetch()} /> : d && (
        <>
          <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <DashboardCard title="Saldo inicial" icon={Scale} value={formatCents(d.opening_balance)} hint={`Em ${new Date(`${d.from}T12:00:00`).toLocaleDateString('pt-BR')}`} />
            <DashboardCard title="A receber vencido" icon={ArrowDownCircle} tone={d.overdue_receivable > 0 ? 'warning' : 'default'} value={formatCents(d.overdue_receivable)} hint="Antes do início do período" />
            <DashboardCard title="A pagar vencido" icon={ArrowUpCircle} tone={d.overdue_payable > 0 ? 'danger' : 'default'} value={formatCents(d.overdue_payable)} hint="Antes do início do período" />
            <DashboardCard title="Saldo projetado" icon={Scale} tone={d.closing_projected < 0 ? 'danger' : 'success'} value={<span data-testid="projected">{formatCents(d.closing_projected)}</span>} hint={`Em ${new Date(`${d.to}T12:00:00`).toLocaleDateString('pt-BR')}`} />
          </div>
          <div className="overflow-x-auto rounded-card border border-line bg-surface shadow-card">
            <table className="w-full min-w-[48rem] text-right text-sm">
              <caption className="sr-only">Fluxo de caixa por período</caption>
              <thead className="border-b border-line bg-surface-2 text-xs uppercase text-muted">
                <tr>
                  <th scope="col" className="px-4 py-3 text-left">Período</th>
                  <th scope="col" className="px-4 py-3">Entradas realizadas</th>
                  <th scope="col" className="px-4 py-3">Saídas realizadas</th>
                  <th scope="col" className="px-4 py-3">A receber</th>
                  <th scope="col" className="px-4 py-3">A pagar</th>
                  <th scope="col" className="px-4 py-3">Resultado</th>
                  <th scope="col" className="px-4 py-3">Saldo projetado</th>
                </tr>
              </thead>
              <tbody>
                {d.periods.map((p) => (
                  <tr key={p.period} className="border-b border-line last:border-0">
                    <th scope="row" className="px-4 py-2 text-left font-medium capitalize">{label(p.period, d.group)}</th>
                    <td className="px-4 py-2 text-success">{formatCents(p.realized_in)}</td>
                    <td className="px-4 py-2 text-danger">{formatCents(p.realized_out)}</td>
                    <td className="px-4 py-2">{formatCents(p.forecast_in)}</td>
                    <td className="px-4 py-2">{formatCents(p.forecast_out)}</td>
                    <td className={cn('px-4 py-2 font-medium', p.net < 0 ? 'text-danger' : 'text-success')}>{formatCents(p.net)}</td>
                    <td className={cn('px-4 py-2 font-semibold', p.projected_balance < 0 && 'text-danger')}>{formatCents(p.projected_balance)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
      )}
    </>
  )
}
