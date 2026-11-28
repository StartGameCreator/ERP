import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useId } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { applyServerErrors } from '../../lib/forms'
import { accessLevel } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'
import { createTenant, listResellers, updateTenant } from './api'
import type { TenantInput } from './api'
import { LIMIT_PATTERN, limitField, parseLimit } from './format'
import type { Tenant } from './types'

const TIMEZONES = ['America/Sao_Paulo', 'America/Manaus', 'America/Cuiaba', 'America/Belem', 'America/Fortaleza', 'America/Recife', 'America/Noronha', 'America/Rio_Branco']

const limit = z.string().regex(LIMIT_PATTERN, 'Use um número inteiro ou deixe vazio.')
const schema = z.object({
  legal_name: z.string().trim().min(2, 'Informe a razão social.').max(200, 'Razão social muito longa.'),
  trade_name: z.string().trim().max(200, 'Nome fantasia muito longo.'),
  tax_id: z.union([z.literal(''), z.string().regex(/^(\d{11}|\d{14})$/, 'Informe só os números do CPF (11) ou CNPJ (14).')]),
  timezone: z.string(),
  status: z.enum(['active', 'suspended']),
  max_users: limit,
  max_branches: limit,
  reseller_id: z.string(),
})
type Form = z.infer<typeof schema>

const toForm = (t?: Tenant | null): Form => ({
  legal_name: t?.legal_name ?? '',
  trade_name: t?.trade_name ?? '',
  tax_id: t?.tax_id ?? '',
  timezone: t?.timezone ?? 'America/Sao_Paulo',
  status: t?.status ?? 'active',
  max_users: limitField(t?.max_users ?? null),
  max_branches: limitField(t?.max_branches ?? null),
  reseller_id: t?.reseller_id ?? '',
})

/**
 * Cria ou edita uma empresa. A própria empresa só altera os dados cadastrais;
 * situação e limites ficam com o revendedor e a plataforma (mesma regra do back-end).
 */
export function TenantFormModal({ open, tenant, onClose }: { open: boolean; tenant?: Tenant | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const level = accessLevel(useAuthStore((s) => s.user))
  const editing = Boolean(tenant)
  const managesContract = level === 'platform' || level === 'reseller'
  const choosesReseller = level === 'platform' && !editing
  const lockTaxId = editing && level === 'tenant'

  const resellers = useQuery({ queryKey: ['resellers', 'options'], queryFn: () => listResellers({ per_page: 100 }), enabled: open && choosesReseller })
  const { register, handleSubmit, reset, setError, formState } = useForm<Form>({ resolver: zodResolver(schema), defaultValues: toForm(tenant) })

  useEffect(() => {
    if (open) reset(toForm(tenant))
  }, [open, tenant, reset])

  const mutation = useMutation({
    mutationFn: (v: Form) => {
      const input: TenantInput = { legal_name: v.legal_name, trade_name: v.trade_name || null, timezone: v.timezone }
      if (!lockTaxId) input.tax_id = v.tax_id || null
      if (managesContract) Object.assign(input, { max_users: parseLimit(v.max_users), max_branches: parseLimit(v.max_branches) })
      if (managesContract && editing) input.status = v.status
      if (choosesReseller) input.reseller_id = v.reseller_id
      return tenant ? updateTenant(tenant.id, input) : createTenant(input)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['tenants'] })
      toast.success(editing ? 'Empresa atualizada' : 'Empresa criada')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') applyServerErrors(setError, error)
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={editing ? 'Editar empresa' : 'Nova empresa'}
      size="lg"
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button type="submit" form={formId} variant="primary" loading={mutation.isPending}>
            Salvar
          </Button>
        </>
      }
    >
      <form id={formId} noValidate className="grid gap-4 sm:grid-cols-2" onSubmit={handleSubmit((v) => mutation.mutate(v))}>
        {choosesReseller && (
          <SelectField
            label="Revendedor"
            error={formState.errors.reseller_id?.message}
            options={[{ value: '', label: resellers.isPending ? 'Carregando…' : 'Selecione' }, ...(resellers.data?.rows ?? []).map((r) => ({ value: r.id, label: r.name }))]}
            {...register('reseller_id')}
          />
        )}
        <TextField label="Razão social" error={formState.errors.legal_name?.message} {...register('legal_name')} />
        <TextField label="Nome fantasia" error={formState.errors.trade_name?.message} {...register('trade_name')} />
        <TextField label="CNPJ/CPF" inputMode="numeric" hint={lockTaxId ? 'Alterado somente pelo revendedor' : 'Somente números'} error={formState.errors.tax_id?.message} {...register('tax_id', { disabled: lockTaxId })} />
        <SelectField label="Fuso horário" options={TIMEZONES.map((tz) => ({ value: tz, label: tz.replace('America/', '').replace('_', ' ') }))} {...register('timezone')} />
        {managesContract && (
          <>
            <TextField label="Limite de usuários" inputMode="numeric" hint="Vazio = sem limite" error={formState.errors.max_users?.message} {...register('max_users')} />
            <TextField label="Limite de filiais" inputMode="numeric" hint="Vazio = sem limite" error={formState.errors.max_branches?.message} {...register('max_branches')} />
            {editing && (
              <SelectField
                label="Situação"
                options={[{ value: 'active', label: 'Ativa' }, { value: 'suspended', label: 'Suspensa (bloqueia o acesso)' }]}
                {...register('status')}
              />
            )}
          </>
        )}
      </form>
    </Modal>
  )
}
