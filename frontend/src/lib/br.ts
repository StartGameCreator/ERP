/** Formatação de dados brasileiros para exibição (a API guarda só dígitos). */
export const onlyDigits = (v: string) => v.replace(/\D/g, '')

export function formatDocument(v: string | null | undefined): string {
  if (!v) return '—'
  if (v.length === 14) return v.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  if (v.length === 11) return v.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
  return v
}

export const formatZip = (v: string | null | undefined) => (v && v.length === 8 ? `${v.slice(0, 5)}-${v.slice(5)}` : (v ?? ''))

export const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO']
