import type { LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { cn } from '../../lib/cn'

type Tone = 'default' | 'success' | 'warning' | 'danger'

interface DashboardCardProps {
  title: string
  value: ReactNode
  icon: LucideIcon
  hint?: ReactNode
  tone?: Tone
  action?: ReactNode
}

const tones: Record<Tone, string> = {
  default: 'bg-accent-soft text-accent',
  success: 'bg-success-soft text-success',
  warning: 'bg-warning-soft text-warning',
  danger: 'bg-danger-soft text-danger',
}

export function DashboardCard({ title, value, icon: Icon, hint, tone = 'default', action }: DashboardCardProps) {
  return (
    <section aria-label={title} className="flex flex-col gap-3 rounded-card border border-line bg-surface p-4 shadow-card">
      <div className="flex items-center justify-between">
        <h2 className="text-sm font-medium text-muted">{title}</h2>
        <span className={cn('inline-flex size-9 items-center justify-center rounded-card', tones[tone])}>
          <Icon className="size-5" aria-hidden="true" />
        </span>
      </div>
      <div className="text-2xl font-semibold">{value}</div>
      {hint && <p className="text-xs text-muted">{hint}</p>}
      {action}
    </section>
  )
}
