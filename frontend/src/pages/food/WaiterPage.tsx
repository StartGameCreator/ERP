import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Bell, Send } from 'lucide-react'
import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { InstallButton } from '../../components/pwa/InstallButton'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { addItems, advanceItem, getFloor, getTab, ITEM_STATUS, ITEM_TONE, openTab, searchMenu, sendTab } from '../../features/food/api'
import type { FloorTable, MenuProduct, Tab } from '../../features/food/api'
import { OptionsDialog } from '../../features/food/OptionsDialog'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { useAppManifest } from '../../lib/pwa'
import { useDebounced } from '../../lib/useDebounced'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const KEY = 'garcom.branch'
const recall = () => { try { return localStorage.getItem(KEY) ?? '' } catch { return '' } }

/** Comanda no celular: lançar do cardápio (com opções), enviar à cozinha, entregar o que ficou pronto e ver a conta. */
function WaiterTab({ tabId, onBack }: { tabId: string; onBack: () => void }) {
  const client = useQueryClient()
  const tab = useQuery({ queryKey: ['food', 'tab', tabId], queryFn: () => getTab(tabId), refetchInterval: 10_000 })
  const [q, setQ] = useState('')
  const term = useDebounced(q, 250)
  const menu = useQuery({ queryKey: ['food', 'menu', term], queryFn: () => searchMenu(term) })
  const [options, setOptions] = useState<MenuProduct | null>(null)
  const [showBill, setShowBill] = useState(false)
  const set = (t: Tab) => client.setQueryData(['food', 'tab', tabId], t)
  const add = useMutation({
    mutationFn: (input: { product_id: string; quantity: number; modifier_ids?: string[]; notes?: string }) => addItems(tabId, [input]),
    onSuccess: (t) => { set(t); setOptions(null); toast.success('Item lançado') }, onError: fail('Não foi possível lançar'),
  })
  const send = useMutation({ mutationFn: () => sendTab(tabId), onSuccess: (t) => { set(t); toast.success(`${t.sent} item(ns) na cozinha`) }, onError: fail('Não foi possível enviar') })
  const deliver = useMutation({ mutationFn: advanceItem, onSuccess: () => void client.invalidateQueries({ queryKey: ['food'] }), onError: fail('Não foi possível marcar') })
  if (tab.isLoading) return <LoadingState />
  if (tab.isError || !tab.data) return <ErrorState onRetry={() => void tab.refetch()} />
  const t = tab.data
  const pending = t.items.filter((i) => i.status === 'pending').length
  const ready = t.items.filter((i) => i.status === 'ready')
  const title = t.table ? `Mesa ${t.table.number}` : `#${t.number} ${t.label ?? ''}`

  return (
    <div className="flex flex-1 flex-col gap-3 overflow-y-auto p-3">
      <div className="flex items-center gap-2">
        <Button size="sm" variant="ghost" onClick={onBack} aria-label="Voltar às mesas"><ArrowLeft className="size-4" aria-hidden="true" /></Button>
        <h2 className="mr-auto text-lg font-semibold">{title}</h2>
        <span className="text-sm text-muted">{t.people} pessoa(s)</span>
      </div>
      {t.status !== 'open' && <p role="status" className="rounded-ctl bg-surface-2 p-2 text-sm">Comanda {t.status === 'closed' ? 'fechada' : 'cancelada'}.</p>}
      {ready.length > 0 && (
        <section aria-label="Prontos para servir" className="rounded-card border-2 border-success p-2">
          <p className="mb-1 flex items-center gap-1 text-sm font-semibold"><Bell className="size-4" aria-hidden="true" /> Pronto para servir</p>
          <ul className="flex flex-col gap-1">
            {ready.map((i) => (
              <li key={i.id} className="flex items-center gap-2 text-sm">
                <span className="mr-auto">{Number(i.quantity).toLocaleString('pt-BR')}× {i.description}</span>
                <Button size="sm" variant="primary" loading={deliver.isPending && deliver.variables === i.id} onClick={() => deliver.mutate(i.id)}>Entregue</Button>
              </li>
            ))}
          </ul>
        </section>
      )}
      {t.status === 'open' && (
        <section aria-label="Cardápio" className="flex flex-col gap-2">
          <TextField label="Buscar no cardápio" placeholder="Nome ou código" value={q} onChange={(e) => setQ(e.target.value)} />
          <ul className="grid grid-cols-2 gap-2">
            {(menu.data ?? []).map((p) => (
              <li key={p.id}>
                <button type="button" className="flex min-h-14 w-full flex-col items-start justify-center rounded-ctl border border-line px-3 py-2 text-left text-sm active:bg-surface-2"
                  onClick={() => (p.has_options ? setOptions(p) : add.mutate({ product_id: p.id, quantity: 1 }))}>
                  <span className="font-medium">{p.name}</span><span className="text-xs text-muted">{formatCents(p.price_cents)}{p.has_options ? ' · opções' : ''}</span>
                </button>
              </li>
            ))}
          </ul>
        </section>
      )}
      <section aria-label="Pedidos da comanda" className="flex flex-col divide-y divide-line rounded-card border border-line">
        {t.items.length === 0 ? <p className="p-3 text-sm text-muted">Nada lançado ainda.</p> : t.items.map((i) => (
          <div key={i.id} className={`flex flex-wrap items-center gap-2 p-2 text-sm ${i.status === 'canceled' ? 'line-through opacity-60' : ''}`}>
            <span className="mr-auto">{Number(i.quantity).toLocaleString('pt-BR')}× {i.description}{i.modifiers?.length ? <span className="block text-xs text-muted">{i.modifiers.map((m) => m.name).join(', ')}</span> : null}</span>
            <Badge tone={ITEM_TONE[i.status]}>{ITEM_STATUS[i.status]}</Badge>
          </div>
        ))}
      </section>
      {showBill && (
        <section aria-label="Conta" className="rounded-card border border-line p-3 text-sm">
          <p>Itens: <strong>{formatCents(t.bill.items_cents)}</strong></p>
          {t.bill.service_fee_cents > 0 && <p>Serviço ({Number(t.service_fee_pct).toLocaleString('pt-BR')}%): {formatCents(t.bill.service_fee_cents)}</p>}
          <p className="text-lg">Total: <strong>{formatCents(t.bill.total_cents)}</strong></p>
          <p>Por pessoa ({t.bill.people}): {formatCents(t.bill.per_person_cents)}</p>
          <p className="mt-1 text-xs text-muted">O fechamento e o pagamento são feitos no caixa.</p>
        </section>
      )}
      <div className="sticky bottom-0 mt-auto flex gap-2 bg-bg pt-2">
        <Button className="h-12 flex-1" onClick={() => setShowBill((v) => !v)}>{showBill ? 'Esconder conta' : `Conta ${formatCents(t.bill.total_cents)}`}</Button>
        {t.status === 'open' && (
          <Button variant="primary" className="h-12 flex-1" disabled={pending === 0} loading={send.isPending} onClick={() => send.mutate()}>
            <Send className="mr-1 size-4" aria-hidden="true" />Enviar{pending > 0 ? ` (${pending})` : ''}
          </Button>
        )}
      </div>
      {options && <OptionsDialog product={options} onClose={() => setOptions(null)} onAdd={(ids, quantity, notes) => add.mutate({ product_id: options.id, quantity, modifier_ids: ids, notes: notes || undefined })} />}
    </div>
  )
}

/** SEUPOS Food (app do garçom): mesas com o que está pronto para servir, abrir comanda e lançar pedidos. */
export default function WaiterPage() {
  useAppManifest('seupos-food')
  const branches = useBranches()
  const [selected, setSelected] = useState(recall)
  const branchId = selected || branches.data?.[0]?.id || ''
  const [params, setParams] = useSearchParams()
  const tabId = params.get('tab')
  const floor = useQuery({ queryKey: ['food', 'floor', branchId], queryFn: () => getFloor(branchId), enabled: branchId !== '' && !tabId, refetchInterval: 10_000 })
  const [label, setLabel] = useState('')
  const goTab = (id: string | null) => setParams(id ? { tab: id } : {})
  const open = useMutation({
    mutationFn: (input: { table_id?: string; label?: string; kind?: 'counter' }) => openTab({ branch_id: branchId, ...input }),
    onSuccess: (t) => { setLabel(''); goTab(t.id) }, onError: fail('Não foi possível abrir a comanda'),
  })
  const choose = (t: FloorTable) => (t.tabs[0] ? goTab(t.tabs[0].id) : open.mutate({ table_id: t.id }))
  const readyTotal = (floor.data?.tables.flatMap((t) => t.tabs) ?? []).concat(floor.data?.loose_tabs ?? []).reduce((s, t) => s + (t.ready_items ?? 0), 0)

  return (
    <div className="flex h-dvh flex-col bg-bg text-fg">
      <header className="flex flex-wrap items-center gap-2 border-b border-line bg-surface px-3 py-2">
        <Link to="/" className="inline-flex size-9 items-center justify-center rounded-ctl hover:bg-surface-2" aria-label="Sair do app do garçom"><ArrowLeft className="size-5" aria-hidden="true" /></Link>
        <h1 className="mr-auto text-base font-semibold">Garçom</h1>
        {readyTotal > 0 && !tabId && <Badge tone="success">{readyTotal} pronto(s)</Badge>}
        <InstallButton />
        <label className="sr-only" htmlFor="garcom-branch">Filial</label>
        <select id="garcom-branch" className="h-9 max-w-[40vw] rounded-ctl border border-line bg-surface px-2 text-sm" value={branchId}
          onChange={(e) => { setSelected(e.target.value); try { localStorage.setItem(KEY, e.target.value) } catch { /* modo privado */ } }}>
          {(branches.data ?? []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
        </select>
      </header>
      {tabId ? <WaiterTab tabId={tabId} onBack={() => goTab(null)} /> : floor.isLoading ? <LoadingState /> : floor.isError || !floor.data ? <ErrorState onRetry={() => void floor.refetch()} /> : (
        <div className="flex flex-1 flex-col gap-4 overflow-y-auto p-3">
          <ul aria-label="Mesas" className="grid grid-cols-3 gap-2 sm:grid-cols-5">
            {floor.data.tables.map((t) => {
              const tab = t.tabs[0]
              return (
                <li key={t.id}>
                  <button type="button" onClick={() => choose(t)} aria-label={`Mesa ${t.number}${tab ? `, ocupada${tab.ready_items ? `, ${tab.ready_items} pronto(s)` : ''}` : ', livre'}`}
                    className={`relative flex h-20 w-full flex-col items-center justify-center rounded-card border-2 text-sm ${tab ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}>
                    <span className="text-2xl font-bold">{t.number}</span>
                    {tab ? <span className="text-xs">{formatCents(tab.total_cents ?? 0)}</span> : <span className="text-xs text-muted">livre</span>}
                    {(tab?.ready_items ?? 0) > 0 && <span className="absolute right-1 top-1 rounded-full bg-success px-1.5 text-xs font-bold text-white">{tab!.ready_items}</span>}
                  </button>
                </li>
              )
            })}
          </ul>
          {floor.data.loose_tabs.length > 0 && (
            <section aria-label="Comandas de balcão">
              <h2 className="mb-1 text-sm font-semibold">Balcão</h2>
              <ul className="flex flex-wrap gap-2">{floor.data.loose_tabs.map((t) => <li key={t.id}><Button onClick={() => goTab(t.id)}>#{t.number} {t.label}{t.ready_items ? ` · ${t.ready_items} pronto(s)` : ''}</Button></li>)}</ul>
            </section>
          )}
          <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); if (label.trim()) open.mutate({ label: label.trim(), kind: 'counter' }) }}>
            <TextField label="Comanda de balcão (nome ou senha)" value={label} onChange={(e) => setLabel(e.target.value)} />
            <Button type="submit" disabled={!label.trim()} loading={open.isPending && !open.variables?.table_id}>Abrir</Button>
          </form>
        </div>
      )}
    </div>
  )
}
