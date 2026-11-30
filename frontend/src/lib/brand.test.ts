import { afterEach, describe, expect, it } from 'vitest'
import type { BrandSettings } from '../features/tenancy/types'
import { applyBrandToDocument, brandFromSettings, defaultBrand } from './brand'

const resellerBrand: BrandSettings = {
  reseller_id: 'r1',
  display_name: 'Loja Azul',
  logo_url: 'http://localhost:8003/storage/brands/r1/logo.png',
  favicon_url: 'http://localhost:8003/storage/brands/r1/favicon.png',
  colors: { accent: '#0033AA', accent_fg: '#FFFFFF' },
  default_theme: 'dark',
  support_email: null,
}
const platformBrand: BrandSettings = { ...resellerBrand, reseller_id: null, display_name: 'ERP White Label', colors: {}, logo_url: null, favicon_url: null }

describe('marca White Label no documento', () => {
  afterEach(() => {
    document.documentElement.removeAttribute('style')
    document.head.innerHTML = ''
  })

  it('aplica cores, título e favicon do revendedor', () => {
    document.head.innerHTML = '<link rel="icon" href="/favicon-32.png">'

    applyBrandToDocument(resellerBrand)

    const style = document.documentElement.style
    expect(style.getPropertyValue('--accent')).toBe('#0033AA')
    expect(style.getPropertyValue('--accent-fg')).toBe('#FFFFFF')
    expect(style.getPropertyValue('--accent-hover')).toBe('')
    expect(document.title).toBe('Loja Azul')
    expect(document.querySelector('link[rel="icon"]')?.getAttribute('href')).toBe(resellerBrand.favicon_url)
  })

  it('sem revendedor no domínio restaura a identidade padrão', () => {
    document.head.innerHTML = '<link rel="icon" href="/favicon-32.png">'
    applyBrandToDocument(resellerBrand)

    applyBrandToDocument(platformBrand)

    expect(document.documentElement.style.getPropertyValue('--accent')).toBe('')
    expect(document.title).toBe(defaultBrand.name)
    expect(document.querySelector('link[rel="icon"]')?.getAttribute('href')).toBe('/favicon-32.png')
  })

  it('usa o logotipo do revendedor sem recorte circular, e o padrão sem revendedor', () => {
    expect(brandFromSettings(resellerBrand)).toEqual({ name: 'Loja Azul', logoSrc: resellerBrand.logo_url, logoSrcSmall: resellerBrand.logo_url, round: false })
    expect(brandFromSettings(platformBrand)).toBe(defaultBrand)
    expect(brandFromSettings({ ...resellerBrand, logo_url: null }).logoSrc).toBe(defaultBrand.logoSrc)
  })
})
