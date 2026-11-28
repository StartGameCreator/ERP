import type { ReactNode } from 'react'
import { Button } from './Button'
import { EmptyState, ErrorState, LoadingState } from './States'

export interface Column<T> {
  key: string
  header: string
  render: (row: T) => ReactNode
  className?: string
}

interface PaginationProps {
  page: number
  lastPage: number
  total: number
  onPageChange: (page: number) => void
}

interface DataTableProps<T> {
  caption: string
  columns: Column<T>[]
  rows: T[] | undefined
  getRowKey: (row: T) => string
  loading?: boolean
  error?: string | null
  onRetry?: () => void
  emptyTitle?: string
  emptyDescription?: string
  pagination?: PaginationProps
}

export function DataTable<T>({
  caption,
  columns,
  rows,
  getRowKey,
  loading = false,
  error = null,
  onRetry,
  emptyTitle = 'Nada por aqui',
  emptyDescription,
  pagination,
}: DataTableProps<T>) {
  let body: ReactNode
  if (loading) body = <LoadingState label="Carregando dados…" />
  else if (error) body = <ErrorState message={error} onRetry={onRetry} />
  else if (!rows || rows.length === 0) body = <EmptyState title={emptyTitle} description={emptyDescription} />
  else {
    body = (
      <div className="overflow-x-auto">
        <table className="w-full min-w-[40rem] text-left text-sm">
          <caption className="sr-only">{caption}</caption>
          <thead className="border-b border-line bg-surface-2 text-xs uppercase text-muted">
            <tr>
              {columns.map((c) => (
                <th key={c.key} scope="col" className="px-4 py-3 font-medium">
                  {c.header}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={getRowKey(row)} className="border-b border-line last:border-0 hover:bg-surface-2">
                {columns.map((c) => (
                  <td key={c.key} className={c.className ?? 'px-4 py-3'}>
                    {c.render(row)}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    )
  }

  return (
    <div className="overflow-hidden rounded-card border border-line bg-surface shadow-card">
      {body}
      {pagination && !loading && !error && rows && rows.length > 0 && (
        <nav aria-label="Paginação" className="flex items-center justify-between gap-2 border-t border-line px-4 py-3 text-sm">
          <span className="text-muted">
            Página {pagination.page} de {pagination.lastPage} · {pagination.total} registros
          </span>
          <div className="flex gap-2">
            <Button size="sm" disabled={pagination.page <= 1} onClick={() => pagination.onPageChange(pagination.page - 1)}>
              Anterior
            </Button>
            <Button
              size="sm"
              disabled={pagination.page >= pagination.lastPage}
              onClick={() => pagination.onPageChange(pagination.page + 1)}
            >
              Próxima
            </Button>
          </div>
        </nav>
      )}
    </div>
  )
}
