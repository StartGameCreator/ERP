import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { resetMarketingForTests } from '../../lib/marketing'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import MarketingPage from '../../pages/MarketingPage'
import { getMarketing, getPublicMarketing, saveMarketing } from './api'
import type { MarketingSettings } from './api'
import { PublicMarketing } from './PublicMarketing'

vi.mock('./api', () => ({ getMarketing: vi.fn(), saveMarketing: vi.fn(), getPublicMarketing: vi.fn() }))

const scripts = () => document.querySelectorAll('script[id^="mkt-"]').length

describe('banner de cookies e marketing', () => {
  beforeEach(() => { localStorage.clear(); resetMarketingForTests() })

  it('nada carrega antes do aceite; "Só os necessários" não carrega nada; "Aceitar todos" carrega', async () => {
    vi.mocked(getPublicMarketing).mockResolvedValue({ tags: { meta_pixel_id: '123456789012345', ga4_id: 'G-AB12CD34EF' }, consent: { policy_url: 'https://loja.com.br/privacidade' } })
    const user = userEvent.setup()
    const first = renderWithProviders(<Routes><Route path="/agendar/:slug" element={<PublicMarketing slug="salao" />} /></Routes>, { route: '/agendar/salao' })
    const banner = await screen.findByRole('dialog', { name: 'Cookies e privacidade' })
    expect(within(banner).getByRole('link', { name: 'Política de privacidade' })).toHaveAttribute('href', 'https://loja.com.br/privacidade')
    expect(scripts()).toBe(0)
    await user.click(within(banner).getByRole('button', { name: 'Só os necessários' }))
    expect(scripts()).toBe(0)
    expect(JSON.parse(localStorage.getItem('erp.consent')!)).toMatchObject({ analytics: false, marketing: false })
    first.unmount()

    localStorage.clear()
    renderWithProviders(<Routes><Route path="/agendar/:slug" element={<PublicMarketing slug="salao" />} /></Routes>, { route: '/agendar/salao' })
    await user.click(await screen.findByRole('button', { name: 'Aceitar todos' }))
    await waitFor(() => expect(scripts()).toBe(2))
    expect(screen.queryByRole('dialog', { name: 'Cookies e privacidade' })).not.toBeInTheDocument()
    expect(vi.mocked(getPublicMarketing)).toHaveBeenCalledWith('salao')
  })

  it('sem ferramentas configuradas, não mostra banner', async () => {
    vi.mocked(getPublicMarketing).mockResolvedValue({ tags: {}, consent: {} })
    renderWithProviders(<PublicMarketing />)
    await waitFor(() => expect(vi.mocked(getPublicMarketing)).toHaveBeenCalled())
    expect(screen.queryByRole('dialog', { name: 'Cookies e privacidade' })).not.toBeInTheDocument()
  })

  it('configuração da empresa: salva os IDs (sem verificação de site, que é do dono do domínio)', async () => {
    const settings: MarketingSettings = { level: 'tenant', tags: {}, verifications: {}, consent: {}, catalog: {
      tags: [{ key: 'meta_pixel_id', label: 'Meta Pixel (Facebook/Instagram)', example: '123', category: 'marketing' }, { key: 'ga4_id', label: 'Google Analytics 4 (ID de medição)', example: 'G-X', category: 'analytics' }],
      verifications: [] } }
    vi.mocked(getMarketing).mockResolvedValue(settings)
    vi.mocked(saveMarketing).mockResolvedValue(settings)
    const user = userEvent.setup()
    renderWithProviders(<MarketingPage />, { user: tenantUser(['settings.manage']) })

    await user.type(await screen.findByLabelText('Meta Pixel (Facebook/Instagram)'), '123456789012345')
    await user.type(screen.getByLabelText('Endereço da política de privacidade (https)'), 'https://loja.com.br/privacidade')
    expect(screen.queryByText(/Verificação do site/)).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Salvar' }))
    await waitFor(() => expect(vi.mocked(saveMarketing)).toHaveBeenCalledWith({ tags: { meta_pixel_id: '123456789012345' }, verifications: {}, consent: { policy_url: 'https://loja.com.br/privacidade' } }))
  })
})
