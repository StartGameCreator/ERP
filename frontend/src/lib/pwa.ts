import { useEffect, useState } from 'react'

/** Apps instaláveis (PWA) servidos por este frontend — Fases 16 a 18. */
export type AppId = 'seupos' | 'seupos-food' | 'seupdv'

interface InstallPromptEvent extends Event { prompt: () => Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> }

let deferred: InstallPromptEvent | null = null
const listeners = new Set<() => void>()
const notify = () => listeners.forEach((l) => l())

/** Registra o service worker (só no build de produção; no dev o Vite serve tudo ao vivo). */
export function registerServiceWorker(): void {
  if (typeof window === 'undefined') return
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); deferred = e as InstallPromptEvent; notify() })
  window.addEventListener('appinstalled', () => { deferred = null; notify() })
  if (import.meta.env.PROD && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => { void navigator.serviceWorker.register('/sw.js').catch(() => undefined) })
  }
}

/** Liga a página ao manifesto do app (nome, ícone e tela inicial na instalação). */
export function useAppManifest(app: AppId): void {
  useEffect(() => {
    let link = document.querySelector<HTMLLinkElement>('link[rel="manifest"]')
    if (!link) {
      link = document.createElement('link')
      link.rel = 'manifest'
      document.head.appendChild(link)
    }
    link.href = `/apps/${app}/manifest.webmanifest`
    return () => { link?.remove() }
  }, [app])
}

/** Oferta de instalação do navegador (Chrome/Edge/Android); null quando não há (já instalado ou não suportado). */
export function useInstallPrompt(): (() => Promise<boolean>) | null {
  const [, setTick] = useState(0)
  useEffect(() => {
    const update = () => setTick((t) => t + 1)
    listeners.add(update)
    return () => { listeners.delete(update) }
  }, [])
  if (!deferred) return null
  return async () => {
    const event = deferred
    if (!event) return false
    await event.prompt()
    const choice = await event.userChoice
    deferred = null
    notify()
    return choice.outcome === 'accepted'
  }
}

/** Está rodando como app instalado (janela própria)? */
export const isStandalone = (): boolean =>
  typeof window !== 'undefined' && (window.matchMedia?.('(display-mode: standalone)').matches || (navigator as Navigator & { standalone?: boolean }).standalone === true)
