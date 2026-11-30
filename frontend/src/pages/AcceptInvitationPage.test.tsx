import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { acceptInvitation } from '../features/users/api'
import { ApiError } from '../lib/api'
import { renderWithProviders } from '../test/render'
import AcceptInvitationPage from './AcceptInvitationPage'

vi.mock('../features/users/api', () => ({ acceptInvitation: vi.fn() }))

describe('aceite de convite', () => {
  beforeEach(() => {
    vi.mocked(acceptInvitation).mockReset()
  })

  it('cria a senha com o token e o e-mail do link', async () => {
    vi.mocked(acceptInvitation).mockResolvedValue(undefined)
    const user = userEvent.setup()
    renderWithProviders(<AcceptInvitationPage />, { route: '/accept-invitation?token=abc&email=bruno%40example.com' })

    expect(screen.getByText('Convite para bruno@example.com')).toBeInTheDocument()
    await user.type(screen.getByLabelText('Senha'), 'NovaSenha123')
    await user.type(screen.getByLabelText('Confirmar senha'), 'NovaSenha123')
    await user.click(screen.getByRole('button', { name: 'Ativar minha conta' }))

    await waitFor(() =>
      expect(vi.mocked(acceptInvitation).mock.calls[0]?.[0]).toEqual({ token: 'abc', email: 'bruno@example.com', password: 'NovaSenha123', password_confirmation: 'NovaSenha123' }),
    )
  })

  it('mostra o erro de convite expirado', async () => {
    vi.mocked(acceptInvitation).mockRejectedValue(new ApiError('Convite inválido, expirado ou já utilizado.', 'INVALID_INVITATION', 422))
    const user = userEvent.setup()
    renderWithProviders(<AcceptInvitationPage />, { route: '/accept-invitation?token=abc&email=bruno%40example.com' })

    await user.type(screen.getByLabelText('Senha'), 'NovaSenha123')
    await user.type(screen.getByLabelText('Confirmar senha'), 'NovaSenha123')
    await user.click(screen.getByRole('button', { name: 'Ativar minha conta' }))

    expect(await screen.findByText('Convite inválido, expirado ou já utilizado.')).toBeInTheDocument()
  })

  it('link incompleto orienta a pedir novo convite', () => {
    renderWithProviders(<AcceptInvitationPage />, { route: '/accept-invitation' })

    expect(screen.getByText('Convite inválido')).toBeInTheDocument()
  })
})
