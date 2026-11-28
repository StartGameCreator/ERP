import { request } from '../../lib/api'
import type { Pagination } from '../../lib/types'
import type { Branch, BrandSettings, Domain, Reseller, Tenant } from './types'

export interface Page<T> {
  rows: T[]
  pagination?: Pagination
}

export interface ListFilters {
  q?: string
  status?: string
  page?: number
  per_page?: number
  tenant_id?: string
  reseller_id?: string
}

function clean(filters: object): Record<string, unknown> {
  return Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== ''))
}

async function list<T>(url: string, filters: ListFilters): Promise<Page<T>> {
  const { data, meta } = await request<T[]>({ method: 'get', url, params: clean(filters) })
  return { rows: data, pagination: meta.pagination }
}

// Revendedores
export const listResellers = (filters: ListFilters = {}) => list<Reseller>('/resellers', filters)
export type ResellerInput = Pick<Reseller, 'name' | 'slug' | 'contact_email' | 'max_tenants'> & { status?: Reseller['status'] }
export async function createReseller(input: ResellerInput): Promise<Reseller> {
  return (await request<Reseller>({ method: 'post', url: '/resellers', data: input })).data
}
export async function updateReseller(id: string, input: Partial<ResellerInput>): Promise<Reseller> {
  return (await request<Reseller>({ method: 'patch', url: `/resellers/${id}`, data: input })).data
}

// Empresas
export const listTenants = (filters: ListFilters = {}) => list<Tenant>('/tenants', filters)
export type TenantInput = Partial<Pick<Tenant, 'legal_name' | 'trade_name' | 'tax_id' | 'status' | 'timezone' | 'max_users' | 'max_branches' | 'reseller_id'>>
export async function createTenant(input: TenantInput): Promise<Tenant> {
  return (await request<Tenant>({ method: 'post', url: '/tenants', data: input })).data
}
export async function updateTenant(id: string, input: TenantInput): Promise<Tenant> {
  return (await request<Tenant>({ method: 'patch', url: `/tenants/${id}`, data: input })).data
}

// Filiais
export const listBranches = (filters: ListFilters = {}) => list<Branch>('/branches', filters)
export type BranchInput = Partial<Pick<Branch, 'name' | 'code' | 'is_headquarters' | 'address' | 'status' | 'tenant_id'>>
export async function createBranch(input: BranchInput): Promise<Branch> {
  return (await request<Branch>({ method: 'post', url: '/branches', data: input })).data
}
export async function updateBranch(id: string, input: BranchInput): Promise<Branch> {
  return (await request<Branch>({ method: 'patch', url: `/branches/${id}`, data: input })).data
}
export async function deleteBranch(id: string): Promise<void> {
  await request({ method: 'delete', url: `/branches/${id}` })
}

// Domínios
export async function listDomains(resellerId: string): Promise<Domain[]> {
  return (await request<Domain[]>({ method: 'get', url: `/resellers/${resellerId}/domains` })).data
}
export async function createDomain(resellerId: string, input: { hostname: string; is_primary?: boolean }): Promise<Domain> {
  return (await request<Domain>({ method: 'post', url: `/resellers/${resellerId}/domains`, data: input })).data
}
export async function updateDomain(resellerId: string, domainId: string, input: { is_primary?: boolean; verified?: boolean }): Promise<Domain> {
  return (await request<Domain>({ method: 'patch', url: `/resellers/${resellerId}/domains/${domainId}`, data: input })).data
}
export async function verifyDomain(resellerId: string, domainId: string): Promise<Domain> {
  return (await request<Domain>({ method: 'post', url: `/resellers/${resellerId}/domains/${domainId}/verify` })).data
}
export async function deleteDomain(resellerId: string, domainId: string): Promise<void> {
  await request({ method: 'delete', url: `/resellers/${resellerId}/domains/${domainId}` })
}

// Marca
export async function fetchCurrentBrand(): Promise<BrandSettings> {
  return (await request<BrandSettings>({ method: 'get', url: '/brand' })).data
}
export async function fetchBrand(resellerId: string): Promise<BrandSettings> {
  return (await request<BrandSettings>({ method: 'get', url: `/resellers/${resellerId}/brand` })).data
}
export type BrandInput = Pick<BrandSettings, 'display_name' | 'support_email' | 'default_theme' | 'colors'>
export async function updateBrand(resellerId: string, input: BrandInput): Promise<BrandSettings> {
  return (await request<BrandSettings>({ method: 'put', url: `/resellers/${resellerId}/brand`, data: input })).data
}
export async function uploadBrandAsset(resellerId: string, asset: 'logo' | 'favicon', file: File): Promise<BrandSettings> {
  const form = new FormData()
  form.append('file', file)
  return (await request<BrandSettings>({ method: 'post', url: `/resellers/${resellerId}/brand/${asset}`, data: form })).data
}
