import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { payInvoice, voidInvoice } from './api'
import type { Invoice } from './api'

const METHODS = [
  { value: 'pix', label: 'Pix' }, { value: 'boleto', label: 'Boleto' }, { value: 'cartao', label: 'Cartão' },
  { value: 'transferencia', label: 'Transferência' }, { value: 'dinheiro', label: 'Dinheiro' }, { value: 'outro', label: 'Outro' },
]

interface Props {
  invoice: Invoice | null
  action: 'pay' | 'void'
  onClose: () => void
}

/** Baixa manual de pagamento ou anulação de fatura (sempre com registro na auditoria). */
export function InvoiceActionModal({ invoice, ...rest }: Props) {
  return invoice ? <InvoiceAction key={invoice.id + rest.action} invoice={invoice} {...rest} /> : null
}

function InvoiceAction({ invoice, action, onClose }: Props & { invoice: Invoice }) {
  const client = useQueryClient()
  const formId = useId()
  const [method, setMethod] = useState('pix')
  const [today] = useState(() => new Date().toISOString().slice(0, 10))
  const [paidAt, setPaidAt] = useState(today)
  const [notes, setNotes] = useState('')
  const mutation = useMutation({
    mutationFn: () => (action === 'pay' ? payInvoice(invoice.id, { method, paid_at: paidAt, notes: notes || undefined }) : voidInvoice(invoice.id, notes)),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['billing'] })
      toast.success(action === 'pay' ? 'Pagamento registrado' : 'Fatura anulada')
      onClose()
    },
    onError: (e: unknown) => toast.error('Não foi possível concluir', toApiError(e).message),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={action === 'pay' ? `Registrar pagamento — ${invoice.number}` : `Anular fatura ${invoice.number}`}
      size="sm"
      footer={
        <>
          <Button onClick={onClose}>Voltar</Button>
          <Button type="submit" form={formId} variant={action === 'pay' ? 'primary' : 'danger'} loading={mutation.isPending} disabled={action === 'void' && notes.trim() === ''}>
            {action === 'pay' ? 'Registrar pagamento' : 'Anular fatura'}
          </Button>
        </>
      }
    >
      <form
        id={formId}
        noValidate
        className="flex flex-col gap-4"
        onSubmit={(e) => {
          e.preventDefault()
          mutation.mutate()
        }}
      >
        <p className="text-sm">
          {invoice.customer_name} · <strong>{formatCents(invoice.amount_cents)}</strong>
        </p>
        {action === 'pay' && (
          <>
            <SelectField label="Forma de pagamento" value={method} onChange={(e) => setMethod(e.target.value)} options={METHODS} />
            <TextField label="Data do pagamento" type="date" value={paidAt} max={today} onChange={(e) => setPaidAt(e.target.value)} />
          </>
        )}
        <TextField
          label={action === 'pay' ? 'Observação (opcional)' : 'Motivo da anulação'}
          value={notes}
          maxLength={255}
          onChange={(e) => setNotes(e.target.value)}
        />
      </form>
    </Modal>
  )
}
