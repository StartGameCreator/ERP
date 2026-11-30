import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { formatQty } from './api'

export interface ReturnableLine { product_id: string; description: string; quantity: string; returned_quantity: string }

interface Props {
  open: boolean
  title: string
  lines: ReturnableLine[]
  submit: (input: { reason: string; items: Array<{ product_id: string; quantity: string }> }) => Promise<{ number: number; total_cents: number }>
  invalidate: unknown[]
  onClose: () => void
}

/** Devolução parcial ou total: cada item até o que ainda pode ser devolvido. */
export function ReturnModal({ open, ...rest }: Props) {
  return open ? <ReturnForm {...rest} /> : null
}

function ReturnForm({ title, lines, submit, invalidate, onClose }: Omit<Props, 'open'>) {
  const client = useQueryClient()
  const formId = useId()
  const [reason, setReason] = useState('')
  const [quantities, setQuantities] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const items = Object.entries(quantities).filter(([, q]) => q.trim() !== '' && Number(q.replace(',', '.')) > 0).map(([product_id, quantity]) => ({ product_id, quantity }))

  const mutation = useMutation({
    mutationFn: () => submit({ reason, items }),
    onSuccess: (r) => {
      void client.invalidateQueries({ queryKey: invalidate })
      void client.invalidateQueries({ queryKey: ['stock'] })
      toast.success(`Devolução ${r.number} registrada`, `Valor: ${formatCents(r.total_cents)}. O estoque foi atualizado.`)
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
      title={title}
      size="lg"
      footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={items.length === 0 || !reason.trim()} loading={mutation.isPending}>Registrar devolução</Button></>}
    >
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        {error && <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p>}
        <ul className="flex flex-col gap-2">
          {lines.map((l) => {
            const left = Math.max(0, Number(l.quantity) - Number(l.returned_quantity))
            return (
              <li key={l.product_id} className="flex items-end gap-3">
                <span className="flex-1 pb-2 text-sm">{l.description}<span className="ml-2 text-xs text-muted">pode devolver até {formatQty(String(left))}</span></span>
                <div className="w-36">
                  <TextField label={`Devolver de ${l.description}`} inputMode="decimal" disabled={left === 0} value={quantities[l.product_id] ?? ''} onChange={(e) => setQuantities((q) => ({ ...q, [l.product_id]: e.target.value }))} />
                </div>
              </li>
            )
          })}
        </ul>
        <TextField label="Motivo da devolução" value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} />
      </form>
    </Modal>
  )
}
