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

  it('cobrança: quem vende vê planos e faturas; quem compra vê "Minha assinatura"', () => {
    expect(links(renderNav(resellerUser(['billing.manage', 'billing.view'])))).toEqual(expect.arrayContaining(['Planos', 'Assinaturas', 'Faturas', 'Minha assinatura']))
  })

  it('empresa vê só "Minha assinatura"; plataforma não tem assinatura própria', () => {
    const tenantLinks = links(renderNav(tenantUser(['billing.view', 'billing.manage'])))
    expect(tenantLinks).toContain('Minha assinatura')
    expect(tenantLinks).not.toContain('Planos')
  })

  it('plataforma não vê "Minha assinatura"', () => {
    const platformLinks = links(renderNav(platformUser))
    expect(platformLinks).toContain('Planos')
    expect(platformLinks).not.toContain('Minha assinatura')
  })

  it('usuário de empresa vê os cadastros', () => {
    expect(links(renderNav(tenantUser(['people.view', 'products.view'])))).toEqual(expect.arrayContaining(['Pessoas', 'Produtos e serviços', 'Tabelas de preço', 'Tabelas de apoio']))
  })

  it('usuário do revendedor não vê os cadastros da empresa', () => {
    expect(links(renderNav(resellerUser(['people.view', 'products.view'])))).not.toContain('Pessoas')
  })

  it('estoque, vendas e compras só aparecem com o módulo "estoque" no plano', () => {
    expect(links(renderNav(tenantUser(['stock.view', 'sales.view', 'purchases.view'])))).not.toContain('Estoque')
  })

  it('com o módulo contratado, aparecem estoque, vendas e compras', () => {
    const withModule = { ...tenantUser(['stock.view', 'sales.view', 'purchases.view']), modules: ['estoque'] }
    expect(links(renderNav(withModule))).toEqual(expect.arrayContaining(['Estoque', 'Orçamentos', 'Pedidos de venda', 'Compras']))
  })

  it('financeiro completo para quem tem finance.view e o módulo', () => {
    const user = { ...tenantUser(['finance.view']), modules: ['financeiro'] }
    expect(links(renderNav(user))).toEqual(expect.arrayContaining(['Contas a receber', 'Contas a pagar', 'Contas e caixa', 'Fluxo de caixa', 'Conciliação', 'Plano de contas']))
  })

  it('operador de caixa vê só "Caixa"', () => {
    const links_ = links(renderNav({ ...tenantUser(['cash.operate']), modules: ['financeiro'] }))
    expect(links_).toContain('Caixa')
    expect(links_).not.toContain('Contas a receber')
  })
})
