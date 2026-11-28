import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listAuditLogs } from '../features/audit/api'
import { renderWithProviders } from '../test/render'
import AuditPage from './AuditPage'

vi.mock('../features/audit/api', () => ({ listAuditLogs: vi.fn() }))

const rows = [
  { id: '1', occurred_at: '2026-11-13T10:00:00+00:00', event: 'auth.login', user_id: '0123456789abcdef', tenant_id: null, ip_address: '127.0.0.1', request_id: 'abcdef123456' },
]

describe('tela de auditoria', () => {
  beforeEach(() => {
    vi.mocked(listAuditLogs).mockReset().mockResolvedValue({
      rows,
      pagination: { current_page: 1, per_page: 25, total: 60, last_page: 3 },
    })
  })

  it('lista os registros e a paginação', async () => {
    renderWithProviders(<AuditPage />)

    expect(await screen.findByText('auth.login')).toBeInTheDocument()
    expect(screen.getByText('01234567')).toBeInTheDocument()
    expect(screen.getByText(/Página 1 de 3 · 60 registros/)).toBeInTheDocument()
  })

  it('pede a próxima página', async () => {
    const user = userEvent.setup()
    renderWithProviders(<AuditPage />)
    await screen.findByText('auth.login')

    await user.click(screen.getByRole('button', { name: 'Próxima' }))

    await waitFor(() => expect(vi.mocked(listAuditLogs).mock.calls.some((c) => c[0].page === 2)).toBe(true))
  })

  it('aplica o filtro de evento', async () => {
    const user = userEvent.setup()
    renderWithProviders(<AuditPage />)
    await screen.findByText('auth.login')

    await user.type(screen.getByLabelText('Filtrar por evento'), 'auth.mfa')
    await user.click(screen.getByRole('button', { name: 'Aplicar filtros' }))

    await waitFor(() => expect(vi.mocked(listAuditLogs).mock.calls.some((c) => c[0].event === 'auth.mfa')).toBe(true))
  })

  it('mostra o estado de erro e permite tentar de novo', async () => {
    vi.mocked(listAuditLogs).mockReset().mockRejectedValueOnce(new Error('falhou')).mockResolvedValue({ rows, pagination: undefined })
    const user = userEvent.setup()
    renderWithProviders(<AuditPage />)

    await user.click(await screen.findByRole('button', { name: 'Tentar novamente' }))

    expect(await screen.findByText('auth.login')).toBeInTheDocument()
  })
})
