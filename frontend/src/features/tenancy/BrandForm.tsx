import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { toApiError } from '../../lib/api'
import { contrastRatio, isHexColor, MIN_CONTRAST } from '../../lib/contrast'
import type { ThemeMode } from '../../lib/types'
import { toast } from '../../stores/toastStore'
import { currentBrandKey } from '../brand/useBrandBootstrap'
import { updateBrand } from './api'
import type { BrandSettings, ColorKey } from './types'

const COLOR_FIELDS: Array<{ key: ColorKey; label: string; fallback: string }> = [
  { key: 'accent', label: 'Cor de destaque', fallback: '#0B1F6B' },
  { key: 'accent_hover', label: 'Destaque ao passar o mouse', fallback: '#12308F' },
  { key: 'accent_fg', label: 'Texto sobre o destaque', fallback: '#FFC20E' },
  { key: 'accent_soft', label: 'Destaque suave (fundos)', fallback: '#FFF1BF' },
]

interface Draft {
  display_name: string
  support_email: string
  default_theme: ThemeMode
  colors: Partial<Record<ColorKey, string>>
}

const toDraft = (b: BrandSettings): Draft => ({
  display_name: b.display_name,
  support_email: b.support_email ?? '',
  default_theme: b.default_theme,
  colors: { ...b.colors },
})

/**
 * Identidade visual do revendedor: nome, suporte, tema padrão e cores (com prévia e contraste AA).
 * O rascunho nasce da marca recebida; para ressincronizar, o pai troca a `key`.
 */
export function BrandForm({ resellerId, brand }: { resellerId: string; brand: BrandSettings }) {
  const client = useQueryClient()
  const [draft, setDraft] = useState<Draft>(() => toDraft(brand))
  const [errors, setErrors] = useState<Record<string, string>>({})

  const color = (key: ColorKey) => draft.colors[key] ?? COLOR_FIELDS.find((f) => f.key === key)!.fallback
  const colorsValid = Object.values(draft.colors).every((c) => !c || isHexColor(c))
  const ratio = colorsValid ? contrastRatio(color('accent'), color('accent_fg')) : 0
  const readable = ratio >= MIN_CONTRAST

  const mutation = useMutation({
    mutationFn: () =>
      updateBrand(resellerId, {
        display_name: draft.display_name.trim(),
        support_email: draft.support_email.trim() || null,
        default_theme: draft.default_theme,
        colors: Object.fromEntries(Object.entries(draft.colors).filter(([, v]) => v)),
      }),
    onSuccess: (saved) => {
      setErrors({})
      client.setQueryData(['brand', resellerId], saved)
      // Se é a marca do domínio aberto agora, reaplica no app.
      void client.invalidateQueries({ queryKey: currentBrandKey })
      toast.success('Marca atualizada')
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  const setColor = (key: ColorKey, value: string) => setDraft((d) => ({ ...d, colors: { ...d.colors, [key]: value.toUpperCase() } }))

  return (
    <form
      noValidate
      className="flex flex-col gap-6"
      onSubmit={(e) => {
        e.preventDefault()
        mutation.mutate()
      }}
    >
      <div className="grid gap-4 sm:grid-cols-2">
        <TextField label="Nome de exibição" value={draft.display_name} error={errors.display_name} onChange={(e) => setDraft((d) => ({ ...d, display_name: e.target.value }))} />
        <TextField label="E-mail de suporte" type="email" value={draft.support_email} error={errors.support_email} onChange={(e) => setDraft((d) => ({ ...d, support_email: e.target.value }))} />
        <SelectField
          label="Tema padrão"
          value={draft.default_theme}
          onChange={(e) => setDraft((d) => ({ ...d, default_theme: e.target.value as ThemeMode }))}
          options={[{ value: 'system', label: 'Seguir o sistema' }, { value: 'light', label: 'Claro' }, { value: 'dark', label: 'Escuro' }]}
        />
      </div>

      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 text-sm font-medium">Cores</legend>
        {COLOR_FIELDS.map(({ key, label }) => (
          <div key={key} className="flex items-end gap-2">
            <input
              type="color"
              aria-label={`${label} (seletor)`}
              value={isHexColor(color(key)) ? color(key).toLowerCase() : '#000000'}
              onChange={(e) => setColor(key, e.target.value)}
              className="h-10 w-12 shrink-0 cursor-pointer rounded-ctl border border-line bg-surface p-1"
            />
            <div className="flex-1">
              <TextField
                label={label}
                value={draft.colors[key] ?? ''}
                placeholder={color(key)}
                maxLength={7}
                error={errors[`colors.${key}`] ?? (draft.colors[key] && !isHexColor(draft.colors[key]!) ? 'Use o formato #RRGGBB.' : undefined)}
                onChange={(e) => setColor(key, e.target.value)}
              />
            </div>
          </div>
        ))}
      </fieldset>

      <div className="flex flex-col gap-3 rounded-card border border-line bg-canvas p-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex items-center gap-3">
          <span className="text-sm text-muted">Prévia:</span>
          <span className="inline-flex h-10 items-center rounded-ctl px-4 text-sm font-medium" style={{ background: color('accent'), color: color('accent_fg') }}>
            Botão principal
          </span>
          <span className="inline-flex h-8 items-center rounded-full px-3 text-xs font-medium" style={{ background: color('accent_soft'), color: color('accent') }}>
            Item ativo
          </span>
        </div>
        <p role="status" className={readable ? 'text-sm text-success' : 'text-sm text-danger'}>
          Contraste {ratio.toFixed(1).replace('.', ',')}:1 — {readable ? 'legível (AA)' : 'insuficiente: mínimo 4,5:1'}
        </p>
      </div>

      <div className="flex justify-end">
        <Button type="submit" variant="primary" loading={mutation.isPending} disabled={!readable || !colorsValid || draft.display_name.trim() === ''}>
          Salvar marca
        </Button>
      </div>
    </form>
  )
}
