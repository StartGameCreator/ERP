import { LogOut, Menu, PanelLeft, Settings, UserRound } from 'lucide-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { logout } from '../../features/auth/api'
import { useAuthStore } from '../../stores/authStore'
import { useUiStore } from '../../stores/uiStore'
import { Dropdown } from '../ui/Dropdown'
import { NotificationsMenu } from './NotificationsMenu'
import { ThemeToggle } from './ThemeToggle'

function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}

export function Topbar() {
  const navigate = useNavigate()
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const clear = useAuthStore((s) => s.clear)
  const collapsed = useUiStore((s) => s.sidebarCollapsed)
  const toggleSidebar = useUiStore((s) => s.toggleSidebar)
  const setMobileNav = useUiStore((s) => s.setMobileNav)

  const signOut = useMutation({
    mutationFn: logout,
    onSettled: () => {
      clear()
      client.clear()
      navigate('/login', { replace: true })
    },
  })

  return (
    <header className="sticky top-0 z-20 flex h-14 items-center gap-2 border-b border-line bg-surface/80 px-3 backdrop-blur-md sm:px-4">
      <button
        type="button"
        aria-label="Abrir menu"
        onClick={() => setMobileNav(true)}
        className="inline-flex size-10 items-center justify-center rounded-ctl hover:bg-surface-2 lg:hidden"
      >
        <Menu className="size-5" aria-hidden="true" />
      </button>
      <button
        type="button"
        aria-label={collapsed ? 'Expandir menu lateral' : 'Recolher menu lateral'}
        aria-expanded={!collapsed}
        onClick={toggleSidebar}
        className="hidden size-10 items-center justify-center rounded-ctl hover:bg-surface-2 lg:inline-flex"
      >
        <PanelLeft className="size-5" aria-hidden="true" />
      </button>

      <div className="flex-1" />

      <ThemeToggle />
      <NotificationsMenu />
      {user && (
        <Dropdown
          label="Menu do usuário"
          button={
            <span className="flex items-center gap-2 px-1.5 py-1">
              <span className="inline-flex size-8 items-center justify-center rounded-full bg-accent text-xs font-semibold text-accent-fg">
                {initials(user.name)}
              </span>
              <span className="hidden max-w-40 truncate text-sm sm:inline">{user.name}</span>
            </span>
          }
          items={[
            { label: 'Meu perfil', icon: <UserRound className="size-4" aria-hidden="true" />, onSelect: () => navigate('/profile') },
            { label: 'Configurações', icon: <Settings className="size-4" aria-hidden="true" />, onSelect: () => navigate('/settings') },
            { label: 'Sair', icon: <LogOut className="size-4" aria-hidden="true" />, danger: true, onSelect: () => signOut.mutate() },
          ]}
        />
      )}
    </header>
  )
}
