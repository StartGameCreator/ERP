import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { DataTable } from './DataTable'
import type { Column } from './DataTable'

interface Row {
  id: string
  name: string
}
const columns: Column<Row>[] = [{ key: 'name', header: 'Nome', render: (r) => r.name }]
const common = { caption: 'Pessoas', columns, getRowKey: (r: Row) => r.id }

describe('DataTable', () => {
  it('mostra as linhas', () => {
    render(<DataTable {...common} rows={[{ id: '1', name: 'Ana' }, { id: '2', name: 'Bia' }]} />)
    expect(screen.getByRole('table', { name: 'Pessoas' })).toBeInTheDocument()
    expect(screen.getByText('Bia')).toBeInTheDocument()
  })

  it('estado de carregamento, vazio e erro', async () => {
    const retry = vi.fn()
    const { rerender } = render(<DataTable {...common} rows={undefined} loading />)
    expect(screen.getByRole('status')).toBeInTheDocument()

    rerender(<DataTable {...common} rows={[]} emptyTitle="Sem registros" />)
    expect(screen.getByText('Sem registros')).toBeInTheDocument()

    rerender(<DataTable {...common} rows={undefined} error="Falhou" onRetry={retry} />)
    await userEvent.click(screen.getByRole('button', { name: 'Tentar novamente' }))
    expect(retry).toHaveBeenCalled()
  })

  it('paginação chama onPageChange', async () => {
    const onPageChange = vi.fn()
    render(
      <DataTable
        {...common}
        rows={[{ id: '1', name: 'Ana' }]}
        pagination={{ page: 1, lastPage: 3, total: 50, onPageChange }}
      />,
    )
    expect(screen.getByRole('button', { name: 'Anterior' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: 'Próxima' }))
    expect(onPageChange).toHaveBeenCalledWith(2)
  })
})
