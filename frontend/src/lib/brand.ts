/**
 * Marca padrão da plataforma. Na Fase 3 (white label) estes valores passam a vir
 * da marca do revendedor/empresa (domínio -> brand), mantendo este objeto como fallback.
 */
export interface Brand {
  name: string
  logoSrc: string
  logoSrcSmall: string
}

export const defaultBrand: Brand = {
  name: 'Lojas da Quebrada',
  logoSrc: '/brand/logo-256.png',
  logoSrcSmall: '/brand/logo-128.png',
}
