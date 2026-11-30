import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { AuthLayout } from '../components/layout/AuthLayout'
import { Button } from '../components/ui/Button'
import { CheckboxField, TextField } from '../components/ui/FormField'
import { login } from '../features/auth/api'
import { loginSchema } from '../features/auth/schemas'
import type { LoginForm } from '../features/auth/schemas'
import { signIn } from '../features/auth/useAuthBootstrap'
import { marketingActive, track } from '../lib/marketing'
import { toApiError } from '../lib/api'
import { applyServerErrors } from '../lib/forms'

export default function LoginPage() {
  const navigate = useNavigate()
  const location = useLocation()
  const from = (location.state as { from?: string } | null)?.from ?? '/'
  const [needsMfa, setNeedsMfa] = useState(false)
  const [formError, setFormError] = useState<string | null>(null)

  const form = useForm<LoginForm>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '', mfa_code: '', remember: false },
  })
  const { register, handleSubmit, setError, formState } = form

  const mutation = useMutation({
    mutationFn: login,
    onSuccess: (user) => {
      signIn(user)
      // Com ferramentas de marketing carregadas no login, entra no sistema numa página nova, sem elas (ADR 0031).
      if (marketingActive()) {
        track('login')
        window.location.assign(from)
        return
      }
      navigate(from, { replace: true })
    },
    onError: (error: unknown) => {
      const apiError = toApiError(error)
      if (apiError.code === 'MFA_REQUIRED') {
        setNeedsMfa(true)
        setFormError(null)
      } else if (apiError.status === 422) {
        applyServerErrors(setError, apiError)
      } else {
        setFormError(apiError.message)
      }
    },
  })

  const onSubmit = handleSubmit((values) => {
    setFormError(null)
    mutation.mutate({
      email: values.email,
      password: values.password,
      mfa_code: needsMfa ? values.mfa_code : undefined,
      remember: values.remember,
    })
  })

  return (
    <AuthLayout title="Entrar" subtitle="Acesse sua conta para continuar">
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        {formError && (
          <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">
            {formError}
          </p>
        )}
        <TextField label="E-mail" type="email" autoComplete="username" error={formState.errors.email?.message} {...register('email')} />
        <TextField
          label="Senha"
          type="password"
          autoComplete="current-password"
          error={formState.errors.password?.message}
          {...register('password')}
        />
        {needsMfa && (
          <TextField
            label="Código de autenticação"
            hint="Informe o código do aplicativo autenticador ou um código de recuperação."
            inputMode="numeric"
            autoComplete="one-time-code"
            autoFocus
            error={formState.errors.mfa_code?.message}
            {...register('mfa_code')}
          />
        )}
        <div className="flex items-center justify-between">
          <CheckboxField label="Manter conectado" {...register('remember')} />
          <Link to="/forgot-password" className="text-sm text-accent hover:underline">
            Esqueci minha senha
          </Link>
        </div>
        <Button type="submit" variant="primary" loading={mutation.isPending}>
          Entrar
        </Button>
      </form>
    </AuthLayout>
  )
}
