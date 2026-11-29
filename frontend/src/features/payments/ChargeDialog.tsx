import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { cancelCharge, CHARGE_TONE, createCharge, listCharges, METHOD_LABELS, refreshCharge } from './api'
import type { Charge, AccountMethod } from './api'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('pt-BR') : '—')

async function copy(text: string, what: string) {
  try {
    await navigator.clipboard.writeText(text)
    toast.success(`${what} copiado`)
  } catch {
    toast.error('Não foi possível copiar', 'Selecione o texto e copie manualmente.')
  }
}

/** O que o cliente precisa para pagar: QR e "copia e cola" do Pix, link/linha do boleto ou link do cartão. */
export function ChargeInstructions({ charge }: { charge: Charge }) {
  return (
    <div className="flex flex-col gap-3 text-sm">
      {charge.method === 'pix' && charge.pix_code && (
        <>
          {charge.pix_qr_base64 && <img src={`data:image/png;base64,${charge.pix_qr_base64}`} alt="QR Code do Pix" className="h-44 w-44 self-center rounded-ctl border border-line bg-white p-2" />}
          <label className="flex flex-col gap-1">
            <span className="text-xs text-muted">Pix copia e cola</span>
            <textarea readOnly value={charge.pix_code} rows={3} className="w-full rounded-ctl border border-line bg-surface-2 p-2 font-mono text-xs" />
          </label>
          <Button size="sm" onClick={() => void copy(charge.pix_code!, 'Código Pix')}>Copiar código Pix</Button>
        </>
      )}
      {charge.method === 'boleto' && (
        <>
          {charge.boleto_barcode && (
            <label className="flex flex-col gap-1">
              <span className="text-xs text-muted">Código de barras</span>
              <input readOnly value={charge.boleto_barcode} className="w-full rounded-ctl border border-line bg-surface-2 p-2 font-mono text-xs" />
            </label>
          )}
          <div className="flex flex-wrap gap-2">
            {charge.boleto_barcode && <Button size="sm" onClick={() => void copy(charge.boleto_barcode!, 'Código de barras')}>Copiar código de barras</Button>}
            {charge.boleto_url && <a className="inline-flex h-8 items-center rounded-ctl border border-line px-3 text-sm hover:bg-surface-2" href={charge.boleto_url} target="_blank" rel="noreferrer">Abrir boleto (PDF)</a>}
          </div>
        </>
      )}
      {charge.method === 'card_link' && charge.checkout_url && (
        <div className="flex flex-wrap gap-2">
          <Button size="sm" onClick={() => void copy(charge.checkout_url!, 'Link de pagamento')}>Copiar link de pagamento</Button>
          <a className="inline-flex h-8 items-center rounded-ctl border border-line px-3 text-sm hover:bg-surface-2" href={charge.checkout_url} target="_blank" rel="noreferrer">Abrir link</a>
        </div>
      )}
      <p className="text-xs text-muted">Válida até {when(charge.expires_at)}. A baixa é automática quando o pagamento cai.</p>
    </div>
  )
}

/**
 * Cobranças de um título/fatura: gerar (Pix, boleto ou link de cartão), ver como pagar, consultar e cancelar.
 * Sem permissão de cobrar (o cliente da fatura), só mostra a cobrança pendente para pagar.
 */
export function ChargeDialog({ payableType, payableId, label, amountCents, methods, canCharge, onClose }: {
  payableType: Charge['payable_type']; payableId: string; label: string; amountCents: number; methods?: AccountMethod[]; canCharge: boolean; onClose: () => void
}) {
  const client = useQueryClient()
  const key = ['payments', 'charges', payableType, payableId]
  const charges = useQuery({ queryKey: key, queryFn: () => listCharges(payableType, payableId) })
  const done = () => { void client.invalidateQueries({ queryKey: key }); void client.invalidateQueries({ queryKey: ['finance'] }); void client.invalidateQueries({ queryKey: ['billing'] }) }
  const create = useMutation({ mutationFn: (m: AccountMethod) => createCharge(payableType, payableId, m), onSuccess: () => { done(); toast.success('Cobrança gerada') }, onError: fail('Não foi possível gerar a cobrança') })
  const refresh = useMutation({ mutationFn: refreshCharge, onSuccess: (c) => { done(); toast.success(c.status_label) }, onError: fail('Não foi possível consultar') })
  const cancel = useMutation({ mutationFn: cancelCharge, onSuccess: () => { done(); toast.success('Cobrança cancelada') }, onError: fail('Não foi possível cancelar') })
  const list = charges.data ?? []
  const pending = list.find((c) => c.status === 'pending')
  const options: AccountMethod[] = methods ?? ['pix', 'boleto', 'card_link']
  return (
    <Modal open onClose={onClose} title={`Cobrança — ${label}`} footer={<Button onClick={onClose}>Fechar</Button>}>
      <div className="flex flex-col gap-4">
        <p className="text-sm">Valor: <strong>{formatCents(amountCents)}</strong></p>
        {pending ? (
          <section aria-label="Cobrança pendente" className="flex flex-col gap-3 rounded-card border border-line p-3">
            <div className="flex flex-wrap items-center gap-2">
              <strong>{pending.method_label}</strong><Badge tone={CHARGE_TONE[pending.status]}>{pending.status_label}</Badge>
              {canCharge && (
                <span className="ml-auto flex gap-2">
                  <Button size="sm" loading={refresh.isPending} onClick={() => refresh.mutate(pending.id)}>Já foi pago? Consultar</Button>
                  <Button size="sm" variant="ghost" loading={cancel.isPending} onClick={() => cancel.mutate(pending.id)}>Cancelar cobrança</Button>
                </span>
              )}
            </div>
            <ChargeInstructions charge={pending} />
          </section>
        ) : canCharge ? (
          <div className="flex flex-col gap-2">
            <p className="text-sm text-muted">Escolha como o cliente vai pagar:</p>
            <div className="flex flex-wrap gap-2">
              {options.map((m) => <Button key={m} variant={m === 'pix' ? 'primary' : 'secondary'} loading={create.isPending && create.variables === m} onClick={() => create.mutate(m)}>Gerar {METHOD_LABELS[m]}</Button>)}
            </div>
          </div>
        ) : (
          <p className="text-sm text-muted">{charges.isLoading ? 'Carregando…' : 'Nenhuma cobrança disponível para pagamento online. Fale com quem emitiu a fatura.'}</p>
        )}
        {list.filter((c) => c.status !== 'pending').length > 0 && (
          <table className="w-full text-left text-xs">
            <caption className="sr-only">Cobranças anteriores</caption>
            <thead className="text-muted"><tr><th scope="col">Meio</th><th scope="col">Situação</th><th scope="col">Gerada</th><th scope="col">Paga</th></tr></thead>
            <tbody>
              {list.filter((c) => c.status !== 'pending').map((c) => (
                <tr key={c.id} className="border-t border-line">
                  <td>{c.method_label}</td>
                  <td><Badge tone={CHARGE_TONE[c.status]}>{c.status_label}</Badge>{c.error && <span className="block text-danger">{c.error}</span>}</td>
                  <td>{when(c.created_at)}</td><td>{c.paid_cents ? `${formatCents(c.paid_cents)} em ${when(c.paid_at)}` : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>
    </Modal>
  )
}
