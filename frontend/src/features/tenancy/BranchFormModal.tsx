import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useId } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { applyServerErrors } from '../../lib/forms'
import { toast } from '../../stores/toastStore'
import { createBranch, updateBranch } from './api'
import type { BranchInput } from './api'
import type { Branch, Tenant } from './types'

const schema = z.object({
  tenant_id: z.string(),
  name: z.string().trim().min(2, 'Informe o nome.').max(150, 'Nome muito longo.'),
  code: z.string().trim().min(1, 'Informe o código.').max(30, 'Código muito longo.'),
  is_headquarters: z.boolean(),
  city: z.string().trim().max(150),
  state: z.union([z.literal(''), z.string().trim().regex(/^[A-Za-z]{2}$/, 'Use a sigla (ex.: SP).')]),
  status: z.enum(['active', 'inactive']),
})
type Form = z.infer<typeof schema>

const toForm = (b?: Branch | null): Form => ({
  tenant_id: b?.tenant_id ?? '',
  name: b?.name ?? '',
  code: b?.code ?? '',
  is_headquarters: b?.is_headquarters ?? false,
  city: b?.address?.city ?? '',
  state: b?.address?.state ?? '',
  status: b?.status ?? 'active',
})

interface Props {
  open: boolean
  branch?: Branch | null
  /** Empresas que o usuário pode escolher (revendedor/plataforma). Vazio = a própria empresa do usuário. */
  tenants?: Tenant[]
  onClose: () => void
}

export function BranchFormModal({ open, branch, tenants = [], onClose }: Props) {
  const client = useQueryClient()
  const formId = useId()
  const editing = Boolean(branch)
  const choosesTenant = !editing && tenants.length > 0
  const { register, handleSubmit, reset, setError, formState } = useForm<Form>({ resolver: zodResolver(schema), defaultValues: toForm(branch) })

  useEffect(() => {
    if (open) reset(toForm(branch))
  }, [open, branch, reset])

  const mutation = useMutation({
    mutationFn: (v: Form) => {
      const input: BranchInput = {
        name: v.name,
        code: v.code,
        is_headquarters: v.is_headquarters,
        address: { ...(branch?.address ?? {}), city: v.city || null, state: v.state ? v.state.toUpperCase() : null },
      }
      if (editing) input.status = v.status
      if (choosesTenant) input.tenant_id = v.tenant_id
      return branch ? updateBranch(branch.id, input) : createBranch(input)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['branches'] })
      toast.success(editing ? 'Filial atualizada' : 'Filial criada')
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
      title={editing ? 'Editar filial' : 'Nova filial'}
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
        {choosesTenant && (
          <div className="sm:col-span-2">
            <SelectField
              label="Empresa"
              error={formState.errors.tenant_id?.message}
              options={[{ value: '', label: 'Selecione' }, ...tenants.map((t) => ({ value: t.id, label: t.trade_name || t.legal_name }))]}
              {...register('tenant_id')}
            />
          </div>
        )}
        <TextField label="Nome" error={formState.errors.name?.message} {...register('name')} />
        <TextField label="Código" hint="Único na empresa (ex.: F01)" error={formState.errors.code?.message} {...register('code')} />
        <TextField label="Cidade" error={formState.errors.city?.message} {...register('city')} />
        <TextField label="UF" maxLength={2} error={formState.errors.state?.message} {...register('state')} />
        <div className="flex items-center sm:col-span-2">
          <CheckboxField label="Matriz (sede) — substitui a matriz atual" {...register('is_headquarters')} />
        </div>
        {editing && <SelectField label="Situação" options={[{ value: 'active', label: 'Ativa' }, { value: 'inactive', label: 'Inativa' }]} {...register('status')} />}
      </form>
    </Modal>
  )
}
