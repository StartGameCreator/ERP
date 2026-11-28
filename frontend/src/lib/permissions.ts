import type { User } from './types'

export function can(user: User | null, code: string): boolean {
  if (!user) return false
  return user.permissions.includes('*') || user.permissions.includes(code)
}
