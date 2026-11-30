import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { listPeople } from '../masterdata/api'
import { getTitle, listCategories, reverseSettlement, saveTitle, today } from './api'
import type { TitleKind } from './api'

const date = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR')

/** Título avulso (aluguel, conta de luz, serviço…). */
export function TitleFormModal({ kind, open, onClose }: { kind: TitleKind; open: boolean; onClose: () => void }) {
  return open ? <TitleForm kind={kind} onClose={onClose} /> : null
}

function TitleForm({ kind, onClose }: { kind: TitleKind; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: listCategories })
  const [personQ, setPersonQ] = useState('')
  const people = useQuery({ queryKey: ['people', 'finance', personQ], queryFn: async () => (await listPeople({ q: personQ })).rows })
  const [f, setF] = useState({ description: '', amount: '', due_date: today(), person_id: '', category_id: '', notes: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: keyof typeof f, v: string) => setF((s) => ({ ...s, [k]: v }))
  const amount = parseMoney(f.amount)

  const mutation = useMutation({
    mutationFn: () => saveTitle({ kind, description: f.description.trim(), amount_cents: amount ?? 0, due_date: f.due_date, person_id: f.person_id || null, category_id: f.category_id || null, notes: f.notes.trim() || null }),
    onSuccess: (t) => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      toast.success(`Título ${t.number} criado`)
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })
  const type = kind === 'receivable' ? 'income' : 'expense'

  return (
    <Modal
      open
      onClose={onClose}
      title={kind === 'receivable' ? 'Nova conta a receber' : 'Nova conta a pagar'}
      footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={!f.description.trim() || !amount || Number.isNaN(amount)} loading={mutation.isPending}>Salvar</Button></>}
    >
      <form id={formId} noValidate className="grid gap-4 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); setErrors({}); mutation.mutate() }}>
        <div className="sm:col-span-2"><TextField label="Descrição" value={f.description} error={errors.description} onChange={(e) => set('description', e.target.value)} /></div>
        <TextField label="Valor (R$)" inputMode="decimal" value={f.amount} error={errors.amount_cents ?? (Number.isNaN(amount) ? 'Use o formato 99,90.' : undefined)} onChange={(e) => set('amount', e.target.value)} />
        <TextField label="Vencimento" type="date" value={f.due_date} error={errors.due_date} onChange={(e) => set('due_date', e.target.value)} />
        <SelectField label="Categoria" value={f.category_id} onChange={(e) => set('category_id', e.target.value)}
          options={[{ value: '', label: '—' }, ...(categories.data ?? []).filter((c) => c.type === type && c.active).map((c) => ({ value: c.id, label: c.name }))]} />
        <div>
          <TextField label={kind === 'receivable' ? 'Buscar cliente' : 'Buscar fornecedor'} value={personQ} onChange={(e) => setPersonQ(e.target.value)} />
          <SelectField label="Pessoa" value={f.person_id} onChange={(e) => set('person_id', e.target.value)} options={[{ value: '', label: '—' }, ...(people.data ?? []).map((p) => ({ value: p.id, label: p.trade_name || p.name }))]} />
        </div>
        <div className="sm:col-span-2"><TextField label="Observações" value={f.notes} maxLength={500} onChange={(e) => set('notes', e.target.value)} /></div>
      </form>
    </Modal>
  )
}

/** Detalhe do título: valores, abatimentos e histórico de baixas (com estorno). */
export function TitleDetailModal({ id, canManage, onClose }: { id: string | null; canManage: boolean; onClose: () => void }) {
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['finance', 'title', id], queryFn: () => getTitle(id!), enabled: id !== null })
  const reverse = useMutation({
    mutationFn: reverseSettlement,
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      toast.success('Baixa estornada', 'O título voltou a ficar em aberto e o lançamento inverso foi registrado.')
    },
    onError: (e: unknown) => toast.error('Não foi possível estornar', toApiError(e).message),
  })
  if (id === null) return null
  const t = query.data

  return (
    <Modal open onClose={onClose} title={t ? `Título ${t.number}` : 'Título'} size="lg" footer={<Button onClick={onClose}>Fechar</Button>}>
      {!t ? (
        <p className="text-sm text-muted">Carregando…</p>
      ) : (
        <div className="flex flex-col gap-4 text-sm">
          <div className="flex flex-wrap items-center gap-2"><StatusBadge status={t.overdue ? 'overdue' : t.status} /><span>{t.description}</span></div>
          <dl className="grid gap-3 sm:grid-cols-4">
            <div><dt className="text-muted">Pessoa</dt><dd>{t.person?.name ?? '—'}</dd></div>
            <div><dt className="text-muted">Vencimento</dt><dd>{date(t.due_date)}</dd></div>
            <div><dt className="text-muted">Valor</dt><dd>{formatCents(t.amount_cents)}</dd></div>
            <div><dt className="text-muted">Em aberto</dt><dd className="font-semibold">{formatCents(t.open_cents)}</dd></div>
            {t.deducted_cents > 0 && <div><dt className="text-muted">Abatido (devolução)</dt><dd>{formatCents(t.deducted_cents)}</dd></div>}
            {(t.interest_cents > 0 || t.fine_cents > 0) && <div><dt className="text-muted">Juros + multa</dt><dd>{formatCents(t.interest_cents + t.fine_cents)}</dd></div>}
            {t.discount_cents > 0 && <div><dt className="text-muted">Descontos</dt><dd>{formatCents(t.discount_cents)}</dd></div>}
          </dl>
          <div>
            <h3 className="mb-2 font-semibold">Baixas</h3>
            {t.settlements.length === 0 ? <p className="text-muted">Nenhuma baixa.</p> : (
              <ul className="flex flex-col divide-y divide-line" aria-label="Baixas">
                {t.settlements.map((s) => (
                  <li key={s.id} className="flex items-center justify-between gap-3 py-2">
                    <span className={s.reversed ? 'text-muted line-through' : ''}>{date(s.paid_at)} · {s.account} · {formatCents(s.total_cents)}</span>
                    {s.reversed ? <span className="text-xs text-muted">Estornada</span> : canManage && (
                      <Button size="sm" variant="ghost" loading={reverse.isPending} onClick={() => reverse.mutate(s.id)} aria-label={`Estornar baixa de ${date(s.paid_at)}`}>Estornar</Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
    </Modal>
  )
}
