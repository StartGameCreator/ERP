import { request } from '../../lib/api'
import type { ThemeMode, User } from '../../lib/types'

export interface ProfilePatch {
  name?: string
  phone?: string | null
  locale?: string
  timezone?: string
  preferences?: { theme?: ThemeMode }
}

export async function updateProfile(patch: ProfilePatch): Promise<User> {
  const { data } = await request<{ user: User }>({ method: 'patch', url: '/me/profile', data: patch })
  return data.user
}

export async function changePassword(payload: {
  current_password: string
  password: string
  password_confirmation: string
}): Promise<void> {
  await request({ method: 'put', url: '/me/password', data: payload })
}

export async function mfaSetup(): Promise<{ secret: string; otpauth_url: string }> {
  const { data } = await request<{ secret: string; otpauth_url: string }>({ method: 'post', url: '/auth/mfa/setup' })
  return data
}

export async function mfaConfirm(code: string): Promise<string[]> {
  const { data } = await request<{ recovery_codes: string[] }>({ method: 'post', url: '/auth/mfa/confirm', data: { code } })
  return data.recovery_codes
}

export async function mfaDisable(payload: { password: string; code: string }): Promise<void> {
  await request({ method: 'post', url: '/auth/mfa/disable', data: payload })
}

export interface Device {
  id: number
  name: string
  last_used_at: string | null
  created_at: string | null
  expires_at: string | null
  current: boolean
}

export async function listDevices(): Promise<Device[]> {
  const { data } = await request<Device[]>({ method: 'get', url: '/auth/devices' })
  return data
}

export async function revokeDevice(id: number): Promise<void> {
  await request({ method: 'delete', url: `/auth/devices/${id}` })
}

export async function revokeOtherDevices(): Promise<number> {
  const { data } = await request<{ revoked: number }>({ method: 'delete', url: '/auth/devices' })
  return data.revoked
}

export interface BrowserSession {
  ref: string
  ip: string | null
  agent: string
  created_at: string
  current: boolean
}

export async function listSessions(): Promise<BrowserSession[]> {
  const { data } = await request<BrowserSession[]>({ method: 'get', url: '/auth/sessions' })
  return data
}

export async function revokeSession(ref: string): Promise<void> {
  await request({ method: 'delete', url: `/auth/sessions/${ref}` })
}

export async function revokeOtherSessions(): Promise<number> {
  const { data } = await request<{ revoked: number }>({ method: 'delete', url: '/auth/sessions' })
  return data.revoked
}
