import { CheckCircle2, Info, X, XCircle } from 'lucide-react'
import { useEffect } from 'react'
import { cn } from '../../lib/cn'
import { useToastStore } from '../../stores/toastStore'
import type { ToastItem } from '../../stores/toastStore'

const icons = { success: CheckCircle2, error: XCircle, info: Info } as const
const tones = {
  success: 'text-success',
  error: 'text-danger',
  info: 'text-accent',
} as const

function ToastView({ item }: { item: ToastItem }) {
  const dismiss = useToastStore((s) => s.dismiss)
  const Icon = icons[item.kind]

  useEffect(() => {
    const timer = window.setTimeout(() => dismiss(item.id), 5000)
    return () => window.clearTimeout(timer)
  }, [item.id, dismiss])

  return (
    <div className="flex w-full max-w-sm items-start gap-3 rounded-card border border-line bg-surface p-3 shadow-flyout">
      <Icon className={cn('mt-0.5 size-5 shrink-0', tones[item.kind])} aria-hidden="true" />
      <div className="min-w-0 flex-1">
        <p className="text-sm font-medium">{item.title}</p>
        {item.description && <p className="text-xs text-muted">{item.description}</p>}
      </div>
      <button
        type="button"
        aria-label="Dispensar notificação"
        onClick={() => dismiss(item.id)}
        className="rounded-ctl p-1 text-muted hover:bg-surface-2"
      >
        <X className="size-4" aria-hidden="true" />
      </button>
    </div>
  )
}

export function Toaster() {
  const toasts = useToastStore((s) => s.toasts)
  return (
    <div
      role="status"
      aria-live="polite"
      className="pointer-events-none fixed inset-x-0 bottom-0 z-50 flex flex-col items-center gap-2 p-4 sm:items-end"
    >
      {toasts.map((t) => (
        <div key={t.id} className="pointer-events-auto w-full max-w-sm">
          <ToastView item={t} />
        </div>
      ))}
    </div>
  )
}
