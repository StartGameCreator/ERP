import { useEffect } from 'react'
import { applyTheme, useThemeStore } from '../../lib/theme'
import type { User } from '../../lib/types'
import { toApiError } from '../../lib/api'
import { cachedUser, useAuthStore } from '../../stores/authStore'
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
      .catch((e: unknown) => {
        // Sem rede (não é sessão inválida): entra com o último usuário deste aparelho, para o caixa off-line funcionar.
        const cached = cachedUser()
        if (toApiError(e).code === 'NETWORK_ERROR' && cached) useAuthStore.getState().setOfflineUser(cached)
        else useAuthStore.getState().clear()
      })
      .finally(() => {
        inflight = null
      })
  }, [status])
}
