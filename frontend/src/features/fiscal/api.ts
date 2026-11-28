import { request } from '../../lib/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

export type Regime = 'mei' | 'simples' | 'presumido' | 'real'
export interface FiscalProfile {
  id: string
  regime: Regime
  regime_label: string
  crt: number
  pis_cofins_regime: 'mei' | 'simples' | 'cumulative' | 'non_cumulative'
  irpj_period: 'none' | 'quarterly' | 'annual_estimate'
  estimate_method: 'revenue' | 'balance' | null
  simples_annexes: string[] | null
  simples_sublimit_exceeded: boolean
  main_cnae: string | null
  secondary_cnaes: string[] | null
  notes: string | null
  valid_from: string
  valid_until: string | null
}
export interface FiscalProfileState {
  current: FiscalProfile | null
  history: FiscalProfile[]
  regimes: Record<Regime, string>
}
export interface FiscalProfileInput {
  regime: Regime
  valid_from: string
  simples_annexes?: string[]
  simples_sublimit_exceeded?: boolean
  irpj_period?: 'quarterly' | 'annual_estimate'
  estimate_method?: 'revenue' | 'balance'
  main_cnae?: string
  notes?: string
}
export interface NcmOption { code: string; description: string }
export interface Municipality { code: string; name: string; uf: string }

export const getFiscalProfile = () => data<FiscalProfileState>({ method: 'GET', url: '/fiscal/profile' })
export const defineFiscalProfile = (input: FiscalProfileInput) => data<FiscalProfile>({ method: 'POST', url: '/fiscal/profile', data: input })
export const searchNcm = (search: string) => data<NcmOption[]>({ method: 'GET', url: '/fiscal/reference/ncms', params: { search } })
export const listMunicipalities = (uf: string) => data<Municipality[]>({ method: 'GET', url: '/fiscal/reference/municipalities', params: { uf } })
