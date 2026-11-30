import { createBrowserRouter } from 'react-router-dom'
import type { RouteObject } from 'react-router-dom'
import { AppShell } from './components/layout/AppShell'
import { RedirectIfAuthenticated, RequireAuth, RequirePermission } from './components/layout/guards'
import AuditPage from './pages/AuditPage'
import DashboardPage from './pages/DashboardPage'
import EmailVerifiedPage from './pages/EmailVerifiedPage'
import ForgotPasswordPage from './pages/ForgotPasswordPage'
import LoginPage from './pages/LoginPage'
import NotFoundPage from './pages/NotFoundPage'
import ProfilePage from './pages/ProfilePage'
import ResetPasswordPage from './pages/ResetPasswordPage'
import SettingsPage from './pages/SettingsPage'
import SystemHealthPage from './pages/SystemHealthPage'

export const routes: RouteObject[] = [
  {
    element: <RedirectIfAuthenticated />,
    children: [
      { path: '/login', element: <LoginPage /> },
      { path: '/forgot-password', element: <ForgotPasswordPage /> },
      { path: '/reset-password', element: <ResetPasswordPage /> },
    ],
  },
  { path: '/email-verified', element: <EmailVerifiedPage /> },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <AppShell />,
        children: [
          { path: '/', element: <DashboardPage /> },
          { path: '/profile', element: <ProfilePage /> },
          { path: '/settings', element: <SettingsPage /> },
          {
            path: '/audit',
            element: (
              <RequirePermission code="audit.view">
                <AuditPage />
              </RequirePermission>
            ),
          },
          {
            path: '/system',
            element: (
              <RequirePermission code="system.monitor">
                <SystemHealthPage />
              </RequirePermission>
            ),
          },
        ],
      },
    ],
  },
  { path: '*', element: <NotFoundPage /> },
]

export const router = createBrowserRouter(routes)
