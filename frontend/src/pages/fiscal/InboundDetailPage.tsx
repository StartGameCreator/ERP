import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { discardInbound, getInbound, receiveInbound, updateInbound } from '../../features/fiscal/api'
import type { InboundDetail, InboundItem } from '../../features/fiscal/api'
import { ProductPicker } from '../../features/trade/pickers'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (d: string | null) => (d ? new Date(d.length === 10 ? `${d}T12:00:00` : d).toLocaleDateString('pt-BR') : '—')
const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)

/** Conferência da nota de entrada: vínculo dos itens, fator de conversão, pedido de compra, créditos e entrada. */
export default function InboundDetailPage() {
  const { id } = useParams()
  const doc = useQuery({ queryKey: ['inbound', 'doc', id], queryFn: () => getInbound(id!) })
  if (doc.isPending) return <LoadingState />
  if (doc.isError) return <ErrorState message={toApiError(doc.error).message} onRetry={() => void doc.refetch()} />
  return <Inbound key={`${doc.data.id}-${doc.data.status}`} doc={doc.data} />
}

function Inbound({ doc }: { doc: InboundDetail }) {
  const client = useQueryClient()
  const canManage = can(useAuthStore((s) => s.user), 'purchases.manage')
  const editable = canManage && doc.status === 'pending'
  const [links, setLinks] = useState(() => Object.fromEntries(doc.items.map((i) => [i.id, { product: i.product, factor: i.conversion_factor.replace(/\.?0+$/, '') || '1' }])))
  const [orderId, setOrderId] = useState(doc.purchase_order_id ?? '')
  const [confirm, setConfirm] = useState<'receive' | 'discard' | null>(null)
  const done = (d: InboundDetail) => client.setQueryData(['inbound', 'doc', doc.id], d)
  const dirty = orderId !== (doc.purchase_order_id ?? '') || doc.items.some((i) => links[i.id]?.product?.id !== i.product?.id || Number(links[i.id]?.factor) !== Number(i.conversion_factor))

  const save = useMutation({
    mutationFn: () => updateInbound(doc.id, { purchase_order_id: orderId || null, items: doc.items.map((i) => ({ item_id: i.id, product_id: links[i.id]?.product?.id ?? null, conversion_factor: (links[i.id]?.factor ?? '1').replace(',', '.') })) }),
    onSuccess: (d) => { done(d); toast.success('Vínculos salvos', d.divergences.length ? `${d.divergences.length} divergência(s) com o pedido.` : 'Sem divergências.') },
    onError: fail('Não foi possível salvar'),
  })
  const receive = useMutation({
    mutationFn: () => receiveInbound(doc.id, doc.divergences.length > 0),
    onSuccess: (d) => { setConfirm(null); done(d); void client.invalidateQueries({ queryKey: ['inbound', 'list'] }); toast.success('Entrada registrada', 'Estoque, custo e contas a pagar atualizados.') },
    onError: (e: unknown) => { setConfirm(null); fail('Entrada não registrada')(e) },
  })
  const discard = useMutation({
    mutationFn: () => discardInbound(doc.id),
    onSuccess: (d) => { setConfirm(null); done(d); void client.invalidateQueries({ queryKey: ['inbound', 'list'] }) },
    onError: fail('Não foi possível descartar'),
  })
  const unmapped = doc.items.filter((i) => !links[i.id]?.product).length
  const credits = doc.items.reduce((s, i) => s + (i.credits ? i.credits.icms + i.credits.ipi + i.credits.pis + i.credits.cofins : 0), 0)

  return (
    <>
      <PageHeader
        title={`NF-e ${doc.number} — ${doc.supplier_name}`}
        description={`Série ${doc.series} · emitida em ${date(doc.issued_at)} · ${doc.operation_name ?? ''}`}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Notas de entrada', to: '/purchases/inbound' }, { label: String(doc.number) }]}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone={doc.status === 'received' ? 'success' : doc.status === 'pending' ? 'warning' : 'neutral'}>{doc.status_label}</Badge>
            {editable && <Button variant="danger" onClick={() => setConfirm('discard')}>Descartar</Button>}
            {editable && <Button variant="primary" disabled={dirty || unmapped > 0} onClick={() => setConfirm('receive')}>Dar entrada</Button>}
          </div>
        }
      />
      <div className="flex max-w-6xl flex-col gap-6">
        <Section title="Resumo">
          <dl className="grid gap-3 text-sm sm:grid-cols-4">
            <div><dt className="text-xs text-muted">Total da nota (a pagar)</dt><dd className="text-lg font-semibold">{formatCents(doc.total_cents)}</dd></div>
            <div><dt className="text-xs text-muted">Produtos</dt><dd>{formatCents(doc.products_cents)}</dd></div>
            <div><dt className="text-xs text-muted">Créditos (ICMS, IPI, PIS, COFINS)</dt><dd data-testid="credits-total">{formatCents(credits)}</dd></div>
            <div><dt className="text-xs text-muted">Autorização</dt><dd>{doc.authorized ? `Protocolo ${doc.protocol}` : <Badge tone="danger">Sem protocolo de autorização</Badge>}</dd></div>
            <div className="sm:col-span-4"><dt className="text-xs text-muted">Duplicatas</dt><dd>{doc.installments.length ? doc.installments.map((d) => `${date(d.due_date)}: ${formatCents(d.amount_cents)}`).join(' · ') : 'À vista (vencimento na emissão)'}</dd></div>
          </dl>
        </Section>

        <Section title="Pedido de compra" description="Com pedido, a nota é conferida com ele e o próprio pedido é recebido; sem pedido, a compra é gerada pela nota.">
          <div className="max-w-md">
            <SelectField label="Conferir com o pedido" value={orderId} disabled={!editable} onChange={(e) => setOrderId(e.target.value)}
              options={[{ value: '', label: 'Sem pedido (gerar a compra pela nota)' }, ...doc.open_purchase_orders.map((o) => ({ value: o.id, label: `Pedido ${o.number} · ${date(o.issue_date)} · ${formatCents(o.total_cents)}` }))]} />
          </div>
          {doc.divergences.length > 0 && (
            <div role="alert" className="mt-3 rounded-ctl bg-danger-soft p-3 text-sm">
              <p className="mb-1 font-medium">Divergências com o pedido</p>
              <ul className="list-disc pl-5">{doc.divergences.map((d) => <li key={d}>{d}</li>)}</ul>
            </div>
          )}
        </Section>

        <Section title="Itens" description="Vincule cada item a um produto. Fator = quantas unidades suas há em 1 unidade do fornecedor (ex.: caixa com 6 → 6).">
          <ul className="flex flex-col divide-y divide-line">
            {doc.items.map((item) => (
              <ItemRow key={item.id} item={item} editable={editable} link={links[item.id]!}
                onChange={(patch) => setLinks((l) => ({ ...l, [item.id]: { ...l[item.id]!, ...patch } }))} />
            ))}
          </ul>
          {editable && (
            <div className="mt-4 flex items-center justify-end gap-3">
              {unmapped > 0 && <span className="text-sm text-muted">{unmapped} item(ns) sem produto</span>}
              <Button variant="primary" disabled={!dirty} loading={save.isPending} onClick={() => save.mutate()}>Salvar e conferir</Button>
            </div>
          )}
        </Section>
      </div>
      <ConfirmationDialog
        open={confirm !== null}
        title={confirm === 'discard' ? 'Descartar nota' : 'Dar entrada'}
        description={confirm === 'discard'
          ? 'A nota sai da fila de conferência e não entra no estoque.'
          : doc.divergences.length > 0
            ? `A nota tem ${doc.divergences.length} divergência(s) com o pedido. Dar entrada pelo que veio na nota?`
            : 'Entrada no estoque com o custo líquido dos créditos e contas a pagar pelas duplicatas.'}
        confirmLabel={confirm === 'discard' ? 'Descartar' : 'Dar entrada'}
        danger={confirm === 'discard'}
        loading={receive.isPending || discard.isPending}
        onConfirm={() => (confirm === 'discard' ? discard.mutate() : receive.mutate())}
        onCancel={() => setConfirm(null)}
      />
    </>
  )
}

type Link = { product: InboundItem['product']; factor: string }

function ItemRow({ item, link, editable, onChange }: { item: InboundItem; link: Link; editable: boolean; onChange: (patch: Partial<Link>) => void }) {
  const c = item.credits
  return (
    <li className="grid gap-3 py-3 text-sm lg:grid-cols-[2fr_2fr_1fr_1fr]">
      <div>
        <p className="font-medium">{item.position}. {item.description}</p>
        <p className="text-xs text-muted">Cód. {item.supplier_code}{item.gtin ? ` · GTIN ${item.gtin}` : ''} · NCM {item.ncm ?? '—'} · CFOP {item.cfop}</p>
        <p className="text-xs">{Number(item.quantity).toLocaleString('pt-BR')} {item.unit} · {formatCents(item.gross_cents)}</p>
      </div>
      <div className="flex flex-col gap-2">
        {link.product ? (
          <p className="flex items-center gap-2">
            <Badge tone="success">{link.product.code}</Badge> <span>{link.product.name}</span>
            {editable && <Button size="sm" variant="ghost" onClick={() => onChange({ product: null })}>Trocar</Button>}
          </p>
        ) : editable ? (
          <ProductPicker onlyProducts label={`Produto do item ${item.position}`} onPick={(p) => onChange({ product: { id: p.id, code: p.code, name: p.name, unit: p.unit_code, sped_item_type: p.sped_item_type ?? null } })} />
        ) : <Badge tone="danger">Sem produto</Badge>}
      </div>
      <label className="flex flex-col gap-1 text-xs">
        <span>Fator ({item.unit} → {link.product?.unit ?? 'sua unidade'})</span>
        <input aria-label={`Fator de conversão do item ${item.position}`} inputMode="decimal" disabled={!editable} value={link.factor} onChange={(e) => onChange({ factor: e.target.value })}
          className="h-9 w-24 rounded-ctl border border-line bg-surface px-2 text-right" />
      </label>
      <div className="text-xs">
        {c ? (
          <>
            <p>Custo: <strong data-testid={`cost-${item.position}`}>{item.cost_cents !== null ? formatCents(item.cost_cents) : '—'}</strong></p>
            <p className="text-muted">Créditos: ICMS {formatCents(c.icms)} · IPI {formatCents(c.ipi)} · PIS {formatCents(c.pis)} · COFINS {formatCents(c.cofins)}</p>
            {c.icms_ciap > 0 && <p className="text-muted">ICMS do ativo (CIAP): {formatCents(c.icms_ciap)}</p>}
          </>
        ) : <p className="text-muted">Créditos e custo aparecem depois de vincular e salvar.</p>}
      </div>
    </li>
  )
}
