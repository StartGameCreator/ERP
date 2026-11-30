import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchBrand, listDomains, updateBrand, updateDomain, uploadBrandAsset, verifyDomain } from '../features/tenancy/api'
import type { BrandSettings } from '../features/tenancy/types'
import { platformUser, RESELLER_ID, resellerUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import BrandSettingsPage from './BrandSettingsPage'

vi.mock('../features/tenancy/api', () => ({
  fetchBrand: vi.fn(), updateBrand: vi.fn(), uploadBrandAsset: vi.fn(),
  listDomains: vi.fn(), createDomain: vi.fn(), updateDomain: vi.fn(), deleteDomain: vi.fn(), verifyDomain: vi.fn(),
}))

const brand: BrandSettings = {
  reseller_id: RESELLER_ID, display_name: 'Loja Azul', logo_url: null, favicon_url: null,
  colors: { accent: '#0033AA', accent_fg: '#FFFFFF' }, default_theme: 'system', support_email: null,
}

const renderPage = (user = resellerUser(['brand.manage']), route = '/brand') =>
  renderWithProviders(
    <Routes>
      <Route path="/brand" element={<BrandSettingsPage />} />
      <Route path="/resellers/:id/brand" element={<BrandSettingsPage />} />
    </Routes>,
    { user, route },
  )

describe('personalização da marca', () => {
  beforeEach(() => {
    vi.mocked(fetchBrand).mockReset().mockResolvedValue(brand)
    vi.mocked(updateBrand).mockReset().mockResolvedValue(brand)
    vi.mocked(uploadBrandAsset).mockReset().mockResolvedValue(brand)
    vi.mocked(updateDomain).mockReset()
    vi.mocked(verifyDomain).mockReset()
    vi.mocked(listDomains).mockReset().mockResolvedValue([
      {
        id: 'd1', hostname: 'erp.lojaazul.com.br', is_primary: true, verified: false, verified_at: null, last_checked_at: null,
        verification: { type: 'TXT', name: '_erp-verify.erp.lojaazul.com.br', value: 'erp-verify=abc123' },
      },
    ])
  })

  it('revendedor abre a própria marca e salva cores em maiúsculas', async () => {
    const user = userEvent.setup()
    renderPage()

    const accent = await screen.findByLabelText('Cor de destaque')
    await user.clear(accent)
    await user.type(accent, '#1a2b3c')
    await user.click(screen.getByRole('button', { name: 'Salvar marca' }))

    expect(fetchBrand).toHaveBeenCalledWith(RESELLER_ID)
    await waitFor(() => expect(vi.mocked(updateBrand).mock.calls[0]).toEqual([RESELLER_ID, expect.objectContaining({ colors: { accent: '#1A2B3C', accent_fg: '#FFFFFF' } })]))
  })

  it('bloqueia salvar com contraste insuficiente e explica o motivo', async () => {
    const user = userEvent.setup()
    renderPage()

    const fg = await screen.findByLabelText('Texto sobre o destaque')
    await user.clear(fg)
    await user.type(fg, '#0033AB')

    expect(screen.getByRole('status')).toHaveTextContent('insuficiente: mínimo 4,5:1')
    expect(screen.getByRole('button', { name: 'Salvar marca' })).toBeDisabled()
  })

  it('envia o logotipo escolhido', async () => {
    const user = userEvent.setup()
    renderPage()
    const file = new File(['png'], 'logo.png', { type: 'image/png' })

    await user.upload(await screen.findByLabelText('Logotipo'), file)

    await waitFor(() => expect(uploadBrandAsset).toHaveBeenCalledWith(RESELLER_ID, 'logo', file))
  })

  it('revendedor vê o domínio pendente mas não pode verificá-lo', async () => {
    renderPage()

    const table = await screen.findByRole('table', { name: 'Domínios' })
    expect(within(table).getByText('Aguardando verificação')).toBeInTheDocument()
    expect(within(table).queryByRole('button', { name: 'Marcar como verificado' })).not.toBeInTheDocument()
  })

  it('mostra o registro DNS do domínio pendente e verifica pelo DNS', async () => {
    vi.mocked(verifyDomain).mockResolvedValue({ id: 'd1', hostname: 'erp.lojaazul.com.br', is_primary: true, verified: true, verified_at: null, last_checked_at: null, verification: null })
    const user = userEvent.setup()
    renderPage()

    const table = await screen.findByRole('table', { name: 'Domínios' })
    expect(within(table).getByText('_erp-verify.erp.lojaazul.com.br')).toBeInTheDocument()
    expect(within(table).getByText('erp-verify=abc123')).toBeInTheDocument()
    await user.click(within(table).getByRole('button', { name: 'Verificar agora' }))

    await waitFor(() => expect(verifyDomain).toHaveBeenCalledWith(RESELLER_ID, 'd1'))
  })

  it('plataforma abre a marca de um revendedor e verifica o domínio', async () => {
    const user = userEvent.setup()
    renderPage(platformUser, `/resellers/${RESELLER_ID}/brand`)

    await user.click(await screen.findByRole('button', { name: 'Marcar como verificado' }))

    await waitFor(() => expect(updateDomain).toHaveBeenCalledWith(RESELLER_ID, 'd1', { id: 'd1', verified: true }))
  })

  it('plataforma sem revendedor escolhido recebe orientação', async () => {
    renderPage(platformUser, '/brand')

    expect(await screen.findByText('Escolha um revendedor')).toBeInTheDocument()
    expect(fetchBrand).not.toHaveBeenCalled()
  })
})
