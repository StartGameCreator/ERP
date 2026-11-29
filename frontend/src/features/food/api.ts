import { request } from '../../lib/api'
import type { PosBootstrap, PosSaleInput } from '../pos/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Food — restaurantes (Fase 11A)
export type ItemStatus = 'pending' | 'sent' | 'preparing' | 'ready' | 'delivered' | 'canceled'
export interface TabSummary { id: string; number: number; branch_id: string; table_id: string | null; label: string | null; people: number; status: 'open' | 'closed' | 'canceled'; service_fee_pct: string; opened_at: string | null; total_cents?: number; ready_items?: number; cancel_reason?: string | null }
export interface FloorTable { id: string; number: number; name: string | null; seats: number; tabs: TabSummary[] }
export interface Floor { tables: FloorTable[]; loose_tabs: TabSummary[]; service_fee_pct: string; checkout: Pick<PosBootstrap, 'payment_methods' | 'cash_sessions' | 'requires_cash_session' | 'fiscal' | 'online_payments'> }
export interface ChosenModifier { id: string; group: string; name: string; price_cents: number }
export interface TabItem { id: string; product_id: string; description: string; quantity: string; unit_price_cents: number; total_cents: number; modifiers: ChosenModifier[] | null; notes: string | null; station: string; status: ItemStatus; cancel_reason: string | null; sent_at: string | null }
export interface Bill { items_cents: number; service_fee_pct: string; service_fee_cents: number; total_cents: number; people: number; per_person_cents: number; pending_kitchen: number }
export interface Tab extends TabSummary { table: { id: string; number: number; name: string | null } | null; items: TabItem[]; bill: Bill; sales_order_id: string | null }
export interface MenuProduct { id: string; code: string; name: string; price_cents: number; station: string; has_options: boolean }
export interface ModifierGroup { id: string; name: string; min_choices: number; max_choices: number; options: Array<{ id: string; name: string; price_cents: number }> }
export interface KitchenItem { id: string; description: string; quantity: string; modifiers: ChosenModifier[] | null; notes: string | null; station: string; status: ItemStatus; sent_at: string | null; tab: { number: number; label: string | null; table_number: number | null } }
export interface FoodTableRow { id: string; number: number; name: string | null; seats: number; active: boolean }
export type CloseInput = Pick<PosSaleInput, 'cash_session_id' | 'payments' | 'customer_document' | 'customer_name' | 'document'> & { with_service_fee: boolean }

export const getFloor = (branchId: string) => data<Floor>({ method: 'GET', url: '/food/floor', params: { branch_id: branchId } })
export const searchMenu = (q: string) => data<MenuProduct[]>({ method: 'GET', url: '/food/menu', params: { q } })
export const productOptions = (productId: string) => data<ModifierGroup[]>({ method: 'GET', url: `/food/products/${productId}/modifiers` })
export const openTab = (input: { branch_id: string; table_id?: string; label?: string; people?: number }) => data<Tab>({ method: 'POST', url: '/food/tabs', data: input })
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
export const saveProductOptions = (productId: string, groups: Array<{ name: string; min_choices: number; max_choices: number; options: Array<{ name: string; price_cents: number }> }>) =>
  data<ModifierGroup[]>({ method: 'PUT', url: `/food/products/${productId}/modifiers`, data: { groups } })

export const ITEM_STATUS: Record<ItemStatus, string> = { pending: 'Não enviado', sent: 'Na fila', preparing: 'Preparando', ready: 'Pronto', delivered: 'Entregue', canceled: 'Cancelado' }
export const ITEM_TONE: Record<ItemStatus, 'neutral' | 'success' | 'warning' | 'danger' | 'accent'> = { pending: 'neutral', sent: 'accent', preparing: 'warning', ready: 'success', delivered: 'neutral', canceled: 'danger' }
