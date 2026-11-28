import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useId } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { listMunicipalities } from '../fiscal/api'
import { toApiError } from '../../lib/api'
import { formatDocument, onlyDigits, UFS } from '../../lib/br'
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
  cnpj: z.string().trim().refine((v) => v === '' || onlyDigits(v).length === 14, 'O CNPJ tem 14 dígitos.'),
  state_registration: z.string().trim().max(20),
  municipal_registration: z.string().trim().max(20),
  city_ibge: z.string(),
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
  cnpj: b?.cnpj ? formatDocument(b.cnpj) : '',
  state_registration: b?.state_registration ?? '',
  municipal_registration: b?.municipal_registration ?? '',
  city_ibge: b?.city_ibge ?? '',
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
  const { register, handleSubmit, reset, setError, setValue, control, formState } = useForm<Form>({ resolver: zodResolver(schema), defaultValues: toForm(branch) })
  const uf = (useWatch({ control, name: 'state' }) ?? '').toUpperCase()
  const validUf = UFS.includes(uf) ? uf : ''
  // Municípios do IBGE da UF (tabela oficial). Sem tabela carregada, a cidade fica só como texto.
  const municipalities = useQuery({ queryKey: ['fiscal', 'municipalities', validUf], queryFn: () => listMunicipalities(validUf), enabled: open && validUf !== '' })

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
        cnpj: v.cnpj ? onlyDigits(v.cnpj) : null,
        state_registration: v.state_registration || null,
        municipal_registration: v.municipal_registration || null,
        uf: v.state ? v.state.toUpperCase() : null,
        city_ibge: v.city_ibge || null,
      }
      if (editing) input.status = v.status
      if (choosesTenant) input.tenant_id = v.tenant_id
      return branch ? updateBranch(branch.id, input) : createBranch(input)
    },
    onSuccess: (saved: Branch) => {
      void client.invalidateQueries({ queryKey: ['branches'] })
      toast.success(editing ? 'Filial atualizada' : 'Filial criada')
      for (const warning of saved.fiscal_warnings ?? []) toast.info('Confira os dados fiscais', warning)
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
        <TextField label="UF" maxLength={2} error={formState.errors.state?.message} {...register('state')} />
        {municipalities.data && municipalities.data.length > 0 ? (
          <SelectField
            label="Município"
            error={formState.errors.city_ibge?.message}
            options={[{ value: '', label: 'Selecione' }, ...municipalities.data.map((m) => ({ value: m.code, label: m.name }))]}
            {...register('city_ibge', {
              onChange: (e: { target: { value: string } }) => setValue('city', municipalities.data?.find((m) => m.code === e.target.value)?.name ?? ''),
            })}
          />
        ) : (
          <TextField label="Cidade" error={formState.errors.city?.message} {...register('city')} />
        )}
        <div className="sm:col-span-2 border-t border-[var(--line)] pt-3 text-sm font-medium">Dados fiscais do estabelecimento (emissão de notas)</div>
        <TextField label="CNPJ" inputMode="numeric" hint="Mesma raiz (8 primeiros dígitos) do CNPJ da empresa" error={formState.errors.cnpj?.message} {...register('cnpj')} />
        <TextField label="Inscrição estadual" hint='Só números, ou "ISENTO"' error={formState.errors.state_registration?.message} {...register('state_registration')} />
        <TextField label="Inscrição municipal" error={formState.errors.municipal_registration?.message} {...register('municipal_registration')} />
        {(branch?.fiscal_warnings ?? []).map((w) => (
          <p key={w} role="status" className="sm:col-span-2 rounded bg-[var(--warning-soft)] px-3 py-2 text-sm">{w}</p>
        ))}
        <div className="flex items-center sm:col-span-2">
          <CheckboxField label="Matriz (sede) — substitui a matriz atual" {...register('is_headquarters')} />
        </div>
        {editing && <SelectField label="Situação" options={[{ value: 'active', label: 'Ativa' }, { value: 'inactive', label: 'Inativa' }]} {...register('status')} />}
      </form>
    </Modal>
  )
}
