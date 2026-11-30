import type { ReactNode } from 'react'

/** Bloco de conteúdo com título (cartão), usado nas telas de configuração. */
export function Section({ title, description, actions, children }: { title: string; description?: string; actions?: ReactNode; children: ReactNode }) {
  return (
    <section aria-label={title} className="rounded-card border border-line bg-surface p-5 shadow-card">
      <div className="flex items-start justify-between gap-4">
        <h2 className="text-base font-semibold">{title}</h2>
        {actions}
      </div>
      {description && <p className="mb-4 text-sm text-muted">{description}</p>}
      {!description && <div className="mb-4" />}
      {children}
    </section>
  )
}
