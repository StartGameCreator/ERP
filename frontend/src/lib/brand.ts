import type { BrandSettings, ColorKey } from '../features/tenancy/types'

/** Marca exibida na interface. Sem revendedor no domínio, vale a marca padrão da plataforma. */
export interface Brand {
  name: string
  logoSrc: string
  logoSrcSmall: string
  /** Logo circular (marca padrão). Logos de revendedor são exibidos inteiros. */
  round: boolean
}

export const defaultBrand: Brand = {
  name: 'Lojas da Quebrada',
  logoSrc: '/brand/logo-256.png',
  logoSrcSmall: '/brand/logo-128.png',
  round: true,
}

const CSS_VARS: Record<ColorKey, string> = {
  accent: '--accent',
  accent_hover: '--accent-hover',
  accent_fg: '--accent-fg',
  accent_soft: '--accent-soft',
}

export function brandFromSettings(settings: BrandSettings | null | undefined): Brand {
  if (!settings?.reseller_id) return defaultBrand
  return {
    name: settings.display_name,
    logoSrc: settings.logo_url ?? defaultBrand.logoSrc,
    logoSrcSmall: settings.logo_url ?? defaultBrand.logoSrcSmall,
    round: !settings.logo_url,
  }
}

/**
 * Aplica a marca do revendedor no documento: cores (sobrescrevem os tokens --accent* nos dois temas),
 * título e favicon. Sem revendedor, restaura a identidade padrão.
 */
export function applyBrandToDocument(settings: BrandSettings | null | undefined, doc: Document = document): void {
  const root = doc.documentElement
  const colors = settings?.reseller_id ? settings.colors : {}
  for (const [key, cssVar] of Object.entries(CSS_VARS) as Array<[ColorKey, string]>) {
    const value = colors[key]
    if (value) root.style.setProperty(cssVar, value)
    else root.style.removeProperty(cssVar)
  }

  doc.title = settings?.reseller_id ? settings.display_name : defaultBrand.name

  const favicon = settings?.reseller_id ? settings.favicon_url : null
  doc.querySelectorAll<HTMLLinkElement>('link[rel="icon"]').forEach((link) => {
    link.dataset.defaultHref ??= link.getAttribute('href') ?? ''
    link.href = favicon ?? link.dataset.defaultHref
  })
}
