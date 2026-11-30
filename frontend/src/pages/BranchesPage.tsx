import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge, StatusBadge } from '../components/ui/Badge'
import { Button } from '../components/ui/Button'
import { ConfirmationDialog } from '../components/ui/ConfirmationDialog'
import { DataTable } from '../components/ui/DataTable'
import type { Column } from '../components/ui/DataTable'
import { SelectField } from '../components/ui/FormField'
import { PageHeader } from '../components/ui/PageHeader'
import { deleteBranch, listBranches, listTenants } from '../features/tenancy/api'
import { BranchFormModal } from '../features/tenancy/BranchFormModal'
import type { Branch } from '../features/tenancy/types'
import { toApiError } from '../lib/api'
import { accessLevel, can } from '../lib/permissions'
import { useAuthStore } from '../stores/authStore'
import { toast } from '../stores/toastStore'

export default function BranchesPage() {
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'branches.manage')
  const choosesTenant = accessLevel(user) !== 'tenant'
  const [tenantId, setTenantId] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Branch | null>(null)
  const [creating, setCreating] = useState(false)
  const [removing, setRemoving] = useState<Branch | null>(null)

  const tenants = useQuery({ queryKey: ['tenants', 'options'], queryFn: () => listTenants({ per_page: 100 }), enabled: choosesTenant && can(user, 'tenants.view') })
  const query = useQuery({ queryKey: ['branches', { tenantId, page }], queryFn: () => listBranches({ tenant_id: tenantId, page, per_page: 25 }) })
  const pagination = query.data?.pagination
  const tenantName = (id: string) => {
    const t = tenants.data?.rows.find((row) => row.id === id)
    return t ? t.trade_name || t.legal_name : '—'
  }

  const remove = useMutation({
    mutationFn: (b: Branch) => deleteBranch(b.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['branches'] })
      toast.success('Filial excluída')
      setRemoving(null)
    },
    onError: (e: unknown) => toast.error('Não foi possível excluir', toApiError(e).message),
  })

  const columns: Column<Branch>[] = [
    {
      key: 'name',
      header: 'Filial',
      render: (b) => (
        <div className="flex items-center gap-2">
          <span className="font-medium">{b.name}</span>
          {b.is_headquarters && <Badge tone="accent">Matriz</Badge>}
        </div>
      ),
    },
    { key: 'code', header: 'Código', render: (b) => <code className="text-xs">{b.code}</code> },
    ...(choosesTenant ? [{ key: 'tenant', header: 'Empresa', render: (b: Branch) => tenantName(b.tenant_id) }] : []),
    { key: 'city', header: 'Cidade/UF', render: (b) => [b.address?.city, b.address?.state].filter(Boolean).join(' / ') || '—' },
    { key: 'status', header: 'Situação', render: (b) => <StatusBadge status={b.status} /> },
    {
      key: 'actions',
      header: 'Ações',
      render: (b) =>
        canManage ? (
          <div className="flex gap-2">
            <Button size="sm" onClick={() => setEditing(b)} aria-label={`Editar ${b.name}`}>
              Editar
            </Button>
            <Button size="sm" variant="ghost" onClick={() => setRemoving(b)} aria-label={`Excluir ${b.name}`}>
              Excluir
            </Button>
          </div>
        ) : null,
    },
  ]

  return (
    <>
      <PageHeader
        title="Filiais"
        description="Unidades da empresa. A matriz aparece primeiro."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Filiais' }]}
        actions={
          canManage && (
            <Button variant="primary" onClick={() => setCreating(true)}>
              Nova filial
            </Button>
          )
        }
      />
      {choosesTenant && (
        <div className="mb-4 max-w-sm">
          <SelectField
            label="Empresa"
            value={tenantId}
            onChange={(e) => { setTenantId(e.target.value); setPage(1) }}
            options={[{ value: '', label: 'Todas as empresas' }, ...(tenants.data?.rows ?? []).map((t) => ({ value: t.id, label: t.trade_name || t.legal_name }))]}
          />
        </div>
      )}
      <DataTable
        caption="Filiais"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(b) => b.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhuma filial cadastrada"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <BranchFormModal
        open={creating || editing !== null}
        branch={editing}
        tenants={choosesTenant ? (tenants.data?.rows ?? []) : []}
        onClose={() => { setCreating(false); setEditing(null) }}
      />
      <ConfirmationDialog
        open={removing !== null}
        title="Excluir filial"
        description={`A filial "${removing?.name ?? ''}" será excluída. Esta ação fica registrada na auditoria.`}
        confirmLabel="Excluir"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
