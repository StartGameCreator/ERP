import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { CheckboxField, SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { SearchInput } from '../../components/ui/SearchInput'
import { formatQty, getStockSettings, listBalances, listMovements, REASONS, saveStockSettings } from '../../features/trade/api'
import type { StockBalance, StockMovement } from '../../features/trade/api'
import { useBranches } from '../../features/trade/hooks'
import { StockActionModal } from '../../features/trade/StockModals'
import { toApiError } from '../../lib/api'
import { cn } from '../../lib/cn'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const negative = (qty: string) => Number(qty) < 0

const balanceColumns: Column<StockBalance>[] = [
  { key: 'product', header: 'Produto', render: (b) => <span><code className="mr-2 text-xs text-muted">{b.product.code}</code>{b.product.name}</span> },
  { key: 'branch', header: 'Filial', render: (b) => b.branch.name },
  { key: 'qty', header: 'Físico', render: (b) => <span className={cn(negative(b.quantity) && 'font-medium text-danger')}>{formatQty(b.quantity)} {b.product.unit}</span> },
  { key: 'reserved', header: 'Reservado', render: (b) => formatQty(b.reserved) },
  { key: 'available', header: 'Disponível', render: (b) => <span className="font-medium">{formatQty(b.available)}</span> },
]

const movementColumns: Column<StockMovement>[] = [
  { key: 'when', header: 'Data', render: (m) => (m.created_at ? new Date(m.created_at).toLocaleString('pt-BR') : '—') },
  { key: 'product', header: 'Produto', render: (m) => m.product.name },
  { key: 'branch', header: 'Filial', render: (m) => m.branch.name },
  { key: 'reason', header: 'Motivo', render: (m) => m.reason_label },
  { key: 'qty', header: 'Quantidade', render: (m) => <span className={m.direction === 'in' ? 'text-success' : 'text-danger'}>{m.direction === 'in' ? '+' : '−'}{formatQty(m.quantity)}</span> },
  { key: 'after', header: 'Saldo após', render: (m) => formatQty(m.balance_after) },
  { key: 'notes', header: 'Observação', render: (m) => m.notes ?? '—' },
]

export default function StockPage() {
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'stock.manage')
  const [tab, setTab] = useState<'balances' | 'movements'>('balances')
  const [branchId, setBranchId] = useState('')
  const [q, setQ] = useState('')
  const [onlyNegative, setOnlyNegative] = useState(false)
  const [reason, setReason] = useState('')
  const [page, setPage] = useState(1)
  const [action, setAction] = useState<'adjust' | 'count' | 'transfer' | null>(null)
  const search = useDebounced(q)
  const branches = useBranches()
  const settings = useQuery({ queryKey: ['stock', 'settings'], queryFn: getStockSettings })
  const balances = useQuery({ queryKey: ['stock', 'balances', { branchId, search, onlyNegative, page }], queryFn: () => listBalances({ branch_id: branchId, q: search, only_negative: onlyNegative, page }), enabled: tab === 'balances' })
  const movements = useQuery({ queryKey: ['stock', 'movements', { branchId, reason, page }], queryFn: () => listMovements({ branch_id: branchId, reason, page }), enabled: tab === 'movements' })
  const current = tab === 'balances' ? balances : movements
  const pagination = current.data?.pagination

  const toggleNegative = useMutation({
    mutationFn: saveStockSettings,
    onSuccess: (s) => {
      void client.invalidateQueries({ queryKey: ['stock', 'settings'] })
      toast.success(s.allow_negative_stock ? 'Estoque negativo permitido' : 'Estoque negativo bloqueado')
    },
    onError: (e: unknown) => toast.error('Não foi possível alterar', toApiError(e).message),
  })

  return (
    <>
      <PageHeader
        title="Estoque"
        description="Saldo por filial (físico, reservado por pedidos confirmados e disponível) e o histórico de cada movimento."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Estoque' }]}
        actions={
          canManage && (
            <div className="flex flex-wrap gap-2">
              <Button onClick={() => setAction('adjust')}>Ajuste</Button>
              <Button onClick={() => setAction('count')}>Inventário</Button>
              <Button onClick={() => setAction('transfer')}>Transferência</Button>
            </div>
          )
        }
      />
      <div className="mb-4 flex flex-wrap items-end gap-4">
        <div role="tablist" aria-label="Visão do estoque" className="flex rounded-ctl border border-line p-1">
          {(['balances', 'movements'] as const).map((t) => (
            <button key={t} type="button" role="tab" aria-selected={tab === t} onClick={() => { setTab(t); setPage(1) }} className={cn('rounded-ctl px-3 py-1.5 text-sm', tab === t ? 'bg-accent text-accent-fg' : 'hover:bg-surface-2')}>
              {t === 'balances' ? 'Saldos' : 'Movimentos'}
            </button>
          ))}
        </div>
        <div className="w-48">
          <SelectField label="Filial" value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todas' }, ...(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))]} />
        </div>
        {tab === 'balances' ? (
          <>
            <div className="w-72"><SearchInput label="Pesquisar produto" value={q} onChange={(v) => { setQ(v); setPage(1) }} /></div>
            <CheckboxField label="Só negativos" checked={onlyNegative} onChange={(e) => { setOnlyNegative(e.target.checked); setPage(1) }} />
          </>
        ) : (
          <div className="w-56">
            <SelectField label="Motivo" value={reason} onChange={(e) => { setReason(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todos' }, ...Object.entries(REASONS).map(([value, label]) => ({ value, label }))]} />
          </div>
        )}
        <div className="ml-auto flex items-center gap-2 text-sm">
          {settings.data && <Badge tone={settings.data.allow_negative_stock ? 'warning' : 'neutral'}>{settings.data.allow_negative_stock ? 'Negativo permitido' : 'Negativo bloqueado'}</Badge>}
          {can(user, 'settings.manage') && settings.data && (
            <Button size="sm" variant="ghost" loading={toggleNegative.isPending} onClick={() => toggleNegative.mutate(!settings.data.allow_negative_stock)}>
              {settings.data.allow_negative_stock ? 'Bloquear negativo' : 'Permitir negativo'}
            </Button>
          )}
        </div>
      </div>
      {tab === 'balances' ? (
        <DataTable caption="Saldos de estoque" columns={balanceColumns} rows={balances.data?.rows} getRowKey={(b) => `${b.branch.id}-${b.product.id}`}
          loading={balances.isPending} error={balances.isError ? toApiError(balances.error).message : null} onRetry={() => void balances.refetch()}
          emptyTitle="Nenhum saldo" emptyDescription="O saldo aparece após compras recebidas, ajustes ou inventário."
          pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined} />
      ) : (
        <DataTable caption="Movimentos de estoque" columns={movementColumns} rows={movements.data?.rows} getRowKey={(m) => m.id}
          loading={movements.isPending} error={movements.isError ? toApiError(movements.error).message : null} onRetry={() => void movements.refetch()}
          emptyTitle="Nenhum movimento"
          pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined} />
      )}
      <StockActionModal kind={action} onClose={() => setAction(null)} />
    </>
  )
}
