import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useId } from 'react'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { currentBrandKey } from '../brand/useBrandBootstrap'
import { uploadBrandAsset } from './api'
import type { BrandSettings } from './types'

const ACCEPT = 'image/png,image/jpeg,image/webp'

function AssetInput({ resellerId, asset, label, current }: { resellerId: string; asset: 'logo' | 'favicon'; label: string; current: string | null }) {
  const client = useQueryClient()
  const id = useId()
  const mutation = useMutation({
    mutationFn: (file: File) => uploadBrandAsset(resellerId, asset, file),
    onSuccess: (saved) => {
      client.setQueryData(['brand', resellerId], saved)
      void client.invalidateQueries({ queryKey: currentBrandKey })
      toast.success(asset === 'logo' ? 'Logotipo atualizado' : 'Favicon atualizado')
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      toast.error('Arquivo recusado', error.details.file?.[0] ?? error.message)
    },
  })

  return (
    <div className="flex items-center gap-4">
      <div className="flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-card border border-line bg-canvas">
        {current ? <img src={current} alt={`${label} atual`} className="max-h-full max-w-full object-contain" /> : <span className="text-xs text-muted">Padrão</span>}
      </div>
      <div className="flex flex-col gap-1">
        <label htmlFor={id} className="text-sm font-medium">
          {label}
        </label>
        <input
          id={id}
          type="file"
          accept={ACCEPT}
          disabled={mutation.isPending}
          onChange={(e) => {
            const file = e.target.files?.[0]
            if (file) mutation.mutate(file)
            e.target.value = ''
          }}
          className="text-sm file:mr-3 file:h-9 file:cursor-pointer file:rounded-ctl file:border file:border-line file:bg-surface file:px-3 file:text-sm hover:file:bg-surface-2"
        />
        <p className="text-xs text-muted">PNG, JPG ou WebP, até 1 MB e 2048×2048 px. SVG não é aceito.</p>
      </div>
    </div>
  )
}

export function BrandAssets({ resellerId, brand }: { resellerId: string; brand: BrandSettings }) {
  return (
    <div className="grid gap-6 md:grid-cols-2">
      <AssetInput resellerId={resellerId} asset="logo" label="Logotipo" current={brand.logo_url} />
      <AssetInput resellerId={resellerId} asset="favicon" label="Favicon" current={brand.favicon_url} />
    </div>
  )
}
