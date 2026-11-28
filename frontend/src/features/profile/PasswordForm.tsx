import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { changePasswordSchema } from '../auth/schemas'
import type { ChangePasswordForm } from '../auth/schemas'
import { toApiError } from '../../lib/api'
import { applyServerErrors } from '../../lib/forms'
import { toast } from '../../stores/toastStore'
import { changePassword } from './api'

export function PasswordForm() {
  const { register, handleSubmit, setError, reset, formState } = useForm<ChangePasswordForm>({
    resolver: zodResolver(changePasswordSchema),
    defaultValues: { current_password: '', password: '', password_confirmation: '' },
  })

  const mutation = useMutation({
    mutationFn: changePassword,
    onSuccess: () => {
      toast.success('Senha alterada', 'Os outros dispositivos foram desconectados.')
      reset()
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      if (apiError.code === 'INVALID_CURRENT_PASSWORD') setError('current_password', { message: apiError.message })
      else if (apiError.status === 422) applyServerErrors(setError, apiError)
      else toast.error('Não foi possível alterar a senha', apiError.message)
    },
  })

  return (
    <form noValidate className="grid gap-4 sm:grid-cols-3" onSubmit={handleSubmit((v) => mutation.mutate(v))}>
      <TextField
        label="Senha atual"
        type="password"
        autoComplete="current-password"
        error={formState.errors.current_password?.message}
        {...register('current_password')}
      />
      <TextField
        label="Nova senha"
        type="password"
        autoComplete="new-password"
        hint="Mín. 10 caracteres, com maiúscula, minúscula e número."
        error={formState.errors.password?.message}
        {...register('password')}
      />
      <TextField
        label="Confirmar nova senha"
        type="password"
        autoComplete="new-password"
        error={formState.errors.password_confirmation?.message}
        {...register('password_confirmation')}
      />
      <div className="sm:col-span-3 sm:flex sm:justify-end">
        <Button type="submit" variant="primary" loading={mutation.isPending}>
          Alterar senha
        </Button>
      </div>
    </form>
  )
}
