import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { updateProfile } from '../features/profile/api'
import { useThemeStore } from '../lib/theme'
import { fakeUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import SettingsPage from './SettingsPage'

vi.mock('../features/profile/api', () => ({ updateProfile: vi.fn() }))

describe('tela de configurações', () => {
  beforeEach(() => {
    vi.mocked(updateProfile).mockReset().mockResolvedValue(fakeUser)
    useThemeStore.setState({ mode: 'light' })
  })

  it('troca o tema, aplica na hora e salva no perfil', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SettingsPage />)

    expect(screen.getByRole('radio', { name: 'Claro' })).toHaveAttribute('aria-checked', 'true')
    await user.click(screen.getByRole('radio', { name: 'Escuro' }))

    expect(useThemeStore.getState().mode).toBe('dark')
    expect(document.documentElement.dataset.theme).toBe('dark')
    await waitFor(() => expect(vi.mocked(updateProfile).mock.calls[0]?.[0]).toEqual({ preferences: { theme: 'dark' } }))
  })

  it('salva idioma e fuso horário somente quando algo mudou', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SettingsPage />)

    const save = screen.getByRole('button', { name: 'Salvar' })
    expect(save).toBeDisabled()

    await user.selectOptions(screen.getByLabelText('Idioma'), 'en')
    expect(save).toBeEnabled()
    await user.click(save)

    await waitFor(() =>
      expect(vi.mocked(updateProfile).mock.calls[0]?.[0]).toEqual({ locale: 'en', timezone: 'America/Sao_Paulo' }),
    )
  })
})
