import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { Section } from '../../components/ui/Section'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { deleteSupport, listSupport, saveSupport } from './api'
import type { SupportResource } from './api'

type Row = { id: string; active: boolean } & Record<string, unknown>

export interface FieldSpec {
  name: string
  label: string
  type?: 'text' | 'select'
  options?: (rows: Row[], editing: Row | null) => Array<{ value: string; label: string }>
  /** Valor do formulário → valor da API (ex.: "30/60" → [30, 60]). */
  toApi?: (value: string) => unknown
  /** Valor da API → texto do formulário. */
  fromApi?: (value: unknown) => string
}

interface Props {
  resource: SupportResource
  title: string
  description: string
  canManage: boolean
  fields: FieldSpec[]
  /** Texto de cada linha na lista. */
  describe: (row: Row, rows: Row[]) => string
}

/** Lista simples de uma tabela de apoio com criar/editar/desativar/excluir. */
export function SupportSection({ resource, title, description, canManage, fields, describe }: Props) {
  const client = useQueryClient()
  const query = useQuery({ queryKey: [resource], queryFn: () => listSupport<Row>(resource) })
  const [editing, setEditing] = useState<Row | null | 'new'>(null)
  const remove = useMutation({
    mutationFn: (row: Row) => deleteSupport(resource, row.id),
    onSuccess: () => void client.invalidateQueries({ queryKey: [resource] }),
    onError: (e: unknown) => toast.error('Não foi possível excluir', toApiError(e).details.id?.[0] ?? toApiError(e).message),
  })
  const rows = query.data ?? []

  return (
    <Section
      title={title}
      description={description}
      actions={canManage && <Button size="sm" onClick={() => setEditing('new')} aria-label={`Adicionar em ${title}`}>Adicionar</Button>}
    >
      {query.isPending ? (
        <p className="text-sm text-muted">Carregando…</p>
      ) : (
        <ul className="flex flex-col divide-y divide-line" aria-label={title}>
          {rows.map((row) => (
            <li key={row.id} className="flex items-center justify-between gap-3 py-2 text-sm">
              <span className={row.active ? '' : 'text-muted line-through'}>
                {describe(row, rows)} {!row.active && <Badge>Inativo</Badge>}
              </span>
              {canManage && (
                <span className="flex gap-1">
                  <Button size="sm" variant="ghost" onClick={() => setEditing(row)} aria-label={`Editar ${describe(row, rows)}`}>Editar</Button>
                  <Button size="sm" variant="ghost" onClick={() => remove.mutate(row)} aria-label={`Excluir ${describe(row, rows)}`}>Excluir</Button>
                </span>
              )}
            </li>
          ))}
        </ul>
      )}
      {editing !== null && (
        <SupportForm key={editing === 'new' ? 'new' : editing.id} resource={resource} title={title} fields={fields} rows={rows} row={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />
      )}
    </Section>
  )
}

function SupportForm({ resource, title, fields, rows, row, onClose }: { resource: SupportResource; title: string; fields: FieldSpec[]; rows: Row[]; row: Row | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const [values, setValues] = useState<Record<string, string>>(() =>
    Object.fromEntries(fields.map((f) => [f.name, f.fromApi ? f.fromApi(row?.[f.name]) : String(row?.[f.name] ?? '')])),
  )
  const [active, setActive] = useState(row?.active ?? true)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const mutation = useMutation({
    mutationFn: () =>
      saveSupport(resource, { ...Object.fromEntries(fields.map((f) => [f.name, f.toApi ? f.toApi(values[f.name] ?? '') : (values[f.name] || null)])), active }, row?.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: [resource] })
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
      title={`${row ? 'Editar' : 'Adicionar'} — ${title}`}
      size="sm"
      footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" loading={mutation.isPending}>Salvar</Button></>}
    >
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setErrors({}); mutation.mutate() }}>
        {fields.map((f) =>
          f.type === 'select' ? (
            <SelectField key={f.name} label={f.label} value={values[f.name] ?? ''} error={errors[f.name]} options={f.options?.(rows, row) ?? []} onChange={(e) => setValues((v) => ({ ...v, [f.name]: e.target.value }))} />
          ) : (
            <TextField key={f.name} label={f.label} value={values[f.name] ?? ''} error={errors[f.name]} onChange={(e) => setValues((v) => ({ ...v, [f.name]: e.target.value }))} />
          ),
        )}
        <CheckboxField label="Ativo" checked={active} onChange={(e) => setActive(e.target.checked)} />
      </form>
    </Modal>
  )
}
