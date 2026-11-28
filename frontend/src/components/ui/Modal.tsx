import { X } from 'lucide-react'
import { useEffect, useRef } from 'react'
import type { ReactNode } from 'react'
import { cn } from '../../lib/cn'

interface DialogShellProps {
  open: boolean
  onClose: () => void
  title: string
  children: ReactNode
  footer?: ReactNode
  className: string
}

/** <dialog> nativo: foco preso, ESC e fundo inerte vêm do navegador. */
function DialogShell({ open, onClose, title, children, footer, className }: DialogShellProps) {
  const ref = useRef<HTMLDialogElement>(null)
  // Valor atual de `open` para o evento nativo "close", que chega depois do efeito.
  const openRef = useRef(open)

  useEffect(() => {
    openRef.current = open
    const dialog = ref.current
    if (!dialog) return
    if (open && !dialog.open) dialog.showModal()
    if (!open && dialog.open) dialog.close()
  }, [open])

  return (
    <dialog
      ref={ref}
      aria-label={title}
      // O "close" nativo dispara também quando o próprio componente fecha o diálogo (open=false).
      // Só repassa ao pai quando o fechamento veio do usuário (ESC); senão, trocar de um diálogo
      // para outro (ex.: QR Code -> códigos de recuperação) fecharia o segundo logo em seguida.
      onClose={() => {
        if (openRef.current) onClose()
      }}
      onClick={(e) => {
        if (e.target === e.currentTarget) onClose()
      }}
      className={cn('border border-line bg-surface p-0 text-fg shadow-dialog backdrop:bg-black/40', className)}
    >
      {open && (
        <div className="flex max-h-[inherit] flex-col">
          <header className="flex items-center justify-between gap-4 border-b border-line px-5 py-4">
            <h2 className="text-lg font-semibold">{title}</h2>
            <button
              type="button"
              aria-label="Fechar"
              onClick={onClose}
              className="rounded-ctl p-1.5 text-muted hover:bg-surface-2"
            >
              <X className="size-5" aria-hidden="true" />
            </button>
          </header>
          <div className="overflow-y-auto px-5 py-4">{children}</div>
          {footer && <footer className="flex justify-end gap-2 border-t border-line px-5 py-3">{footer}</footer>}
        </div>
      )}
    </dialog>
  )
}

interface ModalProps {
  open: boolean
  onClose: () => void
  title: string
  children: ReactNode
  footer?: ReactNode
  size?: 'sm' | 'md' | 'lg'
}

const sizes = { sm: 'max-w-sm', md: 'max-w-lg', lg: 'max-w-2xl' } as const

export function Modal({ open, onClose, title, children, footer, size = 'md' }: ModalProps) {
  return (
    <DialogShell
      open={open}
      onClose={onClose}
      title={title}
      footer={footer}
      className={cn('m-auto w-[calc(100%-2rem)] rounded-flyout', sizes[size])}
    >
      {children}
    </DialogShell>
  )
}

interface DrawerProps {
  open: boolean
  onClose: () => void
  title: string
  children: ReactNode
  footer?: ReactNode
  side?: 'left' | 'right'
}

export function Drawer({ open, onClose, title, children, footer, side = 'right' }: DrawerProps) {
  return (
    <DialogShell
      open={open}
      onClose={onClose}
      title={title}
      footer={footer}
      className={cn(
        'm-0 h-dvh max-h-none w-[min(100vw,22rem)] max-w-none',
        side === 'right' ? 'ml-auto rounded-l-flyout' : 'mr-auto rounded-r-flyout',
      )}
    >
      {children}
    </DialogShell>
  )
}
