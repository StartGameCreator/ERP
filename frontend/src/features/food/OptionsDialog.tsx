import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { formatCents } from '../../lib/money'
import { productOptions } from './api'
import type { MenuProduct } from './api'

/** Escolha de opções/adicionais do produto (mínimo e máximo por grupo), quantidade e observação. */
export function OptionsDialog({ product, onAdd, onClose }: { product: MenuProduct; onAdd: (modifierIds: string[], quantity: number, notes: string) => void; onClose: () => void }) {
  const groups = useQuery({ queryKey: ['food', 'options', product.id], queryFn: () => productOptions(product.id) })
  const [picked, setPicked] = useState<Record<string, string[]>>({})
  const [quantity, setQuantity] = useState('1')
  const [notes, setNotes] = useState('')
  const list = groups.data ?? []
  const ok = list.every((g) => (picked[g.id]?.length ?? 0) >= g.min_choices && (picked[g.id]?.length ?? 0) <= g.max_choices) && Number(quantity) > 0
  const extra = list.flatMap((g) => g.options.filter((o) => picked[g.id]?.includes(o.id))).reduce((sum, o) => sum + o.price_cents, 0)
  const toggle = (groupId: string, optionId: string, single: boolean) => setPicked((s) => {
    const current = s[groupId] ?? []
    if (single) return { ...s, [groupId]: [optionId] }
    return { ...s, [groupId]: current.includes(optionId) ? current.filter((x) => x !== optionId) : [...current, optionId] }
  })
  return (
    <Modal open onClose={onClose} title={product.name} footer={(
      <>
        <Button onClick={onClose}>Voltar</Button>
        <Button variant="primary" disabled={!ok} onClick={() => onAdd(Object.values(picked).flat(), Number(quantity), notes)}>Adicionar · {formatCents((product.price_cents + extra) * (Number(quantity) || 0))}</Button>
      </>
    )}>
      <div className="flex flex-col gap-4">
        {list.map((g) => (
          <fieldset key={g.id} className="flex flex-col gap-1">
            <legend className="mb-1 text-sm font-medium">{g.name} <span className="text-xs text-muted">({g.min_choices === g.max_choices ? `escolha ${g.min_choices}` : `${g.min_choices} a ${g.max_choices}`})</span></legend>
            {g.options.map((o) => (
              <label key={o.id} className="flex items-center gap-2 text-sm">
                <input type={g.max_choices === 1 ? 'radio' : 'checkbox'} name={g.id} checked={picked[g.id]?.includes(o.id) ?? false} onChange={() => toggle(g.id, o.id, g.max_choices === 1)} />
                {o.name}{o.price_cents > 0 && <span className="text-muted">+ {formatCents(o.price_cents)}</span>}
              </label>
            ))}
          </fieldset>
        ))}
        <div className="grid grid-cols-2 gap-3">
          <TextField label="Quantidade" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value.replace(',', '.'))} />
          <TextField label="Observação" placeholder="Ex.: sem cebola" value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>
      </div>
    </Modal>
  )
}
