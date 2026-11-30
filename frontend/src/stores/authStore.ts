import { create } from 'zustand'
import type { User } from '../lib/types'

export type AuthStatus = 'unknown' | 'authenticated' | 'anonymous'

/** Último usuário logado neste aparelho: permite abrir o caixa off-line (SEUPDV, Fase 18). Some ao sair ou ao perder a sessão. */
const CACHE = 'erp.session-user'

export function cachedUser(): User | null {
  try {
    const raw = localStorage.getItem(CACHE)
    return raw ? (JSON.parse(raw) as User) : null
  } catch {
    return null
  }
}

interface AuthState {
  user: User | null
  status: AuthStatus
  /** Sessão de quando o servidor estava inacessível (dados do último login neste aparelho). */
  offline: boolean
  setUser: (user: User) => void
  setOfflineUser: (user: User) => void
  clear: () => void
}

export const useAuthStore = create<AuthState>()((set) => ({
  user: null,
  status: 'unknown',
  offline: false,
  setUser: (user) => {
    try { localStorage.setItem(CACHE, JSON.stringify(user)) } catch { /* modo privado */ }
    set({ user, status: 'authenticated', offline: false })
  },
  setOfflineUser: (user) => set({ user, status: 'authenticated', offline: true }),
  clear: () => {
    try { localStorage.removeItem(CACHE) } catch { /* modo privado */ }
    set({ user: null, status: 'anonymous', offline: false })
  },
}))
