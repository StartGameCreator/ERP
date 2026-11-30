import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '../../stores/authStore'
import { fakeUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { fetchMe } from '../auth/api'
import { mfaConfirm, mfaDisable, mfaSetup } from './api'
import { MfaPanel } from './MfaPanel'

vi.mock('./api', () => ({ mfaSetup: vi.fn(), mfaConfirm: vi.fn(), mfaDisable: vi.fn() }))
vi.mock('../auth/api', () => ({ fetchMe: vi.fn() }))

describe('painel de MFA', () => {
  beforeEach(() => {
    vi.mocked(mfaSetup).mockReset()
    vi.mocked(mfaConfirm).mockReset()
    vi.mocked(mfaDisable).mockReset()
    vi.mocked(fetchMe).mockReset()
  })

  it('ativa o MFA: segredo, confirmação por código e códigos de recuperação', async () => {
    vi.mocked(mfaSetup).mockResolvedValue({ secret: 'JBSWY3DPEHPK3PXP', otpauth_url: 'otpauth://totp/ERP:ana@example.com?secret=JBSWY3DPEHPK3PXP' })
    vi.mocked(mfaConfirm).mockResolvedValue(['abcde-fghij', 'klmno-pqrst'])
    vi.mocked(fetchMe).mockResolvedValue({ ...fakeUser, mfa_enabled: true })
    const user = userEvent.setup()
    renderWithProviders(<MfaPanel />)

    await user.click(screen.getByRole('button', { name: 'Ativar autenticação em duas etapas' }))
    expect(await screen.findByText('JBSWY3DPEHPK3PXP')).toBeInTheDocument()

    await user.type(screen.getByLabelText('Código de 6 dígitos'), '123456')
    await user.click(screen.getByRole('button', { name: 'Confirmar' }))

    await waitFor(() => expect(vi.mocked(mfaConfirm).mock.calls[0]?.[0]).toBe('123456'))
    expect(await screen.findByText('abcde-fghij')).toBeInTheDocument()
    await waitFor(() => expect(useAuthStore.getState().user?.mfa_enabled).toBe(true))
  })

  it('o botão Confirmar só habilita com 6 dígitos', async () => {
    vi.mocked(mfaSetup).mockResolvedValue({ secret: 'ABC', otpauth_url: 'otpauth://totp/x?secret=ABC' })
    const user = userEvent.setup()
    renderWithProviders(<MfaPanel />)

    await user.click(screen.getByRole('button', { name: 'Ativar autenticação em duas etapas' }))
    await screen.findByText('ABC')

    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeDisabled()
    await user.type(screen.getByLabelText('Código de 6 dígitos'), '12345')
    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeDisabled()
  })

  it('desativa o MFA exigindo senha e código', async () => {
    vi.mocked(mfaDisable).mockResolvedValue(undefined)
    vi.mocked(fetchMe).mockResolvedValue({ ...fakeUser, mfa_enabled: false })
    const user = userEvent.setup()
    renderWithProviders(<MfaPanel />, { user: { ...fakeUser, mfa_enabled: true } })

    await user.click(screen.getByRole('button', { name: 'Desativar' }))
    // com o diálogo aberto há dois botões "Desativar": o do painel e o do rodapé do diálogo
    const buttons = screen.getAllByRole('button', { name: 'Desativar' })
    const confirm = buttons[buttons.length - 1]!
    expect(confirm).toBeDisabled() // sem senha e código ainda

    await user.type(screen.getByLabelText('Senha'), 'SenhaAtual123')
    await user.type(screen.getByLabelText('Código do autenticador ou de recuperação'), 'abcde-fghij')
    await user.click(confirm)

    await waitFor(() => expect(vi.mocked(mfaDisable).mock.calls[0]?.[0]).toEqual({ password: 'SenhaAtual123', code: 'abcde-fghij' }))
  })
})
