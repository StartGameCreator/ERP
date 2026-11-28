import { Building2, LayoutDashboard, MapPin, Palette, ScrollText, Settings, ShieldCheck, Store, UserRound, Users } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import type { User } from '../../lib/types'

export interface NavItem {
  to: string
  label: string
  icon: LucideIcon
  end?: boolean
  permission?: string
  /** Regra extra de exibição (ex.: depende do nível da conta). */
  visible?: (user: User) => boolean
}

// Só entram itens que têm página real. Novos módulos acrescentam suas entradas aqui.
export const navItems: NavItem[] = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true },
  { to: '/resellers', label: 'Revendedores', icon: Store, permission: 'resellers.view' },
  { to: '/tenants', label: 'Empresas', icon: Building2, permission: 'tenants.view' },
  { to: '/branches', label: 'Filiais', icon: MapPin, permission: 'branches.view' },
  // Marca do próprio revendedor; a plataforma acessa pela tela de Revendedores.
  { to: '/brand', label: 'Marca', icon: Palette, permission: 'brand.manage', visible: (u) => u.reseller_id !== null && u.tenant_id === null },
  { to: '/users', label: 'Usuários', icon: Users, permission: 'users.view' },
  { to: '/roles', label: 'Papéis', icon: ShieldCheck, permission: 'roles.manage' },
  { to: '/audit', label: 'Auditoria', icon: ScrollText, permission: 'audit.view' },
  { to: '/profile', label: 'Meu perfil', icon: UserRound },
  { to: '/settings', label: 'Configurações', icon: Settings },
]
