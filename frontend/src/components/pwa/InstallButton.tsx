import { Download } from 'lucide-react'
import { useInstallPrompt } from '../../lib/pwa'

/** "Instalar app": aparece só quando o navegador oferece a instalação (o app ganha ícone e janela própria). */
export function InstallButton({ label = 'Instalar app' }: { label?: string }) {
  const install = useInstallPrompt()
  if (!install) return null
  return (
    <button type="button" onClick={() => void install()} className="inline-flex h-9 items-center gap-1 rounded-ctl border border-line px-2 text-sm hover:bg-surface-2">
      <Download className="size-4" aria-hidden="true" />{label}
    </button>
  )
}
