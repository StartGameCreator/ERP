import { Moon, Sun } from 'lucide-react'
import { resolveTheme, useThemeStore } from '../../lib/theme'
import { useAuthStore } from '../../stores/authStore'
import { updateProfile } from '../../features/profile/api'

/** Alterna claro/escuro. Se houver sessão, grava a preferência no perfil (sem bloquear a UI). */
export function ThemeToggle() {
  const mode = useThemeStore((s) => s.mode)
  const setMode = useThemeStore((s) => s.setMode)
  const authenticated = useAuthStore((s) => s.status === 'authenticated')
  const isDark = resolveTheme(mode) === 'dark'

  const toggle = () => {
    const next = isDark ? 'light' : 'dark'
    setMode(next)
    if (authenticated) void updateProfile({ preferences: { theme: next } }).catch(() => undefined)
  }

  return (
    <button
      type="button"
      onClick={toggle}
      aria-label="Alternar tema claro/escuro"
      aria-pressed={isDark}
      className="inline-flex size-10 items-center justify-center rounded-ctl hover:bg-surface-2"
    >
      {isDark ? <Sun className="size-5" aria-hidden="true" /> : <Moon className="size-5" aria-hidden="true" />}
    </button>
  )
}
