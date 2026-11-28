import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { Link } from 'react-router-dom'
import { AuthLayout } from '../components/layout/AuthLayout'
import { Button } from '../components/ui/Button'
import { TextField } from '../components/ui/FormField'
import { forgotPassword } from '../features/auth/api'
import { forgotSchema } from '../features/auth/schemas'
import type { ForgotForm } from '../features/auth/schemas'
import { toApiError } from '../lib/api'

export default function ForgotPasswordPage() {
  const [sent, setSent] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const { register, handleSubmit, formState } = useForm<ForgotForm>({
    resolver: zodResolver(forgotSchema),
    defaultValues: { email: '' },
  })

  const mutation = useMutation({
    mutationFn: forgotPassword,
    onSuccess: () => setSent(true),
    onError: (e: unknown) => setError(toApiError(e).message),
  })

  return (
    <AuthLayout title="Recuperar senha" subtitle="Enviaremos um link de redefinição para o seu e-mail">
      {sent ? (
        <div className="flex flex-col gap-4 text-center">
          <p role="status" className="rounded-ctl bg-success-soft px-3 py-2 text-sm text-success">
            Se o e-mail estiver cadastrado, você receberá as instruções em instantes.
          </p>
          <Link to="/login" className="text-sm text-accent hover:underline">
            Voltar para o login
          </Link>
        </div>
      ) : (
        <form
          noValidate
          className="flex flex-col gap-4"
          onSubmit={handleSubmit((v) => {
            setError(null)
            mutation.mutate(v.email)
          })}
        >
          {error && (
            <p role="alert" className="rounded-ctl bg-danger-soft px-3 py-2 text-sm text-danger">
              {error}
            </p>
          )}
          <TextField label="E-mail" type="email" autoComplete="email" error={formState.errors.email?.message} {...register('email')} />
          <Button type="submit" variant="primary" loading={mutation.isPending}>
            Enviar link
          </Button>
          <Link to="/login" className="text-center text-sm text-accent hover:underline">
            Voltar para o login
          </Link>
        </form>
      )}
    </AuthLayout>
  )
}
