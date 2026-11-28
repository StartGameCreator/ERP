import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { toApiError } from '../../lib/api'
import { applyServerErrors } from '../../lib/forms'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'
import { updateProfile } from './api'

const schema = z.object({
  name: z.string().min(2, 'Informe seu nome.').max(255, 'Nome muito longo.'),
  phone: z.string().max(30, 'Telefone muito longo.').optional(),
})
type Form = z.infer<typeof schema>

export function ProfileForm() {
  const user = useAuthStore((s) => s.user)
  const setUser = useAuthStore((s) => s.setUser)
  const { register, handleSubmit, setError, formState } = useForm<Form>({
    resolver: zodResolver(schema),
    defaultValues: { name: user?.name ?? '', phone: user?.profile.phone ?? '' },
  })

  const mutation = useMutation({
    mutationFn: updateProfile,
    onSuccess: (updated) => {
      setUser(updated)
      toast.success('Perfil atualizado')
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      if (apiError.status === 422) applyServerErrors(setError, apiError)
      else toast.error('Não foi possível salvar', apiError.message)
    },
  })

  return (
    <form
      noValidate
      className="grid gap-4 sm:grid-cols-2"
      onSubmit={handleSubmit((v) => mutation.mutate({ name: v.name, phone: v.phone ? v.phone : null }))}
    >
      <TextField label="Nome" autoComplete="name" error={formState.errors.name?.message} {...register('name')} />
      <TextField label="Telefone" type="tel" autoComplete="tel" error={formState.errors.phone?.message} {...register('phone')} />
      <TextField label="E-mail" value={user?.email ?? ''} readOnly disabled hint="O e-mail não pode ser alterado aqui." onChange={() => undefined} />
      <div className="flex items-end sm:justify-end">
        <Button type="submit" variant="primary" loading={mutation.isPending} disabled={!formState.isDirty}>
          Salvar alterações
        </Button>
      </div>
    </form>
  )
}
