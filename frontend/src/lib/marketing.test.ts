import { beforeEach, describe, expect, it } from 'vitest'
import { loadTags, marketingActive, resetMarketingForTests, track } from './marketing'
import type { Tags } from './marketing'

const tags: Tags = { ga4_id: 'G-AB12CD34EF', google_ads_id: 'AW-123456789', google_ads_label: 'AbC-D_efG12', meta_pixel_id: '123456789012345', tiktok_pixel_id: 'C1A2B3C4D5E6F7G8H9I0', clarity_id: 'abc123defg' }
const scripts = () => [...document.querySelectorAll('script[id^="mkt-"]')].map((s) => s.id).sort()
type W = Window & { fbq?: { queue?: unknown[] }; dataLayer?: unknown[][]; ttq?: unknown[] }

describe('marketing nas páginas públicas', () => {
  beforeEach(() => resetMarketingForTests())

  it('só estatística: carrega GA4 e Clarity, nada de anúncios', () => {
    loadTags(tags, { analytics: true, marketing: false, at: '' })
    expect(scripts()).toEqual(['mkt-clarity', 'mkt-gtag'])
    expect((window as W).fbq).toBeUndefined()
    const consent = (window as W).dataLayer!.find((c) => c[0] === 'consent' && c[1] === 'update')!
    expect(consent[2]).toMatchObject({ analytics_storage: 'granted', ad_storage: 'denied', ad_personalization: 'denied' })
    expect(marketingActive()).toBe(true)
  })

  it('tudo aceito: agendamento vira conversão em cada ferramenta', () => {
    loadTags(tags, { analytics: true, marketing: true, at: '' })
    expect(scripts()).toEqual(['mkt-clarity', 'mkt-gtag', 'mkt-meta', 'mkt-tiktok'])
    track('schedule', { value_cents: 4000 })
    const W = window as W
    expect(W.fbq!.queue).toContainEqual(['init', '123456789012345'])
    expect(W.fbq!.queue).toContainEqual(['track', 'Schedule', { value: 40, currency: 'BRL' }])
    expect(W.dataLayer).toContainEqual(['event', 'conversion', { send_to: 'AW-123456789/AbC-D_efG12', value: 40, currency: 'BRL' }])
    expect(W.dataLayer).toContainEqual(['event', 'generate_lead', { value: 40, currency: 'BRL' }])
    expect(W.ttq).toContainEqual(['track', 'SubmitForm', { value: 40, currency: 'BRL' }])
  })

  it('sem nenhuma permissão, nada é carregado', () => {
    loadTags(tags, { analytics: false, marketing: false, at: '' })
    expect(scripts()).toEqual([])
    expect(marketingActive()).toBe(false)
  })
})
