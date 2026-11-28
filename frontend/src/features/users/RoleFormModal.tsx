import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { CheckboxField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { createRole, listPermissions, updateRole } from './api'
import type { PermissionOption, Role } from './api'

const MODULES: Record<string, string> = {
  resellers: 'Revendedores', tenants: 'Empresas', branches: 'Filiais', users: 'Usuários',
  roles: 'Papéis', audit: 'Auditoria', settings: 'Configurações', brand: 'Marca',
}

export function RoleFormModal({ open, role, onClose }: { open: boolean; role?: Role | null; onClose: () => void }) {
  return open ? <RoleForm key={role?.id ?? 'new'} role={role ?? null} onClose={onClose} /> : null
}

/** Papel personalizado: só aparecem as permissões que você possui (o back-end aplica a mesma regra). */
function RoleForm({ role, onClose }: { role: Role | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const [name, setName] = useState(role?.name ?? '')
  const [description, setDescription] = useState(role?.description ?? '')
  const [codes, setCodes] = useState<string[]>(role?.permissions ?? [])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const permissions = useQuery({ queryKey: ['permissions'], queryFn: listPermissions })

  const groups = (permissions.data ?? []).reduce<Record<string, PermissionOption[]>>((acc, p) => {
    ;(acc[p.module] ??= []).push(p)
    return acc
  }, {})

  const mutation = useMutation({
    mutationFn: () => {
      const input = { name: name.trim(), description: description.trim() || null, permissions: codes }
      return role ? updateRole(role.id, input) : createRole(input)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['roles'] })
      toast.success(role ? 'Papel atualizado' : 'Papel criado')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k.split('.')[0]!, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={role ? 'Editar papel' : 'Novo papel'}
      size="lg"
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button type="submit" form={formId} variant="primary" loading={mutation.isPending} disabled={name.trim() === ''}>
            Salvar
          </Button>
        </>
      }
    >
      <form
        id={formId}
        noValidate
        className="flex flex-col gap-4"
        onSubmit={(e) => {
          e.preventDefault()
          setErrors({})
          mutation.mutate()
        }}
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Nome do papel" value={name} error={errors.name} onChange={(e) => setName(e.target.value)} />
          <TextField label="Descrição" value={description} error={errors.description} onChange={(e) => setDescription(e.target.value)} />
        </div>
        <fieldset className="flex flex-col gap-3">
          <legend className="mb-1 text-sm font-medium">Permissões</legend>
          {permissions.isPending && <p className="text-sm text-muted">Carregando permissões…</p>}
          <div className="grid gap-4 sm:grid-cols-2">
            {Object.entries(groups).map(([module, items]) => (
              <div key={module} className="rounded-ctl border border-line p-3">
                <p className="mb-2 text-xs font-semibold uppercase text-muted">{MODULES[module] ?? module}</p>
                <div className="flex flex-col gap-2">
                  {items.map((p) => (
                    <CheckboxField
                      key={p.code}
                      label={p.description ?? p.code}
                      checked={codes.includes(p.code)}
                      onChange={(e) => setCodes((c) => (e.target.checked ? [...c, p.code] : c.filter((x) => x !== p.code)))}
                    />
                  ))}
                </div>
              </div>
            ))}
          </div>
          {errors.permissions && (
            <p role="alert" className="text-xs text-danger">
              {errors.permissions}
            </p>
          )}
        </fieldset>
      </form>
    </Modal>
  )
}
