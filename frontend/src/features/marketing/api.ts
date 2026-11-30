import { request } from '../../lib/api'
import type { Tags } from '../../lib/marketing'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Marketing e rastreamento (ADR 0031)
export interface CatalogItem { key: string; label: string; example: string; category?: 'analytics' | 'marketing' }
export interface MarketingSettings {
  level: 'platform' | 'reseller' | 'tenant'
  tags: Tags; verifications: Record<string, string>; consent: { policy_url?: string }
  catalog: { tags: CatalogItem[]; verifications: CatalogItem[] }
}
export interface PublicMarketing { tags: Tags; consent: { policy_url?: string } }

export const getMarketing = () => data<MarketingSettings>({ method: 'GET', url: '/marketing' })
export const saveMarketing = (input: { tags: Tags; verifications: Record<string, string>; consent: { policy_url?: string } }) =>
  data<MarketingSettings>({ method: 'PUT', url: '/marketing', data: input })
export const getPublicMarketing = (slug?: string) => data<PublicMarketing>({ method: 'GET', url: '/public/marketing', params: { slug } })
