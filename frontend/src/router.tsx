// Arquivo de configuração de rotas (não é um módulo de componentes): fast refresh não se aplica.
// oxlint-disable react/only-export-components
import { lazy, Suspense } from 'react'
import type { ReactNode } from 'react'
import { createBrowserRouter } from 'react-router-dom'
import type { RouteObject } from 'react-router-dom'
import { AppShell } from './components/layout/AppShell'
import { RedirectIfAuthenticated, RequireAuth, RequirePermission } from './components/layout/guards'
import { LoadingState } from './components/ui/States'

// Cada página vira um "chunk" carregado sob demanda (reduz o pacote inicial).
const AuditPage = lazy(() => import('./pages/AuditPage'))
const DashboardPage = lazy(() => import('./pages/DashboardPage'))
const EmailVerifiedPage = lazy(() => import('./pages/EmailVerifiedPage'))
const ForgotPasswordPage = lazy(() => import('./pages/ForgotPasswordPage'))
const LoginPage = lazy(() => import('./pages/LoginPage'))
const NotFoundPage = lazy(() => import('./pages/NotFoundPage'))
const ProfilePage = lazy(() => import('./pages/ProfilePage'))
const ResetPasswordPage = lazy(() => import('./pages/ResetPasswordPage'))
const SettingsPage = lazy(() => import('./pages/SettingsPage'))

const page = (element: ReactNode) => <Suspense fallback={<LoadingState label="Carregando…" />}>{element}</Suspense>

export const routes: RouteObject[] = [
  {
    element: <RedirectIfAuthenticated />,
    children: [
      { path: '/login', element: page(<LoginPage />) },
      { path: '/forgot-password', element: page(<ForgotPasswordPage />) },
      { path: '/reset-password', element: page(<ResetPasswordPage />) },
    ],
  },
  { path: '/email-verified', element: page(<EmailVerifiedPage />) },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <AppShell />,
        children: [
          { path: '/', element: page(<DashboardPage />) },
          { path: '/profile', element: page(<ProfilePage />) },
          { path: '/settings', element: page(<SettingsPage />) },
          {
            path: '/audit',
            element: (
              <RequirePermission code="audit.view">{page(<AuditPage />)}</RequirePermission>
            ),
          },
        ],
      },
    ],
  },
  { path: '*', element: page(<NotFoundPage />) },
]

export const router = createBrowserRouter(routes)
