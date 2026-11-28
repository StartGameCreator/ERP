import { describe, expect, it } from 'vitest'
import { formatDocument, formatZip } from './br'

describe('formatação brasileira', () => {
  it('formata CNPJ, CPF e CEP', () => {
    expect(formatDocument('11222333000181')).toBe('11.222.333/0001-81')
    expect(formatDocument('52998224725')).toBe('529.982.247-25')
    expect(formatDocument(null)).toBe('—')
    expect(formatZip('01310100')).toBe('01310-100')
  })
})
