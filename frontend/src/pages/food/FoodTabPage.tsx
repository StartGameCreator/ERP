import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { addItems, cancelItem, cancelTab, closeTab, DELIVERY_STATUS, getBill, getFloor, getTab, ITEM_STATUS, ITEM_TONE, KIND_LABEL, productOptions, searchMenu, sendTab, transferTab } from '../../features/food/api'
import type { MenuProduct, Tab } from '../../features/food/api'
import { PaymentDialog } from '../../features/pos/PaymentDialog'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { useDebounced } from '../../lib/useDebounced'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)

/** Escolha de opções/adicionais do produto (mínimo e máximo por grupo), quantidade e observação. */
function OptionsDialog({ product, onAdd, onClose }: { product: MenuProduct; onAdd: (modifierIds: string[], quantity: number, notes: string) => void; onClose: () => void }) {
  const groups = useQuery({ queryKey: ['food', 'options', product.id], queryFn: () => productOptions(product.id) })
  const [picked, setPicked] = useState<Record<string, string[]>>({})
  const [quantity, setQuantity] = useState('1')
  const [notes, setNotes] = useState('')
  const list = groups.data ?? []
  const ok = list.every((g) => (picked[g.id]?.length ?? 0) >= g.min_choices && (picked[g.id]?.length ?? 0) <= g.max_choices) && Number(quantity) > 0
  const extra = list.flatMap((g) => g.options.filter((o) => picked[g.id]?.includes(o.id))).reduce((sum, o) => sum + o.price_cents, 0)
  const toggle = (groupId: string, optionId: string, single: boolean) => setPicked((s) => {
    const current = s[groupId] ?? []
    if (single) return { ...s, [groupId]: [optionId] }
    return { ...s, [groupId]: current.includes(optionId) ? current.filter((x) => x !== optionId) : [...current, optionId] }
  })
  return (
    <Modal open onClose={onClose} title={product.name} footer={(
      <>
        <Button onClick={onClose}>Voltar</Button>
        <Button variant="primary" disabled={!ok} onClick={() => onAdd(Object.values(picked).flat(), Number(quantity), notes)}>Adicionar · {formatCents((product.price_cents + extra) * (Number(quantity) || 0))}</Button>
      </>
    )}>
      <div className="flex flex-col gap-4">
        {list.map((g) => (
          <fieldset key={g.id} className="flex flex-col gap-1">
            <legend className="mb-1 text-sm font-medium">{g.name} <span className="text-xs text-muted">({g.min_choices === g.max_choices ? `escolha ${g.min_choices}` : `${g.min_choices} a ${g.max_choices}`})</span></legend>
            {g.options.map((o) => (
              <label key={o.id} className="flex items-center gap-2 text-sm">
                <input type={g.max_choices === 1 ? 'radio' : 'checkbox'} name={g.id} checked={picked[g.id]?.includes(o.id) ?? false} onChange={() => toggle(g.id, o.id, g.max_choices === 1)} />
                {o.name}{o.price_cents > 0 && <span className="text-muted">+ {formatCents(o.price_cents)}</span>}
              </label>
            ))}
          </fieldset>
        ))}
        <div className="grid grid-cols-2 gap-3">
          <TextField label="Quantidade" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value.replace(',', '.'))} />
          <TextField label="Observação" placeholder="Ex.: sem cebola" value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>
      </div>
    </Modal>
  )
}

/** Comanda (salão, balcão, entrega ou retirada): lançar itens, mandar para a produção, conta com taxas e divisão, transferir e fechar. */
export default function FoodTabPage() {
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const client = useQueryClient()
  const tab = useQuery({ queryKey: ['food', 'tab', id], queryFn: () => getTab(id), refetchInterval: 10_000 })
  const floor = useQuery({ queryKey: ['food', 'floor', tab.data?.branch_id], queryFn: () => getFloor(tab.data!.branch_id), enabled: Boolean(tab.data?.branch_id) })
  const [q, setQ] = useState('')
  const term = useDebounced(q, 250)
  const menu = useQuery({ queryKey: ['food', 'menu', term], queryFn: () => searchMenu(term) })
  const [options, setOptions] = useState<MenuProduct | null>(null)
  const [withFee, setWithFee] = useState(true)
  const [people, setPeople] = useState<number | null>(null)
  const [paying, setPaying] = useState(false)
  const [canceling, setCanceling] = useState(false)
  const [reason, setReason] = useState('')
  const t = tab.data
  const remote = t?.kind === 'delivery' || t?.kind === 'takeout'
  const back = remote ? '/food/delivery' : '/food'
  const set = (next: Tab) => client.setQueryData(['food', 'tab', id], next)
  const add = useMutation({ mutationFn: (input: { product_id: string; quantity: number; modifier_ids?: string[]; notes?: string }) => addItems(id, [input]), onSuccess: (t) => { set(t); setOptions(null) }, onError: fail('Não foi possível lançar') })
  const send = useMutation({ mutationFn: () => sendTab(id), onSuccess: (t) => { set(t); toast.success(t.sent ? `${t.sent} item(ns) enviados para a produção` : 'Nada novo para enviar') }, onError: fail('Não foi possível enviar') })
  const transfer = useMutation({ mutationFn: (tableId: string) => transferTab(id, tableId || null), onSuccess: (t) => { set(t); toast.success('Comanda transferida') }, onError: fail('Não foi possível transferir') })
  const cancelOne = useMutation({ mutationFn: (v: { itemId: string; reason?: string }) => cancelItem(v.itemId, v.reason), onSuccess: set, onError: fail('Não foi possível cancelar o item') })
  const cancel = useMutation({ mutationFn: () => cancelTab(id, reason), onSuccess: () => { toast.success('Comanda cancelada'); navigate(back) }, onError: fail('Não foi possível cancelar a comanda') })
  const bill = useQuery({ queryKey: ['food', 'bill', id, withFee, people, t?.bill.items_cents], queryFn: () => getBill(id, withFee, people ?? t!.people), enabled: Boolean(t) })
  const close = useMutation({
    mutationFn: (p: Parameters<typeof closeTab>[1]) => closeTab(id, p),
    onSuccess: (r) => { toast.success(`Conta fechada — venda ${r.order_number}`, r.change_cents > 0 ? `Troco ${formatCents(r.change_cents)}` : undefined); navigate(back) },
    onError: fail('Não foi possível fechar a conta'),
  })
  if (tab.isLoading) return <LoadingState />
  if (tab.isError || !t) return <ErrorState onRetry={() => void tab.refetch()} />
  const pending = t.items.filter((i) => i.status === 'pending').length
  const total = bill.data?.total_cents ?? t.bill.total_cents
  const checkout = floor.data?.checkout
  const session = checkout?.cash_sessions.find((s) => !s.account?.branch_id || s.account.branch_id === t.branch_id) ?? checkout?.cash_sessions[0]
  const title = remote ? `${KIND_LABEL[t.kind!]} #${t.number} — ${t.customer_name ?? ''}`
    : t.table ? `Mesa ${t.table.number}${t.label ? ` — ${t.label}` : ''}` : `Comanda #${t.number}${t.label ? ` — ${t.label}` : ''}`
  const address = t.address ? [t.address.street, t.address.number, t.address.complement, t.address.district, t.address.city].filter(Boolean).join(', ') : null
  const hasServiceFee = Number(t.service_fee_pct) > 0
  const deliveryFee = bill.data?.delivery_fee_cents ?? t.bill.delivery_fee_cents ?? 0

  return (
    <>
      <PageHeader title={title} description={remote ? `Pedido #${t.number}${t.delivery_status ? ` · ${DELIVERY_STATUS[t.delivery_status]}` : ''}` : `Comanda #${t.number} · ${t.people} pessoa(s)`}
        breadcrumbs={[remote ? { label: 'Delivery', to: '/food/delivery' } : { label: 'Salão', to: '/food' }, { label: title }]}
        actions={t.status === 'open' && (
          <span className="flex flex-wrap gap-2">
            <Button variant="primary" disabled={pending === 0} loading={send.isPending} onClick={() => send.mutate()}>Enviar para produção{pending > 0 ? ` (${pending})` : ''}</Button>
            <Button variant="ghost" onClick={() => setCanceling(true)}>Cancelar comanda</Button>
          </span>
        )} />
      {t.status !== 'open' && <p role="status" className="mb-4 rounded-ctl bg-surface-2 p-3 text-sm">Comanda {t.status === 'closed' ? 'fechada' : `cancelada (${t.cancel_reason})`}.</p>}
      <div className="grid gap-6 lg:grid-cols-[1fr_22rem]">
        <div className="flex flex-col gap-6">
          {remote && (
            <Section title="Cliente">
              <dl className="grid gap-1 text-sm sm:grid-cols-2">
                <div><dt className="text-xs text-muted">Nome</dt><dd>{t.customer_name}</dd></div>
                {t.customer_phone && <div><dt className="text-xs text-muted">Telefone</dt><dd>{t.customer_phone}</dd></div>}
                {address && <div className="sm:col-span-2"><dt className="text-xs text-muted">Endereço</dt><dd>{address}{t.address?.reference ? ` (${t.address.reference})` : ''}</dd></div>}
                {t.driver && <div><dt className="text-xs text-muted">Entregador</dt><dd>{t.driver}</dd></div>}
              </dl>
            </Section>
          )}
          {t.status === 'open' && (
            <Section title="Lançar">
              <TextField label="Buscar no cardápio" placeholder="Nome ou código" value={q} onChange={(e) => setQ(e.target.value)} />
              <ul aria-label="Cardápio" className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3">
                {(menu.data ?? []).map((p) => (
                  <li key={p.id}>
                    <button type="button" className="flex h-16 w-full flex-col items-start justify-center rounded-ctl border border-line px-3 text-left text-sm hover:bg-surface-2"
                      onClick={() => (p.has_options ? setOptions(p) : add.mutate({ product_id: p.id, quantity: 1 }))}>
                      <span className="font-medium">{p.name}</span><span className="text-xs text-muted">{formatCents(p.price_cents)}{p.has_options ? ' · com opções' : ''}</span>
                    </button>
                  </li>
                ))}
              </ul>
            </Section>
          )}
          <Section title="Itens">
            {t.items.length === 0 ? <p className="text-sm text-muted">Nenhum item lançado.</p> : (
              <ul aria-label="Itens da comanda" className="flex flex-col divide-y divide-line">
                {t.items.map((i) => (
                  <li key={i.id} className={`flex flex-wrap items-center gap-2 py-2 text-sm ${i.status === 'canceled' ? 'opacity-60 line-through' : ''}`}>
                    <span className="font-medium">{Number(i.quantity).toLocaleString('pt-BR')}× {i.description}</span>
                    {i.modifiers && <span className="text-xs text-muted">{i.modifiers.map((m) => m.name).join(', ')}</span>}
                    {i.notes && <span className="text-xs italic text-muted">“{i.notes}”</span>}
                    <Badge tone={ITEM_TONE[i.status]}>{ITEM_STATUS[i.status]}</Badge>
                    <span className="ml-auto">{formatCents(i.total_cents)}</span>
                    {t.status === 'open' && i.status !== 'canceled' && (
                      <Button size="sm" variant="ghost" aria-label={`Cancelar ${i.description}`}
                        onClick={() => { const r = i.status === 'pending' ? undefined : window.prompt('Motivo do cancelamento (o item já foi para a produção):') ?? ''; if (r === '') return; cancelOne.mutate({ itemId: i.id, reason: r }) }}>Cancelar</Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Section>
        </div>
        <Section title="Conta">
          <div className="flex flex-col gap-3 text-sm">
            <p>Itens: <strong>{formatCents(bill.data?.items_cents ?? t.bill.items_cents)}</strong></p>
            {hasServiceFee && <CheckboxField label={`Taxa de serviço (${Number(t.service_fee_pct).toLocaleString('pt-BR')}%) ${formatCents(bill.data?.service_fee_cents ?? 0)}`} checked={withFee} onChange={(e) => setWithFee(e.target.checked)} />}
            {deliveryFee > 0 && <p>Taxa de entrega: <strong>{formatCents(deliveryFee)}</strong></p>}
            <p className="text-lg">Total: <strong data-testid="tab-total">{formatCents(total)}</strong></p>
            <TextField label="Dividir por" inputMode="numeric" value={String(people ?? t.people)} onChange={(e) => setPeople(Math.max(1, Number(e.target.value) || 1))} />
            <p>Por pessoa: <strong>{formatCents(bill.data?.per_person_cents ?? 0)}</strong></p>
            {(bill.data?.pending_kitchen ?? 0) > 0 && <p className="text-xs text-warning">{bill.data!.pending_kitchen} item(ns) ainda na produção.</p>}
            {t.status === 'open' && floor.data && (
              <>
                {!remote && <SelectField label="Transferir para a mesa" value={t.table_id ?? ''} onChange={(e) => transfer.mutate(e.target.value)}
                  options={[{ value: '', label: 'Sem mesa (avulsa)' }, ...floor.data.tables.map((m) => ({ value: m.id, label: `Mesa ${m.number}` }))]} />}
                <Button variant="primary" className="h-12" disabled={total <= 0 || (checkout?.requires_cash_session && !session)} onClick={() => setPaying(true)}>Fechar conta</Button>
                {checkout?.requires_cash_session && !session && <p className="text-xs text-danger">Abra o caixa para fechar contas.</p>}
              </>
            )}
          </div>
        </Section>
      </div>
      {options && <OptionsDialog product={options} onClose={() => setOptions(null)} onAdd={(ids, quantity, notes) => add.mutate({ product_id: options.id, quantity, modifier_ids: ids, notes: notes || undefined })} />}
      {paying && checkout && (
        <PaymentDialog total={total} methods={checkout.payment_methods} fiscal={checkout.fiscal} loading={close.isPending} branchId={t.branch_id} online={checkout.online_payments}
          onClose={() => setPaying(false)} onConfirm={(p) => close.mutate({ ...p, cash_session_id: session?.id ?? null, with_service_fee: withFee })} />
      )}
      {canceling && (
        <Modal open onClose={() => setCanceling(false)} title="Cancelar comanda" footer={(
          <><Button onClick={() => setCanceling(false)}>Voltar</Button><Button variant="danger" disabled={reason.trim().length < 3} loading={cancel.isPending} onClick={() => cancel.mutate()}>Cancelar comanda</Button></>
        )}>
          <TextField label="Motivo" value={reason} onChange={(e) => setReason(e.target.value)} />
        </Modal>
      )}
    </>
  )
}
