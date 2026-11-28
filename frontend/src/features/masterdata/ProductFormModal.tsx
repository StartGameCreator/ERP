import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { searchNcm } from '../fiscal/api'
import { toApiError } from '../../lib/api'
import { useDebounced } from '../../lib/useDebounced'
import { centsToField, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { listSupport, saveProduct } from './api'
import type { Category, Product, ProductInput, Unit } from './api'

const ORIGINS = [
  '0 – Nacional', '1 – Estrangeira (importação direta)', '2 – Estrangeira (mercado interno)', '3 – Nacional, conteúdo importado > 40% e ≤ 70%',
  '4 – Nacional, processos produtivos básicos', '5 – Nacional, conteúdo importado ≤ 40%', '6 – Estrangeira sem similar (importação direta)',
  '7 – Estrangeira sem similar (mercado interno)', '8 – Nacional, conteúdo importado > 70%',
]

// Tipo do item no SPED (registro 0200): define, entre outras coisas, crédito e inventário.
const SPED_ITEM_TYPES = [
  ['', 'Não informado'], ['00', '00 – Mercadoria para revenda'], ['01', '01 – Matéria-prima'], ['02', '02 – Embalagem'], ['03', '03 – Produto em processo'],
  ['04', '04 – Produto acabado'], ['05', '05 – Subproduto'], ['06', '06 – Produto intermediário'], ['07', '07 – Material de uso e consumo'],
  ['08', '08 – Ativo imobilizado'], ['09', '09 – Serviços'], ['10', '10 – Outros insumos'], ['99', '99 – Outras'],
]

export function ProductFormModal({ open, product, onClose }: { open: boolean; product: Product | null; onClose: () => void }) {
  return open ? <ProductForm key={product?.id ?? 'new'} product={product} onClose={onClose} /> : null
}

/** Produto ou serviço: identificação, unidade/categoria, preços (R$) e dados fiscais básicos. */
function ProductForm({ product, onClose }: { product: Product | null; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const units = useQuery({ queryKey: ['units'], queryFn: () => listSupport<Unit>('units') })
  const categories = useQuery({ queryKey: ['categories'], queryFn: () => listSupport<Category>('categories') })
  const [d, setD] = useState({
    type: product?.type ?? 'product',
    code: product?.code ?? '',
    name: product?.name ?? '',
    description: product?.description ?? '',
    unit_id: product?.unit_id ?? '',
    category_id: product?.category_id ?? '',
    barcode: product?.barcode ?? '',
    ncm: product?.ncm ?? '',
    cest: product?.cest ?? '',
    origin: String(product?.origin ?? 0),
    ex_tipi: product?.ex_tipi ?? '',
    sped_item_type: product?.sped_item_type ?? (product?.type === 'service' ? '09' : ''),
    class_trib: product?.class_trib ?? '',
    cost: centsToField(product?.cost_cents),
    price: centsToField(product?.price_cents),
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: keyof typeof d, v: string) => setD((s) => ({ ...s, [k]: v }))
  const cost = parseMoney(d.cost)
  const price = parseMoney(d.price)
  // Busca na tabela oficial de NCM (por código ou descrição) para sugerir enquanto digita.
  const ncmTerm = useDebounced(d.ncm.trim(), 300)
  const ncmOptions = useQuery({ queryKey: ['fiscal', 'ncm', ncmTerm], queryFn: () => searchNcm(ncmTerm), enabled: ncmTerm.length >= 2, staleTime: 60_000 })
  const ncmMatch = ncmOptions.data?.find((n) => n.code === d.ncm.replace(/\D/g, ''))
  const unitId = d.unit_id || units.data?.find((u) => u.code === 'UN')?.id || ''

  const mutation = useMutation({
    mutationFn: () => {
      const input: ProductInput = {
        type: d.type as Product['type'], code: d.code.trim(), name: d.name.trim(), description: d.description.trim() || null,
        unit_id: unitId, category_id: d.category_id || null, barcode: d.barcode.trim() || null, ncm: d.ncm.trim() || null,
        cest: d.cest.trim() || null, origin: Number(d.origin),
        ex_tipi: d.ex_tipi.trim() || null, sped_item_type: d.sped_item_type || null, class_trib: d.class_trib.trim() || null, cost_cents: cost, price_cents: price ?? 0,
      }
      return saveProduct(input, product?.id)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['products'] })
      toast.success(product ? 'Item atualizado' : 'Item cadastrado')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  const categoryOptions = (categories.data ?? []).filter((c) => c.active).map((c) => {
    const parent = categories.data?.find((p) => p.id === c.parent_id)
    return { value: c.id, label: parent ? `${parent.name} › ${c.name}` : c.name }
  }).sort((a, b) => a.label.localeCompare(b.label))

  return (
    <Modal
      open
      onClose={onClose}
      title={product ? 'Editar item' : 'Novo produto ou serviço'}
      size="lg"
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button type="submit" form={formId} variant="primary" loading={mutation.isPending} disabled={Number.isNaN(cost) || Number.isNaN(price) || price === null}>
            Salvar
          </Button>
        </>
      }
    >
      <form
        id={formId}
        noValidate
        className="flex flex-col gap-5"
        onSubmit={(e) => {
          e.preventDefault()
          setErrors({})
          mutation.mutate()
        }}
      >
        <div className="grid gap-4 sm:grid-cols-3">
          <SelectField label="Tipo" value={d.type} onChange={(e) => set('type', e.target.value)} options={[{ value: 'product', label: 'Produto' }, { value: 'service', label: 'Serviço' }]} />
          <TextField label="Código" value={d.code} error={errors.code} onChange={(e) => set('code', e.target.value)} />
          <SelectField
            label="Unidade"
            value={unitId}
            error={errors.unit_id}
            onChange={(e) => set('unit_id', e.target.value)}
            options={(units.data ?? []).filter((u) => u.active).map((u) => ({ value: u.id, label: `${u.code} – ${u.name}` }))}
          />
          <div className="sm:col-span-2">
            <TextField label="Nome" value={d.name} error={errors.name} onChange={(e) => set('name', e.target.value)} />
          </div>
          <SelectField label="Categoria" value={d.category_id} onChange={(e) => set('category_id', e.target.value)} options={[{ value: '', label: 'Sem categoria' }, ...categoryOptions]} />
          <TextField label="Preço de venda (R$)" inputMode="decimal" placeholder="0,00" value={d.price} error={errors.price_cents ?? (Number.isNaN(price) ? 'Use o formato 99,90.' : undefined)} onChange={(e) => set('price', e.target.value)} />
          <TextField label="Custo (R$)" inputMode="decimal" placeholder="0,00" value={d.cost} error={Number.isNaN(cost) ? 'Use o formato 99,90.' : undefined} onChange={(e) => set('cost', e.target.value)} />
          <TextField label="Código de barras (GTIN)" inputMode="numeric" value={d.barcode} error={errors.barcode} onChange={(e) => set('barcode', e.target.value)} />
        </div>
        {d.type === 'product' && (
          <fieldset className="grid gap-4 sm:grid-cols-3">
            <legend className="mb-2 text-sm font-medium">Dados fiscais (o cálculo de impostos vem no módulo Fiscal)</legend>
            <TextField label="NCM" list={`${formId}-ncm`} hint={ncmMatch?.description ?? '8 dígitos — digite o código ou parte da descrição'} value={d.ncm} error={errors.ncm} onChange={(e) => set('ncm', e.target.value)} />
            <datalist id={`${formId}-ncm`}>
              {(ncmOptions.data ?? []).map((n) => <option key={n.code} value={n.code}>{n.description}</option>)}
            </datalist>
            <TextField label="EX TIPI" inputMode="numeric" hint="Exceção da TIPI, se houver" value={d.ex_tipi} error={errors.ex_tipi} onChange={(e) => set('ex_tipi', e.target.value)} />
            <TextField label="CEST" inputMode="numeric" hint="7 dígitos" value={d.cest} error={errors.cest} onChange={(e) => set('cest', e.target.value)} />
            <SelectField label="Origem" value={d.origin} onChange={(e) => set('origin', e.target.value)} options={ORIGINS.map((label, i) => ({ value: String(i), label }))} />
            <SelectField label="Tipo do item (SPED)" value={d.sped_item_type} error={errors.sped_item_type} onChange={(e) => set('sped_item_type', e.target.value)} options={SPED_ITEM_TYPES.map(([value, label]) => ({ value, label }))} />
            <TextField label="cClassTrib (CBS/IBS)" inputMode="numeric" hint="6 dígitos — classificação da reforma tributária" value={d.class_trib} error={errors.class_trib} onChange={(e) => set('class_trib', e.target.value)} />
          </fieldset>
        )}
      </form>
    </Modal>
  )
}
