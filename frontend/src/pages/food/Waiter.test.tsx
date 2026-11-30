import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addItems, advanceItem, getFloor, getTab, openTab, searchMenu, sendTab } from '../../features/food/api'
import type { Floor, Tab } from '../../features/food/api'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import WaiterPage from './WaiterPage'

vi.mock('../../features/food/api', async (original) => ({
  ...(await original<typeof import('../../features/food/api')>()),
  getFloor: vi.fn(), openTab: vi.fn(), getTab: vi.fn(), searchMenu: vi.fn(), addItems: vi.fn(), sendTab: vi.fn(), advanceItem: vi.fn(), productOptions: vi.fn(),
}))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const waiter = { ...tenantUser(['pos.sell']), modules: ['food', 'pdv'] }
const floor: Floor = {
  service_fee_pct: '10.00', loose_tabs: [],
  tables: [{ id: 'm1', number: 1, name: null, seats: 4, tabs: [] },
    { id: 'm2', number: 2, name: null, seats: 4, tabs: [{ id: 't2', number: 5, branch_id: 'b1', table_id: 'm2', label: null, people: 2, status: 'open', service_fee_pct: '10.00', opened_at: null, total_cents: 5000, ready_items: 1 }] }],
  checkout: { payment_methods: [], cash_sessions: [], requires_cash_session: false, fiscal: false },
}
const tab: Tab = {
  id: 't1', number: 6, branch_id: 'b1', table_id: 'm1', label: null, people: 2, status: 'open', service_fee_pct: '10.00', opened_at: null, sales_order_id: null,
  table: { id: 'm1', number: 1, name: null },
  items: [
    { id: 'i1', product_id: 'p1', description: 'Chopp', quantity: '2.000', unit_price_cents: 1200, total_cents: 2400, modifiers: null, notes: null, station: 'bar', status: 'ready', cancel_reason: null, sent_at: null },
    { id: 'i2', product_id: 'p2', description: 'Batata', quantity: '1.000', unit_price_cents: 3000, total_cents: 3000, modifiers: null, notes: null, station: 'cozinha', status: 'pending', cancel_reason: null, sent_at: null },
  ],
  bill: { items_cents: 5400, service_fee_pct: '10.00', service_fee_cents: 540, total_cents: 5940, people: 2, per_person_cents: 2970, pending_kitchen: 1 },
}

describe('App do garçom', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(getFloor).mockResolvedValue(floor)
    vi.mocked(getTab).mockResolvedValue(tab)
    vi.mocked(searchMenu).mockResolvedValue([{ id: 'p9', code: 'AGUA', name: 'Água', price_cents: 500, station: 'bar', has_options: false }])
  })

  it('mesas mostram o que está pronto; mesa livre abre a comanda e lança, envia, entrega e mostra a conta', async () => {
    vi.mocked(openTab).mockResolvedValue(tab)
    vi.mocked(addItems).mockResolvedValue(tab)
    vi.mocked(sendTab).mockResolvedValue({ ...tab, sent: 1 })
    vi.mocked(advanceItem).mockResolvedValue({ id: 'i1', status: 'delivered' })
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/garcom" element={<WaiterPage />} /></Routes>, { user: waiter, route: '/garcom' })

    expect(await screen.findByRole('button', { name: 'Mesa 2, ocupada, 1 pronto(s)' })).toBeInTheDocument()
    expect(screen.getByText('1 pronto(s)')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Mesa 1, livre' }))
    await waitFor(() => expect(vi.mocked(openTab)).toHaveBeenCalledWith({ branch_id: 'b1', table_id: 'm1' }))

    expect(await screen.findByRole('heading', { name: 'Mesa 1' })).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: /Água/ }))
    await waitFor(() => expect(vi.mocked(addItems)).toHaveBeenCalledWith('t1', [{ product_id: 'p9', quantity: 1 }]))
    await user.click(screen.getByRole('button', { name: /Enviar \(1\)/ }))
    await waitFor(() => expect(vi.mocked(sendTab)).toHaveBeenCalledWith('t1'))

    await user.click(within(screen.getByRole('region', { name: 'Prontos para servir' })).getByRole('button', { name: 'Entregue' }))
    await waitFor(() => expect(vi.mocked(advanceItem)).toHaveBeenCalledWith('i1', expect.anything()))
    await user.click(screen.getByRole('button', { name: /Conta R\$\s59,40/ }))
    expect(within(screen.getByRole('region', { name: 'Conta' })).getByText(/Por pessoa \(2\): R\$\s29,70/)).toBeInTheDocument()
  })
})
