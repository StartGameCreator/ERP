import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { adjustStock, getStockSettings, listBalances, saveStockSettings } from '../../features/trade/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import StockPage from './StockPage'
import { mockCatalogs } from './trade.mocks'

vi.mock('../../features/trade/api', async (original) => ({
  ...(await original<typeof import('../../features/trade/api')>()),
  listBalances: vi.fn(), listMovements: vi.fn(), adjustStock: vi.fn(), countStock: vi.fn(), transferStock: vi.fn(), getStockSettings: vi.fn(), saveStockSettings: vi.fn(),
}))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listProducts: vi.fn(), listPeople: vi.fn(), listPriceTables: vi.fn(), listSupport: vi.fn(), getProductPrice: vi.fn() }))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

describe('tela de estoque', () => {
  beforeEach(() => {
    mockCatalogs()
    vi.mocked(getStockSettings).mockReset().mockResolvedValue({ allow_negative_stock: false })
    vi.mocked(saveStockSettings).mockReset().mockResolvedValue({ allow_negative_stock: true })
    vi.mocked(adjustStock).mockReset().mockResolvedValue({ balance_after: '12.000' })
    vi.mocked(listBalances).mockReset().mockResolvedValue({
      rows: [{ branch: { id: 'br1', name: 'Matriz' }, product: { id: 'prod-bolo', code: 'BOLO', name: 'Bolo', unit: 'UN' }, quantity: '10.000', reserved: '3.000', available: '7.000', cost_cents: 1000 }],
    })
  })

  it('mostra físico, reservado e disponível por filial', async () => {
    renderWithProviders(<StockPage />, { user: tenantUser(['stock.view']) })

    const table = await screen.findByRole('table', { name: 'Saldos de estoque' })
    expect(within(table).getByText('10 UN')).toBeInTheDocument()
    expect(within(table).getByText('3')).toBeInTheDocument()
    expect(within(table).getByText('7')).toBeInTheDocument()
    expect(screen.getByText('Negativo bloqueado')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Ajuste' })).not.toBeInTheDocument()
  })

  it('ajuste exige motivo e lança no histórico', async () => {
    const user = userEvent.setup()
    renderWithProviders(<StockPage />, { user: tenantUser(['stock.view', 'stock.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Ajuste' }))
    const dialog = screen.getByRole('dialog', { name: 'Ajuste de estoque' })
    await user.type(within(dialog).getByLabelText('Produto'), 'bo')
    await user.click(await within(dialog).findByRole('button', { name: /Bolo/ }))
    await user.type(within(dialog).getByLabelText('Quantidade (UN)'), '2')
    expect(within(dialog).getByRole('button', { name: 'Lançar' })).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Motivo (obrigatório)'), 'Achado no depósito')
    await user.click(within(dialog).getByRole('button', { name: 'Lançar' }))

    await waitFor(() => expect(adjustStock).toHaveBeenCalledWith({ branch_id: 'br1', product_id: 'prod-bolo', direction: 'in', quantity: '2', notes: 'Achado no depósito' }))
  })

  it('quem gerencia configurações permite estoque negativo', async () => {
    const user = userEvent.setup()
    renderWithProviders(<StockPage />, { user: tenantUser(['stock.view', 'settings.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Permitir negativo' }))

    await waitFor(() => expect(vi.mocked(saveStockSettings).mock.calls[0]?.[0]).toBe(true))
  })
})
