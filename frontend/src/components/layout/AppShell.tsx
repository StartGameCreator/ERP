import { Outlet } from 'react-router-dom'
import { cn } from '../../lib/cn'
import { useUiStore } from '../../stores/uiStore'
import { Drawer } from '../ui/Modal'
import { SidebarContent } from './Sidebar'
import { Topbar } from './Topbar'

export function AppShell() {
  const collapsed = useUiStore((s) => s.sidebarCollapsed)
  const mobileOpen = useUiStore((s) => s.mobileNavOpen)
  const setMobileNav = useUiStore((s) => s.setMobileNav)

  return (
    <div className="flex min-h-dvh bg-canvas text-fg">
      <a
        href="#conteudo"
        className="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded-ctl focus:bg-accent focus:px-3 focus:py-2 focus:text-accent-fg"
      >
        Pular para o conteúdo
      </a>

      <aside
        aria-label="Navegação lateral"
        className={cn(
          'sticky top-0 hidden h-dvh shrink-0 border-r border-line bg-surface transition-[width] duration-200 ease-fluent lg:flex',
          collapsed ? 'w-16' : 'w-64',
        )}
      >
        <div className="w-full">
          <SidebarContent collapsed={collapsed} />
        </div>
      </aside>

      <Drawer open={mobileOpen} onClose={() => setMobileNav(false)} side="left" title="Menu">
        <SidebarContent collapsed={false} onNavigate={() => setMobileNav(false)} />
      </Drawer>

      <div className="flex min-w-0 flex-1 flex-col">
        <Topbar />
        <main id="conteudo" tabIndex={-1} className="flex-1 p-4 outline-none sm:p-6 lg:p-8">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
