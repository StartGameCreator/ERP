import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getPurchase, purchaseAction, savePurchase } from '../../features/trade/api'
import type { PurchaseOrder } from '../../features/trade/api'
import { listPeople } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import PurchaseEditorPage from './PurchaseEditorPage'
import { mockCatalogs } from './trade.mocks'

vi.mock('../../features/trade/api', async (original) => ({ ...(await original<typeof import('../../features/trade/api')>()), getPurchase: vi.fn(), savePurchase: vi.fn(), purchaseAction: vi.fn(), returnPurchase: vi.fn() }))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listProducts: vi.fn(), listPeople: vi.fn(), listPriceTables: vi.fn(), listSupport: vi.fn(), getProductPrice: vi.fn() }))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const purchase: PurchaseOrder = {
  id: 'po1', number: 3, status: 'sent', supplier: { id: 'sup', name: 'Moinho' }, branch: { id: 'br1', name: 'Matriz' }, issue_date: '2026-11-28',
  expected_date: null, total_cents: 10000, payment_term_id: null, notes: null, received_at: null, returns: [],
  items: [{ product_id: 'prod-bolo', description: 'Bolo', quantity: '10.000', unit_cost_cents: 1000, total_cents: 10000, returned_quantity: '0.000' }],
}
const user = tenantUser(['purchases.view', 'purchases.manage', 'products.view', 'people.view', 'branches.view'])

describe('editor de compra', () => {
  beforeEach(() => {
    mockCatalogs()
    vi.mocked(listPeople).mockResolvedValue({ rows: [{ id: 'sup', name: 'Moinho', trade_name: null } as never] })
    vi.mocked(savePurchase).mockReset().mockResolvedValue(purchase)
    vi.mocked(purchaseAction).mockReset().mockResolvedValue({ ...purchase, status: 'received' })
    vi.mocked(getPurchase).mockReset().mockResolvedValue(purchase)
  })

  it('nova compra usa o custo atual do produto e salva', async () => {
    const u = userEvent.setup()
    renderWithProviders(<Routes><Route path="/purchases/new" element={<PurchaseEditorPage />} /></Routes>, { user, route: '/purchases/new' })

    await screen.findByRole('option', { name: 'Moinho' })
    await u.selectOptions(screen.getByLabelText('Fornecedor'), 'sup')
    await u.type(screen.getByLabelText('Adicionar item'), 'bo')
    await u.click(await screen.findByRole('button', { name: /Bolo/ }))
    expect(screen.getByLabelText('Custo de Bolo')).toHaveValue('10,00')
    await u.clear(screen.getByLabelText('Quantidade de Bolo'))
    await u.type(screen.getByLabelText('Quantidade de Bolo'), '12')
    expect(screen.getByTestId('purchase-total')).toHaveTextContent(/R\$\s120,00/)
    await u.click(screen.getByRole('button', { name: 'Salvar rascunho' }))

    await waitFor(() => expect(vi.mocked(savePurchase).mock.calls[0]?.[0]).toMatchObject({ supplier_id: 'sup', branch_id: 'br1', items: [{ product_id: 'prod-bolo', quantity: '12', unit_cost_cents: 1000 }] }))
  })

  it('receber pede confirmação explicando a entrada no estoque', async () => {
    const u = userEvent.setup()
    renderWithProviders(<Routes><Route path="/purchases/:id" element={<PurchaseEditorPage />} /></Routes>, { user, route: '/purchases/po1' })

    await u.click(await screen.findByRole('button', { name: 'Receber mercadoria' }))
    const dialog = screen.getByRole('dialog', { name: 'Receber mercadoria' })
    expect(dialog).toHaveTextContent('Todos os itens entram no estoque da filial')
    await u.click(within(dialog).getByRole('button', { name: 'Receber mercadoria' }))

    await waitFor(() => expect(purchaseAction).toHaveBeenCalledWith('po1', 'receive'))
  })
})
