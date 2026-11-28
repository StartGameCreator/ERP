import { Search, X } from 'lucide-react'

interface SearchInputProps {
  value: string
  onChange: (value: string) => void
  label?: string
  placeholder?: string
}

export function SearchInput({ value, onChange, label = 'Pesquisar', placeholder = 'Pesquisar…' }: SearchInputProps) {
  return (
    <div className="relative">
      <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
      <input
        type="search"
        aria-label={label}
        value={value}
        placeholder={placeholder}
        onChange={(e) => onChange(e.target.value)}
        className="h-10 w-full rounded-ctl border border-line bg-surface pl-9 pr-9 text-sm placeholder:text-muted hover:bg-surface-2 [&::-webkit-search-cancel-button]:hidden"
      />
      {value && (
        <button
          type="button"
          aria-label="Limpar pesquisa"
          onClick={() => onChange('')}
          className="absolute right-2 top-1/2 -translate-y-1/2 rounded-ctl p-1 text-muted hover:bg-surface-2"
        >
          <X className="size-4" aria-hidden="true" />
        </button>
      )}
    </div>
  )
}
