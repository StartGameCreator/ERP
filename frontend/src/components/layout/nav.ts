import { Activity, Megaphone, MonitorSmartphone, HandPlatter, Sprout, Tractor, PawPrint, HeartHandshake, Stethoscope, Bike, CalendarClock, CalendarDays, SlidersHorizontal, ChefHat, UtensilsCrossed, Wallet, FileCode2, FileDown, Map as MapIcon, KeyRound, ScanBarcode, ArrowDownToLine, ArrowUpFromLine, BookOpen, Calculator, Gavel, Boxes, Building2, ChartNoAxesColumn, FileCheck2, Landmark, Contact, FileSignature, ShoppingCart, Truck, Warehouse, CreditCard, FileText, ListChecks, Tags, LayoutDashboard, MapPin, Package, Palette, ReceiptText, Scale, ScrollText, Settings, ShieldCheck, Store, UserRound, Users } from 'lucide-react'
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
  // PDV (frente de caixa): módulo "pdv" no plano.
  // Food — restaurantes (Fase 11).
  { to: '/food', label: 'Salão (mesas)', icon: UtensilsCrossed, end: true, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('food') },
  { to: '/garcom', label: 'App do garçom', icon: HandPlatter, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('food') },
  { to: '/food/kitchen', label: 'Produção (cozinha/bar)', icon: ChefHat, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('food') },
  { to: '/food/delivery', label: 'Delivery e retirada', icon: Bike, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('food') },
  { to: '/food/reservations', label: 'Reservas', icon: CalendarClock, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('food') },
  { to: '/food/settings', label: 'Restaurante', icon: Settings, permission: 'products.manage', visible: (u) => u.tenant_id !== null && u.modules.includes('food') },
  // Clínicas (Fase 13).
  { to: '/clinic/patients', label: 'Pacientes', icon: Stethoscope, permission: 'clinic.patients', visible: (u) => u.tenant_id !== null && u.modules.includes('clinicas') },
  { to: '/clinic/insurance', label: 'Convênios', icon: HeartHandshake, permission: 'clinic.billing', visible: (u) => u.tenant_id !== null && u.modules.includes('clinicas') },
  // Agro (Fase 15).
  { to: '/agro/seasons', label: 'Safras', icon: Sprout, permission: 'agro.manage', visible: (u) => u.tenant_id !== null && u.modules.includes('agro') },
  { to: '/agro/farms', label: 'Fazendas', icon: Tractor, permission: 'agro.manage', visible: (u) => u.tenant_id !== null && u.modules.includes('agro') },
  // Pet (Fase 14).
  { to: '/pet/pets', label: 'Pets', icon: PawPrint, permission: 'pet.manage', visible: (u) => u.tenant_id !== null && u.modules.includes('pet') },
  // Agenda (Fase 12).
  { to: '/agenda', label: 'Agenda', icon: CalendarDays, end: true, permission: 'agenda.book', visible: (u) => u.tenant_id !== null && u.modules.includes('agenda') },
  { to: '/agenda/settings', label: 'Configurar agenda', icon: SlidersHorizontal, permission: 'agenda.manage', visible: (u) => u.tenant_id !== null && u.modules.includes('agenda') },
  { to: '/caixa', label: 'Caixa off-line (SEUPDV)', icon: MonitorSmartphone, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('pdv') },
  { to: '/pdv', label: 'PDV (frente de caixa)', icon: ScanBarcode, permission: 'pos.sell', visible: (u) => u.tenant_id !== null && u.modules.includes('pdv') },
  { to: '/resellers', label: 'Revendedores', icon: Store, permission: 'resellers.view' },
  { to: '/tenants', label: 'Empresas', icon: Building2, permission: 'tenants.view' },
  // Mapa de clientes (revendedores e empresas por estado e cidade) — painel da plataforma e do revendedor.
  { to: '/client-map', label: 'Mapa de clientes', icon: MapIcon, permission: 'tenants.view', visible: (u) => u.tenant_id === null },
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
  // Notas de entrada (Fase 9.5): XML do fornecedor; módulos estoque + fiscal.
  { to: '/purchases/inbound', label: 'Notas de entrada', icon: FileDown, permission: 'purchases.view', visible: (u) => u.tenant_id !== null && u.modules.includes('estoque') && u.modules.includes('fiscal') },
  // Financeiro (Fase 8): usuário de empresa com o módulo "financeiro" no plano.
  { to: '/finance/receivables', label: 'Contas a receber', icon: ArrowDownToLine, permission: 'finance.view', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') },
  { to: '/finance/payables', label: 'Contas a pagar', icon: ArrowUpFromLine, permission: 'finance.view', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') },
  { to: '/finance/accounts', label: 'Contas e caixa', icon: Landmark, permission: 'finance.view', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') },
  { to: '/finance/cash', label: 'Caixa', icon: Landmark, permission: 'cash.operate', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') && !u.permissions.includes('finance.view') && !u.permissions.includes('*') },
  { to: '/finance/cash-flow', label: 'Fluxo de caixa', icon: ChartNoAxesColumn, permission: 'finance.view', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') },
  { to: '/finance/reconciliation', label: 'Conciliação', icon: FileCheck2, permission: 'finance.view', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') },
  // HUB de pagamentos (Fase 10): conta Mercado Pago da empresa.
  { to: '/payments', label: 'Pagamentos', icon: Wallet, permission: 'finance.manage', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') && u.modules.includes('pagamentos') },
  { to: '/finance/settings', label: 'Plano de contas', icon: BookOpen, permission: 'finance.view', visible: (u) => u.tenant_id !== null && u.modules.includes('financeiro') },
  // Fiscal (Fase 9): regime tributário é dado cadastral da empresa, não depende do módulo "fiscal".
  { to: '/fiscal/profile', label: 'Regime tributário', icon: Scale, permission: 'fiscal.view', visible: (u) => u.tenant_id !== null },
  // Motor de regras (Fase 9.2): módulo "fiscal" no plano; a plataforma mantém as regras-base.
  { to: '/fiscal/rules', label: 'Regras fiscais', icon: Gavel, permission: 'fiscal.view', visible: (u) => (u.tenant_id !== null && u.modules.includes('fiscal')) || (u.tenant_id === null && u.reseller_id === null) },
  { to: '/fiscal/simulator', label: 'Simulador fiscal', icon: Calculator, permission: 'fiscal.view', visible: (u) => u.tenant_id !== null && u.modules.includes('fiscal') },
  // Documentos eletrônicos (Fase 9.4).
  { to: '/fiscal/documents', label: 'Notas fiscais', icon: FileText, permission: 'fiscal.view', visible: (u) => u.tenant_id !== null && u.modules.includes('fiscal') },
  { to: '/fiscal/emitters', label: 'Emissor de notas', icon: KeyRound, permission: 'fiscal.view', visible: (u) => u.tenant_id !== null && u.modules.includes('fiscal') },
  // Apurações (Fase 9.6).
  { to: '/fiscal/assessments', label: 'Apurações', icon: Landmark, permission: 'fiscal.view', visible: (u) => u.tenant_id !== null && u.modules.includes('fiscal') },
  // SPED (Fase 9.7).
  { to: '/fiscal/sped', label: 'SPED', icon: FileCode2, permission: 'fiscal.view', visible: (u) => u.tenant_id !== null && u.modules.includes('fiscal') },
  // Cobrança: quem vende (plataforma/revendedor) e quem compra (revendedor/empresa).
  { to: '/billing/plans', label: 'Planos', icon: Package, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/billing/subscriptions', label: 'Assinaturas', icon: CreditCard, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/billing/invoices', label: 'Faturas', icon: FileText, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/payments', label: 'Recebimento (Mercado Pago)', icon: Wallet, permission: 'billing.manage', visible: (u) => u.tenant_id === null },
  { to: '/billing/my', label: 'Minha assinatura', icon: ReceiptText, permission: 'billing.view', visible: (u) => !u.is_platform_admin && u.reseller_id !== null },
  // Marketing e rastreamento (ADR 0031): cada nível configura o seu.
  { to: '/marketing', label: 'Marketing e rastreamento', icon: Megaphone, permission: 'settings.manage' },
  { to: '/audit', label: 'Auditoria', icon: ScrollText, permission: 'audit.view' },
  // Saúde do sistema: infraestrutura de todos os tenants, só o administrador da plataforma.
  { to: '/system', label: 'Saúde do sistema', icon: Activity, permission: 'system.monitor', visible: (u) => u.is_platform_admin },
  { to: '/profile', label: 'Meu perfil', icon: UserRound },
  { to: '/settings', label: 'Configurações', icon: Settings },
]
