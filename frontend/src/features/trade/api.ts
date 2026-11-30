import { request } from '../../lib/api'
import type { Pagination } from '../../lib/types'

export interface Page<T> { rows: T[]; pagination?: Pagination }
async function page<T>(url: string, params: Record<string, unknown>): Promise<Page<T>> {
  const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== '' && v !== false))
  const { data, meta } = await request<T[]>({ method: 'get', url, params: clean })
  return { rows: data, pagination: meta.pagination }
}
const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// ---- Estoque
export interface StockBalance {
  branch: { id: string; name: string | null }
  product: { id: string; code: string | null; name: string | null; unit: string | null }
  quantity: string
  reserved: string
  available: string
  cost_cents: number | null
}
export interface StockMovement {
  id: string
  created_at: string | null
  branch: { id: string; name: string | null }
  product: { id: string; code: string | null; name: string | null }
  direction: 'in' | 'out'
  reason: string
  reason_label: string
  quantity: string
  balance_after: string
  notes: string | null
}
export const REASONS: Record<string, string> = {
  purchase_receipt: 'Recebimento de compra', sale_invoice: 'Faturamento de venda', sale_return: 'Devolução de venda',
  purchase_return: 'Devolução de compra', adjustment: 'Ajuste manual', inventory_count: 'Inventário (contagem)',
  transfer_in: 'Transferência recebida', transfer_out: 'Transferência enviada',
}

export const listBalances = (p: { branch_id?: string; q?: string; only_negative?: boolean; page?: number } = {}) => page<StockBalance>('/stock/balances', { per_page: 50, ...p })
export const listMovements = (p: { branch_id?: string; product_id?: string; reason?: string; page?: number } = {}) => page<StockMovement>('/stock/movements', { per_page: 50, ...p })
export const adjustStock = (input: { branch_id: string; product_id: string; direction: 'in' | 'out'; quantity: string; notes: string }) =>
  data<{ balance_after: string }>({ method: 'post', url: '/stock/adjustments', data: input })
export const countStock = (input: { branch_id: string; notes?: string; items: Array<{ product_id: string; counted: string }> }) =>
  data<{ adjusted: number }>({ method: 'post', url: '/stock/counts', data: input })
export const transferStock = (input: { from_branch_id: string; to_branch_id: string; notes?: string; items: Array<{ product_id: string; quantity: string }> }) =>
  data<{ transferred: number }>({ method: 'post', url: '/stock/transfers', data: input })
export const getStockSettings = () => data<{ allow_negative_stock: boolean }>({ method: 'get', url: '/stock/settings' })
export const saveStockSettings = (allow_negative_stock: boolean) => data<{ allow_negative_stock: boolean }>({ method: 'put', url: '/stock/settings', data: { allow_negative_stock } })

// ---- Vendas
export type SalesType = 'quote' | 'order'
export interface SalesItem {
  product_id: string
  description: string
  quantity: string
  unit_price_cents: number
  discount_cents: number
  total_cents: number
  returned_quantity: string
  /** Módulo fiscal (Fase 9.3). */
  cfop?: string | null
  /** Serviço: vai na NFS-e, não na NF-e/NFC-e. */
  is_service?: boolean
  order_discount_cents?: number
  taxes_added_cents?: number
  tax_steps?: string[]
  taxes?: Array<{ tax: string; code: string | null; base_cents: number; rate: string; amount_cents: number }>
}
export interface SalesFiscal {
  operation_id: string | null
  status: 'none' | 'ok' | 'error'
  messages: { errors: string[]; warnings: string[] } | null
  totals: Record<string, number> | null
  taxes_added_cents: number
  /** ISS e tributos federais retidos pelo tomador: saem do valor a receber. */
  withheld_cents?: number
  frozen_at: string | null
}
export interface DocReturn { id: string; number: number; total_cents: number; reason: string; created_at: string | null }
export interface SalesOrderSummary {
  id: string
  type: SalesType
  number: number
  status: string
  customer: { id: string; name: string | null }
  branch: { id: string; name: string | null }
  issue_date: string | null
  valid_until: string | null
  total_cents: number
  quote_id: string | null
}
export interface SalesOrder extends SalesOrderSummary {
  price_table_id: string | null
  payment_method_id: string | null
  payment_term_id: string | null
  subtotal_cents: number
  discount_cents: number
  notes: string | null
  confirmed_at: string | null
  invoiced_at: string | null
  canceled_at: string | null
  items: SalesItem[]
  returns: DocReturn[]
  fiscal?: SalesFiscal
}
export interface SalesInput {
  type?: SalesType
  branch_id: string
  customer_id: string
  price_table_id: string | null
  payment_method_id: string | null
  payment_term_id: string | null
  valid_until: string | null
  discount_cents: number
  notes: string | null
  fiscal_operation_id?: string | null
  items: Array<{ product_id: string; quantity: string; unit_price_cents: number | null; discount_cents: number }>
}
export type SalesAction = 'confirm' | 'invoice' | 'cancel' | 'approve' | 'convert'

export const listSales = (type: SalesType, p: { status?: string; q?: string; page?: number } = {}) => page<SalesOrderSummary>('/sales-orders', { type, per_page: 25, ...p })
export const getSale = (id: string) => data<SalesOrder>({ method: 'get', url: `/sales-orders/${id}` })
export const saveSale = (input: SalesInput, id?: string) => data<SalesOrder>({ method: id ? 'put' : 'post', url: id ? `/sales-orders/${id}` : '/sales-orders', data: input })
export const saleAction = (id: string, action: SalesAction) => data<SalesOrder>({ method: 'post', url: `/sales-orders/${id}/${action}` })
export const returnSale = (id: string, input: { reason: string; items: Array<{ product_id: string; quantity: string }> }) =>
  data<{ id: string; number: number; total_cents: number }>({ method: 'post', url: `/sales-orders/${id}/returns`, data: input })

// ---- Compras
export interface PurchaseItem { product_id: string; description: string; quantity: string; unit_cost_cents: number; total_cents: number; returned_quantity: string }
export interface PurchaseOrderSummary {
  id: string
  number: number
  status: string
  supplier: { id: string; name: string | null }
  branch: { id: string; name: string | null }
  issue_date: string | null
  expected_date: string | null
  total_cents: number
}
export interface PurchaseOrder extends PurchaseOrderSummary {
  payment_term_id: string | null
  notes: string | null
  received_at: string | null
  items: PurchaseItem[]
  returns: DocReturn[]
}
export interface PurchaseInput {
  branch_id: string
  supplier_id: string
  payment_term_id: string | null
  expected_date: string | null
  notes: string | null
  items: Array<{ product_id: string; quantity: string; unit_cost_cents: number }>
}
export type PurchaseAction = 'send' | 'receive' | 'cancel'

export const listPurchases = (p: { status?: string; q?: string; page?: number } = {}) => page<PurchaseOrderSummary>('/purchase-orders', { per_page: 25, ...p })
export const getPurchase = (id: string) => data<PurchaseOrder>({ method: 'get', url: `/purchase-orders/${id}` })
export const savePurchase = (input: PurchaseInput, id?: string) => data<PurchaseOrder>({ method: id ? 'put' : 'post', url: id ? `/purchase-orders/${id}` : '/purchase-orders', data: input })
export const purchaseAction = (id: string, action: PurchaseAction) => data<PurchaseOrder>({ method: 'post', url: `/purchase-orders/${id}/${action}` })
export const returnPurchase = (id: string, input: { reason: string; items: Array<{ product_id: string; quantity: string }> }) =>
  data<{ id: string; number: number; total_cents: number }>({ method: 'post', url: `/purchase-orders/${id}/returns`, data: input })

/** "2.500" → "2,5"; "3.000" → "3". */
export function formatQty(qty: string): string {
  const n = Number(qty)
  return Number.isFinite(n) ? n.toLocaleString('pt-BR', { maximumFractionDigits: 3 }) : qty
}
