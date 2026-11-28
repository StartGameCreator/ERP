import { defaultBrand } from '../../lib/brand'
import type { Brand } from '../../lib/brand'
import { cn } from '../../lib/cn'

interface BrandLogoProps {
  brand?: Brand
  className?: string
}

/** Logo da marca (substitui o nome em texto). O nome fica no `alt` para leitores de tela. */
export function BrandLogo({ brand = defaultBrand, className }: BrandLogoProps) {
  return (
    <img
      src={brand.logoSrc}
      srcSet={`${brand.logoSrcSmall} 1x, ${brand.logoSrc} 2x`}
      alt={brand.name}
      width={128}
      height={128}
      draggable={false}
      className={cn('block aspect-square shrink-0 select-none rounded-full object-contain', className)}
    />
  )
}
