import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { advanceDelivery, DELIVERY_STATUS, getDeliveryBoard, getFloor, KIND_LABEL, openTab } from '../../features/food/api'
import type { DeliveryOrder, DeliveryStatus } from '../../features/food/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const COLUMNS: DeliveryStatus[] = ['received', 'preparing', 'dispatched', 'delivered']
const NEXT_LABEL: Record<DeliveryStatus, string> = { received: 'Iniciar preparo', preparing: 'Saiu para entrega', dispatched: 'Entregue', delivered: '' }
const EMPTY = { kind: 'delivery' as 'delivery' | 'takeout', name: '', phone: '', street: '', number: '', complement: '', district: '', city: '', reference: '', fee: '' }

/** Novo pedido de entrega ou retirada: cliente, telefone, endereço e taxa de entrega (padrão da empresa). */
function NewOrderDialog({ branchId, defaultFee, onClose }: { branchId: string; defaultFee: number; onClose: () => void }) {
  const navigate = useNavigate()
  const [f, setF] = useState({ ...EMPTY, fee: centsToField(defaultFee) })
  const set = (k: keyof typeof EMPTY) => (e: { target: { value: string } }) => setF((s) => ({ ...s, [k]: e.target.value }))
  const fee = parseMoney(f.fee) ?? 0
  const delivery = f.kind === 'delivery'
  const ok = f.name.trim() !== '' && (!delivery || (f.phone.trim() !== '' && f.street.trim() !== '' && f.district.trim() !== '' && !Number.isNaN(fee)))
  const open = useMutation({
    mutationFn: () => openTab({
      branch_id: branchId, kind: f.kind, customer_name: f.name.trim(), customer_phone: f.phone.trim() || undefined,
      ...(delivery ? { address: { street: f.street, number: f.number, complement: f.complement, district: f.district, city: f.city, reference: f.reference }, delivery_fee_cents: fee } : {}),
    }),
    onSuccess: (tab) => navigate(`/food/tabs/${tab.id}`),
    onError: fail('Não foi possível criar o pedido'),
  })
  return (
    <Modal open onClose={onClose} title="Novo pedido" footer={(
      <><Button onClick={onClose}>Voltar</Button><Button variant="primary" disabled={!ok} loading={open.isPending} onClick={() => open.mutate()}>Criar e lançar itens</Button></>
    )}>
      <div className="grid gap-3 sm:grid-cols-2">
        <SelectField label="Tipo" value={f.kind} onChange={set('kind')} options={[{ value: 'delivery', label: 'Entrega' }, { value: 'takeout', label: 'Retirada no local' }]} />
        <TextField label="Cliente" value={f.name} onChange={set('name')} />
        <TextField label="Telefone" inputMode="tel" value={f.phone} onChange={set('phone')} />
        {delivery && (
          <>
            <TextField label="Rua" value={f.street} onChange={set('street')} />
            <TextField label="Número" value={f.number} onChange={set('number')} />
            <TextField label="Complemento" value={f.complement} onChange={set('complement')} />
            <TextField label="Bairro" value={f.district} onChange={set('district')} />
            <TextField label="Cidade" value={f.city} onChange={set('city')} />
            <TextField label="Referência" value={f.reference} onChange={set('reference')} />
            <TextField label="Taxa de entrega (R$)" inputMode="decimal" value={f.fee} onChange={set('fee')} error={Number.isNaN(fee) ? 'Valor inválido' : undefined} />
          </>
        )}
      </div>
    </Modal>
  )
}

const address = (o: DeliveryOrder) => (o.address ? [o.address.street, o.address.number, o.address.complement, o.address.district].filter(Boolean).join(', ') : null)

/** Quadro de pedidos de entrega e retirada: recebido → em preparo → saiu (ou pronto para retirar) → entregue. */
export default function DeliveryPage() {
  const client = useQueryClient()
  const navigate = useNavigate()
  const branches = useBranches()
  const [branch, setBranch] = useState('')
  const [creating, setCreating] = useState(false)
  const branchId = branch || branches.data?.[0]?.id || ''
  const board = useQuery({ queryKey: ['food', 'delivery', branchId], queryFn: () => getDeliveryBoard(branchId), enabled: branchId !== '', refetchInterval: 10_000 })
  const floor = useQuery({ queryKey: ['food', 'floor', branchId], queryFn: () => getFloor(branchId), enabled: creating && branchId !== '' })
  const advance = useMutation({
    mutationFn: (v: { id: string; driver?: string }) => advanceDelivery(v.id, v.driver),
    onSuccess: () => void client.invalidateQueries({ queryKey: ['food', 'delivery'] }),
    onError: fail('Não foi possível atualizar o pedido'),
  })
  const next = (o: DeliveryOrder) => {
    if (o.delivery_status === 'preparing' && o.kind === 'delivery') {
      const driver = window.prompt('Entregador (opcional):', o.driver ?? '')
      if (driver === null) return
      advance.mutate({ id: o.id, driver: driver.trim() || undefined })
      return
    }
    advance.mutate({ id: o.id })
  }

  return (
    <>
      <PageHeader title="Delivery e retirada" description="Pedidos do dia por situação. Pagos ou não, seguem no quadro até a entrega."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Food' }, { label: 'Delivery' }]}
        actions={<Button variant="primary" disabled={!branchId} onClick={() => setCreating(true)}>Novo pedido</Button>} />
      <div className="mb-4 w-56"><SelectField label="Filial" value={branchId} onChange={(e) => setBranch(e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
      {board.isLoading ? <LoadingState /> : board.isError ? <ErrorState onRetry={() => void board.refetch()} /> : (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
          {COLUMNS.map((status) => {
            const orders = (board.data ?? []).filter((o) => o.delivery_status === status)
            return (
              <section key={status} aria-label={DELIVERY_STATUS[status]} className="flex flex-col gap-2 rounded-card bg-surface-2 p-3">
                <h2 className="text-sm font-semibold">{DELIVERY_STATUS[status]} <span className="text-muted">({orders.length})</span></h2>
                {orders.length === 0 && <p className="text-xs text-muted">Nenhum pedido.</p>}
                <ul className="flex flex-col gap-2">
                  {orders.map((o) => (
                    <li key={o.id} className="flex flex-col gap-1 rounded-card border border-line bg-surface p-3 text-sm">
                      <div className="flex items-center justify-between gap-2">
                        <strong>#{o.number} {o.customer_name}</strong>
                        <Badge tone={o.kind === 'delivery' ? 'accent' : 'neutral'}>{KIND_LABEL[o.kind ?? 'delivery']}</Badge>
                      </div>
                      {o.customer_phone && <span className="text-xs text-muted">{o.customer_phone}</span>}
                      {address(o) && <span className="text-xs">{address(o)}</span>}
                      {o.driver && <span className="text-xs text-muted">Entregador: {o.driver}</span>}
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{formatCents(o.items_cents + (o.delivery_fee_cents ?? 0))}</span>
                        {o.status === 'closed' ? <Badge tone="success">Pago</Badge> : <Badge tone="warning">A receber</Badge>}
                        {o.pending_kitchen > 0 && <Badge tone="neutral">{o.pending_kitchen} na produção</Badge>}
                      </div>
                      <div className="mt-1 flex gap-2">
                        <Button size="sm" onClick={() => navigate(`/food/tabs/${o.id}`)}>Abrir</Button>
                        {status !== 'delivered' && (
                          <Button size="sm" variant="primary" loading={advance.isPending && advance.variables?.id === o.id} onClick={() => next(o)}>
                            {o.kind === 'takeout' && status === 'preparing' ? 'Pronto para retirar' : NEXT_LABEL[status]}
                          </Button>
                        )}
                      </div>
                    </li>
                  ))}
                </ul>
              </section>
            )
          })}
        </div>
      )}
      {creating && floor.data && <NewOrderDialog branchId={branchId} defaultFee={floor.data.delivery_fee_cents ?? 0} onClose={() => setCreating(false)} />}
    </>
  )
}
