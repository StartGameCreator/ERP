import { Activity, LayoutDashboard, ScrollText, Settings, UserRound } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'

export interface NavItem {
  to: string
  label: string
  icon: LucideIcon
  end?: boolean
  permission?: string
}

// Só entram itens que têm página real. Novos módulos acrescentam suas entradas aqui.
export const navItems: NavItem[] = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true },
  { to: '/audit', label: 'Auditoria', icon: ScrollText, permission: 'audit.view' },
  { to: '/system', label: 'Saúde do sistema', icon: Activity, permission: 'system.monitor' },
  { to: '/profile', label: 'Meu perfil', icon: UserRound },
  { to: '/settings', label: 'Configurações', icon: Settings },
]
