import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { SearchInput } from '../../components/ui/SearchInput'
import { cancelTitle, listTitles } from '../../features/finance/api'
import type { Title, TitleKind } from '../../features/finance/api'
import { SettleModal } from '../../features/finance/SettleModal'
import { ChargeDialog } from '../../features/payments/ChargeDialog'
import { TitleDetailModal, TitleFormModal } from '../../features/finance/TitleModals'
import { toApiError } from '../../lib/api'
import { cn } from '../../lib/cn'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR')

export default function TitlesPage({ kind }: { kind: TitleKind }) {
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'finance.manage')
  const payments = (user?.modules ?? []).includes('pagamentos')
  const [charging, setCharging] = useState<Title | null>(null)
  const receivable = kind === 'receivable'
  const [status, setStatus] = useState('pending')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [settling, setSettling] = useState<Title | null>(null)
  const [detail, setDetail] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)
  const [canceling, setCanceling] = useState<Title | null>(null)
  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['finance', 'titles', kind, { status, search, page }], queryFn: () => listTitles({ kind, status, q: search, page }) })
  const pagination = query.data?.meta.pagination

  const cancel = useMutation({
    mutationFn: (t: Title) => cancelTitle(t.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      setCanceling(null)
      toast.success('Título cancelado')
    },
    onError: (e: unknown) => {
      setCanceling(null)
      toast.error('Não foi possível cancelar', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message)
    },
  })

  const columns: Column<Title>[] = [
    { key: 'number', header: 'Nº', render: (t) => <span className="font-medium">{t.number}</span> },
    { key: 'due', header: 'Vencimento', render: (t) => <span className={cn(t.overdue && 'font-medium text-danger')}>{date(t.due_date)}</span> },
    { key: 'person', header: receivable ? 'Cliente' : 'Fornecedor', render: (t) => t.person?.name ?? '—' },
    { key: 'description', header: 'Descrição', render: (t) => <span>{t.description}{t.category && <span className="ml-1 text-xs text-muted">· {t.category.name}</span>}</span> },
    { key: 'amount', header: 'Valor', render: (t) => formatCents(t.amount_cents) },
    { key: 'open', header: 'Em aberto', render: (t) => <span className="font-medium">{formatCents(t.open_cents)}</span> },
    { key: 'status', header: 'Situação', render: (t) => <StatusBadge status={t.overdue ? 'overdue' : t.status} /> },
    {
      key: 'actions',
      header: 'Ações',
      render: (t) => (
        <div className="flex gap-2">
          {canManage && (t.status === 'open' || t.status === 'partial') && (
            <Button size="sm" variant="primary" onClick={() => setSettling(t)} aria-label={`${receivable ? 'Receber' : 'Pagar'} título ${t.number}`}>{receivable ? 'Receber' : 'Pagar'}</Button>
          )}
          {receivable && payments && canManage && (t.status === 'open' || t.status === 'partial') && (
            <Button size="sm" onClick={() => setCharging(t)} aria-label={`Cobrar título ${t.number}`}>Cobrar</Button>
          )}
          <Button size="sm" onClick={() => setDetail(t.id)} aria-label={`Detalhes do título ${t.number}`}>Detalhes</Button>
          {canManage && t.status === 'open' && t.paid_cents === 0 && (
            <Button size="sm" variant="ghost" onClick={() => setCanceling(t)} aria-label={`Cancelar título ${t.number}`}>Cancelar</Button>
          )}
        </div>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title={receivable ? 'Contas a receber' : 'Contas a pagar'}
        description={receivable ? 'Vendas faturadas geram as parcelas automaticamente; lance também títulos avulsos.' : 'Compras recebidas geram as contas automaticamente; lance também despesas avulsas.'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Financeiro' }, { label: receivable ? 'A receber' : 'A pagar' }]}
        actions={canManage && <Button variant="primary" onClick={() => setCreating(true)}>{receivable ? 'Nova conta a receber' : 'Nova conta a pagar'}</Button>}
      />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="w-72"><SearchInput label="Pesquisar título" placeholder="Pessoa, descrição ou número…" value={q} onChange={(v) => { setQ(v); setPage(1) }} /></div>
        <div className="w-48">
          <SelectField label="Situação" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}
            options={[{ value: 'pending', label: 'Em aberto' }, { value: 'overdue', label: 'Vencidos' }, { value: 'paid', label: receivable ? 'Recebidos' : 'Pagos' }, { value: 'canceled', label: 'Cancelados' }, { value: '', label: 'Todos' }]} />
        </div>
        {query.data?.meta.open_total_cents !== undefined && (
          <p className="ml-auto text-sm">Total em aberto no filtro: <strong data-testid="open-total">{formatCents(query.data.meta.open_total_cents)}</strong></p>
        )}
      </div>
      <DataTable
        caption={receivable ? 'Contas a receber' : 'Contas a pagar'}
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(t) => t.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum título"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <SettleModal title={settling} onClose={() => setSettling(null)} />
      {charging && <ChargeDialog payableType="title" payableId={charging.id} label={`título ${charging.number}`} amountCents={charging.open_cents} canCharge onClose={() => setCharging(null)} />}
      <TitleDetailModal id={detail} canManage={canManage} onClose={() => setDetail(null)} />
      <TitleFormModal kind={kind} open={creating} onClose={() => setCreating(false)} />
      <ConfirmationDialog
        open={canceling !== null}
        title="Cancelar título"
        description={`O título ${canceling?.number ?? ''} (${canceling ? formatCents(canceling.amount_cents) : ''}) será cancelado.`}
        confirmLabel="Cancelar título"
        cancelLabel="Voltar"
        danger
        loading={cancel.isPending}
        onConfirm={() => canceling && cancel.mutate(canceling)}
        onCancel={() => setCanceling(null)}
      />
    </>
  )
}
