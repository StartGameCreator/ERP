import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import type { Product } from '../masterdata/api'
import { adjustStock, countStock, transferStock } from './api'
import { useBranches } from './hooks'
import { ProductPicker } from './pickers'

type Kind = 'adjust' | 'count' | 'transfer'
const TITLES: Record<Kind, string> = { adjust: 'Ajuste de estoque', count: 'Inventário (contagem)', transfer: 'Transferência entre filiais' }

interface Line { product: Product; quantity: string }

function errorText(e: unknown): string {
  const error = toApiError(e)
  return Object.values(error.details)[0]?.[0] ?? error.message
}

/** Ajuste manual, inventário por contagem e transferência — todos geram movimentos no histórico. */
export function StockActionModal({ kind, onClose }: { kind: Kind | null; onClose: () => void }) {
  return kind ? <StockAction key={kind} kind={kind} onClose={onClose} /> : null
}

function StockAction({ kind, onClose }: { kind: Kind; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const branches = useBranches()
  const [branchId, setBranchId] = useState('')
  const [toBranchId, setToBranchId] = useState('')
  const [direction, setDirection] = useState<'in' | 'out'>('in')
  const [notes, setNotes] = useState('')
  const [lines, setLines] = useState<Line[]>([])
  const [error, setError] = useState<string | null>(null)
  const from = branchId || branches.data?.[0]?.id || ''

  const mutation = useMutation({
    mutationFn: async () => {
      if (kind === 'adjust') {
        const line = lines[0]!
        return adjustStock({ branch_id: from, product_id: line.product.id, direction, quantity: line.quantity, notes })
      }
      if (kind === 'count') return countStock({ branch_id: from, notes: notes || undefined, items: lines.map((l) => ({ product_id: l.product.id, counted: l.quantity })) })
      return transferStock({ from_branch_id: from, to_branch_id: toBranchId, notes: notes || undefined, items: lines.map((l) => ({ product_id: l.product.id, quantity: l.quantity })) })
    },
    onSuccess: (result) => {
      void client.invalidateQueries({ queryKey: ['stock'] })
      toast.success(TITLES[kind], kind === 'count' ? `${(result as { adjusted: number }).adjusted} item(ns) com diferença lançada.` : 'Lançado no histórico.')
      onClose()
    },
    onError: (e: unknown) => setError(errorText(e)),
  })

  const addLine = (product: Product) => {
    if (product.type !== 'product') return toast.error('Serviços não têm estoque')
    setLines((ls) => (kind === 'adjust' ? [{ product, quantity: '' }] : ls.some((l) => l.product.id === product.id) ? ls : [...ls, { product, quantity: '' }]))
  }
  const ready = from && lines.length > 0 && lines.every((l) => l.quantity.trim() !== '') && (kind !== 'adjust' || notes.trim() !== '') && (kind !== 'transfer' || (toBranchId && toBranchId !== from))
  const branchOptions = (branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))

  return (
    <Modal
      open
      onClose={onClose}
      title={TITLES[kind]}
      size="lg"
      footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={!ready} loading={mutation.isPending}>Lançar</Button></>}
    >
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}>
        {error && <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p>}
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label={kind === 'transfer' ? 'De (filial de origem)' : 'Filial'} value={from} onChange={(e) => setBranchId(e.target.value)} options={branchOptions} />
          {kind === 'transfer' && (
            <SelectField label="Para (filial de destino)" value={toBranchId} onChange={(e) => setToBranchId(e.target.value)} options={[{ value: '', label: 'Selecione' }, ...branchOptions.filter((b) => b.value !== from)]} />
          )}
          {kind === 'adjust' && (
            <SelectField label="Tipo de ajuste" value={direction} onChange={(e) => setDirection(e.target.value as 'in' | 'out')} options={[{ value: 'in', label: 'Entrada (+)' }, { value: 'out', label: 'Saída (−)' }]} />
          )}
        </div>
        <ProductPicker onPick={addLine} onlyProducts label={kind === 'adjust' ? 'Produto' : 'Adicionar produto'} />
        {lines.length > 0 && (
          <ul className="flex flex-col gap-2" aria-label="Itens">
            {lines.map((l, i) => (
              <li key={l.product.id} className="flex items-end gap-3">
                <span className="flex-1 pb-2 text-sm"><code className="mr-2 text-xs text-muted">{l.product.code}</code>{l.product.name}</span>
                <div className="w-40">
                  <TextField
                    label={kind === 'count' ? `Contado (${l.product.unit_code})` : `Quantidade (${l.product.unit_code})`}
                    inputMode="decimal"
                    value={l.quantity}
                    onChange={(e) => setLines((ls) => ls.map((x, j) => (j === i ? { ...x, quantity: e.target.value } : x)))}
                  />
                </div>
                <Button variant="ghost" aria-label={`Remover ${l.product.name}`} onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}>
                  <Trash2 className="size-4" aria-hidden="true" />
                </Button>
              </li>
            ))}
          </ul>
        )}
        <TextField label={kind === 'adjust' ? 'Motivo (obrigatório)' : 'Observação'} value={notes} maxLength={255} onChange={(e) => setNotes(e.target.value)} />
        {kind === 'count' && <p className="text-xs text-muted">Informe o que foi contado; o sistema lança só a diferença em relação ao saldo atual.</p>}
      </form>
    </Modal>
  )
}
