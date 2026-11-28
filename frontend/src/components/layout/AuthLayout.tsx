import type { ReactNode } from 'react'
import { BrandLogo } from '../ui/BrandLogo'
import { ThemeToggle } from './ThemeToggle'

export function AuthLayout({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  return (
    <div className="relative flex min-h-dvh items-center justify-center bg-canvas p-4">
      <div className="absolute right-3 top-3">
        <ThemeToggle />
      </div>
      <main className="w-full max-w-md rounded-flyout border border-line bg-surface/90 p-6 shadow-dialog backdrop-blur-md sm:p-8">
        <div className="mb-6 flex flex-col items-center gap-3 text-center">
          <BrandLogo className="size-28" />
          <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
          {subtitle && <p className="text-sm text-muted">{subtitle}</p>}
        </div>
        {children}
      </main>
    </div>
  )
}
