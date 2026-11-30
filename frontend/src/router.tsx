// Arquivo de configuração de rotas (não é um módulo de componentes): fast refresh não se aplica.
// oxlint-disable react/only-export-components
import { lazy, Suspense } from 'react'
import type { ReactNode } from 'react'
import { createBrowserRouter } from 'react-router-dom'
import type { RouteObject } from 'react-router-dom'
import { AppShell } from './components/layout/AppShell'
import { RedirectIfAuthenticated, RequireAuth, RequirePermission } from './components/layout/guards'
import { LoadingState } from './components/ui/States'
import { PublicMarketingLayout } from './features/marketing/PublicMarketing'

// Cada página vira um "chunk" carregado sob demanda (reduz o pacote inicial).
const AcceptInvitationPage = lazy(() => import('./pages/AcceptInvitationPage'))
const AuditPage = lazy(() => import('./pages/AuditPage'))
const SystemHealthPage = lazy(() => import('./pages/SystemHealthPage'))
const BranchesPage = lazy(() => import('./pages/BranchesPage'))
const BrandSettingsPage = lazy(() => import('./pages/BrandSettingsPage'))
const DashboardPage = lazy(() => import('./pages/DashboardPage'))
const ClientMapPage = lazy(() => import('./pages/ClientMapPage'))
const PaymentAccountPage = lazy(() => import('./pages/payments/PaymentAccountPage'))
const FoodFloorPage = lazy(() => import('./pages/food/FoodFloorPage'))
const FoodTabPage = lazy(() => import('./pages/food/FoodTabPage'))
const KitchenPage = lazy(() => import('./pages/food/KitchenPage'))
const FoodSettingsPage = lazy(() => import('./pages/food/FoodSettingsPage'))
const CaixaPage = lazy(() => import('./pages/pos/CaixaPage'))
const WaiterPage = lazy(() => import('./pages/food/WaiterPage'))
const DeliveryPage = lazy(() => import('./pages/food/DeliveryPage'))
const AgendaPage = lazy(() => import('./pages/agenda/AgendaPage'))
const AgendaSettingsPage = lazy(() => import('./pages/agenda/AgendaSettingsPage'))
const PatientsPage = lazy(() => import('./pages/clinic/PatientsPage'))
const PatientPage = lazy(() => import('./pages/clinic/PatientPage'))
const InsurancePage = lazy(() => import('./pages/clinic/InsurancePage'))
const PetsPage = lazy(() => import('./pages/pet/PetsPage'))
const PetPage = lazy(() => import('./pages/pet/PetPage'))
const FarmsPage = lazy(() => import('./pages/agro/FarmsPage'))
const SeasonsPage = lazy(() => import('./pages/agro/SeasonsPage'))
const SeasonPage = lazy(() => import('./pages/agro/SeasonPage'))
const PrintRecordPage = lazy(() => import('./pages/clinic/PrintRecordPage'))
const PublicBookingPage = lazy(() => import('./pages/agenda/PublicBookingPage'))
const PublicBookingStatusPage = lazy(() => import('./pages/agenda/PublicBookingPage').then((m) => ({ default: m.PublicBookingStatusPage })))
const ReservationsPage = lazy(() => import('./pages/food/ReservationsPage'))
const EmailVerifiedPage = lazy(() => import('./pages/EmailVerifiedPage'))
const ForgotPasswordPage = lazy(() => import('./pages/ForgotPasswordPage'))
const LoginPage = lazy(() => import('./pages/LoginPage'))
const NotFoundPage = lazy(() => import('./pages/NotFoundPage'))
const InvoicesPage = lazy(() => import('./pages/billing/InvoicesPage'))
const AccountsPage = lazy(() => import('./pages/finance/AccountsPage'))
const CashFlowPage = lazy(() => import('./pages/finance/CashFlowPage'))
const FinanceSettingsPage = lazy(() => import('./pages/finance/FinanceSettingsPage'))
const FiscalProfilePage = lazy(() => import('./pages/fiscal/FiscalProfilePage'))
const FiscalRulesPage = lazy(() => import('./pages/fiscal/FiscalRulesPage'))
const FiscalSimulatorPage = lazy(() => import('./pages/fiscal/FiscalSimulatorPage'))
const FiscalDocumentsPage = lazy(() => import('./pages/fiscal/FiscalDocumentsPage'))
const EmitterSettingsPage = lazy(() => import('./pages/fiscal/EmitterSettingsPage'))
const PosPage = lazy(() => import('./pages/pos/PosPage'))
const AssessmentsPage = lazy(() => import('./pages/fiscal/AssessmentsPage'))
const SpedPage = lazy(() => import('./pages/fiscal/SpedPage'))
const InboundListPage = lazy(() => import('./pages/fiscal/InboundListPage'))
const InboundDetailPage = lazy(() => import('./pages/fiscal/InboundDetailPage'))
const ReconciliationPage = lazy(() => import('./pages/finance/ReconciliationPage'))
const TitlesPage = lazy(() => import('./pages/finance/TitlesPage'))
const PeoplePage = lazy(() => import('./pages/masterdata/PeoplePage'))
const PurchaseEditorPage = lazy(() => import('./pages/trade/PurchaseEditorPage'))
const PurchasesListPage = lazy(() => import('./pages/trade/PurchasesListPage'))
const SalesEditorPage = lazy(() => import('./pages/trade/SalesEditorPage'))
const SalesListPage = lazy(() => import('./pages/trade/SalesListPage'))
const StockPage = lazy(() => import('./pages/trade/StockPage'))
const PriceTablesPage = lazy(() => import('./pages/masterdata/PriceTablesPage'))
const ProductsPage = lazy(() => import('./pages/masterdata/ProductsPage'))
const SupportTablesPage = lazy(() => import('./pages/masterdata/SupportTablesPage'))
const MyBillingPage = lazy(() => import('./pages/billing/MyBillingPage'))
const PlansPage = lazy(() => import('./pages/billing/PlansPage'))
const SubscriptionsPage = lazy(() => import('./pages/billing/SubscriptionsPage'))
const ProfilePage = lazy(() => import('./pages/ProfilePage'))
const ResellersPage = lazy(() => import('./pages/ResellersPage'))
const RolesPage = lazy(() => import('./pages/RolesPage'))
const ResetPasswordPage = lazy(() => import('./pages/ResetPasswordPage'))
const SettingsPage = lazy(() => import('./pages/SettingsPage'))
const MarketingPage = lazy(() => import('./pages/MarketingPage'))
const TenantsPage = lazy(() => import('./pages/TenantsPage'))
const UsersPage = lazy(() => import('./pages/UsersPage'))

const page = (element: ReactNode) => <Suspense fallback={<LoadingState label="Carregando…" />}>{element}</Suspense>
const guarded = (code: string | string[], element: ReactNode) => <RequirePermission code={code}>{page(element)}</RequirePermission>

export const routes: RouteObject[] = [
  {
    element: <RedirectIfAuthenticated />,
    children: [
      {
        // Páginas públicas do domínio: ferramentas de marketing do dono do domínio, com consentimento (ADR 0031).
        element: <PublicMarketingLayout />,
        children: [
          { path: '/login', element: page(<LoginPage />) },
          { path: '/forgot-password', element: page(<ForgotPasswordPage />) },
          { path: '/reset-password', element: page(<ResetPasswordPage />) },
          { path: '/accept-invitation', element: page(<AcceptInvitationPage />) },
        ],
      },
    ],
  },
  { path: '/email-verified', element: page(<EmailVerifiedPage />) },
  // Agendamento online pelo cliente (Agenda 12B): público, sem login.
  { path: '/agendar/:slug', element: page(<PublicBookingPage />) },
  { path: '/agendar/:slug/reserva/:token', element: page(<PublicBookingStatusPage />) },
  {
    element: <RequireAuth />,
    children: [
      // PDV em tela cheia (sem menu lateral), pensado para o celular.
      { path: '/pdv', element: guarded('pos.sell', <PosPage />) },
      // SEUPDV (caixa que vende off-line, Fase 18), em tela cheia.
      { path: '/caixa', element: guarded('pos.sell', <CaixaPage />) },
      // SEUPOS Food (app do garçom, Fase 17), em tela cheia.
      { path: '/garcom', element: guarded('pos.sell', <WaiterPage />) },
      // Documento clínico para impressão (sem menu).
      { path: '/clinic/records/:id/print', element: guarded('clinic.records', <PrintRecordPage />) },
      {
        element: <AppShell />,
        children: [
          { path: '/', element: page(<DashboardPage />) },
          { path: '/profile', element: page(<ProfilePage />) },
          { path: '/settings', element: page(<SettingsPage />) },
          { path: '/marketing', element: guarded('settings.manage', <MarketingPage />) },
          { path: '/audit', element: guarded('audit.view', <AuditPage />) },
          { path: '/system', element: guarded('system.monitor', <SystemHealthPage />) },
          { path: '/resellers', element: guarded('resellers.view', <ResellersPage />) },
          { path: '/resellers/:id/brand', element: guarded('brand.manage', <BrandSettingsPage />) },
          { path: '/brand', element: guarded('brand.manage', <BrandSettingsPage />) },
          { path: '/tenants', element: guarded('tenants.view', <TenantsPage />) },
          { path: '/client-map', element: guarded('tenants.view', <ClientMapPage />) },
          { path: '/branches', element: guarded('branches.view', <BranchesPage />) },
          { path: '/users', element: guarded('users.view', <UsersPage />) },
          { path: '/roles', element: guarded('roles.manage', <RolesPage />) },
          { path: '/people', element: guarded('people.view', <PeoplePage />) },
          { path: '/products', element: guarded('products.view', <ProductsPage />) },
          { path: '/price-tables', element: guarded('products.view', <PriceTablesPage />) },
          { path: '/support-tables', element: guarded('products.view', <SupportTablesPage />) },
          { path: '/stock', element: guarded('stock.view', <StockPage />) },
          { path: '/sales/quotes', element: guarded('sales.view', <SalesListPage type="quote" />) },
          { path: '/sales/quotes/new', element: guarded('sales.manage', <SalesEditorPage type="quote" />) },
          { path: '/sales/quotes/:id', element: guarded('sales.view', <SalesEditorPage type="quote" />) },
          { path: '/sales/orders', element: guarded('sales.view', <SalesListPage type="order" />) },
          { path: '/sales/orders/new', element: guarded('sales.manage', <SalesEditorPage type="order" />) },
          { path: '/sales/orders/:id', element: guarded('sales.view', <SalesEditorPage type="order" />) },
          { path: '/purchases', element: guarded('purchases.view', <PurchasesListPage />) },
          { path: '/purchases/inbound', element: guarded('purchases.view', <InboundListPage />) },
          { path: '/purchases/inbound/:id', element: guarded('purchases.view', <InboundDetailPage />) },
          { path: '/purchases/new', element: guarded('purchases.manage', <PurchaseEditorPage />) },
          { path: '/purchases/:id', element: guarded('purchases.view', <PurchaseEditorPage />) },
          { path: '/finance/receivables', element: guarded('finance.view', <TitlesPage kind="receivable" />) },
          { path: '/finance/payables', element: guarded('finance.view', <TitlesPage kind="payable" />) },
          { path: '/finance/accounts', element: guarded('finance.view', <AccountsPage />) },
          { path: '/finance/cash', element: guarded('cash.operate', <AccountsPage />) },
          { path: '/finance/cash-flow', element: guarded('finance.view', <CashFlowPage />) },
          { path: '/finance/reconciliation', element: guarded('finance.view', <ReconciliationPage />) },
          { path: '/finance/settings', element: guarded('finance.view', <FinanceSettingsPage />) },
          { path: '/fiscal/profile', element: guarded('fiscal.view', <FiscalProfilePage />) },
          { path: '/fiscal/rules', element: guarded('fiscal.view', <FiscalRulesPage />) },
          { path: '/fiscal/simulator', element: guarded('fiscal.view', <FiscalSimulatorPage />) },
          { path: '/fiscal/documents', element: guarded('fiscal.view', <FiscalDocumentsPage />) },
          { path: '/fiscal/emitters', element: guarded('fiscal.view', <EmitterSettingsPage />) },
          { path: '/fiscal/assessments', element: guarded('fiscal.view', <AssessmentsPage />) },
          { path: '/fiscal/sped', element: guarded('fiscal.view', <SpedPage />) },
          { path: '/billing/plans', element: guarded('billing.manage', <PlansPage />) },
          { path: '/billing/subscriptions', element: guarded('billing.manage', <SubscriptionsPage />) },
          { path: '/billing/invoices', element: guarded('billing.manage', <InvoicesPage />) },
          { path: '/billing/my', element: guarded('billing.view', <MyBillingPage />) },
          // Empresa (finance.manage) ou plataforma (billing.manage): cada uma configura a própria conta.
          { path: '/payments', element: guarded(['finance.manage', 'billing.manage'], <PaymentAccountPage />) },
          { path: '/food', element: guarded('pos.sell', <FoodFloorPage />) },
          { path: '/food/tabs/:id', element: guarded('pos.sell', <FoodTabPage />) },
          { path: '/food/kitchen', element: guarded('pos.sell', <KitchenPage />) },
          { path: '/food/delivery', element: guarded('pos.sell', <DeliveryPage />) },
          { path: '/food/reservations', element: guarded('pos.sell', <ReservationsPage />) },
          { path: '/clinic/patients', element: guarded('clinic.patients', <PatientsPage />) },
          { path: '/clinic/patients/:id', element: guarded('clinic.patients', <PatientPage />) },
          { path: '/agro/farms', element: guarded('agro.manage', <FarmsPage />) },
          { path: '/agro/seasons', element: guarded('agro.manage', <SeasonsPage />) },
          { path: '/agro/seasons/:id', element: guarded('agro.manage', <SeasonPage />) },
          { path: '/pet/pets', element: guarded('pet.manage', <PetsPage />) },
          { path: '/pet/pets/:id', element: guarded('pet.manage', <PetPage />) },
          { path: '/clinic/insurance', element: guarded('clinic.billing', <InsurancePage />) },
          { path: '/agenda', element: guarded('agenda.book', <AgendaPage />) },
          { path: '/agenda/settings', element: guarded('agenda.manage', <AgendaSettingsPage />) },
          { path: '/food/settings', element: guarded('products.manage', <FoodSettingsPage />) },
        ],
      },
    ],
  },
  { path: '*', element: page(<NotFoundPage />) },
]

export const router = createBrowserRouter(routes)
