import { ensureCsrfCookie, request } from '../../lib/api'
import type { User } from '../../lib/types'

export interface LoginPayload {
  email: string
  password: string
  mfa_code?: string
  remember?: boolean
}

export async function login(payload: LoginPayload): Promise<User> {
  await ensureCsrfCookie()
  const { data } = await request<{ user: User }>({ method: 'post', url: '/auth/login', data: payload })
  return data.user
}

export async function logout(): Promise<void> {
  await request({ method: 'post', url: '/auth/logout' })
}

export async function fetchMe(): Promise<User> {
  const { data } = await request<{ user: User }>({ method: 'get', url: '/me' })
  return data.user
}

export async function forgotPassword(email: string): Promise<void> {
  await ensureCsrfCookie()
  await request({ method: 'post', url: '/auth/forgot-password', data: { email } })
}

export async function resetPassword(payload: {
  token: string
  email: string
  password: string
  password_confirmation: string
}): Promise<void> {
  await ensureCsrfCookie()
  await request({ method: 'post', url: '/auth/reset-password', data: payload })
}

export async function resendVerification(): Promise<void> {
  await request({ method: 'post', url: '/auth/email/resend' })
}
