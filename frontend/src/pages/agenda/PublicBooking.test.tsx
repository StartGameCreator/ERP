import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bookOnline, cancelPublicBooking, getPublicAgenda, getPublicBooking, getPublicSlots, zonedIso } from '../../features/agenda/api'
import type { PublicBooking } from '../../features/agenda/api'
import { renderWithProviders } from '../../test/render'
import PublicBookingPage, { PublicBookingStatusPage } from './PublicBookingPage'

vi.mock('../../features/marketing/api', () => ({ getPublicMarketing: vi.fn().mockResolvedValue({ tags: {}, consent: {} }) }))
vi.mock('../../features/agenda/api', async (original) => ({
  ...(await original<typeof import('../../features/agenda/api')>()),
  getPublicAgenda: vi.fn(), getPublicSlots: vi.fn(), bookOnline: vi.fn(), getPublicBooking: vi.fn(), cancelPublicBooking: vi.fn(),
}))

const TZ = 'America/Sao_Paulo'
const nine = zonedIso('2026-12-07', '09:00', TZ)
const booking: PublicBooking = { token: 't'.repeat(32), status: 'booked', customer_name: 'Marina', service: 'Corte', professional: 'Carlos', price_cents: 4000,
  starts_at: nine, ends_at: nine, company: 'Barbearia do Carlos', timezone: TZ, can_cancel: true }

describe('Agendamento online', () => {
  beforeEach(() => {
    vi.mocked(getPublicAgenda).mockResolvedValue({
      company: 'Barbearia do Carlos', branch: { name: 'Centro', city: 'São Paulo', uf: 'SP' }, timezone: TZ, rules: { min_notice_minutes: 60, max_days: 30, cancel_until_minutes: 120 },
      services: [{ id: 's1', name: 'Corte', description: null, duration_minutes: 30, price_cents: 4000 }], professionals: [{ id: 'p1', name: 'Carlos', service_ids: ['s1'] }],
    })
    vi.mocked(getPublicSlots).mockResolvedValue([{ starts_at: nine, professional_id: 'p1', professional: 'Carlos' }])
    vi.mocked(bookOnline).mockResolvedValue(booking)
  })

  it('cliente escolhe serviço e horário, informa os dados e recebe o link', async () => {
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/agendar/:slug" element={<PublicBookingPage />} /></Routes>, { route: '/agendar/barbearia' })

    expect(await screen.findByRole('heading', { name: 'Barbearia do Carlos' })).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Serviço'), 's1')
    await user.click(await screen.findByRole('button', { name: '09:00 com Carlos' }))
    const confirm = screen.getByRole('button', { name: 'Confirmar agendamento' })
    await user.type(screen.getByLabelText('Seu nome'), 'Marina')
    expect(confirm).toBeDisabled()
    await user.type(screen.getByLabelText('Celular (com DDD)'), '11988887777')
    await user.type(screen.getByLabelText(/E-mail/), 'marina@example.com')
    await user.click(confirm)
    await waitFor(() => expect(vi.mocked(bookOnline)).toHaveBeenCalledWith('barbearia', { product_id: 's1', professional_id: undefined, starts_at: nine, name: 'Marina', phone: '11988887777', email: 'marina@example.com', notes: undefined }))
    expect(await screen.findByRole('heading', { name: 'Agendamento confirmado' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Ver meu agendamento' })).toHaveAttribute('href', `/agendar/barbearia/reserva/${booking.token}`)
  })

  it('pelo código, o cliente cancela', async () => {
    vi.mocked(getPublicBooking).mockResolvedValueOnce(booking).mockResolvedValue({ ...booking, status: 'canceled', can_cancel: false })
    vi.mocked(cancelPublicBooking).mockResolvedValue({ ...booking, status: 'canceled', can_cancel: false })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/agendar/:slug/reserva/:token" element={<PublicBookingStatusPage />} /></Routes>, { route: `/agendar/barbearia/reserva/${booking.token}` })

    await user.click(await screen.findByRole('button', { name: 'Cancelar agendamento' }))
    await waitFor(() => expect(vi.mocked(cancelPublicBooking)).toHaveBeenCalledWith(booking.token))
    expect(await screen.findByText('Cancelado')).toBeInTheDocument()
  })
})
