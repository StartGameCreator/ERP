import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { advanceDelivery, createReservation, getDeliveryBoard, getFloor, listReservations, openTab, seatReservation } from '../../features/food/api'
import type { DeliveryOrder, Floor, Reservation, Tab } from '../../features/food/api'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import DeliveryPage from './DeliveryPage'
import ReservationsPage from './ReservationsPage'

vi.mock('../../features/food/api', async (original) => ({
  ...(await original<typeof import('../../features/food/api')>()),
  getFloor: vi.fn(), openTab: vi.fn(), getDeliveryBoard: vi.fn(), advanceDelivery: vi.fn(), listReservations: vi.fn(), createReservation: vi.fn(),
  updateReservation: vi.fn(), seatReservation: vi.fn(), finishReservation: vi.fn(),
}))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const waiter = { ...tenantUser(['pos.sell']), modules: ['food', 'pdv'] }
const floor: Floor = {
  service_fee_pct: '10.00', delivery_fee_cents: 700, loose_tabs: [],
  tables: [{ id: 'm1', number: 1, name: null, seats: 4, tabs: [] }, { id: 'm2', number: 2, name: null, seats: 6, tabs: [] }],
  checkout: { payment_methods: [], cash_sessions: [], requires_cash_session: false, fiscal: false, online_payments: { pix: false, terminals: [] } },
}
const order = (over: Partial<DeliveryOrder>): DeliveryOrder => ({
  id: 'd1', number: 7, branch_id: 'b1', table_id: null, label: 'Maria', people: 1, status: 'open', service_fee_pct: '0', opened_at: null, kind: 'delivery',
  customer_name: 'Maria', customer_phone: '11999990000', address: { street: 'Rua A', number: '10', district: 'Centro' }, delivery_fee_cents: 700, delivery_status: 'preparing',
  items_cents: 10000, pending_kitchen: 1, ...over,
})

describe('Food — delivery e reservas', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(getFloor).mockResolvedValue(floor)
  })

  it('quadro: pedidos por situação, saída com entregador e novo pedido com a taxa padrão', async () => {
    vi.mocked(getDeliveryBoard).mockResolvedValue([order({}), order({ id: 'd2', number: 8, kind: 'takeout', customer_name: 'Ana', address: null, delivery_fee_cents: 0, delivery_status: 'received', status: 'closed' })])
    vi.mocked(advanceDelivery).mockResolvedValue(order({ delivery_status: 'dispatched' }))
    vi.mocked(openTab).mockResolvedValue({ id: 'novo' } as Tab)
    vi.spyOn(window, 'prompt').mockReturnValue('João')
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/" element={<DeliveryPage />} /><Route path="/food/tabs/:id" element={<p>pedido aberto</p>} /></Routes>, { user: waiter })

    expect(await screen.findByText('Rua A, 10, Centro')).toBeInTheDocument()
    const preparing = screen.getByRole('region', { name: 'Em preparo' })
    expect(within(preparing).getByText('Rua A, 10, Centro')).toBeInTheDocument()
    expect(within(preparing).getByText(/R\$\s107,00/)).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Recebido' })).getByText('Pago')).toBeInTheDocument()
    await user.click(within(preparing).getByRole('button', { name: 'Saiu para entrega' }))
    await waitFor(() => expect(vi.mocked(advanceDelivery)).toHaveBeenCalledWith('d1', 'João'))

    await user.click(screen.getByRole('button', { name: 'Novo pedido' }))
    const dialog = await screen.findByRole('dialog', { name: 'Novo pedido' })
    expect(within(dialog).getByLabelText('Taxa de entrega (R$)')).toHaveValue('7,00')
    const create = within(dialog).getByRole('button', { name: 'Criar e lançar itens' })
    await user.type(within(dialog).getByLabelText('Cliente'), 'Pedro')
    expect(create).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Telefone'), '11911112222')
    await user.type(within(dialog).getByLabelText('Rua'), 'Rua B')
    await user.type(within(dialog).getByLabelText('Bairro'), 'Vila')
    await user.click(create)
    await waitFor(() => expect(vi.mocked(openTab).mock.calls[0][0]).toMatchObject({ branch_id: 'b1', kind: 'delivery', customer_name: 'Pedro', delivery_fee_cents: 700, address: { street: 'Rua B', district: 'Vila' } }))
    expect(await screen.findByText('pedido aberto')).toBeInTheDocument()
  })

  it('reservas: agenda com mesa e acomoda abrindo a comanda', async () => {
    const booked: Reservation = { id: 'r1', branch_id: 'b1', table_id: 'm2', name: 'Família Souza', phone: null, people: 5, status: 'booked', notes: null, tab_id: null,
      reserved_for: new Date(2026, 11, 1, 20, 0).toISOString(), table: { id: 'm2', number: 2, name: null } }
    vi.mocked(listReservations).mockResolvedValue([booked])
    vi.mocked(createReservation).mockResolvedValue(booked)
    vi.mocked(seatReservation).mockResolvedValue({ tab_id: 't5', number: 5 })
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/" element={<ReservationsPage />} /><Route path="/food/tabs/:id" element={<p>comanda da reserva</p>} /></Routes>, { user: waiter })

    const row = (await screen.findByText('Família Souza')).closest('li')!
    expect(within(row).getByText('20:00')).toBeInTheDocument()
    expect(screen.getByText(/1 reserva\(s\) a atender · 5 pessoa\(s\)/)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Nova reserva' }))
    const dialog = await screen.findByRole('dialog', { name: 'Nova reserva' })
    await user.type(within(dialog).getByLabelText('Nome'), 'Carla')
    await user.selectOptions(within(dialog).getByLabelText('Mesa'), 'm1')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))
    await waitFor(() => expect(vi.mocked(createReservation).mock.calls[0][0]).toMatchObject({ branch_id: 'b1', name: 'Carla', people: 2, table_id: 'm1' }))

    await user.click(within(row).getByRole('button', { name: 'Acomodar' }))
    await waitFor(() => expect(vi.mocked(seatReservation)).toHaveBeenCalledWith('r1'))
    expect(await screen.findByText('comanda da reserva')).toBeInTheDocument()
  })
})
