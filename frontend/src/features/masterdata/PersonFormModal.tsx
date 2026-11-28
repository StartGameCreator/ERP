import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatDocument, formatZip, onlyDigits, UFS } from '../../lib/br'
import { toast } from '../../stores/toastStore'
import { lookupCep, lookupCnpj, ROLE_LABELS, savePerson } from './api'
import type { Person, PersonInput, PersonRole } from './api'

type Draft = Required<Pick<PersonInput, 'kind' | 'roles'>> & Record<string, string | string[] | boolean>

const TEXT_FIELDS = ['name', 'trade_name', 'document', 'state_registration', 'email', 'phone', 'zip', 'street', 'number', 'complement', 'district', 'city', 'state', 'notes'] as const

const toDraft = (p: Person | null): Draft => ({
  kind: p?.kind ?? 'company',
  roles: p?.roles ?? ['customer'],
  ...Object.fromEntries(TEXT_FIELDS.map((f) => [f, (p?.[f] as string | null) ?? ''])),
  document: p?.document ? formatDocument(p.document) : '',
  zip: formatZip(p?.zip),
  city_ibge: p?.city_ibge ?? '',
})

export function PersonFormModal({ open, person, onClose }: { open: boolean; person: Person | null; onClose: () => void }) {
  return open ? <PersonForm key={person?.id ?? 'new'} person={person} onClose={onClose} /> : null
}

/** Cadastro de pessoa com preenchimento por CNPJ e por CEP (BrasilAPI); os dados podem ser editados depois. */
function PersonForm({ person, onClose }: { person: Person | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const [draft, setDraft] = useState<Draft>(() => toDraft(person))
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (field: string, value: string | string[]) => setDraft((d) => ({ ...d, [field]: value }))
  const text = (field: string) => (draft[field] as string) ?? ''

  const cnpj = useMutation({
    mutationFn: () => lookupCnpj(onlyDigits(text('document'))),
    onSuccess: (data) => {
      setDraft((d) => ({
        ...d,
        ...Object.fromEntries(Object.entries(data).filter(([k, v]) => v && k !== 'kind' && k !== 'situation' && k in d)),
        document: formatDocument(data.document ?? ''),
        zip: formatZip(data.zip),
        city_ibge: data.city_ibge ?? '',
      }))
      if (data.situation && data.situation !== 'ATIVA') toast.info('Atenção', `Situação do CNPJ na Receita: ${data.situation}.`)
    },
    onError: (e: unknown) => toast.error('Consulta de CNPJ', toApiError(e).message),
  })
  const cep = useMutation({
    mutationFn: () => lookupCep(onlyDigits(text('zip'))),
    onSuccess: (data) => setDraft((d) => ({ ...d, street: data.street ?? '', district: data.district ?? '', city: data.city ?? '', state: data.state ?? '' })),
    onError: (e: unknown) => toast.error('Consulta de CEP', toApiError(e).message),
  })

  const mutation = useMutation({
    mutationFn: () => {
      const input: Record<string, unknown> = { kind: draft.kind, roles: draft.roles }
      for (const f of [...TEXT_FIELDS, 'city_ibge']) input[f] = text(f).trim() || null
      return savePerson(input as PersonInput, person?.id)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['people'] })
      toast.success(person ? 'Cadastro atualizado' : 'Pessoa cadastrada')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k.split('.')[0]!, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  const company = draft.kind === 'company'
  const field = (name: string, label: string, extra: Record<string, unknown> = {}) => (
    <TextField label={label} value={text(name)} error={errors[name]} onChange={(e) => set(name, e.target.value)} {...extra} />
  )

  return (
    <Modal
      open
      onClose={onClose}
      title={person ? 'Editar pessoa' : 'Nova pessoa'}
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
      <form
        id={formId}
        noValidate
        className="flex flex-col gap-5"
        onSubmit={(e) => {
          e.preventDefault()
          setErrors({})
          mutation.mutate()
        }}
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField
            label="Tipo"
            value={draft.kind}
            disabled={person !== null}
            onChange={(e) => set('kind', e.target.value)}
            options={[{ value: 'company', label: 'Pessoa jurídica (CNPJ)' }, { value: 'individual', label: 'Pessoa física (CPF)' }]}
          />
          <div className="flex items-end gap-2">
            <div className="flex-1">{field('document', company ? 'CNPJ' : 'CPF', { inputMode: 'numeric' })}</div>
            {company && (
              <Button onClick={() => cnpj.mutate()} loading={cnpj.isPending} disabled={onlyDigits(text('document')).length !== 14}>
                Buscar CNPJ
              </Button>
            )}
          </div>
          {field('name', company ? 'Razão social' : 'Nome')}
          {company && field('trade_name', 'Nome fantasia')}
          {company && field('state_registration', 'Inscrição estadual')}
          {field('email', 'E-mail', { type: 'email' })}
          {field('phone', 'Telefone', { type: 'tel' })}
        </div>

        <fieldset className="flex flex-wrap gap-4">
          <legend className="mb-2 text-sm font-medium">Papéis</legend>
          {(Object.keys(ROLE_LABELS) as PersonRole[]).map((role) => (
            <CheckboxField
              key={role}
              label={ROLE_LABELS[role]}
              checked={draft.roles.includes(role)}
              onChange={(e) => set('roles', e.target.checked ? [...draft.roles, role] : draft.roles.filter((r) => r !== role))}
            />
          ))}
          {errors.roles && <p role="alert" className="w-full text-xs text-danger">{errors.roles}</p>}
        </fieldset>

        <fieldset className="grid gap-4 sm:grid-cols-6">
          <legend className="mb-2 text-sm font-medium">Endereço</legend>
          <div className="flex items-end gap-2 sm:col-span-2">
            <div className="flex-1">{field('zip', 'CEP', { inputMode: 'numeric' })}</div>
            <Button onClick={() => cep.mutate()} loading={cep.isPending} disabled={onlyDigits(text('zip')).length !== 8}>
              Buscar
            </Button>
          </div>
          <div className="sm:col-span-4">{field('street', 'Logradouro')}</div>
          <div className="sm:col-span-1">{field('number', 'Número')}</div>
          <div className="sm:col-span-2">{field('complement', 'Complemento')}</div>
          <div className="sm:col-span-3">{field('district', 'Bairro')}</div>
          <div className="sm:col-span-4">{field('city', 'Cidade')}</div>
          <div className="sm:col-span-2">
            <SelectField label="UF" value={text('state')} error={errors.state} onChange={(e) => set('state', e.target.value)} options={[{ value: '', label: '—' }, ...UFS.map((uf) => ({ value: uf, label: uf }))]} />
          </div>
        </fieldset>
      </form>
    </Modal>
  )
}
