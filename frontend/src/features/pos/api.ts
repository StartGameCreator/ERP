import { request } from '../../lib/api'
import type { FiscalDocumentRow } from '../fiscal/api'
import type { Charge } from '../payments/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

export interface PosLine {
  product_id: string
  code: string
  name: string
  barcode: string | null
  unit: string | null
  decimals: number
  unit_price_cents: number
  quantity: string
  discount_cents: number
  label_price_cents?: number
  from_scale?: boolean
}
export interface PosBootstrap {
  /** Cabeçalho do cupom (Fase 16); ausente em respostas antigas. */
  company?: { name: string; legal_name: string; document: string | null }
  branches: Array<{ id: string; name: string; uf: string | null; nfce_ready: boolean; cnpj?: string | null; address?: Record<string, string | null> | null }>
  payment_methods: Array<{ id: string; name: string; type: string }>
  cash_sessions: Array<{ id: string; account_id: string; account: { name: string; branch_id: string | null } | null; opened_at: string | null }>
  requires_cash_session: boolean
  fiscal: boolean
  quick_products: PosLine[]
  /** Pix com QR e maquininha Point (Fase 10B); ausente em respostas antigas. */
  online_payments?: { pix: boolean; terminals: Array<{ id: string; name: string; branch_id: string }> }
}
export interface PosSaleInput {
  /** Código gerado no aparelho: a mesma venda nunca entra duas vezes (SEUPDV). */
  client_ref?: string
  branch_id: string
  cash_session_id: string | null
  customer_document?: string
  customer_name?: string
  document?: 'nfce' | 'nfe' | 'none'
  items: Array<{ product_id: string; quantity: string; discount_cents: number }>
  payments: Array<{ payment_method_id: string; amount_cents: number; charge_id?: string }>
}
export interface PosReceipt {
  id: string
  number: number
  invoiced_at: string | null
  customer: { name: string | null; document: string | null }
  items: Array<{ description: string; quantity: string; unit_price_cents: number; total_cents: number }>
  subtotal_cents: number
  discount_cents: number
  taxes_added_cents: number
  total_cents: number
  payments: Array<{ method: string | null; type: string; amount_cents: number; change_cents: number }>
  change_cents: number
  document: FiscalDocumentRow | null
  document_error: string | null
}

export const posBootstrap = () => data<PosBootstrap>({ method: 'GET', url: '/pos/bootstrap' })
export const posLookup = (q: string) => data<PosLine[]>({ method: 'GET', url: '/pos/lookup', params: { q } })
export const posSell = (input: PosSaleInput) => data<PosReceipt>({ method: 'POST', url: '/pos/sales', data: input })

// SEUPDV off-line (Fase 18)
export interface OfflineSale extends Omit<PosSaleInput, 'document'> { client_ref: string; sold_at: string }
export interface SyncResult { client_ref: string; status: 'created' | 'duplicate' | 'rejected'; order_id?: string; number?: number; error?: string }
export const posCatalog = () => data<{ generated_at: string; products: PosLine[] }>({ method: 'GET', url: '/pos/catalog' })
export const posSync = (sales: OfflineSale[]) => data<{ results: SyncResult[] }>({ method: 'POST', url: '/pos/sync', data: { sales } })

// Pagamento online no caixa (Fase 10B): Pix com QR ou cartão na maquininha Point.
export interface PosChargeInput { branch_id: string; method: 'pix' | 'point'; amount_cents: number; terminal_id?: string; card_type?: 'credit_card' | 'debit_card'; installments?: number }
export const createPosCharge = (input: PosChargeInput) => data<Charge>({ method: 'POST', url: '/pos/charges', data: input })
export const refreshPosCharge = (id: string) => data<Charge>({ method: 'POST', url: `/pos/charges/${id}/refresh` })
export const cancelPosCharge = (id: string) => data<Charge>({ method: 'POST', url: `/pos/charges/${id}/cancel` })
