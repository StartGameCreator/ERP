import { useQuery } from '@tanstack/react-query'
import { useEffect } from 'react'
import { applyBrandToDocument } from '../../lib/brand'
import { useThemeStore } from '../../lib/theme'
import { useBrandStore } from '../../stores/brandStore'
import { fetchCurrentBrand } from '../tenancy/api'

export const currentBrandKey = ['brand', 'current'] as const

/**
 * Carrega a marca do domínio e aplica no documento. Se a pessoa nunca escolheu um tema,
 * vale o tema padrão da marca. Falha ao carregar mantém a marca padrão (não bloqueia o app).
 */
export function useBrandBootstrap(): void {
  const setSettings = useBrandStore((s) => s.setSettings)
  const query = useQuery({ queryKey: currentBrandKey, queryFn: fetchCurrentBrand, staleTime: 5 * 60_000, retry: 1 })

  useEffect(() => {
    if (!query.data) return
    setSettings(query.data)
    applyBrandToDocument(query.data)
    if (query.data.reseller_id && localStorage.getItem('erp.theme') === null) {
      useThemeStore.getState().setMode(query.data.default_theme)
    }
  }, [query.data, setSettings])
}
