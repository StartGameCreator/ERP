import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { listSupport } from '../masterdata/api'
import type { PaymentMethod } from '../masterdata/api'
import { getCharges, listAccounts, settleTitle, today } from './api'
import type { Title } from './api'

export function SettleModal({ title, onClose }: { title: Title | null; onClose: () => void }) {
  return title ? <SettleForm key={title.id} title={title} onClose={onClose} /> : null
}

/** Baixa: valor (parcial ou total), conta, data e encargos — juros e multa sugeridos pelo atraso. */
function SettleForm({ title, onClose }: { title: Title; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const receivable = title.kind === 'receivable'
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: listAccounts })
  const methods = useQuery({ queryKey: ['payment-methods'], queryFn: () => listSupport<PaymentMethod>('payment-methods') })
  const [accountId, setAccountId] = useState('')
  const [paidAt, setPaidAt] = useState(today())
  const [principal, setPrincipal] = useState(centsToField(title.open_cents))
  // null = usar a sugestão pelo atraso; texto = valor digitado pelo usuário.
  const [interestTyped, setInterest] = useState<string | null>(null)
  const [fineTyped, setFine] = useState<string | null>(null)
  const [discount, setDiscount] = useState('')
  const [methodId, setMethodId] = useState('')
  const [error, setError] = useState<string | null>(null)
  const charges = useQuery({ queryKey: ['finance', 'charges', title.id, paidAt], queryFn: () => getCharges(title.id, paidAt), enabled: receivable && paidAt !== '' })

  const interest = interestTyped ?? centsToField(charges.data?.interest_cents || null)
  const fine = fineTyped ?? centsToField(charges.data?.fine_cents || null)

  const activeAccounts = (accounts.data ?? []).filter((a) => a.active)
  const account = accountId || activeAccounts.find((a) => a.type !== 'cash')?.id || activeAccounts[0]?.id || ''
  const values = [principal, interest, fine, discount].map(parseMoney)
  const invalid = values.some((v) => Number.isNaN(v))
  const [p, i, f, d] = values.map((v) => (v === null || Number.isNaN(v) ? 0 : v))
  const total = p + i + f - d

  const mutation = useMutation({
    mutationFn: () => settleTitle(title.id, { account_id: account, paid_at: paidAt, principal_cents: p, interest_cents: i, fine_cents: f, discount_cents: d, payment_method_id: methodId || null }),
    onSuccess: (r) => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      toast.success(receivable ? 'Recebimento registrado' : 'Pagamento registrado', `${formatCents(r.total_cents)} lançados na conta.`)
      onClose()
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      setError(Object.values(apiError.details)[0]?.[0] ?? apiError.message)
    },
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={`${receivable ? 'Receber' : 'Pagar'} título ${title.number}`}
      footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={invalid || p <= 0 || total <= 0 || !account} loading={mutation.isPending}>{receivable ? 'Confirmar recebimento' : 'Confirmar pagamento'}</Button></>}
    >
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        <p className="text-sm">{title.person?.name ?? 'Sem pessoa'} · {title.description} · em aberto <strong>{formatCents(title.open_cents)}</strong></p>
        {error && <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p>}
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label="Conta" value={account} onChange={(e) => setAccountId(e.target.value)} options={activeAccounts.map((a) => ({ value: a.id, label: `${a.name}${a.type === 'cash' && !a.open_session_id ? ' (caixa fechado)' : ''}` }))} />
          <TextField label="Data" type="date" max={today()} value={paidAt} onChange={(e) => { setPaidAt(e.target.value); setInterest(null); setFine(null) }} />
          <TextField label="Valor baixado (R$)" inputMode="decimal" hint="Menor que o em aberto = baixa parcial" value={principal} onChange={(e) => setPrincipal(e.target.value)} />
          <SelectField label="Forma de pagamento" value={methodId} onChange={(e) => setMethodId(e.target.value)} options={[{ value: '', label: '—' }, ...(methods.data ?? []).filter((m) => m.active).map((m) => ({ value: m.id, label: m.name }))]} />
          <TextField label="Juros (R$)" inputMode="decimal" value={interest} onChange={(e) => setInterest(e.target.value)} />
          <TextField label="Multa (R$)" inputMode="decimal" value={fine} onChange={(e) => setFine(e.target.value)} />
          <TextField label="Desconto (R$)" inputMode="decimal" value={discount} onChange={(e) => setDiscount(e.target.value)} />
        </div>
        {receivable && charges.data && charges.data.days_late > 0 && (
          <p className="text-xs text-muted">{charges.data.days_late} dia(s) de atraso: juros e multa sugeridos pela configuração da empresa (podem ser alterados).</p>
        )}
        <p className="text-right text-base font-semibold">Total: <span data-testid="settle-total">{formatCents(total)}</span></p>
      </form>
    </Modal>
  )
}
