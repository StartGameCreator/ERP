/**
 * Marketing e rastreamento nas páginas PÚBLICAS (login, recuperação de senha, convite e agendamento online) — ADR 0031.
 * Nunca no sistema logado. Nada carrega antes do consentimento (LGPD): "estatística" libera GA4 e Clarity;
 * "marketing" libera Tag Manager, Google Ads, Meta, TikTok, Microsoft (UET), LinkedIn e Pinterest.
 */
export type TagKey = 'ga4_id' | 'gtm_id' | 'google_ads_id' | 'google_ads_label' | 'meta_pixel_id' | 'tiktok_pixel_id' | 'clarity_id' | 'bing_uet_id' | 'linkedin_partner_id' | 'pinterest_tag_id'
export type Tags = Partial<Record<TagKey, string>>
export interface Consent { analytics: boolean; marketing: boolean; at: string }

const ANALYTICS: TagKey[] = ['ga4_id', 'clarity_id']
const CONSENT_KEY = 'erp.consent'

type Fn = ((...args: unknown[]) => void) & { q?: unknown[]; queue?: unknown[]; callMethod?: (...a: unknown[]) => void; loaded?: boolean; push?: Fn; version?: string }
type Win = Window & {
  dataLayer?: unknown[]; gtag?: (...args: unknown[]) => void; fbq?: Fn; _fbq?: Fn; ttq?: { page: () => void; track: (e: string, p?: object) => void }
  clarity?: Fn; uetq?: unknown[] & { push: (...a: unknown[]) => void }; _linkedin_partner_id?: string; _linkedin_data_partner_ids?: string[]; lintrk?: Fn; pintrk?: Fn
}
const w = () => window as Win

export function hasAnyTag(tags: Tags): boolean {
  return Object.values(tags).some(Boolean)
}
export const needsMarketingConsent = (tags: Tags) => (Object.keys(tags) as TagKey[]).some((k) => tags[k] && !ANALYTICS.includes(k))
export const needsAnalyticsConsent = (tags: Tags) => ANALYTICS.some((k) => tags[k])

export function readConsent(): Consent | null {
  try {
    const raw = localStorage.getItem(CONSENT_KEY)
    return raw ? (JSON.parse(raw) as Consent) : null
  } catch {
    return null
  }
}
export function saveConsent(analytics: boolean, marketing: boolean): Consent {
  const c = { analytics, marketing, at: new Date().toISOString() }
  try { localStorage.setItem(CONSENT_KEY, JSON.stringify(c)) } catch { /* modo privado */ }
  return c
}

function script(src: string, id: string): void {
  if (document.getElementById(id)) return
  const el = document.createElement('script')
  el.async = true
  el.src = src
  el.id = id
  document.head.appendChild(el)
}

const loaded = new Set<string>()

/** Carrega as ferramentas permitidas pelo consentimento (uma vez cada). */
export function loadTags(tags: Tags, consent: Consent): void {
  const allow = (k: TagKey) => Boolean(tags[k]) && (ANALYTICS.includes(k) ? consent.analytics : consent.marketing) && !loaded.has(k)
  const W = w()

  // Google (GA4 e/ou Ads) via gtag, com Consent Mode v2.
  if (allow('ga4_id') || allow('google_ads_id')) {
    W.dataLayer = W.dataLayer ?? []
    W.gtag = W.gtag ?? function gtag(...args: unknown[]) { W.dataLayer!.push(args) }
    W.gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' })
    W.gtag('consent', 'update', {
      analytics_storage: consent.analytics ? 'granted' : 'denied',
      ad_storage: consent.marketing ? 'granted' : 'denied', ad_user_data: consent.marketing ? 'granted' : 'denied', ad_personalization: consent.marketing ? 'granted' : 'denied',
    })
    W.gtag('js', new Date())
    const first = (allow('ga4_id') ? tags.ga4_id : tags.google_ads_id)!
    script(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(first)}`, 'mkt-gtag')
    if (allow('ga4_id')) { W.gtag('config', tags.ga4_id, { send_page_view: false }); loaded.add('ga4_id') }
    if (allow('google_ads_id')) { W.gtag('config', tags.google_ads_id); loaded.add('google_ads_id') }
  }
  if (allow('gtm_id')) {
    W.dataLayer = W.dataLayer ?? []
    W.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' })
    script(`https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(tags.gtm_id!)}`, 'mkt-gtm')
    loaded.add('gtm_id')
  }
  if (allow('meta_pixel_id')) {
    if (!W.fbq) {
      const fbq: Fn = function (...args: unknown[]) { if (fbq.callMethod) fbq.callMethod(...args); else fbq.queue!.push(args) }
      fbq.queue = []; fbq.loaded = true; fbq.version = '2.0'; fbq.push = fbq
      W.fbq = fbq; W._fbq = fbq
      script('https://connect.facebook.net/en_US/fbevents.js', 'mkt-meta')
    }
    W.fbq('init', tags.meta_pixel_id)
    loaded.add('meta_pixel_id')
  }
  if (allow('tiktok_pixel_id')) {
    // Snippet oficial do TikTok (fila de chamadas até o events.js carregar).
    const methods = ['page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent']
    type Ttq = unknown[] & Record<string, unknown> & { _i?: Record<string, unknown[]>; _t?: Record<string, number>; _o?: Record<string, object> }
    const ttq = ((W as unknown as Record<string, unknown>).ttq as Ttq | undefined) ?? ([] as unknown as Ttq)
    if (!(W as unknown as Record<string, unknown>).ttq) {
      ;(W as unknown as Record<string, unknown>).TiktokAnalyticsObject = 'ttq'
      for (const m of methods) ttq[m] = (...args: unknown[]) => { ttq.push([m, ...args]) }
      ttq.load = (id: string) => {
        ttq._i = ttq._i ?? {}; ttq._i[id] = []; ttq._t = ttq._t ?? {}; ttq._t[id] = Date.now(); ttq._o = ttq._o ?? {}; ttq._o[id] = {}
        script(`https://analytics.tiktok.com/i18n/pixel/events.js?sdkid=${encodeURIComponent(id)}&lib=ttq`, 'mkt-tiktok')
      }
      ;(W as unknown as Record<string, unknown>).ttq = ttq
    }
    ;(ttq.load as (id: string) => void)(tags.tiktok_pixel_id!)
    loaded.add('tiktok_pixel_id')
  }
  if (allow('clarity_id')) {
    if (!W.clarity) { const c: Fn = function (...args: unknown[]) { (c.q = c.q ?? []).push(args) }; W.clarity = c }
    script(`https://www.clarity.ms/tag/${encodeURIComponent(tags.clarity_id!)}`, 'mkt-clarity')
    loaded.add('clarity_id')
  }
  if (allow('bing_uet_id')) {
    // Snippet oficial da Microsoft (UET): ao carregar o bat.js, a fila vira o objeto UET.
    W.uetq = W.uetq ?? ([] as unknown as NonNullable<Win['uetq']>)
    if (!document.getElementById('mkt-uet')) {
      const el = document.createElement('script')
      el.async = true; el.id = 'mkt-uet'; el.src = 'https://bat.bing.com/bat.js'
      el.onload = () => {
        const UET = (window as unknown as { UET?: new (o: object) => NonNullable<Win['uetq']> }).UET
        if (UET) { W.uetq = new UET({ ti: tags.bing_uet_id, enableAutoSpaTracking: true, q: W.uetq }); W.uetq.push('pageLoad') }
      }
      document.head.appendChild(el)
    }
    loaded.add('bing_uet_id')
  }
  if (allow('linkedin_partner_id')) {
    W._linkedin_partner_id = tags.linkedin_partner_id
    W._linkedin_data_partner_ids = [...(W._linkedin_data_partner_ids ?? []), tags.linkedin_partner_id!]
    if (!W.lintrk) { const l: Fn = function (...args: unknown[]) { (l.q = l.q ?? []).push(args) }; l.q = []; W.lintrk = l }
    script('https://snap.licdn.com/li.lms-analytics/insight.min.js', 'mkt-linkedin')
    loaded.add('linkedin_partner_id')
  }
  if (allow('pinterest_tag_id')) {
    if (!W.pintrk) { const p: Fn = function (...args: unknown[]) { (p.queue = p.queue ?? []).push(args) }; p.version = '3.0'; W.pintrk = p }
    script('https://s.pinimg.com/ct/core.js', 'mkt-pinterest')
    W.pintrk('load', tags.pinterest_tag_id)
    loaded.add('pinterest_tag_id')
  }
  activeTags = { ...activeTags, ...Object.fromEntries([...loaded].map((k) => [k, tags[k as TagKey]])) }
  // O rótulo da conversão acompanha a conta do Google Ads (não é uma ferramenta à parte).
  if (loaded.has('google_ads_id') && tags.google_ads_label) activeTags.google_ads_label = tags.google_ads_label
}

let activeTags: Tags = {}

/** Eventos padronizados → evento equivalente em cada ferramenta carregada. */
export function track(event: 'page_view' | 'schedule' | 'login', data: { value_cents?: number; path?: string } = {}): void {
  const W = w()
  const value = data.value_cents !== undefined ? data.value_cents / 100 : undefined
  const money = value !== undefined ? { value, currency: 'BRL' } : {}
  if (event === 'page_view') {
    W.gtag?.('event', 'page_view', { page_path: data.path ?? location.pathname, page_location: location.href })
    if (activeTags.meta_pixel_id) W.fbq?.('track', 'PageView')
    if (activeTags.tiktok_pixel_id) W.ttq?.page()
    if (activeTags.pinterest_tag_id) W.pintrk?.('page')
    if (activeTags.bing_uet_id) W.uetq?.push('event', 'page_view', { page_path: data.path ?? location.pathname })
    return
  }
  if (event === 'schedule') {
    W.gtag?.('event', 'generate_lead', money)
    if (activeTags.google_ads_id && activeTags.google_ads_label) W.gtag?.('event', 'conversion', { send_to: `${activeTags.google_ads_id}/${activeTags.google_ads_label}`, ...money })
    if (activeTags.meta_pixel_id) W.fbq?.('track', 'Schedule', money)
    if (activeTags.tiktok_pixel_id) W.ttq?.track('SubmitForm', money)
    if (activeTags.pinterest_tag_id) W.pintrk?.('track', 'lead', money)
    if (activeTags.bing_uet_id) W.uetq?.push('event', 'submit_lead_form', value !== undefined ? { revenue_value: value, currency: 'BRL' } : {})
    if (activeTags.linkedin_partner_id) W.lintrk?.('track')
    return
  }
  W.gtag?.('event', 'login')
}

/** Alguma ferramenta foi carregada nesta página? (ao entrar no sistema, recarrega a página para não levá-las junto) */
export const marketingActive = (): boolean => loaded.size > 0

/** Testes: volta ao estado inicial. */
export function resetMarketingForTests(): void {
  loaded.clear()
  activeTags = {}
  for (const k of ['dataLayer', 'gtag', 'fbq', '_fbq', 'ttq', 'TiktokAnalyticsObject', 'clarity', 'uetq', 'pintrk', 'lintrk', '_linkedin_partner_id', '_linkedin_data_partner_ids'] as const) delete (window as unknown as Record<string, unknown>)[k]
  document.querySelectorAll('script[id^="mkt-"]').forEach((s) => s.remove())
}
