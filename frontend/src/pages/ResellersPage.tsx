import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { StatusBadge } from '../components/ui/Badge'
import { Button } from '../components/ui/Button'
import { DataTable } from '../components/ui/DataTable'
import type { Column } from '../components/ui/DataTable'
import { PageHeader } from '../components/ui/PageHeader'
import { SearchInput } from '../components/ui/SearchInput'
import { listResellers } from '../features/tenancy/api'
import { limitLabel } from '../features/tenancy/format'
import { ResellerFormModal } from '../features/tenancy/ResellerFormModal'
import type { Reseller } from '../features/tenancy/types'
import { toApiError } from '../lib/api'
import { accessLevel, can } from '../lib/permissions'
import { useDebounced } from '../lib/useDebounced'
import { useAuthStore } from '../stores/authStore'

export default function ResellersPage() {
  const user = useAuthStore((s) => s.user)
  const isPlatform = accessLevel(user) === 'platform'
  const canBrand = can(user, 'brand.manage')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Reseller | null>(null)
  const [creating, setCreating] = useState(false)

  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['resellers', { search, page }], queryFn: () => listResellers({ q: search, page, per_page: 25 }) })
  const pagination = query.data?.pagination

  const columns: Column<Reseller>[] = [
    {
      key: 'name',
      header: 'Revendedor',
      render: (r) => (
        <div>
          <div className="font-medium">{r.name}</div>
          <div className="text-xs text-muted">{r.slug}</div>
        </div>
      ),
    },
    { key: 'status', header: 'Situação', render: (r) => <StatusBadge status={r.status} /> },
    { key: 'limit', header: 'Limite de empresas', render: (r) => limitLabel(r.max_tenants) },
    {
      key: 'actions',
      header: 'Ações',
      render: (r) => (
        <div className="flex gap-2">
          {isPlatform && (
            <Button size="sm" onClick={() => setEditing(r)} aria-label={`Editar ${r.name}`}>
              Editar
            </Button>
          )}
          {canBrand && (
            <Link to={`/resellers/${r.id}/brand`} className="inline-flex h-8 items-center rounded-ctl px-3 text-sm text-accent hover:bg-surface-2">
              Marca e domínios
            </Link>
          )}
        </div>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Revendedores"
        description={isPlatform ? 'Revendedores da plataforma, seus limites e situação.' : 'Dados do seu revendedor.'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Revendedores' }]}
        actions={
          isPlatform && (
            <Button variant="primary" onClick={() => setCreating(true)}>
              Novo revendedor
            </Button>
          )
        }
      />
      <div className="mb-4 max-w-md">
        <SearchInput
          label="Pesquisar revendedor"
          value={q}
          onChange={(v) => {
            setQ(v)
            setPage(1)
          }}
        />
      </div>
      <DataTable
        caption="Revendedores"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(r) => r.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum revendedor encontrado"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <ResellerFormModal open={creating || editing !== null} reseller={editing} onClose={() => { setCreating(false); setEditing(null) }} />
    </>
  )
}
