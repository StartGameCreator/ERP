import type { ThemeMode } from '../../lib/types'

export type Status = 'active' | 'suspended'

export interface Reseller {
  id: string
  name: string
  slug: string
  status: Status
  contact_email: string | null
  max_tenants: number | null
  /** Localização (mapa de clientes). */
  uf?: string | null
  city_ibge?: string | null
  created_at: string | null
}

export interface Tenant {
  id: string
  reseller_id: string
  legal_name: string
  trade_name: string | null
  tax_id: string | null
  status: Status
  timezone: string
  max_users: number | null
  max_branches: number | null
  created_at: string | null
}

export interface BranchAddress {
  street?: string | null
  number?: string | null
  complement?: string | null
  district?: string | null
  city?: string | null
  state?: string | null
  zip?: string | null
}

export interface Branch {
  id: string
  tenant_id: string
  name: string
  code: string
  is_headquarters: boolean
  address: BranchAddress | null
  status: 'active' | 'inactive'
  /** Estabelecimento emissor (Fase 9.1). */
  cnpj?: string | null
  state_registration?: string | null
  municipal_registration?: string | null
  uf?: string | null
  city_ibge?: string | null
  /** Avisos que não bloqueiam (ex.: IE que não confere com o dígito verificador). */
  fiscal_warnings?: string[]
}

export interface Domain {
  id: string
  hostname: string
  is_primary: boolean
  verified: boolean
  verified_at: string | null
  last_checked_at: string | null
  /** Registro DNS a criar enquanto o domínio não estiver verificado. */
  verification: { type: 'TXT'; name: string; value: string } | null
}

export type ColorKey = 'accent' | 'accent_hover' | 'accent_fg' | 'accent_soft'

export interface BrandSettings {
  reseller_id: string | null
  display_name: string
  logo_url: string | null
  favicon_url: string | null
  colors: Partial<Record<ColorKey, string>>
  default_theme: ThemeMode
  support_email: string | null
}
