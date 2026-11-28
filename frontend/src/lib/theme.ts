import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import type { ThemeMode } from './types'

export function resolveTheme(mode: ThemeMode): 'light' | 'dark' {
  if (mode === 'system') {
    const query = window.matchMedia?.('(prefers-color-scheme: dark)')
    return query?.matches ? 'dark' : 'light'
  }
  return mode
}

export function applyTheme(mode: ThemeMode): void {
  document.documentElement.dataset.theme = resolveTheme(mode)
}

interface ThemeState {
  mode: ThemeMode
  setMode: (mode: ThemeMode) => void
}

export const useThemeStore = create<ThemeState>()(
  persist(
    (set) => ({
      mode: 'system',
      setMode: (mode) => {
        applyTheme(mode)
        set({ mode })
      },
    }),
    {
      name: 'erp.theme',
      onRehydrateStorage: () => (state) => {
        if (state) applyTheme(state.mode)
      },
    },
  ),
)

/** Aplica o tema salvo e acompanha mudanças do sistema quando o modo é "system". */
export function initTheme(): void {
  applyTheme(useThemeStore.getState().mode)
  const query = window.matchMedia?.('(prefers-color-scheme: dark)')
  query?.addEventListener('change', () => {
    if (useThemeStore.getState().mode === 'system') applyTheme('system')
  })
}
