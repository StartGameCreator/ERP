import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { resendVerification } from '../features/auth/api'
import { listAuditLogs } from '../features/audit/api'
import { listNotifications } from '../features/notifications/api'
import { listDevices } from '../features/profile/api'
import { fakeUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import DashboardPage from './DashboardPage'

vi.mock('../features/auth/api', () => ({ resendVerification: vi.fn() }))
vi.mock('../features/audit/api', () => ({ listAuditLogs: vi.fn() }))
vi.mock('../features/notifications/api', () => ({ listNotifications: vi.fn() }))
vi.mock('../features/profile/api', () => ({ listDevices: vi.fn() }))

describe('dashboard', () => {
  beforeEach(() => {
    vi.mocked(resendVerification).mockReset().mockResolvedValue(undefined)
    vi.mocked(listNotifications).mockReset().mockResolvedValue({ items: [], unread: 3 })
    vi.mocked(listDevices).mockReset().mockResolvedValue([])
    vi.mocked(listAuditLogs).mockReset().mockResolvedValue({ rows: [], pagination: undefined })
  })

  it('mostra o estado real da conta', async () => {
    renderWithProviders(<DashboardPage />, { user: { ...fakeUser, email_verified: false, mfa_enabled: false } })

    expect(screen.getByText('Olá, Ana')).toBeInTheDocument()
    expect(screen.getByText('Pendente')).toBeInTheDocument()
    expect(screen.getByText('Desativada')).toBeInTheDocument()
    expect(await screen.findByText('3')).toBeInTheDocument()
  })

  it('reenvia a verificação de e-mail', async () => {
    const user = userEvent.setup()
    renderWithProviders(<DashboardPage />, { user: { ...fakeUser, email_verified: false } })

    await user.click(screen.getByRole('button', { name: 'Reenviar verificação' }))

    await waitFor(() => expect(resendVerification).toHaveBeenCalled())
  })

  it('só mostra a atividade recente a quem tem permissão de auditoria', async () => {
    const first = renderWithProviders(<DashboardPage />)
    expect(screen.queryByText('Atividade recente')).not.toBeInTheDocument()
    first.unmount()

    renderWithProviders(<DashboardPage />, { user: { ...fakeUser, permissions: ['audit.view'] } })
    expect(await screen.findByText('Atividade recente')).toBeInTheDocument()
    await waitFor(() => expect(listAuditLogs).toHaveBeenCalled())
  })
})
