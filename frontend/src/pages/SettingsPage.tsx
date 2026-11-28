import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { Monitor, Moon, Sun } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Button } from '../components/ui/Button'
import { SelectField } from '../components/ui/FormField'
import { PageHeader } from '../components/ui/PageHeader'
import { updateProfile } from '../features/profile/api'
import { toApiError } from '../lib/api'
import { cn } from '../lib/cn'
import { useThemeStore } from '../lib/theme'
import type { ThemeMode } from '../lib/types'
import { useAuthStore } from '../stores/authStore'
import { toast } from '../stores/toastStore'

const themes: Array<{ mode: ThemeMode; label: string; icon: LucideIcon }> = [
  { mode: 'light', label: 'Claro', icon: Sun },
  { mode: 'dark', label: 'Escuro', icon: Moon },
  { mode: 'system', label: 'Sistema', icon: Monitor },
]

const locales = [
  { value: 'pt_BR', label: 'Português (Brasil)' },
  { value: 'en', label: 'English' },
  { value: 'es', label: 'Español' },
]
const timezones = [
  'America/Sao_Paulo',
  'America/Manaus',
  'America/Cuiaba',
  'America/Fortaleza',
  'America/Rio_Branco',
  'UTC',
].map((value) => ({ value, label: value }))

const schema = z.object({ locale: z.string().min(1), timezone: z.string().min(1) })
type Form = z.infer<typeof schema>

export default function SettingsPage() {
  const user = useAuthStore((s) => s.user)
  const setUser = useAuthStore((s) => s.setUser)
  const mode = useThemeStore((s) => s.mode)
  const setMode = useThemeStore((s) => s.setMode)
  const { register, handleSubmit, formState } = useForm<Form>({
    resolver: zodResolver(schema),
    defaultValues: { locale: user?.profile.locale ?? 'pt_BR', timezone: user?.profile.timezone ?? 'America/Sao_Paulo' },
  })

  const saveTheme = useMutation({
    mutationFn: (theme: ThemeMode) => updateProfile({ preferences: { theme } }),
    onSuccess: (updated) => setUser(updated),
    onError: (e: unknown) => toast.error('Tema aplicado, mas não foi salvo no perfil', toApiError(e).message),
  })
  const saveRegion = useMutation({
    mutationFn: updateProfile,
    onSuccess: (updated) => {
      setUser(updated)
      toast.success('Preferências salvas')
    },
    onError: (e: unknown) => toast.error('Não foi possível salvar', toApiError(e).message),
  })

  const chooseTheme = (next: ThemeMode) => {
    setMode(next)
    saveTheme.mutate(next)
  }

  return (
    <>
      <PageHeader
        title="Configurações"
        description="Aparência, idioma e fuso horário."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Configurações' }]}
      />
      <div className="flex max-w-3xl flex-col gap-6">
        <section aria-label="Aparência" className="rounded-card border border-line bg-surface p-5 shadow-card">
          <h2 className="mb-1 text-base font-semibold">Aparência</h2>
          <p className="mb-4 text-sm text-muted">Escolha o tema da interface.</p>
          <div role="radiogroup" aria-label="Tema" className="grid grid-cols-3 gap-3">
            {themes.map(({ mode: m, label, icon: Icon }) => (
              <button
                key={m}
                type="button"
                role="radio"
                aria-checked={mode === m}
                onClick={() => chooseTheme(m)}
                className={cn(
                  'flex flex-col items-center gap-2 rounded-card border p-4 text-sm transition-colors duration-150 ease-fluent',
                  mode === m ? 'border-accent bg-accent-soft text-accent' : 'border-line hover:bg-surface-2',
                )}
              >
                <Icon className="size-6" aria-hidden="true" />
                {label}
              </button>
            ))}
          </div>
        </section>

        <section aria-label="Região" className="rounded-card border border-line bg-surface p-5 shadow-card">
          <h2 className="mb-1 text-base font-semibold">Idioma e fuso horário</h2>
          <p className="mb-4 text-sm text-muted">Usados em datas e horários exibidos no sistema.</p>
          <form className="grid gap-4 sm:grid-cols-2" onSubmit={handleSubmit((v) => saveRegion.mutate(v))}>
            <SelectField label="Idioma" options={locales} {...register('locale')} />
            <SelectField label="Fuso horário" options={timezones} {...register('timezone')} />
            <div className="sm:col-span-2 sm:flex sm:justify-end">
              <Button type="submit" variant="primary" loading={saveRegion.isPending} disabled={!formState.isDirty}>
                Salvar
              </Button>
            </div>
          </form>
        </section>
      </div>
    </>
  )
}
