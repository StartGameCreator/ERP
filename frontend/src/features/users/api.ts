import { ensureCsrfCookie, request } from '../../lib/api'
import type { ListFilters, Page } from '../tenancy/api'

export type UserStatus = 'active' | 'suspended' | 'invited'

export interface ManagedUser {
  id: string
  name: string
  email: string
  status: UserStatus
  tenant_id: string | null
  reseller_id: string | null
  mfa_enabled: boolean
  last_login_at: string | null
  roles: Array<{ id: string; name: string }>
}

export interface Role {
  id: string
  name: string
  description: string | null
  scope: 'tenant' | 'reseller'
  is_system: boolean
  permissions: string[]
  users_count: number
}

export interface PermissionOption {
  code: string
  module: string
  description: string | null
}

export async function listUsers(filters: ListFilters = {}): Promise<Page<ManagedUser>> {
  const params = Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== ''))
  const { data, meta } = await request<ManagedUser[]>({ method: 'get', url: '/users', params })
  return { rows: data, pagination: meta.pagination }
}

export interface InviteInput {
  name: string
  email: string
  role_ids: string[]
  tenant_id?: string
  reseller_id?: string
}
export async function inviteUser(input: InviteInput): Promise<ManagedUser> {
  return (await request<ManagedUser>({ method: 'post', url: '/users', data: input })).data
}
export async function updateUser(id: string, input: { name?: string; status?: 'active' | 'suspended'; role_ids?: string[] }): Promise<ManagedUser> {
  return (await request<ManagedUser>({ method: 'patch', url: `/users/${id}`, data: input })).data
}
export async function resendInvitation(id: string): Promise<void> {
  await request({ method: 'post', url: `/users/${id}/resend-invitation` })
}

export async function listRoles(): Promise<Role[]> {
  return (await request<Role[]>({ method: 'get', url: '/roles' })).data
}
export async function listPermissions(): Promise<PermissionOption[]> {
  return (await request<PermissionOption[]>({ method: 'get', url: '/permissions' })).data
}
export interface RoleInput {
  name: string
  description: string | null
  permissions: string[]
}
export async function createRole(input: RoleInput): Promise<Role> {
  return (await request<Role>({ method: 'post', url: '/roles', data: input })).data
}
export async function updateRole(id: string, input: RoleInput): Promise<Role> {
  return (await request<Role>({ method: 'put', url: `/roles/${id}`, data: input })).data
}
export async function deleteRole(id: string): Promise<void> {
  await request({ method: 'delete', url: `/roles/${id}` })
}

export async function acceptInvitation(payload: { token: string; email: string; password: string; password_confirmation: string }): Promise<void> {
  await ensureCsrfCookie()
  await request({ method: 'post', url: '/auth/invitation/accept', data: payload })
}
