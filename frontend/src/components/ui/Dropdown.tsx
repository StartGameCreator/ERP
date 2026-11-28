import type { ReactNode } from 'react'
import { cn } from '../../lib/cn'
import { Popover } from './Popover'

export interface DropdownItem {
  label: string
  icon?: ReactNode
  onSelect: () => void
  danger?: boolean
}

interface DropdownProps {
  label: string
  button: ReactNode
  items: DropdownItem[]
  align?: 'left' | 'right'
}

export function Dropdown({ label, button, items, align = 'right' }: DropdownProps) {
  return (
    <Popover label={label} button={button} align={align} panelClassName="min-w-52 p-1">
      {(close) => (
        <div role="menu" aria-label={label} className="flex flex-col">
          {items.map((item) => (
            <button
              key={item.label}
              type="button"
              role="menuitem"
              onClick={() => {
                close()
                item.onSelect()
              }}
              className={cn(
                'flex items-center gap-2 rounded-ctl px-3 py-2 text-left text-sm hover:bg-surface-2',
                item.danger && 'text-danger',
              )}
            >
              {item.icon}
              {item.label}
            </button>
          ))}
        </div>
      )}
    </Popover>
  )
}
