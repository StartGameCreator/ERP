import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { AuthLayout } from '../components/layout/AuthLayout'
import { Button } from '../components/ui/Button'
import { TextField } from '../components/ui/FormField'
import { acceptInvitation } from '../features/users/api'
import { resetSchema } from '../features/auth/schemas'
import type { ResetForm } from '../features/auth/schemas'
import { toApiError } from '../lib/api'
import { applyServerErrors } from '../lib/forms'
import { toast } from '../stores/toastStore'

/** Aceite do convite: a pessoa cria a senha e a conta é ativada. */
export default function AcceptInvitationPage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const [error, setFormError] = useState<string | null>(null)
  const token = params.get('token') ?? ''
  const email = params.get('email') ?? ''

  const { register, handleSubmit, setError, formState } = useForm<ResetForm>({
    resolver: zodResolver(resetSchema),
    defaultValues: { token, email, password: '', password_confirmation: '' },
  })

  const mutation = useMutation({
    mutationFn: acceptInvitation,
    onSuccess: () => {
      toast.success('Conta ativada', 'Entre com o seu e-mail e a senha que você criou.')
      navigate('/login', { replace: true })
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      if (apiError.status === 422 && Object.keys(apiError.details).length > 0) applyServerErrors(setError, apiError)
      else setFormError(apiError.message)
    },
  })

  if (!token || !email) {
    return (
      <AuthLayout title="Convite inválido">
        <div className="flex flex-col gap-4 text-center">
          <p role="alert" className="text-sm text-muted">
            O link do convite está incompleto. Peça ao administrador para reenviar o convite.
          </p>
          <Link to="/login" className="text-sm text-accent hover:underline">
            Ir para o login
          </Link>
        </div>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout title="Criar sua senha" subtitle={`Convite para ${email}`}>
      <form
        noValidate
        className="flex flex-col gap-4"
        onSubmit={handleSubmit((v) => {
          setFormError(null)
          mutation.mutate(v)
        })}
      >
        {error && (
          <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">
            {error}
          </p>
        )}
        <input type="hidden" {...register('token')} />
        <input type="hidden" {...register('email')} />
        <TextField
          label="Senha"
          type="password"
          autoComplete="new-password"
          hint="Mínimo de 10 caracteres, com maiúscula, minúscula e número."
          error={formState.errors.password?.message}
          {...register('password')}
        />
        <TextField
          label="Confirmar senha"
          type="password"
          autoComplete="new-password"
          error={formState.errors.password_confirmation?.message}
          {...register('password_confirmation')}
        />
        <Button type="submit" variant="primary" loading={mutation.isPending}>
          Ativar minha conta
        </Button>
      </form>
    </AuthLayout>
  )
}
