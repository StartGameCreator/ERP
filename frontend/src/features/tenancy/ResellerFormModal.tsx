import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useId } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { UFS } from '../../lib/br'
import { listMunicipalities } from '../fiscal/api'
import { applyServerErrors } from '../../lib/forms'
import { toast } from '../../stores/toastStore'
import { createReseller, updateReseller } from './api'
import { LIMIT_PATTERN, limitField, parseLimit } from './format'
import type { Reseller } from './types'

const schema = z.object({
  name: z.string().trim().min(2, 'Informe o nome.').max(150, 'Nome muito longo.'),
  slug: z.string().trim().regex(/^[a-z0-9_-]+$/, 'Use letras minúsculas, números, hífen ou sublinhado.').max(100, 'Identificador muito longo.'),
  contact_email: z.union([z.literal(''), z.string().trim().email('E-mail inválido.')]),
  max_tenants: z.string().regex(LIMIT_PATTERN, 'Use um número inteiro ou deixe vazio.'),
  status: z.enum(['active', 'suspended']),
  uf: z.string(),
  city_ibge: z.string(),
})
type Form = z.infer<typeof schema>

const toForm = (r?: Reseller | null): Form => ({
  name: r?.name ?? '',
  slug: r?.slug ?? '',
  contact_email: r?.contact_email ?? '',
  max_tenants: limitField(r?.max_tenants ?? null),
  status: r?.status ?? 'active',
  uf: r?.uf ?? '',
  city_ibge: r?.city_ibge ?? '',
})

/** Cria ou edita um revendedor (somente administração da plataforma). */
export function ResellerFormModal({ open, reseller, onClose }: { open: boolean; reseller?: Reseller | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const editing = Boolean(reseller)
  const { register, handleSubmit, reset, setError, control, formState } = useForm<Form>({ resolver: zodResolver(schema), defaultValues: toForm(reseller) })
  const uf = useWatch({ control, name: 'uf' }) ?? ''
  const municipalities = useQuery({ queryKey: ['fiscal', 'municipalities', uf], queryFn: () => listMunicipalities(uf), enabled: open && uf !== '' })

  useEffect(() => {
    if (open) reset(toForm(reseller))
  }, [open, reseller, reset])

  const mutation = useMutation({
    mutationFn: (v: Form) => {
      const input = { name: v.name, slug: v.slug, contact_email: v.contact_email || null, max_tenants: parseLimit(v.max_tenants), uf: v.uf || null, city_ibge: v.uf ? v.city_ibge || null : null }
      return reseller ? updateReseller(reseller.id, { ...input, status: v.status }) : createReseller(input)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['resellers'] })
      toast.success(editing ? 'Revendedor atualizado' : 'Revendedor criado')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.status === 422) applyServerErrors(setError, error)
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={editing ? 'Editar revendedor' : 'Novo revendedor'}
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
        <TextField label="Nome" error={formState.errors.name?.message} {...register('name')} />
        <TextField label="Identificador" hint="Ex.: loja-azul" error={formState.errors.slug?.message} {...register('slug')} />
        <TextField label="E-mail de contato" type="email" error={formState.errors.contact_email?.message} {...register('contact_email')} />
        <TextField label="Limite de empresas" inputMode="numeric" hint="Vazio = sem limite" error={formState.errors.max_tenants?.message} {...register('max_tenants')} />
        <SelectField label="UF" options={[{ value: '', label: 'Não informada' }, ...UFS.map((u) => ({ value: u, label: u }))]} {...register('uf')} />
        <SelectField
          label="Município"
          disabled={uf === ''}
          error={formState.errors.city_ibge?.message}
          options={[{ value: '', label: uf === '' ? 'Escolha a UF' : 'Selecione' }, ...(municipalities.data ?? []).map((m) => ({ value: m.code, label: m.name }))]}
          {...register('city_ibge')}
        />
        {editing && (
          <SelectField
            label="Situação"
            options={[{ value: 'active', label: 'Ativo' }, { value: 'suspended', label: 'Suspenso (bloqueia todas as empresas)' }]}
            {...register('status')}
          />
        )}
      </form>
    </Modal>
  )
}
