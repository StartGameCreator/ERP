import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { getProductPrice, listPriceTables, listSupport } from '../../features/masterdata/api'
import type { PaymentMethod, PaymentTerm, Product } from '../../features/masterdata/api'
import { formatQty, getSale, returnSale, saleAction, saveSale } from '../../features/trade/api'
import type { SalesAction, SalesOrder, SalesType } from '../../features/trade/api'
import { useBranches, usePeople } from '../../features/trade/hooks'
import { ProductPicker } from '../../features/trade/pickers'
import { ReturnModal } from '../../features/trade/ReturnModal'
import { listOperations } from '../../features/fiscal/api'
import { DocumentTaxes } from '../../features/fiscal/DocumentTaxes'
import { OrderDocuments } from '../../features/fiscal/OrderDocuments'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

interface Line {
  product_id: string
  description: string
  unit: string | null
  quantity: string
  price: string
  discount: string
}

const lineGross = (l: Line) => Math.round(Number(l.quantity.replace(',', '.') || 0) * (parseMoney(l.price) || 0))
const lineTotal = (l: Line) => Math.max(0, lineGross(l) - (parseMoney(l.discount) || 0))

const ACTIONS: Record<SalesAction, { label: string; confirm?: string; variant?: 'primary' | 'danger' }> = {
  confirm: { label: 'Confirmar pedido', confirm: 'Confirmar reserva o estoque dos itens na filial.', variant: 'primary' },
  invoice: { label: 'Faturar', confirm: 'Faturar dá baixa no estoque. Depois disso, só por devolução.', variant: 'primary' },
  cancel: { label: 'Cancelar', confirm: 'O documento será cancelado e a reserva de estoque, liberada.', variant: 'danger' },
  approve: { label: 'Aprovar orçamento', variant: 'primary' },
  convert: { label: 'Gerar pedido', confirm: 'Um pedido em rascunho será criado com os itens e preços deste orçamento.', variant: 'primary' },
}

function available(doc: SalesOrder | undefined, type: SalesType): SalesAction[] {
  if (!doc) return []
  if (type === 'quote') return { draft: ['approve', 'convert', 'cancel'], approved: ['convert', 'cancel'] }[doc.status] as SalesAction[] ?? []
  return ({ draft: ['confirm', 'cancel'], confirmed: ['invoice', 'cancel'] } as Record<string, SalesAction[]>)[doc.status] ?? []
}

/** Editor de orçamento/pedido: rascunho editável; depois, ações conforme a situação. */
export default function SalesEditorPage({ type }: { type: SalesType }) {
  const { id } = useParams()
  const query = useQuery({ queryKey: ['sales', 'doc', id], queryFn: () => getSale(id!), enabled: Boolean(id) })
  if (id && query.isPending) return <LoadingState label="Carregando…" />
  if (id && query.isError) return <ErrorState message={toApiError(query.error).message} onRetry={() => void query.refetch()} />
  return <SalesEditor key={query.data?.id ?? 'new'} type={type} doc={query.data} />
}

function SalesEditor({ type, doc }: { type: SalesType; doc?: SalesOrder }) {
  const navigate = useNavigate()
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'sales.manage')
  // Módulo fiscal: escolha da natureza da operação (venda ou bonificação) e tributos calculados no servidor.
  const fiscalOn = Boolean(user?.modules.includes('fiscal')) && can(user, 'fiscal.view')
  const operations = useQuery({ queryKey: ['fiscal', 'operations'], queryFn: listOperations, enabled: fiscalOn })
  const isQuote = type === 'quote'
  const base = isQuote ? '/sales/quotes' : '/sales/orders'
  const editable = canManage && (!doc || doc.status === 'draft')

  const branches = useBranches()
  const [customerQ, setCustomerQ] = useState('')
  const customers = usePeople('customer', customerQ)
  const tables = useQuery({ queryKey: ['price-tables'], queryFn: listPriceTables })
  const methods = useQuery({ queryKey: ['payment-methods'], queryFn: () => listSupport<PaymentMethod>('payment-methods') })
  const terms = useQuery({ queryKey: ['payment-terms'], queryFn: () => listSupport<PaymentTerm>('payment-terms') })

  const [head, setHead] = useState({
    branch_id: doc?.branch.id ?? '',
    customer_id: doc?.customer.id ?? '',
    price_table_id: doc?.price_table_id ?? '',
    payment_method_id: doc?.payment_method_id ?? '',
    payment_term_id: doc?.payment_term_id ?? '',
    valid_until: doc?.valid_until ?? '',
    discount: centsToField(doc?.discount_cents || null),
    notes: doc?.notes ?? '',
    fiscal_operation_id: doc?.fiscal?.operation_id ?? '',
  })
  const [lines, setLines] = useState<Line[]>(
    doc?.items.map((i) => ({ product_id: i.product_id, description: i.description, unit: null, quantity: formatQty(i.quantity).replace(/\./g, ''), price: centsToField(i.unit_price_cents), discount: centsToField(i.discount_cents || null) })) ?? [],
  )
  const [error, setError] = useState<string | null>(null)
  const [pending, setPending] = useState<SalesAction | null>(null)
  const [returning, setReturning] = useState(false)
  const set = (k: keyof typeof head, v: string) => setHead((h) => ({ ...h, [k]: v }))
  const branchId = head.branch_id || branches.data?.[0]?.id || ''
  const subtotal = lines.reduce((s, l) => s + lineTotal(l), 0)
  const total = Math.max(0, subtotal - (parseMoney(head.discount) || 0))

  const addProduct = async (p: Product) => {
    let price = p.price_cents
    try {
      price = (await getProductPrice(p.id, head.price_table_id || null)).price_cents
    } catch {
      /* sem acesso ao preço da tabela: fica o preço base */
    }
    setLines((ls) => [...ls, { product_id: p.id, description: p.name, unit: p.unit_code, quantity: '1', price: centsToField(price), discount: '' }])
  }
  const update = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)))

  const save = useMutation({
    mutationFn: () =>
      saveSale({
        ...(doc ? {} : { type }),
        branch_id: branchId, customer_id: head.customer_id,
        price_table_id: head.price_table_id || null, payment_method_id: head.payment_method_id || null, payment_term_id: head.payment_term_id || null,
        valid_until: head.valid_until || null, discount_cents: parseMoney(head.discount) || 0, notes: head.notes.trim() || null,
        ...(fiscalOn ? { fiscal_operation_id: head.fiscal_operation_id || null } : {}),
        items: lines.map((l) => ({ product_id: l.product_id, quantity: l.quantity.replace(',', '.'), unit_price_cents: parseMoney(l.price), discount_cents: parseMoney(l.discount) || 0 })),
      }, doc?.id),
    onSuccess: (saved) => {
      void client.invalidateQueries({ queryKey: ['sales'] })
      toast.success(doc ? 'Alterações salvas' : `${isQuote ? 'Orçamento' : 'Pedido'} ${saved.number} criado`)
      if (!doc) navigate(`${base}/${saved.id}`, { replace: true })
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      setError(Object.values(apiError.details)[0]?.[0] ?? apiError.message)
    },
  })
  const act = useMutation({
    mutationFn: (action: SalesAction) => saleAction(doc!.id, action),
    onSuccess: (result, action) => {
      void client.invalidateQueries({ queryKey: ['sales'] })
      void client.invalidateQueries({ queryKey: ['stock'] })
      setPending(null)
      if (action === 'convert') {
        toast.success(`Pedido ${result.number} criado a partir do orçamento`)
        navigate(`/sales/orders/${result.id}`)
      } else toast.success(ACTIONS[action].label, 'Concluído.')
    },
    onError: (e: unknown) => {
      setPending(null)
      toast.error('Não foi possível concluir', toApiError(e).message)
    },
  })

  const ready = branchId && head.customer_id && lines.length > 0 && lines.every((l) => Number(l.quantity.replace(',', '.')) > 0 && !Number.isNaN(parseMoney(l.price)))
  const title = doc ? `${isQuote ? 'Orçamento' : 'Pedido'} ${doc.number}` : isQuote ? 'Novo orçamento' : 'Novo pedido'
  const customerOptions = [
    ...(doc && !customers.data?.some((c) => c.id === doc.customer.id) ? [{ value: doc.customer.id, label: doc.customer.name ?? '' }] : []),
    ...(customers.data ?? []).map((c) => ({ value: c.id, label: c.trade_name || c.name })),
  ]

  return (
    <>
      <PageHeader
        title={title}
        description={doc ? undefined : isQuote ? 'Proposta ao cliente; não mexe no estoque.' : 'Salve como rascunho e confirme para reservar o estoque.'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: isQuote ? 'Orçamentos' : 'Pedidos', to: base }, { label: doc ? String(doc.number) : 'Novo' }]}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {doc && <StatusBadge status={doc.status} />}
            {doc?.quote_id && <Button size="sm" variant="ghost" onClick={() => navigate(`/sales/quotes/${doc.quote_id}`)}>Ver orçamento</Button>}
            {canManage && available(doc, type).map((a) => (
              <Button key={a} variant={ACTIONS[a].variant} onClick={() => (ACTIONS[a].confirm ? setPending(a) : act.mutate(a))} loading={act.isPending && act.variables === a}>
                {ACTIONS[a].label}
              </Button>
            ))}
            {canManage && doc?.status === 'invoiced' && <Button onClick={() => setReturning(true)}>Devolução</Button>}
          </div>
        }
      />
      {error && <p role="alert" className="mb-4 rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p>}
      <div className="flex max-w-6xl flex-col gap-6">
        <Section title="Dados">
          <fieldset disabled={!editable} className="grid gap-4 sm:grid-cols-3">
            <div className="sm:col-span-2">
              {editable && <TextField label="Buscar cliente" placeholder="Nome ou CPF/CNPJ" value={customerQ} onChange={(e) => setCustomerQ(e.target.value)} />}
              <SelectField label="Cliente" value={head.customer_id} onChange={(e) => set('customer_id', e.target.value)} options={[{ value: '', label: 'Selecione' }, ...customerOptions]} />
            </div>
            <SelectField label="Filial" value={branchId} onChange={(e) => set('branch_id', e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
            <SelectField label="Tabela de preço" value={head.price_table_id} onChange={(e) => set('price_table_id', e.target.value)} options={[{ value: '', label: 'Padrão' }, ...(tables.data ?? []).filter((t) => t.active).map((t) => ({ value: t.id, label: t.name }))]} />
            <SelectField label="Forma de pagamento" value={head.payment_method_id} onChange={(e) => set('payment_method_id', e.target.value)} options={[{ value: '', label: '—' }, ...(methods.data ?? []).filter((m) => m.active).map((m) => ({ value: m.id, label: m.name }))]} />
            <SelectField label="Condição de pagamento" value={head.payment_term_id} onChange={(e) => set('payment_term_id', e.target.value)} options={[{ value: '', label: '—' }, ...(terms.data ?? []).filter((t) => t.active).map((t) => ({ value: t.id, label: t.name }))]} />
            {fiscalOn && (
              <SelectField label="Natureza da operação" value={head.fiscal_operation_id} onChange={(e) => set('fiscal_operation_id', e.target.value)}
                options={[{ value: '', label: 'Venda (padrão)' }, ...(operations.data?.operations ?? []).filter((o) => o.active && ['sale', 'bonus'].includes(o.kind)).map((o) => ({ value: o.id, label: o.name }))]} />
            )}
            {isQuote && <TextField label="Válido até" type="date" value={head.valid_until} onChange={(e) => set('valid_until', e.target.value)} />}
            <div className="sm:col-span-3"><TextField label="Observações" value={head.notes} maxLength={1000} onChange={(e) => set('notes', e.target.value)} /></div>
          </fieldset>
        </Section>

        <Section title="Itens">
          {editable && <div className="mb-4 max-w-xl"><ProductPicker onPick={(p) => void addProduct(p)} /></div>}
          <div className="overflow-x-auto">
            <table className="w-full min-w-[44rem] text-left text-sm">
              <caption className="sr-only">Itens do documento</caption>
              <thead className="border-b border-line text-xs uppercase text-muted">
                <tr>
                  <th scope="col" className="py-2 pr-3">Item</th>
                  <th scope="col" className="w-28 py-2 pr-3">Qtd.</th>
                  <th scope="col" className="w-32 py-2 pr-3">Preço (R$)</th>
                  <th scope="col" className="w-28 py-2 pr-3">Desconto (R$)</th>
                  <th scope="col" className="w-28 py-2 pr-3 text-right">Total</th>
                  {editable && <th scope="col" className="w-10 py-2"><span className="sr-only">Remover</span></th>}
                </tr>
              </thead>
              <tbody>
                {lines.length === 0 && <tr><td colSpan={6} className="py-6 text-center text-muted">Nenhum item. Use a busca acima.</td></tr>}
                {lines.map((l, i) => (
                  <tr key={`${l.product_id}-${i}`} className="border-b border-line last:border-0">
                    <td className="py-2 pr-3">{l.description}{l.unit && <span className="ml-1 text-xs text-muted">({l.unit})</span>}</td>
                    <td className="py-2 pr-3"><input aria-label={`Quantidade de ${l.description}`} disabled={!editable} inputMode="decimal" className="h-8 w-full rounded-ctl border border-line bg-surface px-2" value={l.quantity} onChange={(e) => update(i, { quantity: e.target.value })} /></td>
                    <td className="py-2 pr-3"><input aria-label={`Preço de ${l.description}`} disabled={!editable} inputMode="decimal" className="h-8 w-full rounded-ctl border border-line bg-surface px-2" value={l.price} onChange={(e) => update(i, { price: e.target.value })} /></td>
                    <td className="py-2 pr-3"><input aria-label={`Desconto de ${l.description}`} disabled={!editable} inputMode="decimal" className="h-8 w-full rounded-ctl border border-line bg-surface px-2" value={l.discount} onChange={(e) => update(i, { discount: e.target.value })} /></td>
                    <td className="py-2 pr-3 text-right font-medium">{formatCents(lineTotal(l))}</td>
                    {editable && <td className="py-2"><Button size="sm" variant="ghost" aria-label={`Remover ${l.description}`} onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}><Trash2 className="size-4" aria-hidden="true" /></Button></td>}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="mt-4 flex flex-col items-end gap-2 text-sm">
            <div className="flex items-center gap-3"><span className="text-muted">Subtotal</span><span className="w-28 text-right">{formatCents(subtotal)}</span></div>
            <div className="flex items-center gap-3">
              <label htmlFor="order-discount" className="text-muted">Desconto no total (R$)</label>
              <input id="order-discount" disabled={!editable} inputMode="decimal" className="h-8 w-28 rounded-ctl border border-line bg-surface px-2 text-right" value={head.discount} onChange={(e) => set('discount', e.target.value)} />
            </div>
            <div className="flex items-center gap-3 text-base font-semibold"><span>Total</span><span className="w-28 text-right" data-testid="order-total">{formatCents(total)}</span></div>
            {(doc?.fiscal?.taxes_added_cents ?? 0) > 0 && (
              <div className="flex items-center gap-3 text-base font-semibold">
                <span>Total com ST/IPI (último cálculo)</span><span className="w-28 text-right" data-testid="order-total-taxes">{formatCents(doc!.total_cents)}</span>
              </div>
            )}
          </div>
          {editable && (
            <div className="mt-4 flex justify-end">
              <Button variant="primary" disabled={!ready} loading={save.isPending} onClick={() => { setError(null); save.mutate() }}>
                {doc ? 'Salvar alterações' : 'Salvar rascunho'}
              </Button>
            </div>
          )}
        </Section>

        {fiscalOn && doc?.status === 'invoiced' && doc.fiscal?.frozen_at && <OrderDocuments orderId={doc.id} canIssue={can(user, 'fiscal.issue')} hasGoods={doc.items.some((i) => !i.is_service)} hasServices={doc.items.some((i) => i.is_service)} />}
        {doc?.fiscal && <DocumentTaxes fiscal={doc.fiscal} items={doc.items} subtotal={doc.subtotal_cents} discount={doc.discount_cents} total={doc.total_cents} />}

        {doc && doc.returns.length > 0 && (
          <Section title="Devoluções">
            <ul className="flex flex-col gap-1 text-sm">
              {doc.returns.map((r) => <li key={r.id}>Devolução {r.number} · {formatCents(r.total_cents)} · {r.reason}</li>)}
            </ul>
          </Section>
        )}
      </div>

      <ConfirmationDialog
        open={pending !== null}
        title={pending ? ACTIONS[pending].label : ''}
        description={pending ? (ACTIONS[pending].confirm ?? '') : ''}
        confirmLabel={pending ? ACTIONS[pending].label : ''}
        cancelLabel="Voltar"
        danger={pending === 'cancel'}
        loading={act.isPending}
        onConfirm={() => pending && act.mutate(pending)}
        onCancel={() => setPending(null)}
      />
      {doc && (
        <ReturnModal
          open={returning}
          title={`Devolução do pedido ${doc.number}`}
          lines={doc.items}
          submit={(input) => returnSale(doc.id, input)}
          invalidate={['sales']}
          onClose={() => setReturning(false)}
        />
      )}
    </>
  )
}
