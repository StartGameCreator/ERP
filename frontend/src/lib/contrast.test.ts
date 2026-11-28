import { describe, expect, it } from 'vitest'
import { contrastRatio, isHexColor } from './contrast'

describe('contraste de cores (WCAG)', () => {
  it('calcula os extremos e um caso ilegível', () => {
    expect(contrastRatio('#000000', '#FFFFFF')).toBeCloseTo(21, 1)
    expect(contrastRatio('#FFFFFF', '#FFFFFF')).toBeCloseTo(1, 5)
    expect(contrastRatio('#FFFF00', '#FFFFFF')).toBeCloseTo(1.07, 2)
  })

  it('aceita só #RRGGBB', () => {
    expect(isHexColor('#0b1F6b')).toBe(true)
    expect(isHexColor('#fff')).toBe(false)
    expect(isHexColor('red')).toBe(false)
  })
})
