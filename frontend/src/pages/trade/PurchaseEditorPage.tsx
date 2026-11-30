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
import { listSupport } from '../../features/masterdata/api'
import type { PaymentTerm, Product } from '../../features/masterdata/api'
import { formatQty, getPurchase, purchaseAction, returnPurchase, savePurchase } from '../../features/trade/api'
import type { PurchaseAction, PurchaseOrder } from '../../features/trade/api'
import { useBranches, usePeople } from '../../features/trade/hooks'
import { ProductPicker } from '../../features/trade/pickers'
import { ReturnModal } from '../../features/trade/ReturnModal'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

interface Line { product_id: string; description: string; unit: string | null; quantity: string; cost: string }
const lineTotal = (l: Line) => Math.round(Number(l.quantity.replace(',', '.') || 0) * (parseMoney(l.cost) || 0))

const ACTIONS: Record<PurchaseAction, { label: string; confirm: string; variant: 'primary' | 'danger' | 'secondary' }> = {
  send: { label: 'Marcar como enviado', confirm: 'O pedido foi enviado ao fornecedor e não está mais em rascunho.', variant: 'secondary' },
  receive: { label: 'Receber mercadoria', confirm: 'Todos os itens entram no estoque da filial e o custo médio dos produtos é atualizado.', variant: 'primary' },
  cancel: { label: 'Cancelar', confirm: 'O pedido de compra será cancelado.', variant: 'danger' },
}

export default function PurchaseEditorPage() {
  const { id } = useParams()
  const query = useQuery({ queryKey: ['purchases', 'doc', id], queryFn: () => getPurchase(id!), enabled: Boolean(id) })
  if (id && query.isPending) return <LoadingState label="Carregando…" />
  if (id && query.isError) return <ErrorState message={toApiError(query.error).message} onRetry={() => void query.refetch()} />
  return <PurchaseEditor key={query.data?.id ?? 'new'} doc={query.data} />
}

function PurchaseEditor({ doc }: { doc?: PurchaseOrder }) {
  const navigate = useNavigate()
  const client = useQueryClient()
  const canManage = can(useAuthStore((s) => s.user), 'purchases.manage')
  const editable = canManage && (!doc || doc.status === 'draft' || doc.status === 'sent')
  const branches = useBranches()
  const [supplierQ, setSupplierQ] = useState('')
  const suppliers = usePeople('supplier', supplierQ)
  const terms = useQuery({ queryKey: ['payment-terms'], queryFn: () => listSupport<PaymentTerm>('payment-terms') })
  const [head, setHead] = useState({ branch_id: doc?.branch.id ?? '', supplier_id: doc?.supplier.id ?? '', payment_term_id: doc?.payment_term_id ?? '', expected_date: doc?.expected_date ?? '', notes: doc?.notes ?? '' })
  const [lines, setLines] = useState<Line[]>(doc?.items.map((i) => ({ product_id: i.product_id, description: i.description, unit: null, quantity: formatQty(i.quantity).replace(/\./g, ''), cost: centsToField(i.unit_cost_cents) })) ?? [])
  const [error, setError] = useState<string | null>(null)
  const [pending, setPending] = useState<PurchaseAction | null>(null)
  const [returning, setReturning] = useState(false)
  const set = (k: keyof typeof head, v: string) => setHead((h) => ({ ...h, [k]: v }))
  const branchId = head.branch_id || branches.data?.[0]?.id || ''
  const total = lines.reduce((s, l) => s + lineTotal(l), 0)
  const update = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)))

  const save = useMutation({
    mutationFn: () => savePurchase({
      branch_id: branchId, supplier_id: head.supplier_id, payment_term_id: head.payment_term_id || null, expected_date: head.expected_date || null, notes: head.notes.trim() || null,
      items: lines.map((l) => ({ product_id: l.product_id, quantity: l.quantity.replace(',', '.'), unit_cost_cents: parseMoney(l.cost) ?? 0 })),
    }, doc?.id),
    onSuccess: (saved) => {
      void client.invalidateQueries({ queryKey: ['purchases'] })
      toast.success(doc ? 'Alterações salvas' : `Compra ${saved.number} criada`)
      if (!doc) navigate(`/purchases/${saved.id}`, { replace: true })
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      setError(Object.values(apiError.details)[0]?.[0] ?? apiError.message)
    },
  })
  const act = useMutation({
    mutationFn: (action: PurchaseAction) => purchaseAction(doc!.id, action),
    onSuccess: (_r, action) => {
      void client.invalidateQueries({ queryKey: ['purchases'] })
      void client.invalidateQueries({ queryKey: ['stock'] })
      setPending(null)
      toast.success(ACTIONS[action].label, 'Concluído.')
    },
    onError: (e: unknown) => {
      setPending(null)
      toast.error('Não foi possível concluir', toApiError(e).message)
    },
  })

  const actions: PurchaseAction[] = !doc ? [] : ({ draft: ['send', 'receive', 'cancel'], sent: ['receive', 'cancel'] } as Record<string, PurchaseAction[]>)[doc.status] ?? []
  const ready = branchId && head.supplier_id && lines.length > 0 && lines.every((l) => Number(l.quantity.replace(',', '.')) > 0 && parseMoney(l.cost) !== null && !Number.isNaN(parseMoney(l.cost)))
  const supplierOptions = [
    ...(doc && !suppliers.data?.some((c) => c.id === doc.supplier.id) ? [{ value: doc.supplier.id, label: doc.supplier.name ?? '' }] : []),
    ...(suppliers.data ?? []).map((c) => ({ value: c.id, label: c.trade_name || c.name })),
  ]

  return (
    <>
      <PageHeader
        title={doc ? `Compra ${doc.number}` : 'Nova compra'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Compras', to: '/purchases' }, { label: doc ? String(doc.number) : 'Nova' }]}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {doc && <StatusBadge status={doc.status} />}
            {canManage && actions.map((a) => <Button key={a} variant={ACTIONS[a].variant} onClick={() => setPending(a)}>{ACTIONS[a].label}</Button>)}
            {canManage && doc?.status === 'received' && <Button onClick={() => setReturning(true)}>Devolução</Button>}
          </div>
        }
      />
      {error && <p role="alert" className="mb-4 rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p>}
      <div className="flex max-w-6xl flex-col gap-6">
        <Section title="Dados">
          <fieldset disabled={!editable} className="grid gap-4 sm:grid-cols-3">
            <div className="sm:col-span-2">
              {editable && <TextField label="Buscar fornecedor" placeholder="Nome ou CNPJ" value={supplierQ} onChange={(e) => setSupplierQ(e.target.value)} />}
              <SelectField label="Fornecedor" value={head.supplier_id} onChange={(e) => set('supplier_id', e.target.value)} options={[{ value: '', label: 'Selecione' }, ...supplierOptions]} />
            </div>
            <SelectField label="Filial de entrega" value={branchId} onChange={(e) => set('branch_id', e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
            <SelectField label="Condição de pagamento" value={head.payment_term_id} onChange={(e) => set('payment_term_id', e.target.value)} options={[{ value: '', label: '—' }, ...(terms.data ?? []).filter((t) => t.active).map((t) => ({ value: t.id, label: t.name }))]} />
            <TextField label="Previsão de entrega" type="date" value={head.expected_date} onChange={(e) => set('expected_date', e.target.value)} />
            <div className="sm:col-span-3"><TextField label="Observações" value={head.notes} maxLength={1000} onChange={(e) => set('notes', e.target.value)} /></div>
          </fieldset>
        </Section>
        <Section title="Itens">
          {editable && <div className="mb-4 max-w-xl"><ProductPicker onPick={(p: Product) => setLines((ls) => [...ls, { product_id: p.id, description: p.name, unit: p.unit_code, quantity: '1', cost: centsToField(p.cost_cents) }])} /></div>}
          <div className="overflow-x-auto">
            <table className="w-full min-w-[36rem] text-left text-sm">
              <caption className="sr-only">Itens da compra</caption>
              <thead className="border-b border-line text-xs uppercase text-muted">
                <tr>
                  <th scope="col" className="py-2 pr-3">Item</th>
                  <th scope="col" className="w-28 py-2 pr-3">Qtd.</th>
                  <th scope="col" className="w-32 py-2 pr-3">Custo unit. (R$)</th>
                  <th scope="col" className="w-28 py-2 pr-3 text-right">Total</th>
                  {editable && <th scope="col" className="w-10 py-2"><span className="sr-only">Remover</span></th>}
                </tr>
              </thead>
              <tbody>
                {lines.length === 0 && <tr><td colSpan={5} className="py-6 text-center text-muted">Nenhum item. Use a busca acima.</td></tr>}
                {lines.map((l, i) => (
                  <tr key={`${l.product_id}-${i}`} className="border-b border-line last:border-0">
                    <td className="py-2 pr-3">{l.description}{l.unit && <span className="ml-1 text-xs text-muted">({l.unit})</span>}</td>
                    <td className="py-2 pr-3"><input aria-label={`Quantidade de ${l.description}`} disabled={!editable} inputMode="decimal" className="h-8 w-full rounded-ctl border border-line bg-surface px-2" value={l.quantity} onChange={(e) => update(i, { quantity: e.target.value })} /></td>
                    <td className="py-2 pr-3"><input aria-label={`Custo de ${l.description}`} disabled={!editable} inputMode="decimal" className="h-8 w-full rounded-ctl border border-line bg-surface px-2" value={l.cost} onChange={(e) => update(i, { cost: e.target.value })} /></td>
                    <td className="py-2 pr-3 text-right font-medium">{formatCents(lineTotal(l))}</td>
                    {editable && <td className="py-2"><Button size="sm" variant="ghost" aria-label={`Remover ${l.description}`} onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}><Trash2 className="size-4" aria-hidden="true" /></Button></td>}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <p className="mt-4 text-right text-base font-semibold">Total: <span data-testid="purchase-total">{formatCents(total)}</span></p>
          {editable && (
            <div className="mt-4 flex justify-end">
              <Button variant="primary" disabled={!ready} loading={save.isPending} onClick={() => { setError(null); save.mutate() }}>{doc ? 'Salvar alterações' : 'Salvar rascunho'}</Button>
            </div>
          )}
        </Section>
        {doc && doc.returns.length > 0 && (
          <Section title="Devoluções ao fornecedor">
            <ul className="flex flex-col gap-1 text-sm">{doc.returns.map((r) => <li key={r.id}>Devolução {r.number} · {formatCents(r.total_cents)} · {r.reason}</li>)}</ul>
          </Section>
        )}
      </div>
      <ConfirmationDialog
        open={pending !== null}
        title={pending ? ACTIONS[pending].label : ''}
        description={pending ? ACTIONS[pending].confirm : ''}
        confirmLabel={pending ? ACTIONS[pending].label : ''}
        cancelLabel="Voltar"
        danger={pending === 'cancel'}
        loading={act.isPending}
        onConfirm={() => pending && act.mutate(pending)}
        onCancel={() => setPending(null)}
      />
      {doc && (
        <ReturnModal open={returning} title={`Devolução da compra ${doc.number}`} lines={doc.items} submit={(input) => returnPurchase(doc.id, input)} invalidate={['purchases']} onClose={() => setReturning(false)} />
      )}
    </>
  )
}
