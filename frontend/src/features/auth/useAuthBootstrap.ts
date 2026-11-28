import { useEffect } from 'react'
import { applyTheme, useThemeStore } from '../../lib/theme'
import type { User } from '../../lib/types'
import { useAuthStore } from '../../stores/authStore'
import { fetchMe } from './api'

let inflight: Promise<void> | null = null

/** Aplica o usuário logado ao estado global (e o tema salvo no perfil dele). */
export function signIn(user: User): void {
  useAuthStore.getState().setUser(user)
  const theme = user.profile.preferences.theme
  if (theme) {
    useThemeStore.getState().setMode(theme)
    applyTheme(theme)
  }
}

/** Na primeira carga, pergunta à API se já existe sessão ativa. */
export function useAuthBootstrap(): void {
  const status = useAuthStore((s) => s.status)

  useEffect(() => {
    if (status !== 'unknown' || inflight) return
    inflight = fetchMe()
      .then((user) => signIn(user))
      .catch(() => useAuthStore.getState().clear())
      .finally(() => {
        inflight = null
      })
  }, [status])
}
