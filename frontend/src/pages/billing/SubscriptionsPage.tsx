import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { cancelSubscription, cycleLabel, listSubscriptions } from '../../features/billing/api'
import type { Subscription } from '../../features/billing/api'
import { SubscribeModal } from '../../features/billing/SubscribeModal'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { accessLevel } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('pt-BR') : '—')

export default function SubscriptionsPage() {
  const client = useQueryClient()
  const audience = accessLevel(useAuthStore((s) => s.user)) === 'platform' ? 'reseller' : 'tenant'
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [changing, setChanging] = useState<Subscription | null>(null)
  const [canceling, setCanceling] = useState<Subscription | null>(null)
  const query = useQuery({ queryKey: ['billing', 'subscriptions', { status, page }], queryFn: () => listSubscriptions({ status, page }) })
  const pagination = query.data?.pagination

  const cancel = useMutation({
    mutationFn: (s: Subscription) => cancelSubscription(s.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['billing'] })
      toast.success('Assinatura cancelada', 'Faturas em aberto foram anuladas.')
      setCanceling(null)
    },
    onError: (e: unknown) => toast.error('Não foi possível cancelar', toApiError(e).message),
  })

  const columns: Column<Subscription>[] = [
    { key: 'customer', header: audience === 'reseller' ? 'Revendedor' : 'Empresa', render: (s) => <span className="font-medium">{s.customer.name ?? '—'}</span> },
    { key: 'plan', header: 'Plano', render: (s) => `${s.plan.name ?? '—'} · ${cycleLabel(s.cycle)}` },
    { key: 'amount', header: 'Valor', render: (s) => formatCents(s.amount_cents) },
    { key: 'status', header: 'Situação', render: (s) => <StatusBadge status={s.status} /> },
    { key: 'next', header: 'Próximo ciclo', render: (s) => (s.status === 'trialing' ? `Teste até ${date(s.trial_ends_at)}` : date(s.current_period_end)) },
    {
      key: 'actions',
      header: 'Ações',
      render: (s) =>
        s.status === 'canceled' ? null : (
          <div className="flex gap-2">
            <Button size="sm" onClick={() => setChanging(s)} aria-label={`Trocar plano de ${s.customer.name}`}>
              Trocar plano
            </Button>
            <Button size="sm" variant="ghost" onClick={() => setCanceling(s)} aria-label={`Cancelar assinatura de ${s.customer.name}`}>
              Cancelar
            </Button>
          </div>
        ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Assinaturas"
        description="Clientes, plano contratado e situação da cobrança. Atrasados e suspensos aparecem primeiro."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cobrança' }, { label: 'Assinaturas' }]}
        actions={
          <Button variant="primary" onClick={() => setCreating(true)}>
            Nova assinatura
          </Button>
        }
      />
      <div className="mb-4 max-w-xs">
        <SelectField
          label="Situação"
          value={status}
          onChange={(e) => { setStatus(e.target.value); setPage(1) }}
          options={[
            { value: '', label: 'Vigentes' }, { value: 'trialing', label: 'Teste grátis' }, { value: 'active', label: 'Ativas' },
            { value: 'past_due', label: 'Em atraso' }, { value: 'suspended', label: 'Suspensas' }, { value: 'canceled', label: 'Canceladas' },
          ]}
        />
      </div>
      <DataTable
        caption="Assinaturas"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(s) => s.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhuma assinatura"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <SubscribeModal open={creating || changing !== null} subscription={changing} audience={audience} onClose={() => { setCreating(false); setChanging(null) }} />
      <ConfirmationDialog
        open={canceling !== null}
        title="Cancelar assinatura"
        description={`A assinatura de ${canceling?.customer.name ?? ''} será cancelada e as faturas em aberto, anuladas. O acesso não é suspenso por isso.`}
        confirmLabel="Cancelar assinatura"
        cancelLabel="Voltar"
        danger
        loading={cancel.isPending}
        onConfirm={() => canceling && cancel.mutate(canceling)}
        onCancel={() => setCanceling(null)}
      />
    </>
  )
}
