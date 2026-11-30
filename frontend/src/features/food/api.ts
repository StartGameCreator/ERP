import { request } from '../../lib/api'
import type { PosBootstrap, PosSaleInput } from '../pos/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Food — restaurantes (Fase 11): salão, produção, delivery/retirada e reservas
export type ItemStatus = 'pending' | 'sent' | 'preparing' | 'ready' | 'delivered' | 'canceled'
export type TabKind = 'table' | 'counter' | 'delivery' | 'takeout'
export type DeliveryStatus = 'received' | 'preparing' | 'dispatched' | 'delivered'
export interface DeliveryAddress { street: string; number?: string | null; complement?: string | null; district: string; city?: string | null; reference?: string | null }
export interface TabSummary {
  id: string; number: number; branch_id: string; table_id: string | null; label: string | null; people: number; status: 'open' | 'closed' | 'canceled'; service_fee_pct: string; opened_at: string | null
  total_cents?: number; ready_items?: number; cancel_reason?: string | null
  kind?: TabKind; customer_name?: string | null; customer_phone?: string | null; address?: DeliveryAddress | null; delivery_fee_cents?: number; delivery_status?: DeliveryStatus | null
  driver?: string | null; dispatched_at?: string | null; delivered_at?: string | null
}
export interface DeliveryOrder extends TabSummary { items_cents: number; pending_kitchen: number }
export interface Reservation { id: string; branch_id: string; table_id: string | null; name: string; phone: string | null; people: number; status: 'booked' | 'seated' | 'canceled' | 'no_show'; notes: string | null; tab_id: string | null; reserved_for: string; table: { id: string; number: number; name: string | null } | null }
export interface ReservationInput { branch_id?: string; table_id?: string | null; name: string; phone?: string; people: number; reserved_for: string; notes?: string }
export interface OpenTabInput { branch_id: string; table_id?: string; label?: string; people?: number; kind?: TabKind; customer_name?: string; customer_phone?: string; address?: DeliveryAddress; delivery_fee_cents?: number }
export interface FloorTable { id: string; number: number; name: string | null; seats: number; tabs: TabSummary[] }
export interface Floor { tables: FloorTable[]; loose_tabs: TabSummary[]; service_fee_pct: string; delivery_fee_cents?: number; checkout: Pick<PosBootstrap, 'payment_methods' | 'cash_sessions' | 'requires_cash_session' | 'fiscal' | 'online_payments'> }
export interface ChosenModifier { id: string; group: string; name: string; price_cents: number }
export interface TabItem { id: string; product_id: string; description: string; quantity: string; unit_price_cents: number; total_cents: number; modifiers: ChosenModifier[] | null; notes: string | null; station: string; status: ItemStatus; cancel_reason: string | null; sent_at: string | null }
export interface Bill { items_cents: number; service_fee_pct: string; service_fee_cents: number; delivery_fee_cents?: number; total_cents: number; people: number; per_person_cents: number; pending_kitchen: number }
export interface Tab extends TabSummary { table: { id: string; number: number; name: string | null } | null; items: TabItem[]; bill: Bill; sales_order_id: string | null }
export interface MenuProduct { id: string; code: string; name: string; price_cents: number; station: string; has_options: boolean }
export interface ModifierGroup { id: string; name: string; min_choices: number; max_choices: number; options: Array<{ id: string; name: string; price_cents: number }> }
export interface KitchenItem { id: string; description: string; quantity: string; modifiers: ChosenModifier[] | null; notes: string | null; station: string; status: ItemStatus; sent_at: string | null; tab: { number: number; label: string | null; table_number: number | null } }
export interface FoodTableRow { id: string; number: number; name: string | null; seats: number; active: boolean }
export type CloseInput = Pick<PosSaleInput, 'cash_session_id' | 'payments' | 'customer_document' | 'customer_name' | 'document'> & { with_service_fee: boolean }

export const getFloor = (branchId: string) => data<Floor>({ method: 'GET', url: '/food/floor', params: { branch_id: branchId } })
export const searchMenu = (q: string) => data<MenuProduct[]>({ method: 'GET', url: '/food/menu', params: { q } })
export const productOptions = (productId: string) => data<ModifierGroup[]>({ method: 'GET', url: `/food/products/${productId}/modifiers` })
export const openTab = (input: OpenTabInput) => data<Tab>({ method: 'POST', url: '/food/tabs', data: input })
export const getTab = (id: string) => data<Tab>({ method: 'GET', url: `/food/tabs/${id}` })
export const addItems = (id: string, items: Array<{ product_id: string; quantity: number; modifier_ids?: string[]; notes?: string }>, send = false) =>
  data<Tab>({ method: 'POST', url: `/food/tabs/${id}/items`, data: { items, send } })
export const sendTab = (id: string) => data<Tab & { sent: number }>({ method: 'POST', url: `/food/tabs/${id}/send` })
export const getBill = (id: string, withFee: boolean, people: number) => data<Bill>({ method: 'GET', url: `/food/tabs/${id}/bill`, params: { with_service_fee: withFee ? 1 : 0, people } })
export const transferTab = (id: string, tableId: string | null) => data<Tab>({ method: 'POST', url: `/food/tabs/${id}/transfer`, data: { table_id: tableId } })
export const closeTab = (id: string, input: CloseInput) => data<{ order_id: string; order_number: number; change_cents: number; document_error: string | null }>({ method: 'POST', url: `/food/tabs/${id}/close`, data: input })
export const cancelTab = (id: string, reason: string) => data<Tab>({ method: 'POST', url: `/food/tabs/${id}/cancel`, data: { reason } })
export const cancelItem = (itemId: string, reason?: string) => data<Tab>({ method: 'POST', url: `/food/items/${itemId}/cancel`, data: { reason } })
export const getKitchen = (branchId: string, station: string) => data<{ stations: string[]; items: KitchenItem[] }>({ method: 'GET', url: '/food/kitchen', params: { branch_id: branchId, station } })
export const advanceItem = (itemId: string) => data<{ id: string; status: ItemStatus }>({ method: 'POST', url: `/food/kitchen/${itemId}/advance` })
export const listFoodTables = (branchId: string) => data<FoodTableRow[]>({ method: 'GET', url: '/food/tables', params: { branch_id: branchId } })
export const createFoodTables = (input: { branch_id: string; from: number; to?: number; seats?: number }) => data<FoodTableRow[]>({ method: 'POST', url: '/food/tables', data: input })
export const updateFoodTable = (id: string, input: Partial<Pick<FoodTableRow, 'name' | 'seats' | 'active'>>) => data<FoodTableRow>({ method: 'PATCH', url: `/food/tables/${id}`, data: input })
export const saveServiceFee = (pct: number) => data<{ service_fee_pct: string }>({ method: 'PUT', url: '/food/service-fee', data: { service_fee_pct: pct } })
export const saveDeliveryFee = (cents: number) => data<{ delivery_fee_cents: number }>({ method: 'PUT', url: '/food/delivery-fee', data: { delivery_fee_cents: cents } })
export const getDeliveryBoard = (branchId: string) => data<DeliveryOrder[]>({ method: 'GET', url: '/food/delivery', params: { branch_id: branchId } })
export const advanceDelivery = (tabId: string, driver?: string) => data<TabSummary>({ method: 'POST', url: `/food/tabs/${tabId}/delivery-status`, data: { driver } })
/** Reservas do dia no fuso do navegador (date = AAAA-MM-DD local). */
export const listReservations = (branchId: string, date: string) => {
  const from = new Date(`${date}T00:00:00`)
  const to = new Date(from.getTime() + 86_400_000 - 1000)
  return data<Reservation[]>({ method: 'GET', url: '/food/reservations', params: { branch_id: branchId, from: from.toISOString(), to: to.toISOString() } })
}
export const createReservation = (input: ReservationInput) => data<Reservation>({ method: 'POST', url: '/food/reservations', data: input })
export const updateReservation = (id: string, input: ReservationInput) => data<Reservation>({ method: 'PUT', url: `/food/reservations/${id}`, data: input })
export const seatReservation = (id: string, tableId?: string | null) => data<{ tab_id: string; number: number }>({ method: 'POST', url: `/food/reservations/${id}/seat`, data: { table_id: tableId ?? null } })
export const finishReservation = (id: string, status: 'canceled' | 'no_show') => data<Reservation>({ method: 'POST', url: `/food/reservations/${id}/finish`, data: { status } })
export const saveProductOptions = (productId: string, groups: Array<{ name: string; min_choices: number; max_choices: number; options: Array<{ name: string; price_cents: number }> }>) =>
  data<ModifierGroup[]>({ method: 'PUT', url: `/food/products/${productId}/modifiers`, data: { groups } })

export const ITEM_STATUS: Record<ItemStatus, string> = { pending: 'Não enviado', sent: 'Na fila', preparing: 'Preparando', ready: 'Pronto', delivered: 'Entregue', canceled: 'Cancelado' }
export const ITEM_TONE: Record<ItemStatus, 'neutral' | 'success' | 'warning' | 'danger' | 'accent'> = { pending: 'neutral', sent: 'accent', preparing: 'warning', ready: 'success', delivered: 'neutral', canceled: 'danger' }
export const DELIVERY_STATUS: Record<DeliveryStatus, string> = { received: 'Recebido', preparing: 'Em preparo', dispatched: 'Saiu / pronto', delivered: 'Entregue' }
export const KIND_LABEL: Record<TabKind, string> = { table: 'Salão', counter: 'Balcão', delivery: 'Entrega', takeout: 'Retirada' }
export const RESERVATION_STATUS: Record<Reservation['status'], string> = { booked: 'Reservada', seated: 'Acomodada', canceled: 'Cancelada', no_show: 'Não compareceu' }
