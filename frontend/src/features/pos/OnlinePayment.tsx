import { useEffect, useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField } from '../../components/ui/FormField'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import type { Charge } from '../payments/api'
import { cancelPosCharge, createPosCharge, refreshPosCharge } from './api'

/** Intervalo da consulta enquanto o cliente paga (ms). */
const POLL_MS = 3000

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)

/**
 * Cobrança online de UM pagamento da venda: gera o Pix (QR na tela) ou manda o valor para a maquininha, consulta a
 * cada 3 s até pagar e avisa o pai (onPaid trava o valor e guarda o charge_id; onReset libera para editar de novo).
 */
export function OnlinePayment({ kind, branchId, amountCents, terminals, onPaid, onPending }: {
  kind: 'pix' | 'card'
  branchId: string
  amountCents: number
  terminals: Array<{ id: string; name: string }>
  onPaid: (chargeId: string | null) => void
  onPending: (pending: boolean) => void
}) {
  const [charge, setCharge] = useState<Charge | null>(null)
  const [busy, setBusy] = useState(false)
  const [terminal, setTerminal] = useState(terminals[0]?.id ?? '')
  const [cardType, setCardType] = useState<'credit_card' | 'debit_card'>('credit_card')
  const [installments, setInstallments] = useState('1')

  useEffect(() => {
    if (charge?.status !== 'pending') return
    const timer = setInterval(() => {
      refreshPosCharge(charge.id).then((c) => {
        setCharge(c)
        if (c.status === 'paid') { onPaid(c.id); onPending(false); toast.success(kind === 'pix' ? 'Pix recebido' : 'Cartão aprovado') }
        else if (c.status !== 'pending') { onPending(false); toast.error(kind === 'pix' ? 'Pix não concluído' : 'Pagamento não concluído na maquininha', c.error ?? c.status_label) }
      }).catch(() => { /* tenta de novo no próximo ciclo */ })
    }, POLL_MS)
    return () => clearInterval(timer)
  }, [charge, kind, onPaid, onPending])

  const start = async () => {
    setBusy(true)
    try {
      const c = await createPosCharge(kind === 'pix'
        ? { branch_id: branchId, method: 'pix', amount_cents: amountCents }
        : { branch_id: branchId, method: 'point', amount_cents: amountCents, terminal_id: terminal, card_type: cardType, installments: cardType === 'debit_card' ? 1 : Number(installments) })
      setCharge(c)
      onPending(true)
    } catch (e) {
      fail('Não foi possível iniciar a cobrança')(e)
    } finally {
      setBusy(false)
    }
  }
  const cancel = async () => {
    if (!charge) return
    setBusy(true)
    try {
      setCharge(await cancelPosCharge(charge.id))
      onPending(false)
      onPaid(null)
    } catch (e) {
      fail('Não foi possível cancelar')(e)
    } finally {
      setBusy(false)
    }
  }

  if (charge?.status === 'paid') return <Badge tone="success">{kind === 'pix' ? 'Pix recebido' : 'Cartão aprovado'}</Badge>
  if (charge?.status === 'pending') {
    return (
      <div className="flex flex-col items-center gap-2 rounded-ctl border border-line p-3 text-sm" aria-live="polite">
        {kind === 'pix' && charge.pix_qr_base64 && <img src={`data:image/png;base64,${charge.pix_qr_base64}`} alt="QR Code do Pix" className="h-48 w-48 rounded-ctl bg-white p-2" />}
        {kind === 'pix' && charge.pix_code && (
          <Button size="sm" onClick={() => void navigator.clipboard?.writeText(charge.pix_code!).then(() => toast.success('Código Pix copiado'))}>Copiar Pix copia e cola</Button>
        )}
        <p className="font-medium">{kind === 'pix' ? 'Aguardando o pagamento do Pix…' : 'Siga na maquininha: aguardando o cartão…'}</p>
        <Button size="sm" variant="ghost" loading={busy} onClick={() => void cancel()}>Cancelar cobrança</Button>
      </div>
    )
  }
  return (
    <div className="flex flex-col gap-2">
      {kind === 'card' && (
        <div className="grid grid-cols-3 gap-2">
          {terminals.length > 1 && <SelectField label="Maquininha" value={terminal} onChange={(e) => setTerminal(e.target.value)} options={terminals.map((t) => ({ value: t.id, label: t.name }))} />}
          <SelectField label="Cartão" value={cardType} onChange={(e) => setCardType(e.target.value as 'credit_card' | 'debit_card')}
            options={[{ value: 'credit_card', label: 'Crédito' }, { value: 'debit_card', label: 'Débito' }]} />
          {cardType === 'credit_card' && <SelectField label="Parcelas" value={installments} onChange={(e) => setInstallments(e.target.value)}
            options={Array.from({ length: 12 }, (_, i) => ({ value: String(i + 1), label: `${i + 1}x` }))} />}
        </div>
      )}
      {charge && <p className="text-xs text-danger">{charge.error ?? charge.status_label}</p>}
      <Button size="sm" variant="primary" disabled={amountCents <= 0} loading={busy} onClick={() => void start()}>
        {kind === 'pix' ? 'Gerar QR Pix' : 'Cobrar na maquininha'}
      </Button>
    </div>
  )
}
