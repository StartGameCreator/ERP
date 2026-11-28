export type ThemeMode = 'light' | 'dark' | 'system'

export interface Pagination {
  current_page: number
  per_page: number
  total: number
  last_page: number
}

export interface ApiMeta {
  requestId?: string | null
  version?: string
  pagination?: Pagination
  unread?: number
  total?: number
}

export interface ApiSuccess<T> {
  success: true
  data: T
  meta: ApiMeta
}

export interface ApiErrorBody {
  success: false
  error: { code: string; message: string; details: unknown }
}

export interface User {
  id: string
  name: string
  email: string
  email_verified: boolean
  mfa_enabled: boolean
  is_platform_admin: boolean
  reseller_id: string | null
  tenant_id: string | null
  profile: {
    phone: string | null
    locale: string
    timezone: string
    preferences: { theme?: ThemeMode }
  }
  permissions: string[]
  /** Módulos liberados pelo plano (Fase 5). */
  modules: string[]
}
