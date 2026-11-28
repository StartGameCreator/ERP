import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { resendVerification } from '../features/auth/api'
import { listAuditLogs } from '../features/audit/api'
import { listNotifications } from '../features/notifications/api'
import { listDevices } from '../features/profile/api'
import { fetchResellerDashboard } from '../features/tenancy/api'
import { fakeUser, resellerUser, tenantUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import DashboardPage from './DashboardPage'

vi.mock('../features/auth/api', () => ({ resendVerification: vi.fn() }))
vi.mock('../features/audit/api', () => ({ listAuditLogs: vi.fn() }))
vi.mock('../features/notifications/api', () => ({ listNotifications: vi.fn() }))
vi.mock('../features/profile/api', () => ({ listDevices: vi.fn() }))
vi.mock('../features/tenancy/api', () => ({ fetchResellerDashboard: vi.fn() }))

describe('dashboard', () => {
  beforeEach(() => {
    vi.mocked(resendVerification).mockReset().mockResolvedValue(undefined)
    vi.mocked(listNotifications).mockReset().mockResolvedValue({ items: [], unread: 3 })
    vi.mocked(listDevices).mockReset().mockResolvedValue([])
    vi.mocked(listAuditLogs).mockReset().mockResolvedValue({ rows: [], pagination: undefined })
    vi.mocked(fetchResellerDashboard).mockReset()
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

  it('revendedor vê indicadores, empresas perto do limite e acessos recentes', async () => {
    vi.mocked(fetchResellerDashboard).mockResolvedValue({
      reseller: { id: 'r1', name: 'Loja Azul', max_tenants: 10 },
      tenants: { total: 4, active: 3, suspended: 1, limit: 10 },
      users: { total: 12, active: 10, invited: 2 },
      branches: 7,
      near_limit: [{ id: 't1', name: 'Padaria Cheia', users: 9, max_users: 10, branches: 1, max_branches: null }],
      recent_logins: [{ id: 'u1', name: 'Bruno', tenant: 'Padaria Cheia', last_login_at: '2026-11-28T10:00:00+00:00' }],
    })
    renderWithProviders(<DashboardPage />, { user: resellerUser(['tenants.view']) })

    expect(await screen.findByText('Revendedor Loja Azul')).toBeInTheDocument()
    expect(screen.getByText('3 ativas · 1 suspensas · limite: 10')).toBeInTheDocument()
    expect(screen.getByText('2 convites pendentes')).toBeInTheDocument()
    expect(screen.getByText('9 de 10')).toBeInTheDocument()
    expect(screen.getByRole('table', { name: 'Acessos recentes' })).toHaveTextContent('Bruno')
  })

  it('usuário de empresa não vê a visão do revendedor', async () => {
    renderWithProviders(<DashboardPage />, { user: tenantUser(['tenants.view']) })

    await screen.findByText('Olá, Ana')
    expect(screen.queryByRole('region', { name: 'Visão do revendedor' })).not.toBeInTheDocument()
    expect(fetchResellerDashboard).not.toHaveBeenCalled()
  })
})
