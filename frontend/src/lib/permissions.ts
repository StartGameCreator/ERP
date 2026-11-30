import type { User } from './types'

export function can(user: User | null, code: string): boolean {
  if (!user) return false
  return user.permissions.includes('*') || user.permissions.includes(code)
}

/** Nível da conta na hierarquia: plataforma → revendedor → empresa. */
export type AccessLevel = 'platform' | 'reseller' | 'tenant' | 'none'

export function accessLevel(user: User | null): AccessLevel {
  if (!user) return 'none'
  if (user.is_platform_admin) return 'platform'
  if (user.tenant_id) return 'tenant'
  if (user.reseller_id) return 'reseller'
  return 'none'
}
