import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fakeUser } from '../../test/fixtures'
import { useAuthStore } from '../../stores/authStore'
import { RedirectIfAuthenticated, RequireAuth, RequirePermission } from './guards'

vi.mock('../../features/auth/api', () => ({ fetchMe: vi.fn() }))

function renderAt(path: string) {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route element={<RedirectIfAuthenticated />}>
          <Route path="/login" element={<p>tela de login</p>} />
        </Route>
        <Route element={<RequireAuth />}>
          <Route path="/" element={<p>área privada</p>} />
          <Route
            path="/audit"
            element={
              <RequirePermission code="audit.view">
                <p>auditoria</p>
              </RequirePermission>
            }
          />
          <Route
            path="/payments"
            element={
              <RequirePermission code={['finance.manage', 'billing.manage']}>
                <p>pagamentos</p>
              </RequirePermission>
            }
          />
        </Route>
      </Routes>
    </MemoryRouter>,
  )
}

describe('rotas protegidas', () => {
  beforeEach(() => useAuthStore.setState({ user: null, status: 'anonymous' }))

  it('visitante é enviado ao login', () => {
    renderAt('/')
    expect(screen.getByText('tela de login')).toBeInTheDocument()
  })

  it('usuário autenticado acessa a área privada', () => {
    useAuthStore.setState({ user: fakeUser, status: 'authenticated' })
    renderAt('/')
    expect(screen.getByText('área privada')).toBeInTheDocument()
  })

  it('usuário autenticado não volta para a tela de login', () => {
    useAuthStore.setState({ user: fakeUser, status: 'authenticated' })
    renderAt('/login')
    expect(screen.getByText('área privada')).toBeInTheDocument()
  })

  it('sem permissão, a página restrita redireciona; com permissão, abre', () => {
    useAuthStore.setState({ user: fakeUser, status: 'authenticated' })
    const first = renderAt('/audit')
    expect(screen.queryByText('auditoria')).not.toBeInTheDocument()
    first.unmount()

    useAuthStore.setState({ user: { ...fakeUser, permissions: ['audit.view'] }, status: 'authenticated' })
    renderAt('/audit')
    expect(screen.getByText('auditoria')).toBeInTheDocument()
  })

  it('lista de permissões: basta uma delas', () => {
    useAuthStore.setState({ user: { ...fakeUser, permissions: ['pos.sell'] }, status: 'authenticated' })
    const first = renderAt('/payments')
    expect(screen.queryByText('pagamentos')).not.toBeInTheDocument()
    first.unmount()

    useAuthStore.setState({ user: { ...fakeUser, permissions: ['billing.manage'] }, status: 'authenticated' })
    renderAt('/payments')
    expect(screen.getByText('pagamentos')).toBeInTheDocument()
  })
})
