import { z } from 'zod'

export const loginSchema = z.object({
  email: z.string().min(1, 'Informe o e-mail.').email('E-mail inválido.'),
  password: z.string().min(1, 'Informe a senha.'),
  mfa_code: z.string().optional(),
  remember: z.boolean().optional(),
})
export type LoginForm = z.infer<typeof loginSchema>

export const forgotSchema = z.object({
  email: z.string().min(1, 'Informe o e-mail.').email('E-mail inválido.'),
})
export type ForgotForm = z.infer<typeof forgotSchema>

/** Mesma regra do back-end: mínimo 10, maiúscula, minúscula e número. */
export const passwordRule = z
  .string()
  .min(10, 'Use pelo menos 10 caracteres.')
  .regex(/[a-z]/, 'Inclua uma letra minúscula.')
  .regex(/[A-Z]/, 'Inclua uma letra maiúscula.')
  .regex(/\d/, 'Inclua um número.')

export const resetSchema = z
  .object({
    token: z.string().min(1),
    email: z.string().email('E-mail inválido.'),
    password: passwordRule,
    password_confirmation: z.string().min(1, 'Confirme a senha.'),
  })
  .refine((d) => d.password === d.password_confirmation, {
    message: 'As senhas não coincidem.',
    path: ['password_confirmation'],
  })
export type ResetForm = z.infer<typeof resetSchema>

export const changePasswordSchema = z
  .object({
    current_password: z.string().min(1, 'Informe a senha atual.'),
    password: passwordRule,
    password_confirmation: z.string().min(1, 'Confirme a nova senha.'),
  })
  .refine((d) => d.password === d.password_confirmation, {
    message: 'As senhas não coincidem.',
    path: ['password_confirmation'],
  })
export type ChangePasswordForm = z.infer<typeof changePasswordSchema>
