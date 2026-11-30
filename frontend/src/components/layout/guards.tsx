import { Navigate, Outlet, useLocation } from 'react-router-dom'
import type { ReactNode } from 'react'
import { useAuthBootstrap } from '../../features/auth/useAuthBootstrap'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { LoadingState } from '../ui/States'

/** Rotas privadas: só com sessão ativa. */
export function RequireAuth() {
  useAuthBootstrap()
  const status = useAuthStore((s) => s.status)
  const location = useLocation()

  if (status === 'unknown') return <LoadingState label="Verificando sessão…" fullPage />
  if (status === 'anonymous') return <Navigate to="/login" replace state={{ from: location.pathname }} />
  return <Outlet />
}

/** Telas de login/recuperação: quem já está logado vai para o dashboard. */
export function RedirectIfAuthenticated() {
  useAuthBootstrap()
  const status = useAuthStore((s) => s.status)

  if (status === 'unknown') return <LoadingState label="Verificando sessão…" fullPage />
  if (status === 'authenticated') return <Navigate to="/" replace />
  return <Outlet />
}

/** Bloqueia a página se faltar a permissão (a API também valida; isto só melhora a UX). Lista = basta uma delas. */
export function RequirePermission({ code, children }: { code: string | string[]; children: ReactNode }) {
  const user = useAuthStore((s) => s.user)
  const codes = Array.isArray(code) ? code : [code]
  if (!codes.some((c) => can(user, c))) return <Navigate to="/" replace />
  return <>{children}</>
}
