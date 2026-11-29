import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { AlertTriangle } from 'lucide-react'
import { Badge, StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/States'
import { cycleLabel, fetchMyBilling, invoiceStatus } from '../../features/billing/api'
import type { Invoice } from '../../features/billing/api'
import { limitLabel } from '../../features/tenancy/format'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { accessLevel } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { ChargeDialog } from '../../features/payments/ChargeDialog'

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('pt-BR') : '—')

const baseColumns: Column<Invoice>[] = [
  { key: 'number', header: 'Fatura', render: (i) => <code className="text-xs">{i.number}</code> },
  { key: 'period', header: 'Período', render: (i) => `${date(i.period_start)} a ${date(i.period_end)}` },
  { key: 'due', header: 'Vencimento', render: (i) => date(i.due_at) },
  { key: 'amount', header: 'Valor', render: (i) => formatCents(i.amount_cents) },
  { key: 'status', header: 'Situação', render: (i) => <StatusBadge status={invoiceStatus(i)} /> },
]

/** Visão do cliente (empresa ou revendedor): plano, situação, módulos e faturas. */
export default function MyBillingPage() {
  const [paying, setPaying] = useState<Invoice | null>(null)
  const columns: Column<Invoice>[] = [...baseColumns, {
    key: 'pay', header: 'Pagamento', render: (i) => (i.status === 'open'
      ? <Button size="sm" variant={i.overdue ? 'primary' : 'secondary'} onClick={() => setPaying(i)} aria-label={`Pagar fatura ${i.number}`}>Pagar</Button> : null),
  }]
  const isReseller = accessLevel(useAuthStore((s) => s.user)) === 'reseller'
  const query = useQuery({ queryKey: ['billing', 'my'], queryFn: fetchMyBilling })
  const header = (
    <PageHeader
      title="Minha assinatura"
      description={isReseller ? 'Seu plano com a plataforma.' : 'Plano contratado, faturas e módulos liberados.'}
      breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Minha assinatura' }]}
    />
  )

  if (query.isPending) return (<>{header}<LoadingState label="Carregando assinatura…" /></>)
  if (query.isError) return (<>{header}<ErrorState message={toApiError(query.error).message} onRetry={() => void query.refetch()} /></>)

  const { subscription, invoices, modules } = query.data
  const overdue = invoices.filter((i) => i.overdue)

  return (
    <>
      {header}
      <div className="flex max-w-5xl flex-col gap-6">
        {overdue.length > 0 && (
          <div role="alert" className="flex items-start gap-3 rounded-card border border-warning bg-warning-soft p-4 text-sm text-warning">
            <AlertTriangle className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <p>
              {overdue.length === 1 ? 'Há 1 fatura vencida' : `Há ${overdue.length} faturas vencidas`} somando{' '}
              <strong>{formatCents(overdue.reduce((sum, i) => sum + i.amount_cents, 0))}</strong>.
              {subscription?.status === 'suspended'
                ? ' O acesso está suspenso até a regularização.'
                : ' Regularize para evitar a suspensão do acesso.'}
            </p>
          </div>
        )}

        <Section title="Plano">
          {subscription ? (
            <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
              <div>
                <dt className="text-muted">Plano</dt>
                <dd className="font-medium">{subscription.plan.name}</dd>
              </div>
              <div>
                <dt className="text-muted">Situação</dt>
                <dd><StatusBadge status={subscription.status} /></dd>
              </div>
              <div>
                <dt className="text-muted">Valor</dt>
                <dd className="font-medium">{formatCents(subscription.amount_cents)} · {cycleLabel(subscription.cycle)}</dd>
              </div>
              <div>
                <dt className="text-muted">{subscription.status === 'trialing' ? 'Teste grátis até' : 'Próximo ciclo'}</dt>
                <dd className="font-medium">{date(subscription.status === 'trialing' ? subscription.trial_ends_at : subscription.current_period_end)}</dd>
              </div>
              {Object.entries(subscription.plan_details.limits).map(([key, value]) => (
                <div key={key}>
                  <dt className="text-muted">{{ max_users: 'Usuários', max_branches: 'Filiais', max_tenants: 'Empresas' }[key] ?? key}</dt>
                  <dd className="font-medium">{limitLabel(value ?? null)}</dd>
                </div>
              ))}
            </dl>
          ) : (
            <EmptyState title="Sem assinatura" description="Fale com o seu fornecedor para contratar um plano." />
          )}
        </Section>

        <Section title="Módulos liberados">
          {modules.length > 0 ? (
            <div className="flex flex-wrap gap-2">
              {modules.map((m) => (
                <Badge key={m.code} tone="accent">{m.name}</Badge>
              ))}
            </div>
          ) : (
            <p className="text-sm text-muted">Nenhum módulo adicional no plano atual.</p>
          )}
        </Section>

        <Section title="Faturas">
          <DataTable caption="Minhas faturas" columns={columns} rows={invoices} getRowKey={(i) => i.id} emptyTitle="Nenhuma fatura ainda" />
          {paying && <ChargeDialog payableType="invoice" payableId={paying.id} label={`fatura ${paying.number}`} amountCents={paying.amount_cents} canCharge={false} onClose={() => setPaying(null)} />}
        </Section>
      </div>
    </>
  )
}
