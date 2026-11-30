import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { changePassword, listDevices, listSessions, revokeDevice, revokeSession, updateProfile } from '../features/profile/api'
import { fakeUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import ProfilePage from './ProfilePage'

vi.mock('../features/profile/api', () => ({
  updateProfile: vi.fn(),
  changePassword: vi.fn(),
  mfaSetup: vi.fn(),
  mfaConfirm: vi.fn(),
  mfaDisable: vi.fn(),
  listDevices: vi.fn(),
  revokeDevice: vi.fn(),
  revokeOtherDevices: vi.fn(),
  listSessions: vi.fn(),
  revokeSession: vi.fn(),
  revokeOtherSessions: vi.fn(),
}))
vi.mock('../features/auth/api', () => ({ fetchMe: vi.fn() }))

const sessions = [
  { ref: 'a'.repeat(32), ip: '10.0.0.5', agent: 'Mozilla/5.0 Chrome/120.0 Safari/537.36', created_at: '2026-11-13T10:00:00+00:00', current: false },
  { ref: 'b'.repeat(32), ip: '127.0.0.1', agent: 'Mozilla/5.0 Firefox/130.0', created_at: '2026-11-13T11:00:00+00:00', current: true },
]
const devices = [
  { id: 1, name: 'Celular da Ana', last_used_at: null, created_at: '2026-11-12T10:00:00+00:00', expires_at: null, current: false },
]

describe('tela de perfil', () => {
  beforeEach(() => {
    vi.mocked(updateProfile).mockReset()
    vi.mocked(changePassword).mockReset()
    vi.mocked(revokeSession).mockReset().mockResolvedValue(undefined)
    vi.mocked(revokeDevice).mockReset().mockResolvedValue(undefined)
    vi.mocked(listSessions).mockReset().mockResolvedValue(sessions)
    vi.mocked(listDevices).mockReset().mockResolvedValue(devices)
  })

  it('mostra todas as seções', async () => {
    renderWithProviders(<ProfilePage />)
    for (const name of ['Dados pessoais', 'Alterar senha', 'Autenticação em duas etapas', 'Sessões do navegador', 'Dispositivos conectados']) {
      expect(screen.getByRole('region', { name })).toBeInTheDocument()
    }
  })

  it('salva o nome informado', async () => {
    vi.mocked(updateProfile).mockResolvedValue({ ...fakeUser, name: 'Ana Maria' })
    const user = userEvent.setup()
    renderWithProviders(<ProfilePage />)

    const field = screen.getByLabelText('Nome')
    await user.clear(field)
    await user.type(field, 'Ana Maria')
    await user.click(screen.getByRole('button', { name: 'Salvar alterações' }))

    await waitFor(() => expect(vi.mocked(updateProfile).mock.calls[0]?.[0]).toEqual({ name: 'Ana Maria', phone: null }))
  })

  it('valida a confirmação de senha antes de enviar', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ProfilePage />)

    await user.type(screen.getByLabelText('Senha atual'), 'SenhaAtual123')
    await user.type(screen.getByLabelText('Nova senha'), 'NovaSenha123')
    await user.type(screen.getByLabelText('Confirmar nova senha'), 'Diferente123')
    await user.click(screen.getByRole('button', { name: 'Alterar senha' }))

    expect(await screen.findByText('As senhas não coincidem.')).toBeInTheDocument()
    expect(changePassword).not.toHaveBeenCalled()
  })

  it('lista sessões do navegador e marca a atual', async () => {
    renderWithProviders(<ProfilePage />)
    const region = screen.getByRole('region', { name: 'Sessões do navegador' })

    expect(await within(region).findByText('Google Chrome')).toBeInTheDocument()
    expect(within(region).getByText('Firefox (esta sessão)')).toBeInTheDocument()
    expect(within(region).getAllByRole('button', { name: 'Encerrar' })).toHaveLength(1) // a atual não tem botão
  })

  it('encerra uma sessão após confirmar', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ProfilePage />)
    const region = screen.getByRole('region', { name: 'Sessões do navegador' })

    await user.click(await within(region).findByRole('button', { name: 'Encerrar' }))
    await user.click(screen.getByRole('button', { name: 'Encerrar sessão' }))

    await waitFor(() => expect(vi.mocked(revokeSession).mock.calls[0]?.[0]).toBe('a'.repeat(32)))
  })

  it('desconecta um dispositivo após confirmar', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ProfilePage />)
    const region = screen.getByRole('region', { name: 'Dispositivos conectados' })

    await user.click(await within(region).findByRole('button', { name: 'Desconectar' }))
    const confirm = screen.getAllByRole('button', { name: 'Desconectar' })
    await user.click(confirm[confirm.length - 1]!)

    await waitFor(() => expect(vi.mocked(revokeDevice).mock.calls[0]?.[0]).toBe(1))
  })
})
