import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { ACCOUNT_TYPES, closeCash, getCashSession, listCategories, postEntry, saveAccount, today, transfer } from './api'
import type { Account } from './api'

function useFinanceMutation<T>(fn: () => Promise<T>, success: string, onDone: () => void, setError: (m: string) => void) {
  const client = useQueryClient()
  return useMutation({
    mutationFn: fn,
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      toast.success(success)
      onDone()
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      setError(Object.values(apiError.details)[0]?.[0] ?? apiError.message)
    },
  })
}

function ErrorLine({ error }: { error: string | null }) {
  return error ? <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p> : null
}

export function AccountFormModal({ account, onClose }: { account: Account | null | 'new'; onClose: () => void }) {
  if (account === null) return null
  const current = account === 'new' ? null : account
  return <AccountForm key={current?.id ?? 'new'} account={current} onClose={onClose} />
}

function AccountForm({ account, onClose }: { account: Account | null; onClose: () => void }) {
  const formId = useId()
  const [f, setF] = useState({ type: account?.type ?? 'bank', name: account?.name ?? '', bank_code: account?.bank_code ?? '', agency: account?.agency ?? '', number: account?.number ?? '', opening: account ? String(account.opening_balance_cents / 100).replace('.', ',') : '' })
  const [error, setError] = useState<string | null>(null)
  const set = (k: keyof typeof f, v: string) => setF((s) => ({ ...s, [k]: v }))
  const opening = parseMoney(f.opening.replace('-', ''))
  const negative = f.opening.trim().startsWith('-')
  const mutation = useFinanceMutation(
    () => saveAccount({ type: f.type as Account['type'], name: f.name.trim(), bank_code: f.bank_code || null, agency: f.agency || null, number: f.number || null, opening_balance_cents: (opening ?? 0) * (negative ? -1 : 1) }, account?.id),
    account ? 'Conta atualizada' : 'Conta criada', onClose, setError,
  )

  return (
    <Modal open onClose={onClose} title={account ? 'Editar conta' : 'Nova conta'} footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={!f.name.trim() || Number.isNaN(opening)} loading={mutation.isPending}>Salvar</Button></>}>
      <form id={formId} noValidate className="grid gap-4 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        <div className="sm:col-span-2"><ErrorLine error={error} /></div>
        <SelectField label="Tipo" value={f.type} disabled={Boolean(account)} onChange={(e) => set('type', e.target.value)} options={Object.entries(ACCOUNT_TYPES).map(([value, label]) => ({ value, label }))} />
        <TextField label="Nome" value={f.name} onChange={(e) => set('name', e.target.value)} />
        {f.type === 'bank' && (<><TextField label="Banco (código)" value={f.bank_code} maxLength={5} onChange={(e) => set('bank_code', e.target.value)} /><TextField label="Agência" value={f.agency} onChange={(e) => set('agency', e.target.value)} /><TextField label="Conta" value={f.number} onChange={(e) => set('number', e.target.value)} /></>)}
        <TextField label="Saldo inicial (R$)" inputMode="decimal" hint="Só pode mudar enquanto a conta não tiver lançamentos" value={f.opening} onChange={(e) => set('opening', e.target.value)} />
      </form>
    </Modal>
  )
}

export function TransferModal({ accounts, open, onClose }: { accounts: Account[]; open: boolean; onClose: () => void }) {
  return open ? <TransferForm accounts={accounts} onClose={onClose} /> : null
}

function TransferForm({ accounts, onClose }: { accounts: Account[]; onClose: () => void }) {
  const formId = useId()
  const active = accounts.filter((a) => a.active)
  const [from, setFrom] = useState(active[0]?.id ?? '')
  const [to, setTo] = useState('')
  const [amount, setAmount] = useState('')
  const [day, setDay] = useState(today())
  const [error, setError] = useState<string | null>(null)
  const cents = parseMoney(amount)
  const mutation = useFinanceMutation(() => transfer({ from_account_id: from, to_account_id: to, amount_cents: cents ?? 0, entry_date: day }), 'Transferência registrada', onClose, setError)

  return (
    <Modal open onClose={onClose} title="Transferência entre contas" size="sm" footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={!from || !to || from === to || !cents || Number.isNaN(cents)} loading={mutation.isPending}>Transferir</Button></>}>
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        <ErrorLine error={error} />
        <SelectField label="De" value={from} onChange={(e) => setFrom(e.target.value)} options={active.map((a) => ({ value: a.id, label: `${a.name} (${formatCents(a.balance_cents)})` }))} />
        <SelectField label="Para" value={to} onChange={(e) => setTo(e.target.value)} options={[{ value: '', label: 'Selecione' }, ...active.filter((a) => a.id !== from).map((a) => ({ value: a.id, label: a.name }))]} />
        <TextField label="Valor (R$)" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
        <TextField label="Data" type="date" value={day} onChange={(e) => setDay(e.target.value)} />
      </form>
    </Modal>
  )
}

export function EntryModal({ account, onClose }: { account: Account | null; onClose: () => void }) {
  return account ? <EntryForm key={account.id} account={account} onClose={onClose} /> : null
}

/** Lançamento avulso (tarifa, despesa paga na hora, receita sem título). */
function EntryForm({ account, onClose }: { account: Account; onClose: () => void }) {
  const formId = useId()
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: listCategories })
  const [direction, setDirection] = useState<'in' | 'out'>('out')
  const [amount, setAmount] = useState('')
  const [day, setDay] = useState(today())
  const [categoryId, setCategoryId] = useState('')
  const [description, setDescription] = useState('')
  const [error, setError] = useState<string | null>(null)
  const cents = parseMoney(amount)
  const mutation = useFinanceMutation(() => postEntry(account.id, { direction, amount_cents: cents ?? 0, entry_date: day, category_id: categoryId, description }), 'Lançamento registrado', onClose, setError)
  const type = direction === 'in' ? 'income' : 'expense'

  return (
    <Modal open onClose={onClose} title={`Lançamento em ${account.name}`} size="sm" footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={!cents || Number.isNaN(cents) || !categoryId || !description.trim()} loading={mutation.isPending}>Lançar</Button></>}>
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        <ErrorLine error={error} />
        <SelectField label="Tipo" value={direction} onChange={(e) => { setDirection(e.target.value as 'in' | 'out'); setCategoryId('') }} options={[{ value: 'out', label: 'Saída (despesa)' }, { value: 'in', label: 'Entrada (receita)' }]} />
        <TextField label="Valor (R$)" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
        <TextField label="Data" type="date" value={day} onChange={(e) => setDay(e.target.value)} />
        <SelectField label="Categoria" value={categoryId} onChange={(e) => setCategoryId(e.target.value)} options={[{ value: '', label: 'Selecione' }, ...(categories.data ?? []).filter((c) => c.type === type && c.active).map((c) => ({ value: c.id, label: c.name }))]} />
        <TextField label="Descrição" value={description} maxLength={200} onChange={(e) => setDescription(e.target.value)} />
      </form>
    </Modal>
  )
}

export function CloseCashModal({ sessionId, onClose }: { sessionId: string | null; onClose: () => void }) {
  return sessionId ? <CloseCashForm key={sessionId} sessionId={sessionId} onClose={onClose} /> : null
}

/** Fechamento: informe o dinheiro contado; a diferença para o esperado é lançada. */
function CloseCashForm({ sessionId, onClose }: { sessionId: string; onClose: () => void }) {
  const formId = useId()
  const session = useQuery({ queryKey: ['finance', 'cash-session', sessionId], queryFn: () => getCashSession(sessionId) })
  const [counted, setCounted] = useState('')
  const [error, setError] = useState<string | null>(null)
  const cents = parseMoney(counted)
  const expected = session.data?.current_balance_cents ?? 0
  const difference = cents === null || Number.isNaN(cents) ? null : cents - expected
  const mutation = useFinanceMutation(() => closeCash(sessionId, cents ?? 0), 'Caixa fechado', onClose, setError)

  return (
    <Modal open onClose={onClose} title={`Fechar caixa — ${session.data?.account.name ?? ''}`} size="sm" footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={difference === null} loading={mutation.isPending}>Fechar caixa</Button></>}>
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        <ErrorLine error={error} />
        {session.data && (
          <dl className="grid grid-cols-2 gap-2 text-sm">
            <dt className="text-muted">Saldo na abertura</dt><dd className="text-right">{formatCents(session.data.opening_balance_cents)}</dd>
            <dt className="text-muted">Entradas</dt><dd className="text-right text-success">{formatCents(session.data.in_cents ?? 0)}</dd>
            <dt className="text-muted">Saídas</dt><dd className="text-right text-danger">{formatCents(session.data.out_cents ?? 0)}</dd>
            <dt className="font-medium">Esperado na gaveta</dt><dd className="text-right font-medium" data-testid="cash-expected">{formatCents(expected)}</dd>
          </dl>
        )}
        <TextField label="Valor contado (R$)" inputMode="decimal" value={counted} onChange={(e) => setCounted(e.target.value)} />
        {difference !== null && difference !== 0 && (
          <p role="status" className={difference > 0 ? 'text-sm text-success' : 'text-sm text-danger'}>
            {difference > 0 ? 'Sobra' : 'Quebra'} de {formatCents(Math.abs(difference))}: será lançada ao fechar.
          </p>
        )}
      </form>
    </Modal>
  )
}
