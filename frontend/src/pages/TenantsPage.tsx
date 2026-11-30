import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { StatusBadge } from '../components/ui/Badge'
import { Button } from '../components/ui/Button'
import { ConfirmationDialog } from '../components/ui/ConfirmationDialog'
import { DataTable } from '../components/ui/DataTable'
import type { Column } from '../components/ui/DataTable'
import { SelectField } from '../components/ui/FormField'
import { PageHeader } from '../components/ui/PageHeader'
import { SearchInput } from '../components/ui/SearchInput'
import { bulkTenantStatus, listTenants } from '../features/tenancy/api'
import { limitLabel } from '../features/tenancy/format'
import { TenantFormModal } from '../features/tenancy/TenantFormModal'
import type { Tenant } from '../features/tenancy/types'
import { toApiError } from '../lib/api'
import { accessLevel, can } from '../lib/permissions'
import { useDebounced } from '../lib/useDebounced'
import { useAuthStore } from '../stores/authStore'
import { toast } from '../stores/toastStore'

const formatTaxId = (v: string | null) => {
  if (!v) return '—'
  if (v.length === 14) return v.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  return v.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
}

export default function TenantsPage() {
  const user = useAuthStore((s) => s.user)
  const level = accessLevel(user)
  const canManage = can(user, 'tenants.manage')
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Tenant | null>(null)
  const [creating, setCreating] = useState(false)

  const client = useQueryClient()
  const bulk = canManage && level !== 'tenant'
  const [selected, setSelected] = useState<string[]>([])
  const [bulkTarget, setBulkTarget] = useState<'active' | 'suspended' | null>(null)
  const applyBulk = useMutation({
    mutationFn: (status: 'active' | 'suspended') => bulkTenantStatus(selected, status),
    onSuccess: (updated, status) => {
      void client.invalidateQueries({ queryKey: ['tenants'] })
      void client.invalidateQueries({ queryKey: ['dashboard'] })
      toast.success(status === 'suspended' ? 'Empresas suspensas' : 'Empresas reativadas', `${updated} empresa(s) alterada(s).`)
      setSelected([])
      setBulkTarget(null)
    },
    onError: (e: unknown) => {
      toast.error('Não foi possível alterar', toApiError(e).message)
      setBulkTarget(null)
    },
  })

  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['tenants', { search, status, page }], queryFn: () => listTenants({ q: search, status, page, per_page: 25 }) })
  const pagination = query.data?.pagination

  const rows = query.data?.rows ?? []
  const allSelected = rows.length > 0 && rows.every((t) => selected.includes(t.id))
  const toggle = (id: string, on: boolean) => setSelected((ids) => (on ? [...ids, id] : ids.filter((x) => x !== id)))

  const selectColumn: Column<Tenant> = {
    key: 'select',
    header: '',
    className: 'w-10 px-4 py-3',
    render: (t) => (
      <input
        type="checkbox"
        aria-label={`Selecionar ${t.trade_name || t.legal_name}`}
        checked={selected.includes(t.id)}
        onChange={(e) => toggle(t.id, e.target.checked)}
        className="size-4 accent-[var(--accent)]"
      />
    ),
  }

  const columns: Column<Tenant>[] = [
    ...(bulk ? [selectColumn] : []),
    {
      key: 'name',
      header: 'Empresa',
      render: (t) => (
        <div>
          <div className="font-medium">{t.trade_name || t.legal_name}</div>
          {t.trade_name && <div className="text-xs text-muted">{t.legal_name}</div>}
        </div>
      ),
    },
    { key: 'tax', header: 'CNPJ/CPF', render: (t) => formatTaxId(t.tax_id) },
    { key: 'status', header: 'Situação', render: (t) => <StatusBadge status={t.status} /> },
    { key: 'limits', header: 'Limites (usuários · filiais)', render: (t) => `${limitLabel(t.max_users)} · ${limitLabel(t.max_branches)}` },
    {
      key: 'actions',
      header: 'Ações',
      render: (t) =>
        canManage ? (
          <Button size="sm" onClick={() => setEditing(t)} aria-label={`Editar ${t.trade_name || t.legal_name}`}>
            Editar
          </Button>
        ) : null,
    },
  ]

  return (
    <>
      <PageHeader
        title={level === 'tenant' ? 'Minha empresa' : 'Empresas'}
        description={level === 'tenant' ? 'Dados cadastrais da sua empresa.' : 'Empresas atendidas, situação e limites contratados.'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: level === 'tenant' ? 'Minha empresa' : 'Empresas' }]}
        actions={
          canManage && level !== 'tenant' && (
            <Button variant="primary" onClick={() => setCreating(true)}>
              Nova empresa
            </Button>
          )
        }
      />
      {level !== 'tenant' && (
        <div className="mb-4 grid max-w-2xl gap-3 sm:grid-cols-[1fr_12rem] sm:items-end">
          <SearchInput label="Pesquisar empresa" placeholder="Nome ou CNPJ…" value={q} onChange={(v) => { setQ(v); setPage(1) }} />
          <SelectField
            label="Situação"
            value={status}
            onChange={(e) => { setStatus(e.target.value); setPage(1) }}
            options={[{ value: '', label: 'Todas' }, { value: 'active', label: 'Ativas' }, { value: 'suspended', label: 'Suspensas' }]}
          />
        </div>
      )}
      {bulk && rows.length > 0 && (
        <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={allSelected}
              onChange={(e) => setSelected(e.target.checked ? rows.map((t) => t.id) : [])}
              className="size-4 accent-[var(--accent)]"
            />
            Selecionar todas desta página
          </label>
          {selected.length > 0 && (
            <>
              <span className="text-muted">· {selected.length} selecionada(s)</span>
              <Button size="sm" variant="danger" onClick={() => setBulkTarget('suspended')}>
                Suspender selecionadas
              </Button>
              <Button size="sm" onClick={() => setBulkTarget('active')}>
                Reativar selecionadas
              </Button>
            </>
          )}
        </div>
      )}
      <DataTable
        caption="Empresas"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(t) => t.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhuma empresa encontrada"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <ConfirmationDialog
        open={bulkTarget !== null}
        title={bulkTarget === 'suspended' ? 'Suspender empresas' : 'Reativar empresas'}
        description={
          bulkTarget === 'suspended'
            ? `${selected.length} empresa(s) perderão o acesso imediatamente, até serem reativadas.`
            : `${selected.length} empresa(s) voltarão a ter acesso.`
        }
        confirmLabel={bulkTarget === 'suspended' ? 'Suspender' : 'Reativar'}
        danger={bulkTarget === 'suspended'}
        loading={applyBulk.isPending}
        onConfirm={() => bulkTarget && applyBulk.mutate(bulkTarget)}
        onCancel={() => setBulkTarget(null)}
      />
      <TenantFormModal open={creating || editing !== null} tenant={editing} onClose={() => { setCreating(false); setEditing(null) }} />
    </>
  )
}
