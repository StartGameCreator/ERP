import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addItems, advanceItem, closeTab, getBill, getFloor, getKitchen, getTab, openTab, productOptions, searchMenu, sendTab } from '../../features/food/api'
import type { Floor, Tab } from '../../features/food/api'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import FoodFloorPage from './FoodFloorPage'
import FoodTabPage from './FoodTabPage'
import KitchenPage from './KitchenPage'

vi.mock('../../features/food/api', async (original) => ({
  ...(await original<typeof import('../../features/food/api')>()),
  getFloor: vi.fn(), openTab: vi.fn(), getTab: vi.fn(), searchMenu: vi.fn(), productOptions: vi.fn(), addItems: vi.fn(), sendTab: vi.fn(), getBill: vi.fn(),
  closeTab: vi.fn(), getKitchen: vi.fn(), advanceItem: vi.fn(), transferTab: vi.fn(), cancelItem: vi.fn(), cancelTab: vi.fn(),
}))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const waiter = { ...tenantUser(['pos.sell']), modules: ['food', 'pdv'] }
const floor: Floor = {
  service_fee_pct: '10.00',
  tables: [{ id: 'm1', number: 1, name: null, seats: 4, tabs: [] }, { id: 'm2', number: 2, name: null, seats: 4, tabs: [{ id: 't9', number: 9, branch_id: 'b1', table_id: 'm2', label: null, people: 2, status: 'open', service_fee_pct: '10.00', opened_at: null, total_cents: 7400, ready_items: 1 }] }],
  loose_tabs: [],
  checkout: { payment_methods: [{ id: 'cash', name: 'Dinheiro', type: 'cash' }], cash_sessions: [{ id: 's1', account_id: 'a', account: { name: 'Caixa', branch_id: null }, opened_at: null }], requires_cash_session: true, fiscal: false, online_payments: { pix: false, terminals: [] } },
}
const tab: Tab = {
  id: 't9', number: 9, branch_id: 'b1', table_id: 'm2', label: null, people: 2, status: 'open', service_fee_pct: '10.00', opened_at: null, sales_order_id: null,
  table: { id: 'm2', number: 2, name: null },
  items: [{ id: 'i1', product_id: 'p1', description: 'Hambúrguer', quantity: '2.000', unit_price_cents: 3700, total_cents: 7400, modifiers: [{ id: 'o1', group: 'Ponto', name: 'Ao ponto', price_cents: 0 }], notes: null, station: 'cozinha', status: 'pending', cancel_reason: null, sent_at: null }],
  bill: { items_cents: 7400, service_fee_pct: '10.00', service_fee_cents: 740, total_cents: 8140, people: 2, per_person_cents: 4070, pending_kitchen: 1 },
}

describe('Food', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(getFloor).mockResolvedValue(floor)
    vi.mocked(getTab).mockResolvedValue(tab)
    vi.mocked(getBill).mockResolvedValue(tab.bill)
    vi.mocked(searchMenu).mockResolvedValue([{ id: 'p1', code: 'XB', name: 'Hambúrguer', price_cents: 3000, station: 'cozinha', has_options: true }])
    vi.mocked(productOptions).mockResolvedValue([{ id: 'g1', name: 'Ponto', min_choices: 1, max_choices: 1, options: [{ id: 'o1', name: 'Ao ponto', price_cents: 0 }] },
      { id: 'g2', name: 'Adicionais', min_choices: 0, max_choices: 2, options: [{ id: 'o2', name: 'Bacon', price_cents: 400 }] }])
    vi.mocked(addItems).mockReset().mockResolvedValue(tab)
    vi.mocked(closeTab).mockReset().mockResolvedValue({ order_id: 'o', order_number: 5, change_cents: 0, document_error: null })
  })

  it('salão: mesa livre abre comanda; ocupada mostra o total e os prontos', async () => {
    vi.mocked(openTab).mockResolvedValue(tab)
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/" element={<FoodFloorPage />} /><Route path="/food/tabs/:id" element={<p>comanda aberta</p>} /></Routes>, { user: waiter })

    expect(await screen.findByRole('button', { name: /Mesa 2, ocupada/ })).toHaveTextContent('1 pronto(s)')
    await user.click(screen.getByRole('button', { name: 'Mesa 1, livre' }))
    await waitFor(() => expect(vi.mocked(openTab).mock.calls[0][0]).toEqual({ branch_id: 'b1', table_id: 'm1' }))
    expect(await screen.findByText('comanda aberta')).toBeInTheDocument()
  })

  it('comanda: opções obrigatórias, conta com taxa e fechamento pelo caixa', async () => {
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/food/tabs/:id" element={<FoodTabPage />} /></Routes>, { user: waiter, route: '/food/tabs/t9' })

    await user.click(await screen.findByRole('button', { name: /Hambúrguer.*com opções/ }))
    const dialog = await screen.findByRole('dialog', { name: 'Hambúrguer' })
    expect(within(dialog).getByRole('button', { name: /Adicionar/ })).toBeDisabled()
    await user.click(await within(dialog).findByLabelText('Ao ponto'))
    await user.click(within(dialog).getByLabelText(/Bacon/))
    await user.type(within(dialog).getByLabelText('Observação'), 'sem cebola')
    await user.click(within(dialog).getByRole('button', { name: /Adicionar · R\$\s34,00/ }))
    await waitFor(() => expect(vi.mocked(addItems).mock.calls[0]).toEqual(['t9', [{ product_id: 'p1', quantity: 1, modifier_ids: ['o1', 'o2'], notes: 'sem cebola' }]]))

    expect(screen.getByTestId('tab-total')).toHaveTextContent(/R\$\s81,40/)
    await user.click(screen.getByRole('button', { name: 'Fechar conta' }))
    const pay = await screen.findByRole('dialog', { name: 'Pagamento' })
    await user.click(within(pay).getByRole('button', { name: 'Dinheiro' }))
    await user.click(within(pay).getByRole('button', { name: 'Finalizar venda' }))
    await waitFor(() => expect(vi.mocked(closeTab).mock.calls[0][1]).toMatchObject({ cash_session_id: 's1', with_service_fee: true, payments: [{ payment_method_id: 'cash', amount_cents: 8140 }] }))
  })

  it('produção: mostra a fila da estação e avança o item', async () => {
    vi.mocked(getKitchen).mockResolvedValue({ stations: ['bar', 'cozinha'], items: [{ id: 'i1', description: 'Hambúrguer', quantity: '2.000', modifiers: null, notes: 'sem cebola', station: 'cozinha', status: 'sent', sent_at: new Date().toISOString(), tab: { number: 9, label: null, table_number: 2 } }] })
    vi.mocked(advanceItem).mockResolvedValue({ id: 'i1', status: 'preparing' })
    vi.mocked(sendTab).mockResolvedValue({ ...tab, sent: 0 })
    const user = userEvent.setup()
    renderWithProviders(<KitchenPage />, { user: waiter })

    const card = (await screen.findByText('Mesa 2')).closest('li')!
    expect(within(card).getByText('sem cebola')).toBeInTheDocument()
    await user.click(within(card).getByRole('button', { name: 'Começar preparo' }))
    await waitFor(() => expect(vi.mocked(advanceItem).mock.calls[0][0]).toBe('i1'))
  })
})
