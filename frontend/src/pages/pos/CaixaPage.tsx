import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, CloudOff, RefreshCw, Trash2, Wifi } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { InstallButton } from '../../components/pwa/InstallButton'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { LoadingState } from '../../components/ui/States'
import { posSell } from '../../features/pos/api'
import type { OfflineSale, PosLine, PosReceipt, PosSaleInput } from '../../features/pos/api'
import { addLine, cartTotal, lineTotal, splitMultiplier } from '../../features/pos/cart'
import type { CartLine } from '../../features/pos/cart'
import { discardRejected, enqueue, pendingSales, rejectedSales, retryRejected, syncNow } from '../../features/pos/offlineQueue'
import { buildSale, loadOfflineData, searchCatalog } from '../../features/pos/offlineCatalog'
import { PaymentDialog } from '../../features/pos/PaymentDialog'
import { thermalReceiptHtml } from '../../features/pos/thermalReceipt'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { printHtml } from '../../lib/print'
import { useAppManifest } from '../../lib/pwa'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const remember = (key: string, value: string) => { try { localStorage.setItem(key, value) } catch { /* modo privado */ } }
const recall = (key: string) => { try { return localStorage.getItem(key) ?? '' } catch { return '' } }
function useOnline(): boolean {
  const [online, setOnline] = useState(() => (typeof navigator === 'undefined' ? true : navigator.onLine))
  useEffect(() => {
    const on = () => setOnline(true)
    const off = () => setOnline(false)
    window.addEventListener('online', on)
    window.addEventListener('offline', off)
    return () => { window.removeEventListener('online', on); window.removeEventListener('offline', off) }
  }, [])
  return online
}

/** Comprovante local de uma venda guardada off-line (para o cupom; o número oficial vem na sincronização). */
function localReceipt(sale: OfflineSale, cart: CartLine[], change: number): PosReceipt {
  const total = cartTotal(cart)
  return {
    id: sale.client_ref, number: 0, invoiced_at: sale.sold_at, customer: { name: sale.customer_name ?? null, document: sale.customer_document ?? null },
    items: cart.map((l) => ({ description: l.name, quantity: l.quantity, unit_price_cents: l.unit_price_cents, total_cents: lineTotal(l) })),
    subtotal_cents: total, discount_cents: 0, taxes_added_cents: 0, total_cents: total,
    payments: sale.payments.map((p) => ({ method: null, type: 'off-line', amount_cents: p.amount_cents, change_cents: 0 })), change_cents: change, document: null, document_error: null,
  }
}

/** SEUPDV: frente de caixa que vende sem internet (catálogo guardado, fila de vendas) e sincroniza sozinha. */
export default function CaixaPage() {
  useAppManifest('seupdv')
  const user = useAuthStore((s) => s.user)
  const online = useOnline()
  const client = useQueryClient()
  const data = useQuery({ queryKey: ['caixa', 'data'], queryFn: loadOfflineData, staleTime: 5 * 60_000, retry: false })
  const queue = useQuery({ queryKey: ['caixa', 'queue'], queryFn: async () => ({ pending: await pendingSales(), rejected: await rejectedSales() }) })
  const boot = data.data?.boot ?? null
  const catalog = data.data?.catalog ?? []
  const catalogAt = data.data?.catalogAt ?? null
  const pending = queue.data?.pending ?? []
  const rejected = queue.data?.rejected ?? []
  const [branchId, setBranchId] = useState(recall('pdv.branch'))
  const [sessionId, setSessionId] = useState(recall('pdv.session'))
  const [cart, setCart] = useState<CartLine[]>([])
  const [term, setTerm] = useState('')
  const [results, setResults] = useState<PosLine[] | null>(null)
  const [paying, setPaying] = useState(false)
  const [last, setLast] = useState<{ receipt: PosReceipt; offline: boolean } | null>(null)
  const search = useRef<HTMLInputElement>(null)
  const refreshQueue = useCallback(() => client.invalidateQueries({ queryKey: ['caixa', 'queue'] }), [client])

  const sync = useCallback(async (manual = false) => {
    const r = await syncNow().catch(() => ({ sent: 0, rejected: 0 }))
    await refreshQueue()
    if (manual || r.sent || r.rejected) toast.success(`Sincronização: ${r.sent} enviada(s)${r.rejected ? `, ${r.rejected} para conferir` : ''}`)
  }, [refreshQueue])

  // Volta da internet e a cada 30 s: envia a fila.
  useEffect(() => {
    if (!online) return
    const first = setTimeout(() => void sync(), 0)
    const timer = setInterval(() => void sync(), 30_000)
    return () => { clearTimeout(first); clearInterval(timer) }
  }, [online, sync])

  const branch = boot?.branches.find((b) => b.id === branchId) ?? boot?.branches[0]
  const session = boot?.cash_sessions.find((s) => s.id === sessionId) ?? boot?.cash_sessions[0]
  const total = cartTotal(cart)

  const sell = useMutation({
    mutationFn: async ({ p, lines }: { p: Pick<PosSaleInput, 'payments' | 'customer_document' | 'customer_name'>; lines: CartLine[] }) => {
      const due = cartTotal(lines)
      const paid = p.payments.reduce((s, x) => s + x.amount_cents, 0)
      const sale = buildSale(branch!.id, session?.id ?? null, lines, p)
      if (online) {
        try {
          const receipt = await posSell({ ...sale, document: 'none' })
          return { receipt, offline: false }
        } catch (e) {
          if (toApiError(e).code !== 'NETWORK_ERROR') throw e
        }
      }
      await enqueue({ sale, total_cents: due })
      return { receipt: localReceipt(sale, lines, Math.max(0, paid - due)), offline: true }
    },
    onSuccess: (r) => { setPaying(false); setCart([]); setLast(r); void refreshQueue(); search.current?.focus() },
    onError: (e: unknown) => toast.error('Venda não concluída', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })

  const find = (input: string) => {
    const { quantity, term: t } = splitMultiplier(input)
    const found = searchCatalog(catalog, t)
    if (found.length === 1) { setCart((c) => addLine(c, found[0], quantity)); setTerm(''); setResults(null) }
    else if (found.length === 0) toast.error('Produto não encontrado', catalog.length ? `Nada para "${t}" no catálogo guardado.` : 'O catálogo ainda não foi baixado: conecte uma vez.')
    else setResults(found)
  }

  if (data.isPending) return <LoadingState label="Abrindo o caixa…" fullPage />
  if (!boot || !branch) {
    return <div className="flex h-dvh items-center justify-center p-6 text-center"><p>Abra o caixa uma vez com internet para baixar produtos e formas de pagamento.</p></div>
  }
  const methods = boot.payment_methods.filter((m) => online || m.type !== 'pix')

  return (
    <div className="flex h-dvh flex-col bg-bg text-fg">
      <header className="flex flex-wrap items-center gap-2 border-b border-line bg-surface px-3 py-2">
        <Link to="/" className="inline-flex size-9 items-center justify-center rounded-ctl hover:bg-surface-2" aria-label="Sair do caixa"><ArrowLeft className="size-5" aria-hidden="true" /></Link>
        <h1 className="mr-auto text-base font-semibold">Caixa</h1>
        <span role="status" className={`inline-flex items-center gap-1 rounded-ctl px-2 py-1 text-xs font-medium ${online ? 'bg-success-soft' : 'bg-warning-soft'}`}>
          {online ? <Wifi className="size-4" aria-hidden="true" /> : <CloudOff className="size-4" aria-hidden="true" />}{online ? 'On-line' : 'Off-line'}
        </span>
        {pending.length > 0 && <Badge tone="warning">{pending.length} a enviar</Badge>}
        <Button size="sm" variant="ghost" disabled={!online} onClick={() => void sync(true)} aria-label="Sincronizar agora"><RefreshCw className="size-4" aria-hidden="true" /></Button>
        <InstallButton />
        <select aria-label="Filial" className="h-9 max-w-[35vw] rounded-ctl border border-line bg-surface px-2 text-sm" value={branch.id} disabled={cart.length > 0}
          onChange={(e) => { setBranchId(e.target.value); remember('pdv.branch', e.target.value) }}>
          {boot.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
        </select>
        {boot.requires_cash_session && (
          <select aria-label="Caixa aberto" className="h-9 max-w-[30vw] rounded-ctl border border-line bg-surface px-2 text-sm" value={session?.id ?? ''}
            onChange={(e) => { setSessionId(e.target.value); remember('pdv.session', e.target.value) }}>
            {boot.cash_sessions.length === 0 && <option value="">Nenhum caixa aberto</option>}
            {boot.cash_sessions.map((s) => <option key={s.id} value={s.id}>{s.account?.name ?? 'Caixa'}</option>)}
          </select>
        )}
      </header>
      {!online && <p className="bg-warning-soft px-3 py-1 text-xs">Sem internet: as vendas ficam guardadas neste aparelho e são enviadas sozinhas quando a conexão voltar. Sem nota fiscal até lá.</p>}
      <main className="grid flex-1 gap-3 overflow-hidden p-3 md:grid-cols-[1fr_22rem]">
        <div className="flex min-h-0 flex-col gap-3">
          <form onSubmit={(e) => { e.preventDefault(); find(term) }}>
            <label htmlFor="caixa-search" className="text-sm font-medium">Código, código de barras ou nome</label>
            <input id="caixa-search" ref={search} autoFocus value={term} onChange={(e) => setTerm(e.target.value)} className="mt-1 h-12 w-full rounded-ctl border border-line bg-surface px-3 text-lg" />
            <p className="mt-1 text-xs text-muted">{catalog.length} produto(s) no aparelho{catalogAt ? ` · atualizado ${new Date(catalogAt).toLocaleString('pt-BR')}` : ''}</p>
          </form>
          {results && (
            <ul aria-label="Resultados" className="flex flex-col divide-y divide-line rounded-card border border-line">
              {results.map((p) => (
                <li key={p.product_id}><button type="button" className="flex w-full justify-between p-2 text-left text-sm hover:bg-surface-2"
                  onClick={() => { setCart((c) => addLine(c, p, splitMultiplier(term).quantity)); setTerm(''); setResults(null) }}>{p.name}<span>{formatCents(p.unit_price_cents)}</span></button></li>
              ))}
            </ul>
          )}
          <section aria-label="Carrinho" className="flex-1 overflow-y-auto rounded-card border border-line">
            {cart.length === 0 ? <p className="p-3 text-sm text-muted">Carrinho vazio.</p> : cart.map((l) => (
              <div key={l.key} className="flex items-center gap-2 border-b border-line p-2 text-sm">
                <span className="mr-auto">{Number(l.quantity).toLocaleString('pt-BR')}× {l.name}</span>
                <span>{formatCents(lineTotal(l))}</span>
                <Button size="sm" variant="ghost" aria-label={`Remover ${l.name}`} onClick={() => setCart((c) => c.filter((x) => x.key !== l.key))}><Trash2 className="size-4" aria-hidden="true" /></Button>
              </div>
            ))}
          </section>
        </div>
        <aside className="flex min-h-0 flex-col gap-3 overflow-y-auto">
          <div className="rounded-card border border-line p-3">
            <p className="text-sm text-muted">Total</p>
            <p className="text-3xl font-bold" data-testid="caixa-total">{formatCents(total)}</p>
            <Button variant="primary" className="mt-2 h-12 w-full" disabled={total <= 0 || (boot.requires_cash_session && !session)} onClick={() => setPaying(true)}>Pagar</Button>
            {boot.requires_cash_session && !session && <p className="mt-1 text-xs text-danger">Abra o caixa (com internet) antes de vender.</p>}
          </div>
          {last && (
            <div role="status" className="rounded-card border border-line p-3 text-sm">
              <p className="font-semibold">{last.offline ? 'Venda guardada (será enviada)' : `Venda ${last.receipt.number} concluída`}</p>
              {last.receipt.change_cents > 0 && <p>Troco: <strong data-testid="caixa-change">{formatCents(last.receipt.change_cents)}</strong></p>}
              <Button size="sm" className="mt-2" onClick={() => printHtml(thermalReceiptHtml(last.receipt, boot, branch.id, recall('pdv.paper') === '58' ? 58 : 80, user?.name))}>Imprimir cupom</Button>
            </div>
          )}
          {rejected.length > 0 && (
            <section aria-label="Vendas para conferir" className="rounded-card border-2 border-danger p-3 text-sm">
              <p className="mb-1 font-semibold">Vendas recusadas na sincronização</p>
              <ul className="flex flex-col gap-2">
                {rejected.map((r) => (
                  <li key={r.sale.client_ref} className="flex flex-col gap-1">
                    <span>{new Date(r.sale.sold_at).toLocaleString('pt-BR')} · {formatCents(r.total_cents)}</span>
                    <span className="text-xs text-danger">{r.error}</span>
                    <span className="flex gap-2">
                      <Button size="sm" onClick={() => void retryRejected(r.sale.client_ref).then(refreshQueue)}>Tentar de novo</Button>
                      <Button size="sm" variant="ghost" onClick={() => { if (window.confirm('Descartar esta venda? Ela não será registrada no sistema.')) void discardRejected(r.sale.client_ref).then(refreshQueue) }}>Descartar</Button>
                    </span>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </aside>
      </main>
      {paying && (
        <PaymentDialog total={total} methods={methods} fiscal={false} loading={sell.isPending} branchId={branch.id}
          onClose={() => setPaying(false)} onConfirm={(p) => sell.mutate({ p, lines: cart })} />
      )}
    </div>
  )
}
