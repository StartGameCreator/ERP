import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { login } from '../features/auth/api'
import { ApiError } from '../lib/api'
import { useAuthStore } from '../stores/authStore'
import { fakeUser } from '../test/fixtures'
import LoginPage from './LoginPage'

vi.mock('../features/auth/api', () => ({ login: vi.fn() }))

function renderLogin() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <LoginPage />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('tela de login', () => {
  beforeEach(() => {
    vi.mocked(login).mockReset()
    useAuthStore.setState({ user: null, status: 'anonymous' })
  })

  it('valida os campos antes de chamar a API', async () => {
    const user = userEvent.setup()
    renderLogin()
    await user.click(screen.getByRole('button', { name: 'Entrar' }))
    expect(await screen.findByText('Informe o e-mail.')).toBeInTheDocument()
    expect(screen.getByText('Informe a senha.')).toBeInTheDocument()
    expect(login).not.toHaveBeenCalled()
  })

  it('envia as credenciais e grava o usuário na sessão', async () => {
    vi.mocked(login).mockResolvedValue(fakeUser)
    const user = userEvent.setup()
    renderLogin()
    await user.type(screen.getByLabelText('E-mail'), 'ana@example.com')
    await user.type(screen.getByLabelText('Senha'), 'SenhaForte123')
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    await waitFor(() =>
      expect(vi.mocked(login).mock.calls[0]?.[0]).toMatchObject({ email: 'ana@example.com', password: 'SenhaForte123' }),
    )
    await waitFor(() => expect(useAuthStore.getState().status).toBe('authenticated'))
  })

  it('pede o código quando a API exige MFA', async () => {
    vi.mocked(login).mockRejectedValue(new ApiError('Informe o código.', 'MFA_REQUIRED', 401))
    const user = userEvent.setup()
    renderLogin()
    await user.type(screen.getByLabelText('E-mail'), 'ana@example.com')
    await user.type(screen.getByLabelText('Senha'), 'SenhaForte123')
    await user.click(screen.getByRole('button', { name: 'Entrar' }))
    expect(await screen.findByLabelText('Código de autenticação')).toBeInTheDocument()
  })

  it('mostra erro de credenciais inválidas', async () => {
    vi.mocked(login).mockRejectedValue(new ApiError('E-mail ou senha inválidos.', 'INVALID_CREDENTIALS', 401))
    const user = userEvent.setup()
    renderLogin()
    await user.type(screen.getByLabelText('E-mail'), 'ana@example.com')
    await user.type(screen.getByLabelText('Senha'), 'errada')
    await user.click(screen.getByRole('button', { name: 'Entrar' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('E-mail ou senha inválidos.')
  })
})
