import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { checkoutAppointments, createAppointment, createProfessional, getAvailability, getDay, getOnlineSettings, saveOnlineSettings, listBlocks, listProfessionals, listServices, saveHours, searchCustomers, setAppointmentStatus, zonedIso } from '../../features/agenda/api'
import type { AgendaDay, Appointment, Professional } from '../../features/agenda/api'
import { concludeByInsurance } from '../../features/clinic/api'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import AgendaPage from './AgendaPage'
import AgendaSettingsPage from './AgendaSettingsPage'

vi.mock('../../features/agenda/api', async (original) => ({
  ...(await original<typeof import('../../features/agenda/api')>()),
  getDay: vi.fn(), listServices: vi.fn(), searchCustomers: vi.fn(), getAvailability: vi.fn(), createAppointment: vi.fn(), updateAppointment: vi.fn(),
  setAppointmentStatus: vi.fn(), checkoutAppointments: vi.fn(), listProfessionals: vi.fn(), createProfessional: vi.fn(), updateProfessional: vi.fn(),
  saveHours: vi.fn(), saveProfessionalServices: vi.fn(), listBlocks: vi.fn(), createBlock: vi.fn(), deleteBlock: vi.fn(), saveServiceDuration: vi.fn(), saveSlot: vi.fn(), getOnlineSettings: vi.fn(), saveOnlineSettings: vi.fn(), listAgendaUsers: vi.fn().mockResolvedValue([]),
}))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))
vi.mock('../../features/clinic/api', async (original) => ({
  ...(await original<typeof import('../../features/clinic/api')>()),
  concludeByInsurance: vi.fn(), cardsOfPerson: vi.fn().mockResolvedValue([]), patientFromAppointment: vi.fn(),
}))

const TZ = 'America/Sao_Paulo'
const at = (time: string) => zonedIso('2026-12-07', time, TZ)
const staff = { ...tenantUser(['agenda.book', 'agenda.manage']), modules: ['agenda', 'financeiro'] }
const appointment = (over: Partial<Appointment>): Appointment => ({
  id: 'a1', branch_id: 'b1', professional_id: 'p1', product_id: 's1', customer_id: 'c1', customer_name: 'Ana', customer_phone: null, price_cents: 4000, status: 'booked',
  source: 'internal', notes: null, cancel_reason: null, sales_order_id: null, service: 'Corte', starts_at: at('10:00'), ends_at: at('10:30'), ...over,
})
const day: AgendaDay = {
  date: '2026-12-07', timezone: TZ, slot_minutes: 15,
  professionals: [{ id: 'p1', name: 'Carlos', color: '#2563eb', service_ids: ['s1', 's2'], hours: [{ starts_at: at('09:00'), ends_at: at('18:00') }], blocks: [],
    appointments: [appointment({}), appointment({ id: 'a2', product_id: 's2', service: 'Barba', price_cents: 2500, starts_at: at('10:30'), ends_at: at('10:50') })] }],
  checkout: { payment_methods: [{ id: 'cash', name: 'Dinheiro', type: 'cash' }], cash_sessions: [{ id: 'cx', account_id: 'x', account: { name: 'Caixa', branch_id: null }, opened_at: null }], requires_cash_session: true, fiscal: false, online_payments: { pix: false, terminals: [] } },
}

describe('Agenda', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(getDay).mockResolvedValue(day)
    vi.mocked(listServices).mockResolvedValue([{ id: 's1', code: 'CORTE', name: 'Corte', duration_minutes: 30, price_cents: 4000 }, { id: 's2', code: 'BARBA', name: 'Barba', duration_minutes: 20, price_cents: 2500 }])
  })

  it('agenda: horário livre e cliente do cadastro criam o agendamento', async () => {
    vi.mocked(getAvailability).mockResolvedValue({ slots: [at('09:00'), at('11:00')], duration_minutes: 30, price_cents: 4000 })
    vi.mocked(searchCustomers).mockResolvedValue([{ id: 'c9', name: 'Bruno Lima', phone: '11977776666', document: null, email: null }])
    vi.mocked(createAppointment).mockResolvedValue(appointment({ id: 'n' }))
    const user = userEvent.setup()
    renderWithProviders(<AgendaPage />, { user: staff })

    expect(await screen.findByRole('button', { name: '10:00 Ana — Corte, Agendado' })).toBeInTheDocument()
    expect(screen.getByText(/2 atendimento\(s\) · R\$\s65,00/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Novo agendamento' }))
    const dialog = await screen.findByRole('dialog', { name: 'Novo agendamento' })
    await user.click(await within(dialog).findByRole('button', { name: '11:00' }))
    await user.type(within(dialog).getByLabelText('Cliente'), 'Bru')
    await user.click(await within(dialog).findByRole('button', { name: /Bruno Lima/ }))
    await user.click(within(dialog).getByRole('button', { name: 'Agendar' }))
    await waitFor(() => expect(vi.mocked(createAppointment).mock.calls[0][0]).toMatchObject({ professional_id: 'p1', product_id: 's1', customer_id: 'c9', customer_phone: '11977776666', starts_at: at('11:00'), outside_hours: false }))
  })

  it('atendimento: chegou e cobrar junto os serviços do mesmo cliente', async () => {
    vi.mocked(setAppointmentStatus).mockResolvedValue(appointment({ status: 'arrived' }))
    vi.mocked(checkoutAppointments).mockResolvedValue({ order_id: 'o', order_number: 3, change_cents: 0, documents: [], document_error: null })
    const user = userEvent.setup()
    renderWithProviders(<AgendaPage />, { user: staff })

    await user.click(await screen.findByRole('button', { name: '10:00 Ana — Corte, Agendado' }))
    const dialog = await screen.findByRole('dialog', { name: 'Ana — Corte' })
    await user.click(within(dialog).getByRole('button', { name: 'Chegou' }))
    await waitFor(() => expect(vi.mocked(setAppointmentStatus)).toHaveBeenCalledWith('a1', 'arrived', undefined))
    await user.click(within(dialog).getByLabelText(/Barba/))
    await user.click(within(dialog).getByRole('button', { name: /Cobrar R\$\s65,00/ }))
    const pay = await screen.findByRole('dialog', { name: 'Pagamento' })
    await user.click(within(pay).getByRole('button', { name: 'Dinheiro' }))
    await user.click(within(pay).getByRole('button', { name: 'Finalizar venda' }))
    await waitFor(() => expect(vi.mocked(checkoutAppointments).mock.calls[0][0]).toMatchObject({ appointment_ids: ['a1', 'a2'], cash_session_id: 'cx', document: 'none', payments: [{ payment_method_id: 'cash', amount_cents: 6500 }] }))
  })

  it('convênio sem coparticipação: conclui sem passar pelo caixa', async () => {
    vi.mocked(getDay).mockResolvedValue({ ...day, professionals: [{ ...day.professionals[0], appointments: [appointment({ card_id: 'card', price_cents: 0, insurer_price_cents: 12000 })] }] })
    vi.mocked(concludeByInsurance).mockResolvedValue({} as Awaited<ReturnType<typeof concludeByInsurance>>)
    const clinicStaff = { ...tenantUser(['agenda.book', 'clinic.patients']), modules: ['agenda', 'clinicas'] }
    const user = userEvent.setup()
    renderWithProviders(<AgendaPage />, { user: clinicStaff })

    await user.click(await screen.findByRole('button', { name: '10:00 Ana — Corte, Agendado' }))
    const dialog = await screen.findByRole('dialog', { name: 'Ana — Corte' })
    expect(within(dialog).queryByRole('button', { name: /Cobrar/ })).not.toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Concluir pelo convênio' }))
    await waitFor(() => expect(vi.mocked(concludeByInsurance)).toHaveBeenCalledWith('a1'))
  })

  it('pet: em atendimento fica pronto para buscar e oferece o aviso pelo WhatsApp', async () => {
    vi.mocked(getDay).mockResolvedValue({ ...day, professionals: [{ ...day.professionals[0], appointments: [appointment({ status: 'in_service', pet_id: 'pet1', pet: 'Rex', customer_phone: '11944443333' })] }] })
    vi.mocked(setAppointmentStatus).mockResolvedValue(appointment({ status: 'ready', pet_id: 'pet1', pet: 'Rex' }))
    const user = userEvent.setup()
    renderWithProviders(<AgendaPage />, { user: staff })

    await user.click(await screen.findByRole('button', { name: '10:00 Ana — Corte, Em atendimento' }))
    const dialog = await screen.findByRole('dialog', { name: 'Ana — Corte' })
    expect(within(dialog).getByRole('button', { name: 'Ficha do pet (Rex)' })).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Pronto para buscar' }))
    await waitFor(() => expect(vi.mocked(setAppointmentStatus)).toHaveBeenCalledWith('a1', 'ready', undefined))
  })

  it('configuração: cadastra profissional e salva expediente com pausa', async () => {
    const pro: Professional = { id: 'p1', branch_id: 'b1', user_id: null, name: 'Carlos', color: '#2563eb', active: true, online: true, position: 0, services: [],
      hours: [{ weekday: 1, starts: '09:00', ends: '18:00' }] }
    vi.mocked(listProfessionals).mockResolvedValue([pro])
    vi.mocked(listBlocks).mockResolvedValue([])
    vi.mocked(createProfessional).mockResolvedValue({ ...pro, id: 'p2', name: 'Dani' })
    vi.mocked(saveHours).mockResolvedValue(pro)
    const off = { enabled: false, slug: null, url: null, reminder_hours: 24, min_notice_minutes: 60, max_days: 30, cancel_until_minutes: 120 }
    vi.mocked(getOnlineSettings).mockResolvedValue(off)
    vi.mocked(saveOnlineSettings).mockResolvedValue({ ...off, enabled: true, slug: 'barbearia', url: 'https://app.exemplo/agendar/barbearia' })
    const user = userEvent.setup()
    renderWithProviders(<AgendaSettingsPage />, { user: staff })

    await user.type(await screen.findByLabelText('Novo profissional'), 'Dani')
    await user.click(screen.getByRole('button', { name: 'Adicionar' }))
    await waitFor(() => expect(vi.mocked(createProfessional)).toHaveBeenCalledWith({ branch_id: 'b1', name: 'Dani' }))

    await user.type(await screen.findByLabelText('Segunda pausa'), '12:00')
    await user.type(screen.getByLabelText('Segunda volta'), '13:00')
    await user.click(screen.getByRole('button', { name: 'Salvar expediente' }))
    await waitFor(() => expect(vi.mocked(saveHours).mock.calls[0]).toEqual(['p1', [{ weekday: 1, starts: '09:00', ends: '12:00' }, { weekday: 1, starts: '13:00', ends: '18:00' }]]))

    await user.click(screen.getByRole('button', { name: 'Ligar agendamento online' }))
    await waitFor(() => expect(vi.mocked(saveOnlineSettings).mock.calls[0][0]).toMatchObject({ branch_id: 'b1', enabled: true, min_notice_minutes: 60, reminder_hours: 24 }))
    expect(await screen.findByRole('link', { name: 'https://app.exemplo/agendar/barbearia' })).toBeInTheDocument()
  })
})
