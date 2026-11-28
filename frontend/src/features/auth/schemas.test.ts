import { describe, expect, it } from 'vitest'
import { changePasswordSchema, loginSchema, resetSchema } from './schemas'

describe('validação de formulários (zod)', () => {
  it('login: exige e-mail válido e senha', () => {
    const r = loginSchema.safeParse({ email: 'x', password: '' })
    expect(r.success).toBe(false)
    expect(loginSchema.safeParse({ email: 'ana@example.com', password: 'abc' }).success).toBe(true)
  })

  it('reset: rejeita senha fraca e confirmação diferente', () => {
    const base = { token: 't', email: 'ana@example.com' }
    expect(resetSchema.safeParse({ ...base, password: 'fraca', password_confirmation: 'fraca' }).success).toBe(false)
    expect(resetSchema.safeParse({ ...base, password: 'SenhaForte123', password_confirmation: 'Outra12345X' }).success).toBe(false)
    expect(resetSchema.safeParse({ ...base, password: 'SenhaForte123', password_confirmation: 'SenhaForte123' }).success).toBe(true)
  })

  it('alterar senha: exige a senha atual', () => {
    const r = changePasswordSchema.safeParse({ current_password: '', password: 'SenhaForte123', password_confirmation: 'SenhaForte123' })
    expect(r.success).toBe(false)
  })
})
