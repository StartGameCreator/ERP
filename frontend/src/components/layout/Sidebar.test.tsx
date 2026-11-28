import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it } from 'vitest'
import type { User } from '../../lib/types'
import { useAuthStore } from '../../stores/authStore'
import { platformUser, resellerUser, tenantUser } from '../../test/fixtures'
import { SidebarContent } from './Sidebar'

function renderNav(user: User) {
  useAuthStore.setState({ user, status: 'authenticated' })
  render(
    <MemoryRouter>
      <SidebarContent collapsed={false} />
    </MemoryRouter>,
  )
  return screen.getByRole('navigation', { name: 'Principal' })
}

const links = (nav: HTMLElement) => Array.from(nav.querySelectorAll('a')).map((a) => a.textContent)

describe('menu lateral por nível de acesso', () => {
  it('revendedor vê empresas, filiais e a própria marca, sem revendedores', () => {
    const nav = renderNav(resellerUser(['tenants.view', 'branches.view', 'brand.manage']))

    expect(links(nav)).toEqual(expect.arrayContaining(['Empresas', 'Filiais', 'Marca']))
    expect(links(nav)).not.toContain('Revendedores')
  })

  it('plataforma vê revendedores e acessa a marca por eles (sem atalho "Marca")', () => {
    const nav = renderNav(platformUser)

    expect(links(nav)).toContain('Revendedores')
    expect(links(nav)).not.toContain('Marca')
  })

  it('usuário de empresa não vê "Marca" mesmo com a permissão', () => {
    const nav = renderNav(tenantUser(['brand.manage', 'branches.view']))

    expect(links(nav)).toContain('Filiais')
    expect(links(nav)).not.toContain('Marca')
  })
})
