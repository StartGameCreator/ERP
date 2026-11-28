import type { Brand } from '../../lib/brand'
import { cn } from '../../lib/cn'
import { useBrandStore } from '../../stores/brandStore'

interface BrandLogoProps {
  brand?: Brand
  className?: string
}

/** Logo da marca do domínio (substitui o nome em texto). O nome fica no `alt` para leitores de tela. */
export function BrandLogo({ brand, className }: BrandLogoProps) {
  const current = useBrandStore((s) => s.brand)
  brand ??= current
  return (
    <img
      src={brand.logoSrc}
      srcSet={`${brand.logoSrcSmall} 1x, ${brand.logoSrc} 2x`}
      alt={brand.name}
      width={128}
      height={128}
      draggable={false}
      className={cn('block aspect-square shrink-0 select-none object-contain', brand.round && 'rounded-full', className)}
    />
  )
}
