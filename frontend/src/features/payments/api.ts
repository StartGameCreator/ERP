import { request } from '../../lib/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// HUB de pagamentos (Fase 10A): conta de recebimento (Mercado Pago) e cobranças (Pix, boleto, link de cartão).
/** Meios que a conta oferece em cobranças avulsas; 'point' (maquininha) só existe no PDV. */
export type AccountMethod = 'pix' | 'boleto' | 'card_link'
export type ChargeMethod = AccountMethod | 'point'
export type ChargeStatus = 'pending' | 'paid' | 'canceled' | 'expired' | 'failed' | 'refunded'
export interface PaymentAccount {
  id: string
  provider: 'mercadopago'
  environment: 'sandbox' | 'production'
  public_key: string | null
  has_access_token: boolean
  has_webhook_secret: boolean
  financial_account_id: string | null
  methods: AccountMethod[]
  boleto_days: number
  pix_minutes: number
  active: boolean
  webhook_url: string
  last_check: null | { status: 'ok' | 'error'; message: string; at: string }
}
export interface PaymentAccountState { account: PaymentAccount | null; methods: Record<AccountMethod, string>; owner?: 'tenant' | 'reseller' | 'platform' }
export interface PaymentAccountInput {
  environment: 'sandbox' | 'production'
  access_token?: string
  public_key: string | null
  webhook_secret?: string
  financial_account_id?: string | null
  methods: AccountMethod[]
  boleto_days: number
  pix_minutes: number
  active: boolean
}
export interface Charge {
  id: string
  payable_type: 'title' | 'invoice'
  payable_id: string
  method: ChargeMethod
  method_label: string
  amount_cents: number
  status: ChargeStatus
  status_label: string
  provider_id: string | null
  pix_code: string | null
  pix_qr_base64: string | null
  boleto_url: string | null
  boleto_barcode: string | null
  checkout_url: string | null
  paid_cents: number | null
  fee_cents: number | null
  error: string | null
  expires_at: string | null
  paid_at: string | null
  created_at: string | null
}

export const getPaymentAccount = () => data<PaymentAccountState>({ method: 'GET', url: '/payments/account' })
export const savePaymentAccount = (input: PaymentAccountInput) => data<PaymentAccountState>({ method: 'PUT', url: '/payments/account', data: input })
export const checkPaymentAccount = () => data<PaymentAccountState>({ method: 'POST', url: '/payments/account/check' })
export const listCharges = (payableType: Charge['payable_type'], payableId: string) =>
  data<Charge[]>({ method: 'GET', url: '/payments/charges', params: { payable_type: payableType, payable_id: payableId } })
export const createCharge = (payableType: Charge['payable_type'], payableId: string, method: AccountMethod) =>
  data<Charge>({ method: 'POST', url: `/payments/charges/${payableType}`, data: { [payableType === 'title' ? 'title_id' : 'invoice_id']: payableId, method } })
export const refreshCharge = (id: string) => data<Charge>({ method: 'POST', url: `/payments/charges/${id}/refresh` })
export const cancelCharge = (id: string) => data<Charge>({ method: 'POST', url: `/payments/charges/${id}/cancel` })

export const METHOD_LABELS: Record<AccountMethod, string> = { pix: 'Pix', boleto: 'Boleto', card_link: 'Link de pagamento (cartão)' }
export const CHARGE_TONE: Record<ChargeStatus, 'neutral' | 'success' | 'warning' | 'danger' | 'accent'> = {
  pending: 'warning', paid: 'success', canceled: 'neutral', expired: 'neutral', failed: 'danger', refunded: 'danger',
}

// Maquininhas Mercado Pago Point (Fase 10B)
export interface PaymentTerminal { id: string; branch_id: string; device_id: string; name: string; active: boolean }
export interface TerminalsState { terminals: PaymentTerminal[]; devices: Array<{ id: string; operating_mode: string | null; linked: boolean }>; devices_error: string | null }
export const listTerminals = () => data<TerminalsState>({ method: 'GET', url: '/payments/terminals' })
export const addTerminal = (input: { device_id: string; branch_id: string; name: string }) => data<PaymentTerminal>({ method: 'POST', url: '/payments/terminals', data: input })
export const updateTerminal = (id: string, input: Partial<Pick<PaymentTerminal, 'branch_id' | 'name' | 'active'>>) => data<PaymentTerminal>({ method: 'PATCH', url: `/payments/terminals/${id}`, data: input })
