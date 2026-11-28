import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { deletePriceTable, listPriceItems, listPriceTables, listProducts, savePriceItems, savePriceTable } from '../../features/masterdata/api'
import type { PriceTable, PriceTableItem } from '../../features/masterdata/api'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('pt-BR') : null)

function TableFormModal({ table, onClose }: { table: PriceTable | null | 'new'; onClose: () => void }) {
  if (table === null) return null
  return <TableForm key={table === 'new' ? 'new' : table.id} table={table === 'new' ? null : table} onClose={onClose} />
}

function TableForm({ table, onClose }: { table: PriceTable | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const [name, setName] = useState(table?.name ?? '')
  const [isDefault, setIsDefault] = useState(table?.is_default ?? false)
  const [from, setFrom] = useState(table?.valid_from ?? '')
  const [until, setUntil] = useState(table?.valid_until ?? '')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const mutation = useMutation({
    mutationFn: () => savePriceTable({ name: name.trim(), is_default: isDefault, valid_from: from || null, valid_until: until || null }, table?.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['price-tables'] })
      toast.success(table ? 'Tabela atualizada' : 'Tabela criada')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })
  return (
    <Modal
      open
      onClose={onClose}
      title={table ? 'Editar tabela de preço' : 'Nova tabela de preço'}
      size="sm"
      footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" loading={mutation.isPending} disabled={!name.trim()}>Salvar</Button></>}
    >
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setErrors({}); mutation.mutate() }}>
        <TextField label="Nome" value={name} error={errors.name} onChange={(e) => setName(e.target.value)} />
        <div className="grid grid-cols-2 gap-3">
          <TextField label="Vale a partir de" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
          <TextField label="Vale até" type="date" value={until} error={errors.valid_until} onChange={(e) => setUntil(e.target.value)} />
        </div>
        <CheckboxField label="Tabela padrão (usada quando nenhuma outra é escolhida)" checked={isDefault} disabled={table?.is_default} onChange={(e) => setIsDefault(e.target.checked)} />
        {errors.is_default && <p role="alert" className="text-xs text-danger">{errors.is_default}</p>}
      </form>
    </Modal>
  )
}

/** Preços de uma tabela: edição na linha; vazio remove o item (vale o preço base do produto). */
function PriceItems({ table, canManage }: { table: PriceTable; canManage: boolean }) {
  const client = useQueryClient()
  const [q, setQ] = useState('')
  const [draft, setDraft] = useState<Record<string, string>>({})
  const [productQ, setProductQ] = useState('')
  const [productId, setProductId] = useState('')
  const [newPrice, setNewPrice] = useState('')
  const search = useDebounced(q)
  const productSearch = useDebounced(productQ)
  const items = useQuery({ queryKey: ['price-tables', table.id, 'items', search], queryFn: () => listPriceItems(table.id, { q: search }) })
  const products = useQuery({ queryKey: ['products', 'search', productSearch], queryFn: () => listProducts({ q: productSearch, per_page: 20 }), enabled: canManage && productSearch.length >= 2 })

  const save = useMutation({
    mutationFn: (rows: Array<{ product_id: string; price_cents: number | null }>) => savePriceItems(table.id, rows),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['price-tables'] })
      setDraft({})
      setProductId('')
      setNewPrice('')
      setProductQ('')
      toast.success('Preços salvos')
    },
    onError: (e: unknown) => toast.error('Não foi possível salvar', toApiError(e).message),
  })

  const columns: Column<PriceTableItem>[] = [
    { key: 'code', header: 'Código', render: (i) => <code className="text-xs">{i.code}</code> },
    { key: 'name', header: 'Item', render: (i) => i.name },
    { key: 'base', header: 'Preço base', render: (i) => formatCents(i.base_price_cents) },
    {
      key: 'price',
      header: 'Preço nesta tabela',
      render: (i) =>
        canManage ? (
          <input
            aria-label={`Preço de ${i.name}`}
            inputMode="decimal"
            className="h-8 w-28 rounded-ctl border border-line bg-surface px-2 text-sm"
            value={draft[i.product_id] ?? centsToField(i.price_cents)}
            onChange={(e) => setDraft((d) => ({ ...d, [i.product_id]: e.target.value }))}
          />
        ) : (
          formatCents(i.price_cents)
        ),
    },
  ]
  const changed = Object.entries(draft).map(([product_id, v]) => ({ product_id, price_cents: parseMoney(v) }))
  const invalid = changed.some((c) => Number.isNaN(c.price_cents))
  const parsedNew = parseMoney(newPrice)

  return (
    <div className="flex flex-col gap-4">
      {canManage && (
        <div className="grid gap-3 rounded-card border border-line p-3 sm:grid-cols-[1fr_1fr_8rem_auto] sm:items-end">
          <TextField label="Buscar produto para incluir" placeholder="Nome ou código (2+ letras)" value={productQ} onChange={(e) => setProductQ(e.target.value)} />
          <SelectField
            label="Produto"
            value={productId}
            onChange={(e) => setProductId(e.target.value)}
            options={[{ value: '', label: products.isFetching ? 'Buscando…' : 'Selecione' }, ...(products.data?.rows ?? []).map((p) => ({ value: p.id, label: `${p.code} – ${p.name}` }))]}
          />
          <TextField label="Preço (R$)" inputMode="decimal" value={newPrice} onChange={(e) => setNewPrice(e.target.value)} />
          <Button variant="primary" disabled={!productId || parsedNew === null || Number.isNaN(parsedNew)} loading={save.isPending} onClick={() => save.mutate([{ product_id: productId, price_cents: parsedNew }])}>
            Incluir
          </Button>
        </div>
      )}
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="w-full max-w-sm">
          <TextField label="Filtrar itens da tabela" value={q} onChange={(e) => setQ(e.target.value)} />
        </div>
        {canManage && changed.length > 0 && (
          <Button variant="primary" disabled={invalid} loading={save.isPending} onClick={() => save.mutate(changed)}>
            Salvar {changed.length} alteração(ões)
          </Button>
        )}
      </div>
      <DataTable
        caption={`Preços da tabela ${table.name}`}
        columns={columns}
        rows={items.data?.rows}
        getRowKey={(i) => i.product_id}
        loading={items.isPending}
        error={items.isError ? toApiError(items.error).message : null}
        emptyTitle="Nenhum preço nesta tabela"
        emptyDescription="Sem preço aqui, vale o preço base do produto. Deixe o campo vazio para remover um item."
      />
    </div>
  )
}

export default function PriceTablesPage() {
  const client = useQueryClient()
  const canManage = can(useAuthStore((s) => s.user), 'products.manage')
  const tables = useQuery({ queryKey: ['price-tables'], queryFn: listPriceTables })
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const [editing, setEditing] = useState<PriceTable | null | 'new'>(null)
  const [removing, setRemoving] = useState<PriceTable | null>(null)
  const selected = tables.data?.find((t) => t.id === selectedId) ?? tables.data?.[0] ?? null

  const remove = useMutation({
    mutationFn: (t: PriceTable) => deletePriceTable(t.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['price-tables'] })
      setRemoving(null)
      setSelectedId(null)
    },
    onError: (e: unknown) => {
      toast.error('Não foi possível excluir', toApiError(e).details.is_default?.[0] ?? toApiError(e).message)
      setRemoving(null)
    },
  })

  return (
    <>
      <PageHeader
        title="Tabelas de preço"
        description="Preços diferentes por tabela (varejo, atacado, promoção). Item sem preço na tabela usa o preço base."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cadastros' }, { label: 'Tabelas de preço' }]}
        actions={canManage && <Button variant="primary" onClick={() => setEditing('new')}>Nova tabela</Button>}
      />
      <div className="grid gap-6 lg:grid-cols-[18rem_1fr]">
        <nav aria-label="Tabelas de preço" className="flex flex-col gap-2">
          {tables.data?.map((t) => (
            <div key={t.id} className={`rounded-card border p-3 ${selected?.id === t.id ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}>
              <button type="button" className="w-full text-left" onClick={() => setSelectedId(t.id)} aria-current={selected?.id === t.id}>
                <div className="flex items-center gap-2 font-medium">{t.name}{t.is_default && <Badge tone="accent">Padrão</Badge>}</div>
                <div className="text-xs text-muted">
                  {t.items_count} item(ns)
                  {(t.valid_from || t.valid_until) && ` · ${date(t.valid_from) ?? '…'} a ${date(t.valid_until) ?? '…'}`}
                </div>
              </button>
              {canManage && (
                <div className="mt-2 flex gap-2">
                  <Button size="sm" variant="ghost" onClick={() => setEditing(t)} aria-label={`Editar tabela ${t.name}`}>Editar</Button>
                  {!t.is_default && <Button size="sm" variant="ghost" onClick={() => setRemoving(t)} aria-label={`Excluir tabela ${t.name}`}>Excluir</Button>}
                </div>
              )}
            </div>
          ))}
        </nav>
        {selected && (
          <Section title={`Preços — ${selected.name}`}>
            <PriceItems key={selected.id} table={selected} canManage={canManage} />
          </Section>
        )}
      </div>
      <TableFormModal table={editing} onClose={() => setEditing(null)} />
      <ConfirmationDialog
        open={removing !== null}
        title="Excluir tabela de preço"
        description={`A tabela ${removing?.name ?? ''} e seus preços serão excluídos.`}
        confirmLabel="Excluir"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
