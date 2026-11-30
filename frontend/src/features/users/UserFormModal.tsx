import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { accessLevel } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'
import type { Tenant } from '../tenancy/types'
import { inviteUser, listRoles, resendInvitation, updateUser } from './api'
import type { ManagedUser } from './api'

interface Props {
  open: boolean
  /** Sem usuário: convite. Com usuário: edição. */
  user?: ManagedUser | null
  /** Empresas que o revendedor/plataforma pode escolher para o convite. */
  tenants?: Tenant[]
  onClose: () => void
}

/**
 * Convida ou edita usuário. Os papéis oferecidos seguem o nível do usuário (empresa ou revendedor);
 * o back-end ainda recusa qualquer papel com permissões que você não tem.
 */
export function UserFormModal({ open, user, tenants = [], onClose }: Props) {
  // Reinicia o rascunho a cada abertura: o pai troca a key.
  return open ? <UserForm key={user?.id ?? 'new'} user={user ?? null} tenants={tenants} onClose={onClose} /> : null
}

function UserForm({ user, tenants, onClose }: { user: ManagedUser | null; tenants: Tenant[]; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const me = useAuthStore((s) => s.user)
  const level = accessLevel(me)
  const editing = user !== null
  const isSelf = editing && user.id === me?.id
  const [name, setName] = useState(user?.name ?? '')
  const [email, setEmail] = useState('')
  const [tenantId, setTenantId] = useState(user?.tenant_id ?? '')
  const [roleIds, setRoleIds] = useState<string[]>(user?.roles.map((r) => r.id) ?? [])
  const [status, setStatus] = useState<'active' | 'suspended'>(user?.status === 'suspended' ? 'suspended' : 'active')
  const [errors, setErrors] = useState<Record<string, string>>({})

  const roles = useQuery({ queryKey: ['roles'], queryFn: listRoles })
  // Nível do usuário alvo: empresa (tenant) ou revendedor (sem empresa).
  const targetScope = level === 'tenant' || (editing ? user.tenant_id !== null : tenantId !== '') ? 'tenant' : 'reseller'
  const options = (roles.data ?? []).filter((r) => r.scope === targetScope)

  const mutation = useMutation({
    mutationFn: () => {
      const role_ids = roleIds.filter((id) => options.some((r) => r.id === id))
      if (editing) {
        return updateUser(user.id, isSelf ? { name } : { name, role_ids, ...(user.status !== 'invited' && { status }) })
      }
      return inviteUser({ name, email, role_ids, ...(tenantId && { tenant_id: tenantId }) })
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['users'] })
      toast.success(editing ? 'Usuário atualizado' : 'Convite enviado', editing ? undefined : `Enviamos um e-mail para ${email}.`)
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })
  const resend = useMutation({
    mutationFn: () => resendInvitation(user!.id),
    onSuccess: () => toast.success('Convite reenviado'),
    onError: (e: unknown) => toast.error('Não foi possível reenviar', toApiError(e).message),
  })

  const toggle = (id: string, on: boolean) => setRoleIds((ids) => (on ? [...ids, id] : ids.filter((x) => x !== id)))

  return (
    <Modal
      open
      onClose={onClose}
      title={editing ? 'Editar usuário' : 'Convidar usuário'}
      footer={
        <>
          {editing && user.status === 'invited' && (
            <Button className="mr-auto" onClick={() => resend.mutate()} loading={resend.isPending}>
              Reenviar convite
            </Button>
          )}
          <Button onClick={onClose}>Cancelar</Button>
          <Button type="submit" form={formId} variant="primary" loading={mutation.isPending}>
            {editing ? 'Salvar' : 'Enviar convite'}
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
        <TextField label="Nome" value={name} error={errors.name} onChange={(e) => setName(e.target.value)} />
        {editing ? (
          <TextField label="E-mail" value={user.email} disabled readOnly />
        ) : (
          <TextField label="E-mail" type="email" value={email} error={errors.email} onChange={(e) => setEmail(e.target.value)} />
        )}
        {!editing && level !== 'tenant' && (
          <SelectField
            label="Empresa"
            value={tenantId}
            error={errors.tenant_id}
            onChange={(e) => {
              setTenantId(e.target.value)
              setRoleIds([])
            }}
            options={[
              { value: '', label: level === 'reseller' ? 'Nenhuma (usuário do revendedor)' : 'Selecione' },
              ...tenants.map((t) => ({ value: t.id, label: t.trade_name || t.legal_name })),
            ]}
          />
        )}
        {!isSelf && (
          <fieldset className="flex flex-col gap-2">
            <legend className="mb-1 text-sm font-medium">Papéis</legend>
            {roles.isPending && <p className="text-sm text-muted">Carregando papéis…</p>}
            {options.map((r) => (
              <CheckboxField key={r.id} label={r.name} checked={roleIds.includes(r.id)} onChange={(e) => toggle(r.id, e.target.checked)} />
            ))}
            {errors.role_ids && (
              <p role="alert" className="text-xs text-danger">
                {errors.role_ids}
              </p>
            )}
          </fieldset>
        )}
        {editing && !isSelf && user.status !== 'invited' && (
          <SelectField
            label="Situação"
            value={status}
            onChange={(e) => setStatus(e.target.value as 'active' | 'suspended')}
            options={[{ value: 'active', label: 'Ativo' }, { value: 'suspended', label: 'Suspenso (encerra os acessos)' }]}
          />
        )}
        {isSelf && <p className="text-sm text-muted">Você não pode alterar a própria situação nem os próprios papéis.</p>}
      </form>
    </Modal>
  )
}
