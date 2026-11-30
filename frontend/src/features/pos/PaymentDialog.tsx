import { Trash2 } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { CheckboxField, TextField } from '../../components/ui/FormField'
import { onlyDigits } from '../../lib/br'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import type { PosBootstrap, PosSaleInput } from './api'
import { paymentSummary } from './cart'
import { OnlinePayment } from './OnlinePayment'

type Method = PosBootstrap['payment_methods'][number]
/** chargeId: pagamento online já pago (trava o valor); pending: cobrança online em andamento (bloqueia finalizar). */
interface Entry { key: number; method: Method; amount: string; chargeId?: string | null; pending?: boolean }

const NOTES = [1000, 2000, 5000, 10000]
let seq = 0

/**
 * Pagamento: várias formas na mesma venda. Tocar numa forma lança o que falta; dinheiro tem atalhos de notas.
 * Troco só do dinheiro. CPF/CNPJ na nota opcional; com CNPJ pode emitir NF-e em vez de NFC-e.
 */
export function PaymentDialog({ total, methods, fiscal, loading, onConfirm, onClose, branchId = '', online }: {
  total: number
  methods: Method[]
  fiscal: boolean
  /** Filial da venda e pagamentos online disponíveis (Pix com QR, maquininha Point). */
  branchId?: string
  online?: PosBootstrap['online_payments']
  loading: boolean
  onConfirm: (input: Pick<PosSaleInput, 'payments' | 'customer_document' | 'customer_name' | 'document'>) => void
  onClose: () => void
}) {
  const [entries, setEntries] = useState<Entry[]>([])
  const [document, setDocument] = useState('')
  const [name, setName] = useState('')
  const [nfe, setNfe] = useState(false)
  const cents = (e: Entry) => parseMoney(e.amount) || 0
  const summary = paymentSummary(total, entries.map((e) => ({ type: e.method.type, amount_cents: cents(e) })))
  const digits = onlyDigits(document)
  const documentInvalid = digits !== '' && digits.length !== 11 && digits.length !== 14

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  const addMethod = (method: Method) => setEntries((list) => [...list, { key: ++seq, method, amount: centsToField(Math.max(summary.remaining, 0) || null) }])
  const addNote = (note: number) => setEntries((list) => {
    const cash = list.find((e) => e.method.type === 'cash')
    const cashMethod = methods.find((m) => m.type === 'cash')
    if (!cashMethod) return list
    if (cash) return list.map((e) => (e === cash ? { ...e, amount: centsToField(cents(e) + note) } : e))
    return [...list, { key: ++seq, method: cashMethod, amount: centsToField(note) }]
  })
  const ready = entries.length > 0 && summary.remaining === 0 && !summary.changeWithoutCash && !documentInvalid && entries.every((e) => cents(e) > 0 && !e.pending)
  const terminals = (online?.terminals ?? []).filter((t) => t.branch_id === branchId)
  const onlineKind = (m: Method): 'pix' | 'card' | null =>
    m.type === 'pix' && online?.pix ? 'pix' : (m.type === 'credit_card' || m.type === 'debit_card') && terminals.length > 0 ? 'card' : null
  const patch = (key: number, values: Partial<Entry>) => setEntries((list) => list.map((x) => (x.key === key ? { ...x, ...values } : x)))

  return (
    <div role="dialog" aria-modal="true" aria-label="Pagamento" className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-center">
      <div className="flex max-h-[92dvh] w-full max-w-lg flex-col rounded-t-card bg-surface shadow-card sm:rounded-card">
        <div className="flex items-center justify-between border-b border-line px-5 py-3">
          <h2 className="text-lg font-semibold">Pagamento</h2>
          <Button size="sm" variant="ghost" onClick={onClose}>Voltar</Button>
        </div>
        <div className="flex flex-col gap-4 overflow-y-auto px-5 py-4">
          <dl className="grid grid-cols-3 gap-2 text-center">
            <div className="rounded-ctl bg-surface-2 p-2"><dt className="text-xs text-muted">Total</dt><dd className="text-lg font-bold">{formatCents(total)}</dd></div>
            <div className="rounded-ctl bg-surface-2 p-2"><dt className="text-xs text-muted">Falta</dt><dd className={`text-lg font-bold ${summary.remaining > 0 ? 'text-danger' : 'text-muted'}`} data-testid="pay-remaining">{formatCents(summary.remaining)}</dd></div>
            <div className="rounded-ctl bg-surface-2 p-2"><dt className="text-xs text-muted">Troco</dt><dd className="text-lg font-bold text-success" data-testid="pay-change">{formatCents(summary.change)}</dd></div>
          </dl>

          <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
            {methods.map((m) => (
              <Button key={m.id} className="h-12" onClick={() => addMethod(m)}>{m.name}</Button>
            ))}
          </div>
          {methods.some((m) => m.type === 'cash') && (
            <div className="flex flex-wrap gap-2" aria-label="Notas">
              {NOTES.map((n) => <Button key={n} size="sm" onClick={() => addNote(n)}>+ {formatCents(n)}</Button>)}
            </div>
          )}

          {entries.length > 0 && (
            <ul aria-label="Pagamentos lançados" className="flex flex-col gap-2">
              {entries.map((e) => (
                <li key={e.key} className="flex flex-col gap-2">
                  <div className="flex items-end gap-2">
                    <div className="flex-1">
                      <TextField label={e.method.name} inputMode="decimal" value={e.amount} disabled={Boolean(e.chargeId) || e.pending}
                        onChange={(ev) => setEntries((list) => list.map((x) => (x.key === e.key ? { ...x, amount: ev.target.value } : x)))} />
                    </div>
                    <Button variant="ghost" className="h-10 w-10 shrink-0 px-0" aria-label={`Remover ${e.method.name}`} disabled={Boolean(e.chargeId) || e.pending}
                      onClick={() => setEntries((list) => list.filter((x) => x.key !== e.key))}><Trash2 className="size-5" aria-hidden="true" /></Button>
                  </div>
                  {onlineKind(e.method) && (
                    <OnlinePayment kind={onlineKind(e.method)!} branchId={branchId} amountCents={cents(e)} terminals={terminals}
                      onPending={(pending) => patch(e.key, { pending })} onPaid={(chargeId) => patch(e.key, { chargeId })} />
                  )}
                </li>
              ))}
            </ul>
          )}
          {summary.changeWithoutCash && <p role="alert" className="text-sm text-danger">Troco só em dinheiro: o valor em cartão/Pix passa do total.</p>}

          <fieldset className="grid gap-3 sm:grid-cols-2">
            <legend className="mb-1 text-sm font-medium">Na nota (opcional)</legend>
            <TextField label="CPF ou CNPJ" inputMode="numeric" value={document} error={documentInvalid ? 'CPF tem 11 dígitos; CNPJ, 14.' : undefined} onChange={(e) => setDocument(e.target.value)} />
            <TextField label="Nome" value={name} onChange={(e) => setName(e.target.value)} />
            {fiscal && digits.length === 14 && <div className="sm:col-span-2"><CheckboxField label="Emitir NF-e (cliente empresa) em vez de NFC-e" checked={nfe} onChange={(e) => setNfe(e.target.checked)} /></div>}
          </fieldset>
        </div>
        <div className="border-t border-line px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
          <Button variant="primary" className="h-12 w-full text-base" disabled={!ready} loading={loading}
            onClick={() => onConfirm({
              payments: entries.map((e) => ({ payment_method_id: e.method.id, amount_cents: cents(e), ...(e.chargeId ? { charge_id: e.chargeId } : {}) })),
              ...(digits ? { customer_document: digits, customer_name: name.trim() || undefined } : {}),
              document: fiscal ? (nfe && digits.length === 14 ? 'nfe' : 'nfce') : 'none',
            })}>
            Finalizar venda
          </Button>
        </div>
      </div>
    </div>
  )
}
