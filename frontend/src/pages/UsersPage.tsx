import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { StatusBadge } from '../components/ui/Badge'
import { Button } from '../components/ui/Button'
import { DataTable } from '../components/ui/DataTable'
import type { Column } from '../components/ui/DataTable'
import { SelectField } from '../components/ui/FormField'
import { PageHeader } from '../components/ui/PageHeader'
import { SearchInput } from '../components/ui/SearchInput'
import { listTenants } from '../features/tenancy/api'
import { listUsers } from '../features/users/api'
import type { ManagedUser } from '../features/users/api'
import { UserFormModal } from '../features/users/UserFormModal'
import { toApiError } from '../lib/api'
import { accessLevel, can } from '../lib/permissions'
import { useDebounced } from '../lib/useDebounced'
import { useAuthStore } from '../stores/authStore'

export default function UsersPage() {
  const me = useAuthStore((s) => s.user)
  const canManage = can(me, 'users.manage')
  const choosesTenant = accessLevel(me) !== 'tenant'
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<ManagedUser | null>(null)
  const [inviting, setInviting] = useState(false)

  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['users', { search, status, page }], queryFn: () => listUsers({ q: search, status, page, per_page: 25 }) })
  const tenants = useQuery({ queryKey: ['tenants', 'options'], queryFn: () => listTenants({ per_page: 100 }), enabled: choosesTenant && can(me, 'tenants.view') })
  const pagination = query.data?.pagination
  const tenantName = (id: string | null) => {
    if (!id) return 'Revendedor'
    const t = tenants.data?.rows.find((row) => row.id === id)
    return t ? t.trade_name || t.legal_name : '—'
  }

  const columns: Column<ManagedUser>[] = [
    {
      key: 'name',
      header: 'Usuário',
      render: (u) => (
        <div>
          <div className="font-medium">{u.name}</div>
          <div className="text-xs text-muted">{u.email}</div>
        </div>
      ),
    },
    ...(choosesTenant ? [{ key: 'where', header: 'Empresa', render: (u: ManagedUser) => tenantName(u.tenant_id) }] : []),
    { key: 'roles', header: 'Papéis', render: (u) => u.roles.map((r) => r.name).join(', ') || '—' },
    { key: 'status', header: 'Situação', render: (u) => <StatusBadge status={u.status} /> },
    { key: 'login', header: 'Último acesso', render: (u) => (u.last_login_at ? new Date(u.last_login_at).toLocaleString('pt-BR') : '—') },
    {
      key: 'actions',
      header: 'Ações',
      render: (u) =>
        canManage ? (
          <Button size="sm" onClick={() => setEditing(u)} aria-label={`Editar ${u.name}`}>
            Editar
          </Button>
        ) : null,
    },
  ]

  return (
    <>
      <PageHeader
        title="Usuários"
        description="Pessoas com acesso ao sistema. Novos usuários recebem um convite por e-mail para criar a senha."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Usuários' }]}
        actions={
          canManage && (
            <Button variant="primary" onClick={() => setInviting(true)}>
              Convidar usuário
            </Button>
          )
        }
      />
      <div className="mb-4 grid max-w-2xl gap-3 sm:grid-cols-[1fr_12rem] sm:items-end">
        <SearchInput label="Pesquisar usuário" placeholder="Nome ou e-mail…" value={q} onChange={(v) => { setQ(v); setPage(1) }} />
        <SelectField
          label="Situação"
          value={status}
          onChange={(e) => { setStatus(e.target.value); setPage(1) }}
          options={[{ value: '', label: 'Todas' }, { value: 'active', label: 'Ativos' }, { value: 'invited', label: 'Convite pendente' }, { value: 'suspended', label: 'Suspensos' }]}
        />
      </div>
      <DataTable
        caption="Usuários"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(u) => u.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum usuário encontrado"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <UserFormModal
        open={inviting || editing !== null}
        user={editing}
        tenants={tenants.data?.rows ?? []}
        onClose={() => { setInviting(false); setEditing(null) }}
      />
    </>
  )
}
