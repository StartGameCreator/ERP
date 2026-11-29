import { http, request } from '../../lib/api'
import type { Pagination } from '../../lib/types'

export type PersonRole = 'customer' | 'supplier' | 'carrier'
export const ROLE_LABELS: Record<PersonRole, string> = { customer: 'Cliente', supplier: 'Fornecedor', carrier: 'Transportadora' }

export interface Person {
  id: string
  kind: 'individual' | 'company'
  name: string
  trade_name: string | null
  document: string | null
  state_registration: string | null
  municipal_registration: string | null
  roles: PersonRole[]
  email: string | null
  phone: string | null
  zip: string | null
  street: string | null
  number: string | null
  complement: string | null
  district: string | null
  city: string | null
  city_ibge: string | null
  state: string | null
  notes: string | null
  active: boolean
  /** indIEDest da NF-e: 1 contribuinte do ICMS, 2 contribuinte isento, 9 não contribuinte. */
  ie_indicator?: 1 | 2 | 9 | null
  final_consumer?: boolean
  simples_optant?: boolean
  suframa?: string | null
  fiscal_warnings?: string[]
}
export type PersonInput = Partial<Omit<Person, 'id' | 'fiscal_warnings'>>

export interface Product {
  id: string
  type: 'product' | 'service'
  code: string
  name: string
  description: string | null
  unit_id: string
  category_id: string | null
  barcode: string | null
  ncm: string | null
  cest: string | null
  origin: number
  ex_tipi?: string | null
  sped_item_type?: string | null
  class_trib?: string | null
  /** Serviço (NFS-e): item da LC 116, código de tributação nacional, NBS e retenções federais. */
  service_code?: string | null
  national_tax_code?: string | null
  nbs?: string | null
  federal_retentions?: FederalRetention[] | null
  cost_cents: number | null
  price_cents: number
  active: boolean
  unit_code: string | null
  category_name: string | null
}
export type FederalRetention = 'pis_cofins_csll' | 'irrf_1_5' | 'irrf_1' | 'inss'
export type ProductInput = Partial<Omit<Product, 'id' | 'unit_code' | 'category_name'>>

export interface Unit { id: string; code: string; name: string; decimals: number; active: boolean }
export interface Category { id: string; name: string; parent_id: string | null; active: boolean }
export interface PaymentMethod { id: string; name: string; type: string; active: boolean }
export interface PaymentTerm { id: string; name: string; installments: number[]; active: boolean }
export interface PriceTable { id: string; name: string; is_default: boolean; active: boolean; valid_from: string | null; valid_until: string | null; items_count: number }
export interface PriceTableItem { product_id: string; code: string; name: string; base_price_cents: number; price_cents: number }

export interface Page<T> { rows: T[]; pagination?: Pagination }

async function page<T>(url: string, params: Record<string, unknown>): Promise<Page<T>> {
  const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== ''))
  const { data, meta } = await request<T[]>({ method: 'get', url, params: clean })
  return { rows: data, pagination: meta.pagination }
}
const save = async <T>(url: string, id: string | undefined, data: unknown): Promise<T> =>
  (await request<T>({ method: id ? 'put' : 'post', url: id ? `${url}/${id}` : url, data })).data
const remove = async (url: string, id: string) => {
  await request({ method: 'delete', url: `${url}/${id}` })
}

// Pessoas
export const listPeople = (p: { q?: string; role?: string; page?: number } = {}) => page<Person>('/people', { per_page: 25, ...p })
export const savePerson = (input: PersonInput, id?: string) => save<Person>('/people', id, input)
export const deletePerson = (id: string) => remove('/people', id)

// LGPD (ADR 0029): relatório dos dados do titular (JSON para entregar a ele) e anonimização.
export async function downloadPrivacyReport(person: Pick<Person, 'id' | 'name'>): Promise<void> {
  const report = (await request<unknown>({ method: 'GET', url: `/people/${person.id}/privacy-export` })).data
  const url = URL.createObjectURL(new Blob([JSON.stringify(report, null, 2)], { type: 'application/json' }))
  const link = document.createElement('a')
  link.href = url
  link.download = `dados-lgpd-${person.name.normalize('NFD').replace(/[^\w]+/g, '-').toLowerCase()}.json`
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}
export const anonymizePerson = async (id: string, reason: string) =>
  (await request<{ id: string; name: string; active: boolean }>({ method: 'POST', url: `/people/${id}/anonymize`, data: { reason, confirm: true } })).data

// Produtos
export const listProducts = (p: { q?: string; type?: string; page?: number; per_page?: number } = {}) => page<Product>('/products', { per_page: 25, ...p })
export const saveProduct = (input: ProductInput, id?: string) => save<Product>('/products', id, input)
export const deleteProduct = (id: string) => remove('/products', id)

// Tabelas de apoio (genérico)
export type SupportResource = 'units' | 'categories' | 'payment-methods' | 'payment-terms' | 'finance/categories'
export async function listSupport<T>(resource: SupportResource): Promise<T[]> {
  return (await request<T[]>({ method: 'get', url: `/${resource}` })).data
}
export const saveSupport = <T>(resource: SupportResource, input: unknown, id?: string) => save<T>(`/${resource}`, id, input)
export const deleteSupport = (resource: SupportResource, id: string) => remove(`/${resource}`, id)

// Tabelas de preço
export async function listPriceTables(): Promise<PriceTable[]> {
  return (await request<PriceTable[]>({ method: 'get', url: '/price-tables' })).data
}
export const savePriceTable = (input: Partial<PriceTable>, id?: string) => save<PriceTable>('/price-tables', id, input)
export const deletePriceTable = (id: string) => remove('/price-tables', id)
export const listPriceItems = (tableId: string, p: { q?: string; page?: number } = {}) => page<PriceTableItem>(`/price-tables/${tableId}/items`, { per_page: 50, ...p })
export async function savePriceItems(tableId: string, items: Array<{ product_id: string; price_cents: number | null }>): Promise<void> {
  await request({ method: 'put', url: `/price-tables/${tableId}/items`, data: { items } })
}

// Consulta (BrasilAPI)
export async function lookupCnpj(cnpj: string): Promise<PersonInput & { situation?: string | null }> {
  return (await request<PersonInput & { situation?: string | null }>({ method: 'get', url: `/lookup/cnpj/${cnpj}` })).data
}
export async function lookupCep(cep: string): Promise<Pick<Person, 'zip' | 'street' | 'district' | 'city' | 'state'>> {
  return (await request<Pick<Person, 'zip' | 'street' | 'district' | 'city' | 'state'>>({ method: 'get', url: `/lookup/cep/${cep}` })).data
}

// Importação CSV
export type ImportEntity = 'people' | 'products'
export interface ImportResult { total: number; valid: number; imported: number; errors: Array<{ line: number; column: string; message: string }> }
export async function runImport(entity: ImportEntity, file: File, commit: boolean): Promise<ImportResult> {
  const form = new FormData()
  form.append('file', file)
  form.append('commit', commit ? '1' : '0')
  return (await request<ImportResult>({ method: 'post', url: `/imports/${entity}`, data: form })).data
}
export async function downloadTemplate(entity: ImportEntity): Promise<Blob> {
  return (await http.get<Blob>(`/imports/${entity}/template`, { responseType: 'blob' })).data
}

/** Preço vigente de um item (tabela informada ou padrão; senão o preço base). */
export async function getProductPrice(productId: string, priceTableId?: string | null): Promise<{ price_cents: number; source: 'price_table' | 'product' }> {
  return (await request<{ price_cents: number; source: 'price_table' | 'product' }>({ method: 'get', url: `/products/${productId}/price`, params: priceTableId ? { price_table_id: priceTableId } : {} })).data
}
