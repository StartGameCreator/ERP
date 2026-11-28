import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listNotifications, markAllRead, markRead } from '../../features/notifications/api'
import { renderWithProviders } from '../../test/render'
import { NotificationsMenu } from './NotificationsMenu'

vi.mock('../../features/notifications/api', () => ({
  listNotifications: vi.fn(),
  markAllRead: vi.fn(),
  markRead: vi.fn(),
}))

const item = { id: 'n1', type: 'x', data: { title: 'Senha alterada', message: 'Se não foi você, redefina.' }, read_at: null, created_at: null }

describe('menu de notificações', () => {
  beforeEach(() => {
    vi.mocked(listNotifications).mockReset().mockResolvedValue({ items: [item], unread: 1 })
    vi.mocked(markAllRead).mockReset().mockResolvedValue(undefined)
    vi.mocked(markRead).mockReset().mockResolvedValue(undefined)
  })

  it('mostra o contador de não lidas e a lista', async () => {
    const user = userEvent.setup()
    renderWithProviders(<NotificationsMenu />)

    await user.click(await screen.findByRole('button', { name: 'Notificações (1 não lidas)' }))

    expect(await screen.findByText('Senha alterada')).toBeInTheDocument()
    expect(screen.getByText('Se não foi você, redefina.')).toBeInTheDocument()
  })

  it('marca uma notificação como lida', async () => {
    const user = userEvent.setup()
    renderWithProviders(<NotificationsMenu />)
    await user.click(await screen.findByRole('button', { name: 'Notificações (1 não lidas)' }))

    await user.click(await screen.findByText('Senha alterada'))

    await waitFor(() => expect(vi.mocked(markRead).mock.calls[0]?.[0]).toBe('n1'))
  })

  it('marca todas como lidas', async () => {
    const user = userEvent.setup()
    renderWithProviders(<NotificationsMenu />)
    await user.click(await screen.findByRole('button', { name: 'Notificações (1 não lidas)' }))

    await user.click(await screen.findByRole('button', { name: 'Marcar todas como lidas' }))

    await waitFor(() => expect(markAllRead).toHaveBeenCalled())
  })

  it('mostra o estado vazio', async () => {
    vi.mocked(listNotifications).mockReset().mockResolvedValue({ items: [], unread: 0 })
    const user = userEvent.setup()
    renderWithProviders(<NotificationsMenu />)

    await user.click(await screen.findByRole('button', { name: 'Notificações' }))

    expect(await screen.findByText('Sem notificações')).toBeInTheDocument()
  })
})
