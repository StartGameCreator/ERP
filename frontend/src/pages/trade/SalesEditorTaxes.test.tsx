import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listOperations } from '../../features/fiscal/api'
import type { FiscalOperation } from '../../features/fiscal/api'
import { getSale, saveSale } from '../../features/trade/api'
import type { SalesOrder } from '../../features/trade/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import SalesEditorPage from './SalesEditorPage'
import { mockCatalogs } from './trade.mocks'

vi.mock('../../features/trade/api', async (original) => ({ ...(await original<typeof import('../../features/trade/api')>()), getSale: vi.fn(), saveSale: vi.fn(), saleAction: vi.fn(), returnSale: vi.fn() }))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listProducts: vi.fn(), listPeople: vi.fn(), listPriceTables: vi.fn(), listSupport: vi.fn(), getProductPrice: vi.fn() }))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))
vi.mock('../../features/fiscal/api', async (original) => ({ ...(await original<typeof import('../../features/fiscal/api')>()), listOperations: vi.fn() }))

const withTaxes: SalesOrder = {
  id: 'o1', type: 'order', number: 7, status: 'draft', customer: { id: 'cust-ana', name: 'Ana Cliente' }, branch: { id: 'br1', name: 'Matriz' },
  issue_date: '2026-11-28', valid_until: null, total_cents: 6242, quote_id: null, price_table_id: null, payment_method_id: null, payment_term_id: null,
  subtotal_cents: 6000, discount_cents: 0, notes: null, confirmed_at: null, invoiced_at: null, canceled_at: null, returns: [],
  items: [{
    product_id: 'prod-bolo', description: 'Bolo', quantity: '2.000', unit_price_cents: 3000, discount_cents: 0, total_cents: 6000, returned_quantity: '0.000',
    cfop: '5403', taxes_added_cents: 242, tax_steps: ['Valor líquido = R$ 60,00 − R$ 0,00 = R$ 60,00'],
    taxes: [{ tax: 'icms', code: '10', base_cents: 6000, rate: '19.0000', amount_cents: 1140 }, { tax: 'icms_st', code: null, base_cents: 8400, rate: '19.0000', amount_cents: 242 }],
  }],
  fiscal: { operation_id: null, status: 'ok', messages: { errors: [], warnings: ['Regra de ICMS "Venda tributada (GO)" ainda não foi conferida pelo contador.'] }, totals: { icms: 1140, icms_st: 242, pis: 0 }, taxes_added_cents: 242, frozen_at: null },
}
const fiscalUser = { ...tenantUser(['sales.view', 'sales.manage', 'products.view', 'people.view', 'branches.view', 'fiscal.view']), modules: ['estoque', 'fiscal'] }
const renderAt = () => renderWithProviders(<Routes><Route path="/sales/orders/:id" element={<SalesEditorPage type="order" />} /></Routes>, { user: fiscalUser, route: '/sales/orders/o1' })

describe('tributos no pedido de venda', () => {
  beforeEach(() => {
    mockCatalogs()
    vi.mocked(listOperations).mockResolvedValue({ operations: [{ id: 'op-bonus', kind: 'bonus', name: 'Bonificação, doação ou brinde', active: true } as FiscalOperation, { id: 'op-transfer', kind: 'transfer', name: 'Transferência', active: true } as FiscalOperation], kinds: {} })
    vi.mocked(saveSale).mockReset().mockResolvedValue(withTaxes)
  })

  it('mostra CFOP, tributos por item, memória de cálculo e o total com ST', async () => {
    vi.mocked(getSale).mockResolvedValue(withTaxes)
    renderAt()

    const taxes = await screen.findByRole('region', { name: 'Tributos' })
    expect(within(taxes).getByText('CFOP 5403')).toBeInTheDocument()
    expect(within(taxes).getByLabelText('Totais dos tributos')).toHaveTextContent(/ICMS-ST\s*R\$\s2,42/)
    expect(within(taxes).queryByText('PIS')).not.toBeInTheDocument() // tributo zerado não entra nos totais
    expect(within(taxes).getByText('Valor líquido = R$ 60,00 − R$ 0,00 = R$ 60,00')).toBeInTheDocument()
    expect(within(taxes).getByRole('status')).toHaveTextContent('ainda não foi conferida pelo contador')
    expect(screen.getByTestId('order-total-taxes')).toHaveTextContent(/R\$\s62,42/)
  })

  it('tributação incompleta aparece como alerta', async () => {
    vi.mocked(getSale).mockResolvedValue({ ...withTaxes, total_cents: 6000, fiscal: { ...withTaxes.fiscal!, status: 'error', messages: { errors: ['Item 1 (Bolo): Defina o regime tributário da empresa vigente em 28/11/2026.'], warnings: [] }, taxes_added_cents: 0 } })
    renderAt()

    const taxes = await screen.findByRole('region', { name: 'Tributos' })
    expect(within(taxes).getByRole('alert')).toHaveTextContent('Defina o regime tributário')
    expect(within(taxes).getByText('Tributação incompleta')).toBeInTheDocument()
  })

  it('escolhe a natureza da operação (só venda ou bonificação) e envia ao salvar', async () => {
    vi.mocked(getSale).mockResolvedValue(withTaxes)
    const u = userEvent.setup()
    renderAt()

    const select = await screen.findByLabelText('Natureza da operação')
    expect(within(select).queryByRole('option', { name: 'Transferência' })).not.toBeInTheDocument()
    await u.selectOptions(select, await within(select).findByRole('option', { name: 'Bonificação, doação ou brinde' }))
    await u.click(screen.getByRole('button', { name: 'Salvar alterações' }))

    await waitFor(() => expect(vi.mocked(saveSale).mock.calls[0]?.[0]).toMatchObject({ fiscal_operation_id: 'op-bonus' }))
  })
})
