import type { FormEvent, ReactNode } from 'react'
import { Button } from './Button'

interface FilterPanelProps {
  children: ReactNode
  onApply: () => void
  onClear: () => void
}

export function FilterPanel({ children, onApply, onClear }: FilterPanelProps) {
  const submit = (e: FormEvent) => {
    e.preventDefault()
    onApply()
  }
  return (
    <form
      onSubmit={submit}
      aria-label="Filtros"
      className="grid gap-4 rounded-card border border-line bg-surface p-4 shadow-card sm:grid-cols-2 lg:grid-cols-4"
    >
      {children}
      <div className="flex items-end gap-2 sm:col-span-2 lg:col-span-4 lg:justify-end">
        <Button onClick={onClear}>Limpar</Button>
        <Button type="submit" variant="primary">
          Aplicar filtros
        </Button>
      </div>
    </form>
  )
}
