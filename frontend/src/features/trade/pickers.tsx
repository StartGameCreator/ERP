import { useQuery } from '@tanstack/react-query'
import { Search } from 'lucide-react'
import { useId, useState } from 'react'
import { listProducts } from '../masterdata/api'
import type { Product } from '../masterdata/api'
import { formatCents } from '../../lib/money'
import { useDebounced } from '../../lib/useDebounced'

/** Busca de produto por nome/código/código de barras; ao escolher, chama onPick. */
export function ProductPicker({ onPick, label = 'Adicionar item', onlyProducts = false }: { onPick: (p: Product) => void; label?: string; onlyProducts?: boolean }) {
  const id = useId()
  const [q, setQ] = useState('')
  const search = useDebounced(q)
  const results = useQuery({
    queryKey: ['products', 'picker', search, onlyProducts],
    queryFn: async () => (await listProducts({ q: search, per_page: 10, ...(onlyProducts && { type: 'product' }) })).rows.filter((p) => p.active),
    enabled: search.trim().length >= 2,
  })

  return (
    <div className="relative">
      <label htmlFor={id} className="mb-1.5 block text-sm font-medium">{label}</label>
      <div className="relative">
        <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
        <input
          id={id}
          type="search"
          role="combobox"
          aria-expanded={(results.data?.length ?? 0) > 0}
          aria-controls={`${id}-list`}
          placeholder="Nome, código ou código de barras (2+ letras)"
          value={q}
          onChange={(e) => setQ(e.target.value)}
          className="h-10 w-full rounded-ctl border border-line bg-surface pl-9 pr-3 text-sm"
        />
      </div>
      {search.trim().length >= 2 && (
        <ul id={`${id}-list`} role="listbox" aria-label="Produtos encontrados" className="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-ctl border border-line bg-surface shadow-flyout">
          {results.isFetching && <li className="px-3 py-2 text-sm text-muted">Buscando…</li>}
          {!results.isFetching && results.data?.length === 0 && <li className="px-3 py-2 text-sm text-muted">Nada encontrado.</li>}
          {results.data?.map((p) => (
            <li key={p.id} role="option" aria-selected={false}>
              <button
                type="button"
                className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-surface-2"
                onClick={() => {
                  onPick(p)
                  setQ('')
                }}
              >
                <span><code className="mr-2 text-xs text-muted">{p.code}</code>{p.name}</span>
                <span className="text-muted">{formatCents(p.price_cents)} / {p.unit_code}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
