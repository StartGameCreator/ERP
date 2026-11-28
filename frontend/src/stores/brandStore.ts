import { create } from 'zustand'
import { brandFromSettings, defaultBrand } from '../lib/brand'
import type { Brand } from '../lib/brand'
import type { BrandSettings } from '../features/tenancy/types'

interface BrandState {
  brand: Brand
  settings: BrandSettings | null
  setSettings: (settings: BrandSettings | null) => void
}

/** Marca do domínio acessado (carregada de GET /api/v1/brand ao abrir o app). */
export const useBrandStore = create<BrandState>()((set) => ({
  brand: defaultBrand,
  settings: null,
  setSettings: (settings) => set({ settings, brand: brandFromSettings(settings) }),
}))
