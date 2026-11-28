import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../components/ui/Badge'
import { Button } from '../components/ui/Button'
import { ConfirmationDialog } from '../components/ui/ConfirmationDialog'
import { DataTable } from '../components/ui/DataTable'
import type { Column } from '../components/ui/DataTable'
import { PageHeader } from '../components/ui/PageHeader'
import { deleteRole, listRoles } from '../features/users/api'
import type { Role } from '../features/users/api'
import { RoleFormModal } from '../features/users/RoleFormModal'
import { toApiError } from '../lib/api'
import { accessLevel } from '../lib/permissions'
import { useAuthStore } from '../stores/authStore'
import { toast } from '../stores/toastStore'

export default function RolesPage() {
  const client = useQueryClient()
  const isPlatform = accessLevel(useAuthStore((s) => s.user)) === 'platform'
  const [editing, setEditing] = useState<Role | null>(null)
  const [creating, setCreating] = useState(false)
  const [removing, setRemoving] = useState<Role | null>(null)
  const query = useQuery({ queryKey: ['roles'], queryFn: listRoles })

  const remove = useMutation({
    mutationFn: (r: Role) => deleteRole(r.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['roles'] })
      toast.success('Papel excluído')
      setRemoving(null)
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      toast.error('Não foi possível excluir', error.details.role?.[0] ?? error.message)
      setRemoving(null)
    },
  })

  const columns: Column<Role>[] = [
    {
      key: 'name',
      header: 'Papel',
      render: (r) => (
        <div>
          <div className="flex items-center gap-2 font-medium">
            {r.name}
            {r.is_system && <Badge>Sistema</Badge>}
          </div>
          {r.description && <div className="text-xs text-muted">{r.description}</div>}
        </div>
      ),
    },
    { key: 'scope', header: 'Nível', render: (r) => (r.scope === 'tenant' ? 'Empresa' : 'Revendedor') },
    { key: 'perms', header: 'Permissões', render: (r) => r.permissions.length },
    { key: 'users', header: 'Usuários', render: (r) => r.users_count },
    {
      key: 'actions',
      header: 'Ações',
      render: (r) =>
        r.is_system ? (
          <span className="text-xs text-muted">Somente leitura</span>
        ) : (
          <div className="flex gap-2">
            <Button size="sm" onClick={() => setEditing(r)} aria-label={`Editar ${r.name}`}>
              Editar
            </Button>
            <Button size="sm" variant="ghost" onClick={() => setRemoving(r)} aria-label={`Excluir ${r.name}`}>
              Excluir
            </Button>
          </div>
        ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Papéis e permissões"
        description="Papéis de sistema são padrão da plataforma. Crie papéis próprios com as permissões que você possui."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Papéis' }]}
        actions={
          !isPlatform && (
            <Button variant="primary" onClick={() => setCreating(true)}>
              Novo papel
            </Button>
          )
        }
      />
      <DataTable
        caption="Papéis"
        columns={columns}
        rows={query.data}
        getRowKey={(r) => r.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum papel"
      />
      <RoleFormModal open={creating || editing !== null} role={editing} onClose={() => { setCreating(false); setEditing(null) }} />
      <ConfirmationDialog
        open={removing !== null}
        title="Excluir papel"
        description={`O papel "${removing?.name ?? ''}" será excluído.`}
        confirmLabel="Excluir"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
