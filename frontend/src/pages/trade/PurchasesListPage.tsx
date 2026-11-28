import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { SearchInput } from '../../components/ui/SearchInput'
import { listPurchases } from '../../features/trade/api'
import type { PurchaseOrderSummary } from '../../features/trade/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'

const date = (d: string | null) => (d ? new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR') : '—')

export default function PurchasesListPage() {
  const navigate = useNavigate()
  const canManage = can(useAuthStore((s) => s.user), 'purchases.manage')
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['purchases', { search, status, page }], queryFn: () => listPurchases({ q: search, status, page }) })
  const pagination = query.data?.pagination

  const columns: Column<PurchaseOrderSummary>[] = [
    { key: 'number', header: 'Nº', render: (o) => <span className="font-medium">{o.number}</span> },
    { key: 'supplier', header: 'Fornecedor', render: (o) => o.supplier.name },
    { key: 'branch', header: 'Filial', render: (o) => o.branch.name },
    { key: 'expected', header: 'Previsão', render: (o) => date(o.expected_date) },
    { key: 'total', header: 'Total', render: (o) => formatCents(o.total_cents) },
    { key: 'status', header: 'Situação', render: (o) => <StatusBadge status={o.status} /> },
    { key: 'open', header: 'Ações', render: (o) => <Button size="sm" onClick={() => navigate(`/purchases/${o.id}`)} aria-label={`Abrir compra ${o.number}`}>Abrir</Button> },
  ]

  return (
    <>
      <PageHeader
        title="Pedidos de compra"
        description="Receber o pedido dá entrada no estoque da filial e atualiza o custo médio."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Compras' }]}
        actions={canManage && <Button variant="primary" onClick={() => navigate('/purchases/new')}>Nova compra</Button>}
      />
      <div className="mb-4 grid max-w-2xl gap-3 sm:grid-cols-[1fr_12rem] sm:items-end">
        <SearchInput label="Pesquisar" placeholder="Fornecedor ou número…" value={q} onChange={(v) => { setQ(v); setPage(1) }} />
        <SelectField label="Situação" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todas' }, { value: 'draft', label: 'Rascunho' }, { value: 'sent', label: 'Enviado' }, { value: 'received', label: 'Recebido' }, { value: 'canceled', label: 'Cancelado' }]} />
      </div>
      <DataTable caption="Pedidos de compra" columns={columns} rows={query.data?.rows} getRowKey={(o) => o.id} loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null} onRetry={() => void query.refetch()} emptyTitle="Nenhuma compra"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined} />
    </>
  )
}
