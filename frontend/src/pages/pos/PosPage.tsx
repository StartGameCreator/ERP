import { useMutation, useQuery } from '@tanstack/react-query'
import { ArrowLeft, Camera, Minus, Plus, ScanBarcode, Trash2 } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { openDocumentFile, STATUS_TONE } from '../../features/fiscal/api'
import { posBootstrap, posLookup, posSell } from '../../features/pos/api'
import type { PosBootstrap, PosLine, PosReceipt } from '../../features/pos/api'
import { CameraScanner } from '../../features/pos/CameraScanner'
import { addLine, cartTotal, lineTotal, normalizeQty, parseQty, splitMultiplier } from '../../features/pos/cart'
import type { CartLine } from '../../features/pos/cart'
import { PaymentDialog } from '../../features/pos/PaymentDialog'
import { InstallButton } from '../../components/pwa/InstallButton'
import { thermalReceiptHtml } from '../../features/pos/thermalReceipt'
import type { Paper } from '../../features/pos/thermalReceipt'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { printHtml } from '../../lib/print'
import { useAppManifest } from '../../lib/pwa'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const remember = (key: string, value: string) => { try { localStorage.setItem(key, value) } catch { /* modo privado */ } }
const recall = (key: string) => { try { return localStorage.getItem(key) ?? '' } catch { return '' } }

/** PDV — frente de caixa responsiva (celular, tablet e computador). */
export default function PosPage() {
  useAppManifest('seupos')
  const boot = useQuery({ queryKey: ['pos', 'bootstrap'], queryFn: posBootstrap, staleTime: 60_000 })
  if (boot.isPending) return <LoadingState label="Abrindo o PDV…" fullPage />
  if (boot.isError) return <ErrorState message={toApiError(boot.error).message} onRetry={() => void boot.refetch()} />
  return <Pos boot={boot.data} />
}

function Pos({ boot }: { boot: PosBootstrap }) {
  const user = useAuthStore((st) => st.user)
  const [branchId, setBranchId] = useState(() => (boot.branches.some((b) => b.id === recall('pdv.branch')) ? recall('pdv.branch') : boot.branches[0]?.id ?? ''))
  const [sessionId, setSessionId] = useState(() => (boot.cash_sessions.some((s) => s.id === recall('pdv.session')) ? recall('pdv.session') : boot.cash_sessions[0]?.id ?? ''))
  const [cart, setCart] = useState<CartLine[]>([])
  const [term, setTerm] = useState('')
  const [results, setResults] = useState<{ lines: PosLine[]; quantity: string | null } | null>(null)
  const [scanning, setScanning] = useState(false)
  const [paying, setPaying] = useState(false)
  const [receipt, setReceipt] = useState<PosReceipt | null>(null)
  const search = useRef<HTMLInputElement>(null)
  const branch = boot.branches.find((b) => b.id === branchId)
  const total = cartTotal(cart)
  const items = cart.length
  const blocked = boot.requires_cash_session && !sessionId

  const add = useCallback((line: PosLine, quantity: string | null = null) => {
    setCart((c) => addLine(c, line, quantity))
    setResults(null)
    setTerm('')
    navigator.vibrate?.(30)
    search.current?.focus()
  }, [])

  const lookup = useMutation({
    mutationFn: (input: string) => posLookup(splitMultiplier(input).term),
    onSuccess: (lines, input) => {
      const { quantity } = splitMultiplier(input)
      if (lines.length === 1) add(lines[0]!, quantity)
      else if (lines.length === 0) toast.error('Produto não encontrado', `Nada encontrado para "${splitMultiplier(input).term}".`)
      else setResults({ lines, quantity })
    },
    onError: (e: unknown) => toast.error('Falha na busca', toApiError(e).message),
  })
  const submitSearch = (value: string) => { if (value.trim()) lookup.mutate(value) }
  const onDetected = useCallback((code: string) => { setScanning(false); lookup.mutate(code) }, [lookup])

  const sell = useMutation({
    mutationFn: posSell,
    onSuccess: (r) => { setPaying(false); setReceipt(r); setCart([]) },
    onError: (e: unknown) => {
      const error = toApiError(e)
      toast.error('Venda não concluída', Object.values(error.details).flat()[0] ?? error.message)
    },
  })

  // Atalhos: F2 busca, F4 pagamento (leitor USB/Bluetooth digita no campo de busca e manda Enter).
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'F2') { e.preventDefault(); search.current?.focus() }
      if (e.key === 'F4' && items > 0 && !blocked) { e.preventDefault(); setPaying(true) }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [items, blocked])

  const setQty = (key: string, quantity: string) => setCart((c) => c.map((l) => (l.key === key ? { ...l, quantity } : l)))
  const step = (l: CartLine, delta: number) => {
    const next = parseQty(l.quantity) + delta
    if (next <= 0) setCart((c) => c.filter((x) => x.key !== l.key))
    else setQty(l.key, normalizeQty(String(next), l.decimals))
  }

  return (
    <div className="flex h-dvh flex-col bg-bg text-fg">
      {/* Cabeçalho compacto: sair, filial, caixa */}
      <header className="flex flex-wrap items-center gap-2 border-b border-line bg-surface px-3 py-2">
        <Link to="/" className="inline-flex size-9 items-center justify-center rounded-ctl hover:bg-surface-2" aria-label="Sair do PDV"><ArrowLeft className="size-5" aria-hidden="true" /></Link>
        <h1 className="mr-auto text-base font-semibold">PDV</h1>
        <InstallButton />
        <label className="sr-only" htmlFor="pdv-branch">Filial</label>
        <select id="pdv-branch" className="h-9 max-w-[45vw] rounded-ctl border border-line bg-surface px-2 text-sm" value={branchId} disabled={items > 0}
          onChange={(e) => { setBranchId(e.target.value); remember('pdv.branch', e.target.value) }}>
          {boot.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
        </select>
        {boot.requires_cash_session && (
          boot.cash_sessions.length > 0 ? (
            <>
              <label className="sr-only" htmlFor="pdv-session">Caixa</label>
              <select id="pdv-session" className="h-9 max-w-[40vw] rounded-ctl border border-line bg-surface px-2 text-sm" value={sessionId}
                onChange={(e) => { setSessionId(e.target.value); remember('pdv.session', e.target.value) }}>
                {boot.cash_sessions.map((s) => <option key={s.id} value={s.id}>{s.account?.name ?? 'Caixa'}</option>)}
              </select>
            </>
          ) : <Badge tone="danger">Caixa fechado</Badge>
        )}
        {boot.fiscal && <Badge tone={branch?.nfce_ready ? 'success' : 'warning'}>{branch?.nfce_ready ? 'NFC-e' : 'Sem NFC-e'}</Badge>}
      </header>
      {blocked && (
        <p role="alert" className="bg-danger-soft px-3 py-2 text-sm text-danger">
          Nenhum caixa aberto. <Link to="/finance/cash" className="font-medium underline">Abra o caixa</Link> para vender.
        </p>
      )}

      <main className="flex min-h-0 flex-1 flex-col lg:flex-row">
        {/* Busca, leitura e atalhos */}
        <section aria-label="Produtos" className="flex flex-col gap-3 border-line p-3 lg:w-3/5 lg:overflow-y-auto lg:border-r">
          <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); submitSearch(term) }}>
            <div className="relative flex-1">
              <ScanBarcode className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden="true" />
              <input ref={search} autoFocus enterKeyHint="search" inputMode="search" aria-label="Código, código de barras ou nome (F2)"
                placeholder="Código, barras ou nome · 3*código" value={term} onChange={(e) => setTerm(e.target.value)}
                className="h-12 w-full rounded-ctl border border-line bg-surface pl-10 pr-3 text-base" />
            </div>
            <Button type="button" className="h-12 w-12 shrink-0 px-0" aria-label="Ler com a câmera" onClick={() => setScanning(true)}><Camera className="size-5" aria-hidden="true" /></Button>
            {/* No celular o Enter do teclado já adiciona; o botão só aparece em telas maiores. */}
            <span className="hidden sm:block"><Button type="submit" variant="primary" className="h-12" loading={lookup.isPending}>Adicionar</Button></span>
          </form>

          {results && (
            <ul aria-label="Resultados da busca" className="flex max-h-72 flex-col divide-y divide-line overflow-y-auto rounded-card border border-line bg-surface">
              {results.lines.map((l) => (
                <li key={l.product_id}>
                  <button type="button" className="flex w-full items-center justify-between gap-3 px-3 py-3 text-left hover:bg-surface-2" onClick={() => add(l, results.quantity)}>
                    <span><span className="block font-medium">{l.name}</span><span className="text-xs text-muted">{l.code}{l.unit ? ` · ${l.unit}` : ''}</span></span>
                    <span className="font-semibold">{formatCents(l.unit_price_cents)}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}

          {boot.quick_products.length > 0 && (
            <div>
              <h2 className="mb-2 text-xs font-medium uppercase text-muted">Atalhos</h2>
              {/* Celular: faixa rolável; computador: grade. */}
              <ul className="-mx-3 flex gap-2 overflow-x-auto px-3 pb-1 lg:mx-0 lg:grid lg:grid-cols-3 lg:overflow-visible lg:px-0 xl:grid-cols-4">
                {boot.quick_products.map((p) => (
                  <li key={p.product_id} className="shrink-0">
                    <button type="button" onClick={() => add(p)} aria-label={`Adicionar ${p.name}`}
                      className="flex h-20 w-32 flex-col justify-between rounded-card border border-line bg-surface p-2 text-left shadow-card hover:border-accent lg:w-full">
                      <span className="line-clamp-2 text-sm font-medium">{p.name}</span>
                      <span className="text-sm text-muted">{formatCents(p.unit_price_cents)}{p.unit === 'KG' ? '/kg' : ''}</span>
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </section>

        {/* Carrinho + total fixo */}
        <section aria-label="Carrinho" className="flex min-h-0 flex-1 flex-col border-t border-line lg:w-2/5 lg:border-t-0">
          <ul className="min-h-0 flex-1 divide-y divide-line overflow-y-auto">
            {cart.length === 0 && <li className="p-6 text-center text-sm text-muted">Leia ou busque um produto para começar.</li>}
            {cart.map((l) => (
              <li key={l.key} className="flex items-center gap-2 px-3 py-2">
                <div className="min-w-0 flex-1">
                  <p className="truncate font-medium">{l.name}</p>
                  <p className="text-xs text-muted">{formatCents(l.unit_price_cents)}{l.unit ? ` / ${l.unit}` : ''}{l.discount_cents > 0 ? ` · ajuste −${formatCents(l.discount_cents)}` : ''}</p>
                </div>
                {l.from_scale ? (
                  <span className="w-24 text-center text-sm">{l.quantity.replace('.', ',')} {l.unit}</span>
                ) : l.decimals > 0 ? (
                  <input aria-label={`Quantidade de ${l.name}`} inputMode="decimal" className="h-10 w-24 rounded-ctl border border-line bg-surface px-2 text-right"
                    value={l.quantity.replace('.', ',')} onChange={(e) => setQty(l.key, e.target.value.replace(',', '.'))}
                    onBlur={() => setQty(l.key, normalizeQty(l.quantity, l.decimals))} />
                ) : (
                  <div className="flex items-center">
                    <Button size="sm" variant="ghost" className="size-10 px-0" aria-label={`Menos ${l.name}`} onClick={() => step(l, -1)}><Minus className="size-4" aria-hidden="true" /></Button>
                    <span className="w-8 text-center" aria-label={`Quantidade de ${l.name}`}>{l.quantity}</span>
                    <Button size="sm" variant="ghost" className="size-10 px-0" aria-label={`Mais ${l.name}`} onClick={() => step(l, 1)}><Plus className="size-4" aria-hidden="true" /></Button>
                  </div>
                )}
                <span className="w-20 text-right font-semibold">{formatCents(lineTotal(l))}</span>
                <Button size="sm" variant="ghost" className="size-10 px-0" aria-label={`Remover ${l.name}`} onClick={() => setCart((c) => c.filter((x) => x.key !== l.key))}><Trash2 className="size-4" aria-hidden="true" /></Button>
              </li>
            ))}
          </ul>
          <div className="sticky bottom-0 flex items-center gap-3 border-t border-line bg-surface px-3 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
            <div className="flex-1">
              <p className="text-xs text-muted">{items} {items === 1 ? 'item' : 'itens'}</p>
              <p className="text-2xl font-bold" data-testid="pos-total">{formatCents(total)}</p>
            </div>
            <Button variant="primary" className="h-12 min-w-36 text-base" disabled={items === 0 || blocked} onClick={() => setPaying(true)} aria-label="Pagar (F4)">Pagar<span className="hidden sm:inline">&nbsp;(F4)</span></Button>
          </div>
        </section>
      </main>

      <CameraScanner open={scanning} onDetected={onDetected} onClose={() => setScanning(false)} />
      {paying && (
        <PaymentDialog
          total={total}
          methods={boot.payment_methods}
          fiscal={boot.fiscal}
          branchId={branchId}
          online={boot.online_payments}
          loading={sell.isPending}
          onClose={() => setPaying(false)}
          onConfirm={(p) => sell.mutate({
            branch_id: branchId, cash_session_id: sessionId || null, ...p,
            items: cart.map((l) => ({ product_id: l.product_id, quantity: l.quantity, discount_cents: l.discount_cents })),
          })}
        />
      )}
      {receipt && <ReceiptDialog receipt={receipt} boot={boot} branchId={branchId} operator={user?.name} onClose={() => { setReceipt(null); search.current?.focus() }} />}
    </div>
  )
}

function ReceiptDialog({ receipt, boot, branchId, operator, onClose }: { receipt: PosReceipt; boot: PosBootstrap; branchId: string; operator?: string; onClose: () => void }) {
  const doc = receipt.document
  const [paper, setPaper] = useState<Paper>(() => (recall('pdv.paper') === '58' ? 58 : 80))
  return (
    <div role="dialog" aria-modal="true" aria-label="Venda concluída" className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-center">
      <div className="w-full max-w-md rounded-t-card bg-surface p-5 shadow-card sm:rounded-card">
        <h2 className="text-lg font-semibold">Venda {receipt.number} concluída</h2>
        <dl className="my-4 grid grid-cols-2 gap-3">
          <div><dt className="text-xs text-muted">Total</dt><dd className="text-xl font-semibold">{formatCents(receipt.total_cents)}</dd></div>
          <div><dt className="text-xs text-muted">Troco</dt><dd className="text-3xl font-bold text-success" data-testid="pos-change">{formatCents(receipt.change_cents)}</dd></div>
        </dl>
        {doc && <p className="mb-2 text-sm">{doc.model === 55 ? 'NF-e' : 'NFC-e'} {doc.number} · <Badge tone={STATUS_TONE[doc.status] ?? 'accent'}>{doc.status_label}</Badge></p>}
        {doc?.status === 'contingency' && <p className="mb-2 rounded-ctl bg-warning-soft p-2 text-sm">SEFAZ sem resposta: a NFC-e saiu em contingência off-line. Imprima o DANFCE; o envio é automático quando a SEFAZ voltar.</p>}
        {doc?.status === 'rejected' && <p role="alert" className="mb-2 rounded-ctl bg-danger-soft p-2 text-sm">NFC-e rejeitada: {doc.status_message}. Corrija e emita de novo pelo pedido {receipt.number}.</p>}
        {receipt.document_error && <p role="alert" className="mb-2 rounded-ctl bg-warning-soft p-2 text-sm">Nota não emitida: {receipt.document_error} Emita depois pelo pedido {receipt.number}.</p>}
        <div className="mt-4 flex flex-col gap-2 sm:flex-row-reverse">
          <Button variant="primary" className="h-12 flex-1" autoFocus onClick={onClose}>Nova venda</Button>
          {doc && <Button className="h-12 flex-1" onClick={() => void openDocumentFile(doc.id, 'danfe', '')}>Imprimir DANFCE</Button>}
          <Button className="h-12 flex-1" onClick={() => printHtml(thermalReceiptHtml(receipt, boot, branchId, paper, operator))}>{doc ? 'Cupom resumido' : 'Imprimir cupom'}</Button>
        </div>
        <div className="mt-2 flex items-center justify-end gap-2 text-xs text-muted">
          <label htmlFor="pdv-paper">Bobina</label>
          <select id="pdv-paper" className="h-7 rounded-ctl border border-line bg-surface px-1" value={paper} onChange={(e) => { const next = Number(e.target.value) as Paper; setPaper(next); remember('pdv.paper', String(next)) }}>
            <option value={80}>80 mm</option><option value={58}>58 mm</option>
          </select>
        </div>
      </div>
    </div>
  )
}
