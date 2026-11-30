import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getSale, returnSale, saleAction, saveSale } from '../../features/trade/api'
import type { SalesOrder } from '../../features/trade/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import SalesEditorPage from './SalesEditorPage'
import { mockCatalogs } from './trade.mocks'

vi.mock('../../features/trade/api', async (original) => ({ ...(await original<typeof import('../../features/trade/api')>()), getSale: vi.fn(), saveSale: vi.fn(), saleAction: vi.fn(), returnSale: vi.fn() }))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listProducts: vi.fn(), listPeople: vi.fn(), listPriceTables: vi.fn(), listSupport: vi.fn(), getProductPrice: vi.fn() }))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const order = (status: string): SalesOrder => ({
  id: 'o1', type: 'order', number: 7, status, customer: { id: 'cust-ana', name: 'Ana Cliente' }, branch: { id: 'br1', name: 'Matriz' },
  issue_date: '2026-11-28', valid_until: null, total_cents: 6000, quote_id: null, price_table_id: null, payment_method_id: null, payment_term_id: null,
  subtotal_cents: 6000, discount_cents: 0, notes: null, confirmed_at: null, invoiced_at: null, canceled_at: null, returns: [],
  items: [{ product_id: 'prod-bolo', description: 'Bolo', quantity: '2.000', unit_price_cents: 3000, discount_cents: 0, total_cents: 6000, returned_quantity: '0.000' }],
})

const user = tenantUser(['sales.view', 'sales.manage', 'products.view', 'people.view', 'branches.view'])
const renderAt = (route: string) =>
  renderWithProviders(
    <Routes>
      <Route path="/sales/orders/new" element={<SalesEditorPage type="order" />} />
      <Route path="/sales/orders/:id" element={<SalesEditorPage type="order" />} />
    </Routes>,
    { user, route },
  )

describe('editor de pedido de venda', () => {
  beforeEach(() => {
    mockCatalogs()
    vi.mocked(saveSale).mockReset().mockResolvedValue(order('draft'))
    vi.mocked(saleAction).mockReset().mockResolvedValue(order('confirmed'))
    vi.mocked(returnSale).mockReset().mockResolvedValue({ id: 'r1', number: 1, total_cents: 3000 })
    vi.mocked(getSale).mockReset()
  })

  it('novo pedido: preço vem da tabela, totais ao vivo e salva os itens', async () => {
    const u = userEvent.setup()
    renderAt('/sales/orders/new')

    await screen.findByRole('option', { name: 'Ana Cliente' })
    await u.selectOptions(screen.getByLabelText('Cliente'), 'cust-ana')
    await u.type(screen.getByLabelText('Adicionar item'), 'bo')
    await u.click(await screen.findByRole('button', { name: /Bolo/ }))
    const qty = await screen.findByLabelText('Quantidade de Bolo')
    expect(screen.getByLabelText('Preço de Bolo')).toHaveValue('28,00')
    await u.clear(qty)
    await u.type(qty, '3')
    await u.type(screen.getByLabelText('Desconto no total (R$)'), '4')

    expect(screen.getByTestId('order-total')).toHaveTextContent(/R\$\s80,00/)
    await u.click(screen.getByRole('button', { name: 'Salvar rascunho' }))
    await waitFor(() =>
      expect(vi.mocked(saveSale).mock.calls[0]?.[0]).toMatchObject({
        type: 'order', branch_id: 'br1', customer_id: 'cust-ana', discount_cents: 400,
        items: [{ product_id: 'prod-bolo', quantity: '3', unit_price_cents: 2800, discount_cents: 0 }],
      }),
    )
  })

  it('pedido confirmado fica só leitura e oferece faturar com confirmação', async () => {
    vi.mocked(getSale).mockResolvedValue(order('confirmed'))
    const u = userEvent.setup()
    renderAt('/sales/orders/o1')

    expect(await screen.findByLabelText('Quantidade de Bolo')).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Salvar alterações' })).not.toBeInTheDocument()
    await u.click(screen.getByRole('button', { name: 'Faturar' }))
    const dialog = screen.getByRole('dialog', { name: 'Faturar' })
    expect(dialog).toHaveTextContent('Faturar dá baixa no estoque.')
    await u.click(within(dialog).getByRole('button', { name: 'Faturar' }))

    await waitFor(() => expect(saleAction).toHaveBeenCalledWith('o1', 'invoice'))
  })

  it('pedido faturado registra devolução parcial', async () => {
    vi.mocked(getSale).mockResolvedValue(order('invoiced'))
    const u = userEvent.setup()
    renderAt('/sales/orders/o1')

    await u.click(await screen.findByRole('button', { name: 'Devolução' }))
    const dialog = screen.getByRole('dialog', { name: 'Devolução do pedido 7' })
    expect(dialog).toHaveTextContent('pode devolver até 2')
    await u.type(within(dialog).getByLabelText('Devolver de Bolo'), '1')
    await u.type(within(dialog).getByLabelText('Motivo da devolução'), 'Avariado')
    await u.click(within(dialog).getByRole('button', { name: 'Registrar devolução' }))

    await waitFor(() => expect(returnSale).toHaveBeenCalledWith('o1', { reason: 'Avariado', items: [{ product_id: 'prod-bolo', quantity: '1' }] }))
  })

  it('erro de saldo ao confirmar aparece para o usuário', async () => {
    vi.mocked(getSale).mockResolvedValue(order('draft'))
    vi.mocked(saleAction).mockRejectedValue(new (await import('../../lib/api')).ApiError('Saldo insuficiente de "Bolo": disponível 1, necessário 2.', 'INSUFFICIENT_STOCK', 422))
    const { useToastStore } = await import('../../stores/toastStore')
    const u = userEvent.setup()
    renderAt('/sales/orders/o1')

    await u.click(await screen.findByRole('button', { name: 'Confirmar pedido' }))
    await u.click(within(screen.getByRole('dialog', { name: 'Confirmar pedido' })).getByRole('button', { name: 'Confirmar pedido' }))

    await waitFor(() => expect(useToastStore.getState().toasts.at(-1)?.description).toBe('Saldo insuficiente de "Bolo": disponível 1, necessário 2.'))
  })
})
