import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useThemeStore } from '../../lib/theme'
import { useAuthStore } from '../../stores/authStore'
import { useUiStore } from '../../stores/uiStore'
import { fakeUser } from '../../test/fixtures'
import { AppShell } from './AppShell'

vi.mock('../../features/notifications/api', () => ({
  listNotifications: vi.fn().mockResolvedValue({ items: [], unread: 0 }),
  markAllRead: vi.fn(),
  markRead: vi.fn(),
}))
vi.mock('../../features/profile/api', () => ({ updateProfile: vi.fn().mockResolvedValue(undefined) }))
vi.mock('../../features/auth/api', () => ({ logout: vi.fn() }))

function renderShell(user = fakeUser) {
  useAuthStore.setState({ user, status: 'authenticated' })
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/']}>
        <Routes>
          <Route element={<AppShell />}>
            <Route path="/" element={<p>conteúdo da página</p>} />
          </Route>
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('AppShell (layout)', () => {
  beforeEach(() => {
    useUiStore.setState({ sidebarCollapsed: false, mobileNavOpen: false })
    useThemeStore.setState({ mode: 'light' })
  })

  it('renderiza menu lateral, barra superior e conteúdo', () => {
    renderShell()
    expect(screen.getByRole('main')).toHaveTextContent('conteúdo da página')
    expect(screen.getByRole('complementary', { name: 'Navegação lateral' })).toBeInTheDocument()
    expect(screen.getByRole('banner')).toBeInTheDocument()
  })

  it('layout responsivo: menu lateral só no desktop, botão de menu só no mobile', () => {
    renderShell()
    expect(screen.getByRole('complementary', { name: 'Navegação lateral' })).toHaveClass('hidden', 'lg:flex')
    expect(screen.getByRole('button', { name: 'Abrir menu' })).toHaveClass('lg:hidden')
  })

  it('abre o menu móvel (gaveta) e navega', async () => {
    renderShell()
    await userEvent.click(screen.getByRole('button', { name: 'Abrir menu' }))
    expect(screen.getByRole('dialog', { name: 'Menu' })).toBeInTheDocument()
  })

  it('recolhe e expande o menu lateral', async () => {
    renderShell()
    const toggle = screen.getByRole('button', { name: 'Recolher menu lateral' })
    await userEvent.click(toggle)
    expect(useUiStore.getState().sidebarCollapsed).toBe(true)
    expect(screen.getByRole('button', { name: 'Expandir menu lateral' })).toBeInTheDocument()
  })

  it('alterna tema claro/escuro', async () => {
    renderShell()
    await userEvent.click(screen.getByRole('button', { name: 'Alternar tema claro/escuro' }))
    expect(document.documentElement.dataset.theme).toBe('dark')
    await userEvent.click(screen.getByRole('button', { name: 'Alternar tema claro/escuro' }))
    expect(document.documentElement.dataset.theme).toBe('light')
  })

  it('o item Auditoria só aparece com permissão', () => {
    const first = renderShell()
    expect(screen.queryByRole('link', { name: 'Auditoria' })).not.toBeInTheDocument()
    first.unmount()
    renderShell({ ...fakeUser, permissions: ['audit.view'] })
    expect(screen.getAllByRole('link', { name: 'Auditoria' }).length).toBeGreaterThan(0)
  })
})
