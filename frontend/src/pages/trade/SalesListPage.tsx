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
import { listSales } from '../../features/trade/api'
import type { SalesOrderSummary, SalesType } from '../../features/trade/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'

const STATUSES: Record<SalesType, Array<[string, string]>> = {
  quote: [['draft', 'Rascunho'], ['approved', 'Aprovado'], ['rejected', 'Recusado'], ['converted', 'Virou pedido']],
  order: [['draft', 'Rascunho'], ['confirmed', 'Confirmado'], ['invoiced', 'Faturado'], ['canceled', 'Cancelado']],
}
const date = (d: string | null) => (d ? new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR') : '—')

export default function SalesListPage({ type }: { type: SalesType }) {
  const navigate = useNavigate()
  const canManage = can(useAuthStore((s) => s.user), 'sales.manage')
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['sales', type, { search, status, page }], queryFn: () => listSales(type, { q: search, status, page }) })
  const pagination = query.data?.pagination
  const isQuote = type === 'quote'
  const base = isQuote ? '/sales/quotes' : '/sales/orders'

  const columns: Column<SalesOrderSummary>[] = [
    { key: 'number', header: 'Nº', render: (o) => <span className="font-medium">{o.number}</span> },
    { key: 'customer', header: 'Cliente', render: (o) => o.customer.name },
    { key: 'branch', header: 'Filial', render: (o) => o.branch.name },
    { key: 'date', header: isQuote ? 'Validade' : 'Emissão', render: (o) => date(isQuote ? o.valid_until : o.issue_date) },
    { key: 'total', header: 'Total', render: (o) => formatCents(o.total_cents) },
    { key: 'status', header: 'Situação', render: (o) => <StatusBadge status={o.status} /> },
    { key: 'open', header: 'Ações', render: (o) => <Button size="sm" onClick={() => navigate(`${base}/${o.id}`)} aria-label={`Abrir ${isQuote ? 'orçamento' : 'pedido'} ${o.number}`}>Abrir</Button> },
  ]

  return (
    <>
      <PageHeader
        title={isQuote ? 'Orçamentos' : 'Pedidos de venda'}
        description={isQuote ? 'Propostas ao cliente. Não mexem no estoque; aprovadas viram pedido.' : 'Confirmar reserva o estoque; faturar dá a baixa.'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Vendas' }, { label: isQuote ? 'Orçamentos' : 'Pedidos' }]}
        actions={canManage && <Button variant="primary" onClick={() => navigate(`${base}/new`)}>{isQuote ? 'Novo orçamento' : 'Novo pedido'}</Button>}
      />
      <div className="mb-4 grid max-w-2xl gap-3 sm:grid-cols-[1fr_12rem] sm:items-end">
        <SearchInput label="Pesquisar" placeholder="Cliente ou número…" value={q} onChange={(v) => { setQ(v); setPage(1) }} />
        <SelectField label="Situação" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todas' }, ...STATUSES[type].map(([value, label]) => ({ value, label }))]} />
      </div>
      <DataTable
        caption={isQuote ? 'Orçamentos' : 'Pedidos de venda'}
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(o) => o.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle={isQuote ? 'Nenhum orçamento' : 'Nenhum pedido'}
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
    </>
  )
}
