import type { ReactNode } from 'react'
import { cn } from '../../lib/cn'
import type { HealthLevel } from './api'
import { levelLabel } from './labels'

const dot: Record<HealthLevel, string> = {
  operational: 'bg-success',
  degraded: 'bg-warning',
  down: 'bg-danger',
  disabled: 'bg-muted',
  unknown: 'bg-muted',
}

const badge: Record<HealthLevel, string> = {
  operational: 'bg-success-soft text-success',
  degraded: 'bg-warning-soft text-warning',
  down: 'bg-danger-soft text-danger',
  disabled: 'bg-surface-2 text-muted',
  unknown: 'bg-surface-2 text-muted',
}

const bar: Record<HealthLevel, string> = {
  operational: 'bg-success',
  degraded: 'bg-warning',
  down: 'bg-danger',
  disabled: 'bg-muted',
  unknown: 'bg-muted',
}

export function StatusDot({ level, className }: { level: HealthLevel; className?: string }) {
  return (
    <span
      aria-hidden="true"
      className={cn('inline-block size-2.5 shrink-0 rounded-full', dot[level], level === 'down' && 'animate-pulse', className)}
    />
  )
}

export function StatusBadge({ level, children }: { level: HealthLevel; children?: ReactNode }) {
  return (
    <span className={cn('inline-flex items-center rounded-ctl px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide', badge[level])}>
      {children ?? levelLabel[level]}
    </span>
  )
}

export function ProgressBar({ value, level, label }: { value: number | null | undefined; level: HealthLevel; label: string }) {
  const pct = Math.max(0, Math.min(100, value ?? 0))
  return (
    <div
      role="progressbar"
      aria-label={label}
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={value == null ? undefined : Math.round(pct)}
      className="h-1.5 w-full overflow-hidden rounded-full bg-surface-2"
    >
      <div className={cn('h-full rounded-full transition-[width] duration-500', bar[level])} style={{ width: `${pct}%` }} />
    </div>
  )
}

export function Panel({ title, subtitle, action, children, className }: { title?: ReactNode; subtitle?: ReactNode; action?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <section className={cn('rounded-card border border-line bg-surface p-4 shadow-card', className)}>
      {(title || action) && (
        <header className="mb-3 flex items-start justify-between gap-3">
          <div className="min-w-0">
            {title && <h2 className="text-sm font-semibold">{title}</h2>}
            {subtitle && <p className="truncate text-xs text-muted">{subtitle}</p>}
          </div>
          {action}
        </header>
      )}
      {children}
    </section>
  )
}

export function KeyValues({ rows }: { rows: [ReactNode, ReactNode][] }) {
  return (
    <dl className="divide-y divide-line text-sm">
      {rows.map(([k, v], i) => (
        <div key={i} className="flex items-baseline justify-between gap-4 py-1.5">
          <dt className="shrink-0 text-muted">{k}</dt>
          <dd className="min-w-0 break-words text-right font-medium">{v ?? '—'}</dd>
        </div>
      ))}
    </dl>
  )
}

export function MetricCard({ title, value, hint, level, percent }: { title: string; value: ReactNode; hint?: ReactNode; level: HealthLevel; percent?: number | null }) {
  return (
    <section aria-label={title} className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4 shadow-card">
      <div className="flex items-center justify-between">
        <h3 className="text-xs font-medium uppercase tracking-wide text-muted">{title}</h3>
        <StatusDot level={level} />
      </div>
      <div className="text-2xl font-semibold tabular-nums">{value}</div>
      {hint && <p className="text-xs text-muted">{hint}</p>}
      {percent !== undefined && <ProgressBar value={percent} level={level} label={title} />}
    </section>
  )
}
