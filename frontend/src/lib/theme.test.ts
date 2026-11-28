import { describe, expect, it } from 'vitest'
import { applyTheme, resolveTheme, useThemeStore } from './theme'

describe('tema claro/escuro', () => {
  it('aplica o atributo data-theme no <html>', () => {
    applyTheme('dark')
    expect(document.documentElement.dataset.theme).toBe('dark')
    applyTheme('light')
    expect(document.documentElement.dataset.theme).toBe('light')
  })

  it('setMode aplica e persiste a escolha', () => {
    useThemeStore.getState().setMode('dark')
    expect(document.documentElement.dataset.theme).toBe('dark')
    expect(localStorage.getItem('erp.theme')).toContain('dark')
  })

  it('"system" segue a preferência do sistema', () => {
    expect(resolveTheme('system')).toBe('light') // matchMedia do teste devolve matches=false
  })
})
