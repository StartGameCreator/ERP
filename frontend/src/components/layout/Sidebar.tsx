import { Building2 } from 'lucide-react'
import { NavLink } from 'react-router-dom'
import { cn } from '../../lib/cn'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { navItems } from './nav'

interface SidebarContentProps {
  collapsed: boolean
  onNavigate?: () => void
}

export function SidebarContent({ collapsed, onNavigate }: SidebarContentProps) {
  const user = useAuthStore((s) => s.user)
  const items = navItems.filter((item) => !item.permission || can(user, item.permission))

  return (
    <div className="flex h-full flex-col gap-2 p-2">
      <div className={cn('flex items-center gap-3 px-2 py-3', collapsed && 'justify-center')}>
        <span className="inline-flex size-9 shrink-0 items-center justify-center rounded-card bg-accent text-accent-fg">
          <Building2 className="size-5" aria-hidden="true" />
        </span>
        {!collapsed && <span className="truncate text-base font-semibold">ERP White Label</span>}
      </div>
      <nav aria-label="Principal" className="flex flex-col gap-1">
        {items.map(({ to, label, icon: Icon, end }) => (
          <NavLink
            key={to}
            to={to}
            end={end}
            title={collapsed ? label : undefined}
            onClick={onNavigate}
            className={({ isActive }) =>
              cn(
                'flex items-center gap-3 rounded-ctl px-3 py-2.5 text-sm transition-colors duration-150 ease-fluent',
                collapsed && 'justify-center',
                isActive ? 'bg-accent-soft font-medium text-accent' : 'text-fg hover:bg-surface-2',
              )
            }
          >
            <Icon className="size-5 shrink-0" aria-hidden="true" />
            <span className={cn(collapsed && 'sr-only')}>{label}</span>
          </NavLink>
        ))}
      </nav>
    </div>
  )
}
