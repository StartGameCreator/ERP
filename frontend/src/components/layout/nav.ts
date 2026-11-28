import { Boxes, Building2, Contact, FileSignature, ShoppingCart, Truck, Warehouse, CreditCard, FileText, ListChecks, Tags, LayoutDashboard, MapPin, Package, Palette, ReceiptText, ScrollText, Settings, ShieldCheck, Store, UserRound, Users } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import type { User } from '../../lib/types'

export interface NavItem {
  to: string
  label: string
  icon: LucideIcon
  end?: boolean
  permission?: string
  /** Regra extra de exibição (ex.: depende do nível da conta). */
  visible?: (user: User) => boolean
}

// Só entram itens que têm página real. Novos módulos acrescentam suas entradas aqui.
export const navItems: NavItem[] = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true },
  { to: '/resellers', label: 'Revendedores', icon: Store, permission: 'resellers.view' },
  { to: '/tenants', label: 'Empresas', icon: Building2, permission: 'tenants.view' },
  { to: '/branches', label: 'Filiais', icon: MapPin, permission: 'branches.view' },
  // Marca do próprio revendedor; a plataforma acessa pela tela de Revendedores.
  { to: '/brand', label: 'Marca', icon: Palette, permission: 'brand.manage', visible: (u) => u.reseller_id !== null && u.tenant_id === null },
  { to: '/users', label: 'Usuários', icon: Users, permission: 'users.view' },
  { to: '/roles', label: 'Papéis', icon: ShieldCheck, permission: 'roles.manage' },
  // Cadastros da empresa (Fase 6): só usuários de empresa.
  { to: '/people', label: 'Pessoas', icon: Contact, permission: 'people.view', visible: (u) => u.tenant_id !== null },
  { to: '/products', label: 'Produtos e serviços', icon: Boxes, permission: 'products.view', visible: (u) => u.tenant_id !== null },
  { to: '/price-tables', label: 'Tabelas de preço', icon: Tags, permission: 'products.view', visible: (u) => u.tenant_id !== null },
  { to: '/support-tables', label: 'Tabelas de apoio', icon: ListChecks, permission: 'products.view', visible: (u) => u.tenant_id !== null },
  // Estoque, vendas e compras (Fase 7): usuário de empresa com o módulo "estoque" no plano.
  { to: '/stock', label: 'Estoque', icon: Warehouse, permission: 'stock.view', visible: (u) => u.tenant_id !== null && u.modules.includes('estoque') },
  { to: '/sales/quotes', label: 'Orçamentos', icon: FileSignature, permission: 'sales.view', visible: (u) => u.tenant_id !== null && u.modules.includes('estoque') },
  { to: '/sales/orders', label: 'Pedidos de venda', icon: ShoppingCart, permission: 'sales.view', visible: (u) => u.tenant_id !== null && u.modules.includes('estoque') },
  { to: '/purchases', label: 'Compras', icon: Truck, permission: 'purchases.view', visible: (u) => u.tenant_id !== null && u.modules.includes('estoque') },
  // Cobrança: quem vende (plataforma/revendedor) e quem compra (revendedor/empresa).
  { to: '/billing/plans', label: 'Planos', icon: Package, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/billing/subscriptions', label: 'Assinaturas', icon: CreditCard, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/billing/invoices', label: 'Faturas', icon: FileText, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/billing/my', label: 'Minha assinatura', icon: ReceiptText, permission: 'billing.view', visible: (u) => !u.is_platform_admin && u.reseller_id !== null },
  { to: '/audit', label: 'Auditoria', icon: ScrollText, permission: 'audit.view' },
  { to: '/profile', label: 'Meu perfil', icon: UserRound },
  { to: '/settings', label: 'Configurações', icon: Settings },
]
