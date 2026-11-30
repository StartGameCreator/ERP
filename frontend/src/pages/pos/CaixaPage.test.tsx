import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError } from 'axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { posBootstrap, posCatalog, posSell, posSync } from '../../features/pos/api'
import type { PosBootstrap } from '../../features/pos/api'
import { pendingSales } from '../../features/pos/offlineQueue'
import { memoryStore, offlineStore, setOfflineStore } from '../../features/pos/offlineStore'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import CaixaPage from './CaixaPage'

vi.mock('../../features/pos/api', async (original) => ({ ...(await original<typeof import('../../features/pos/api')>()), posBootstrap: vi.fn(), posCatalog: vi.fn(), posSell: vi.fn(), posSync: vi.fn() }))

const cashier = { ...tenantUser(['pos.sell']), modules: ['pdv'] }
const boot: PosBootstrap = {
  company: { name: 'Padaria Sol', legal_name: 'Sol LTDA', document: null }, branches: [{ id: 'b1', name: 'Matriz', uf: 'GO', nfce_ready: false }],
  payment_methods: [{ id: 'cash', name: 'Dinheiro', type: 'cash' }, { id: 'pix', name: 'Pix', type: 'pix' }],
  cash_sessions: [{ id: 's1', account_id: 'a', account: { name: 'Caixa 1', branch_id: null }, opened_at: null }], requires_cash_session: true, fiscal: false, quick_products: [],
}
const bolo = { product_id: 'p2', code: 'BOLO', name: 'Bolo', barcode: '789', unit: 'UN', decimals: 0, unit_price_cents: 3000, quantity: '1', discount_cents: 0 }
const offline = new AxiosError('Network Error', 'ERR_NETWORK')

describe('Caixa off-line (SEUPDV)', () => {
  beforeEach(() => {
    localStorage.clear()
    setOfflineStore(memoryStore())
    vi.mocked(posSync).mockResolvedValue({ results: [] })
    Object.defineProperty(navigator, 'onLine', { configurable: true, get: () => true })
  })

  it('caiu a rede no meio da venda: a venda fica guardada para enviar depois', async () => {
    vi.mocked(posBootstrap).mockResolvedValue(boot)
    vi.mocked(posCatalog).mockResolvedValue({ generated_at: '2026-12-07T12:00:00Z', products: [bolo] })
    vi.mocked(posSell).mockRejectedValue(offline)
    const user = userEvent.setup()
    renderWithProviders(<CaixaPage />, { user: cashier })

    await user.type(await screen.findByLabelText('Código, código de barras ou nome'), '2*789{Enter}')
    expect(screen.getByTestId('caixa-total')).toHaveTextContent(/R\$\s60,00/)
    await user.click(screen.getByRole('button', { name: 'Pagar' }))
    await screen.findByRole('dialog', { name: 'Pagamento' })
    await user.click(screen.getByRole('button', { name: /\+ R\$\s100,00/ })) // nota de R$ 100 em dinheiro
    await user.click(screen.getByRole('button', { name: 'Finalizar venda' }))

    expect(await screen.findByText('Venda guardada (será enviada)')).toBeInTheDocument()
    expect(screen.getByTestId('caixa-change')).toHaveTextContent(/R\$\s40,00/)
    const queued = await pendingSales()
    expect(queued).toHaveLength(1)
    expect(queued[0].sale).toMatchObject({ branch_id: 'b1', cash_session_id: 's1', items: [{ product_id: 'p2', quantity: '2', discount_cents: 0 }], payments: [{ payment_method_id: 'cash', amount_cents: 10000 }] })
    expect(await screen.findByText('1 a enviar')).toBeInTheDocument()
  })

  it('sem internet ao abrir: usa o que está guardado, avisa e não oferece Pix', async () => {
    Object.defineProperty(navigator, 'onLine', { configurable: true, get: () => false })
    await offlineStore().set('boot', boot)
    await offlineStore().set('catalog', [bolo])
    vi.mocked(posBootstrap).mockRejectedValue(offline)
    vi.mocked(posCatalog).mockRejectedValue(offline)
    const user = userEvent.setup()
    renderWithProviders(<CaixaPage />, { user: cashier })

    expect(await screen.findByText(/as vendas ficam guardadas neste aparelho/)).toBeInTheDocument()
    expect(screen.getByText('Off-line')).toBeInTheDocument()
    await user.type(screen.getByLabelText('Código, código de barras ou nome'), 'bolo{Enter}')
    await user.click(screen.getByRole('button', { name: 'Pagar' }))
    await screen.findByRole('dialog', { name: 'Pagamento' })
    expect(screen.queryByRole('button', { name: 'Pix' })).not.toBeInTheDocument()
    expect(posSell).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.getByText(/1 produto\(s\) no aparelho/)).toBeInTheDocument())
  })
})
