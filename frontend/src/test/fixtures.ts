import type { User } from '../lib/types'

export const fakeUser: User = {
  id: '00000000-0000-4000-8000-000000000001',
  name: 'Ana Souza',
  email: 'ana@example.com',
  email_verified: true,
  mfa_enabled: false,
  is_platform_admin: false,
  reseller_id: null,
  tenant_id: null,
  profile: { phone: null, locale: 'pt_BR', timezone: 'America/Sao_Paulo', preferences: { theme: 'system' } },
  permissions: [],
  modules: [],
}

export const RESELLER_ID = '00000000-0000-4000-8000-0000000000aa'
export const TENANT_ID = '00000000-0000-4000-8000-0000000000bb'

export const platformUser: User = { ...fakeUser, is_platform_admin: true, permissions: ['*'] }
export const resellerUser = (permissions: string[]): User => ({ ...fakeUser, reseller_id: RESELLER_ID, permissions })
export const tenantUser = (permissions: string[]): User => ({ ...fakeUser, reseller_id: RESELLER_ID, tenant_id: TENANT_ID, permissions })
