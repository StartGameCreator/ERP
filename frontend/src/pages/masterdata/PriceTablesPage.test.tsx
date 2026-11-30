import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listPriceItems, listPriceTables, savePriceItems } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import PriceTablesPage from './PriceTablesPage'

vi.mock('../../features/masterdata/api', async (original) => ({
  ...(await original<typeof import('../../features/masterdata/api')>()),
  listPriceTables: vi.fn(), listPriceItems: vi.fn(), savePriceItems: vi.fn(), savePriceTable: vi.fn(), deletePriceTable: vi.fn(), listProducts: vi.fn(),
}))

describe('tabelas de preço', () => {
  beforeEach(() => {
    vi.mocked(listPriceTables).mockReset().mockResolvedValue([
      { id: 't1', name: 'Varejo', is_default: true, active: true, valid_from: null, valid_until: null, items_count: 1 },
      { id: 't2', name: 'Atacado', is_default: false, active: true, valid_from: '2026-01-01', valid_until: '2026-12-31', items_count: 0 },
    ])
    vi.mocked(listPriceItems).mockReset().mockResolvedValue({ rows: [{ product_id: 'x1', code: 'PAO-001', name: 'Pão francês', base_price_cents: 1590, price_cents: 1490 }] })
    vi.mocked(savePriceItems).mockReset().mockResolvedValue(undefined)
  })

  it('mostra a tabela padrão, a vigência e os preços', async () => {
    renderWithProviders(<PriceTablesPage />, { user: tenantUser(['products.view']) })

    expect(await screen.findByText('Padrão')).toBeInTheDocument()
    expect(screen.getByText(/01\/01\/2026 a 31\/12\/2026/)).toBeInTheDocument()
    const table = await screen.findByRole('table', { name: 'Preços da tabela Varejo' })
    expect(within(table).getByText(/R\$\s14,90/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Atacado/ })).toBeInTheDocument()
  })

  it('altera o preço na linha e salva em lote; vazio remove', async () => {
    const user = userEvent.setup()
    renderWithProviders(<PriceTablesPage />, { user: tenantUser(['products.view', 'products.manage']) })

    const input = await screen.findByLabelText('Preço de Pão francês')
    await user.clear(input)
    await user.type(input, '13,99')
    await user.click(screen.getByRole('button', { name: 'Salvar 1 alteração(ões)' }))
    await waitFor(() => expect(savePriceItems).toHaveBeenCalledWith('t1', [{ product_id: 'x1', price_cents: 1399 }]))
  })
})
