import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { SearchInput } from '../../components/ui/SearchInput'
import { deleteProduct, listProducts } from '../../features/masterdata/api'
import type { Product } from '../../features/masterdata/api'
import { ImportModal } from '../../features/masterdata/ImportModal'
import { ProductFormModal } from '../../features/masterdata/ProductFormModal'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

export default function ProductsPage() {
  const client = useQueryClient()
  const canManage = can(useAuthStore((s) => s.user), 'products.manage')
  const [q, setQ] = useState('')
  const [type, setType] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Product | null>(null)
  const [creating, setCreating] = useState(false)
  const [importing, setImporting] = useState(false)
  const [removing, setRemoving] = useState<Product | null>(null)
  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['products', { search, type, page }], queryFn: () => listProducts({ q: search, type, page }) })
  const pagination = query.data?.pagination

  const remove = useMutation({
    mutationFn: (p: Product) => deleteProduct(p.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['products'] })
      toast.success('Item excluído')
      setRemoving(null)
    },
    onError: (e: unknown) => toast.error('Não foi possível excluir', toApiError(e).message),
  })

  const columns: Column<Product>[] = [
    { key: 'code', header: 'Código', render: (p) => <code className="text-xs">{p.code}</code> },
    {
      key: 'name',
      header: 'Item',
      render: (p) => (
        <div className="flex items-center gap-2">
          <span className="font-medium">{p.name}</span>
          {p.type === 'service' && <Badge>Serviço</Badge>}
        </div>
      ),
    },
    { key: 'category', header: 'Categoria', render: (p) => p.category_name ?? '—' },
    { key: 'unit', header: 'Un.', render: (p) => p.unit_code ?? '—' },
    { key: 'price', header: 'Preço', render: (p) => formatCents(p.price_cents) },
    {
      key: 'actions',
      header: 'Ações',
      render: (p) =>
        canManage ? (
          <div className="flex gap-2">
            <Button size="sm" onClick={() => setEditing(p)} aria-label={`Editar ${p.name}`}>Editar</Button>
            <Button size="sm" variant="ghost" onClick={() => setRemoving(p)} aria-label={`Excluir ${p.name}`}>Excluir</Button>
          </div>
        ) : null,
    },
  ]

  return (
    <>
      <PageHeader
        title="Produtos e serviços"
        description="Itens vendidos ou comprados pela empresa, com preço base e dados fiscais."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cadastros' }, { label: 'Produtos e serviços' }]}
        actions={
          canManage && (
            <div className="flex gap-2">
              <Button onClick={() => setImporting(true)}>Importar CSV</Button>
              <Button variant="primary" onClick={() => setCreating(true)}>Novo item</Button>
            </div>
          )
        }
      />
      <div className="mb-4 grid max-w-2xl gap-3 sm:grid-cols-[1fr_12rem] sm:items-end">
        <SearchInput label="Pesquisar item" placeholder="Nome, código ou código de barras…" value={q} onChange={(v) => { setQ(v); setPage(1) }} />
        <SelectField label="Tipo" value={type} onChange={(e) => { setType(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todos' }, { value: 'product', label: 'Produtos' }, { value: 'service', label: 'Serviços' }]} />
      </div>
      <DataTable
        caption="Produtos e serviços"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(p) => p.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum item cadastrado"
        emptyDescription="Cadastre um a um ou importe uma planilha CSV."
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <ProductFormModal open={creating || editing !== null} product={editing} onClose={() => { setCreating(false); setEditing(null) }} />
      <ImportModal entity="products" open={importing} onClose={() => setImporting(false)} />
      <ConfirmationDialog
        open={removing !== null}
        title="Excluir item"
        description={`O item ${removing?.name ?? ''} será excluído.`}
        confirmLabel="Excluir"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
