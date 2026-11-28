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

// ---------------------------------------------------------------- Motor de regras (Fase 9.2)
export type Tax = 'cfop' | 'icms' | 'icms_st' | 'ipi' | 'pis_cofins' | 'ibs_cbs'
export const TAX_LABELS: Record<Tax, string> = { cfop: 'CFOP', icms: 'ICMS', icms_st: 'ICMS-ST', ipi: 'IPI', pis_cofins: 'PIS/COFINS', ibs_cbs: 'CBS/IBS' }
export type Source = 'platform' | 'company'

export interface FiscalOperation {
  id: string
  kind: string
  kind_label: string
  name: string
  direction: 'in' | 'out'
  purpose: number
  is_revenue: boolean
  cfops: Record<string, { state?: string; interstate?: string }>
  active: boolean
  source: Source
}

export interface RuleConditions {
  operation_kind?: string | null
  operation_id?: string | null
  issuer_regime?: Regime | null
  uf_origin?: string | null
  uf_destination?: string | null
  scope?: 'state' | 'interstate' | null
  recipient_type?: 'contributor' | 'exempt' | 'non_contributor' | null
  final_consumer?: boolean | null
  ncm_prefix?: string | null
  cest?: string | null
  product_origin?: number | null
  item_nature?: 'resale' | 'production' | null
  product_id?: string | null
}
export interface FiscalRule extends RuleConditions {
  id: string
  tax: Tax
  name: string
  result: Record<string, string | boolean | number>
  legal_act: string | null
  validated: boolean
  active: boolean
  notes: string | null
  valid_from: string
  valid_until: string | null
  source: Source
  operation_name: string | null
  specificity: number
}
export type FiscalRuleInput = RuleConditions & Pick<FiscalRule, 'tax' | 'name' | 'result' | 'valid_from' | 'legal_act' | 'validated' | 'active' | 'notes'> & { valid_until?: string | null }

export interface RuleInfo { id: string; name: string; source: Source; legal_act: string | null; validated: boolean; valid_from: string; score: number; candidates: number; matched: string[] }
export interface Determination {
  context: { date: string; operation: { name: string }; regime: Regime; crt: number; uf_origin: string; uf_destination: string; scope: 'state' | 'interstate'; recipient_type: string; final_consumer: boolean; ncm: string | null; item_nature: string }
  icms: null | { code_type: 'cst' | 'csosn'; code: string; description: string | null; taxed: boolean; rate: string | null; rate_source: string | null; base_reduction_pct?: string | null; fcp_rate?: string | null; reason_code_changed?: string; rule: RuleInfo }
  icms_st: null | { mva_pct: string | null; mva_adjusted_pct: string | null; mva_adjusted: boolean; internal_rate: string | null; interstate_rate: string | null; fcp_st_rate?: string | null; rule: RuleInfo }
  difal: null | { payer: 'sender' | 'recipient'; interstate_rate: string | null; destination_rate: string | null; legal_act: string }
  cfop: null | { code: string; description: string | null; reason: string; rule: RuleInfo | null }
  ipi: null | { cst: string; rate: string; enquadramento?: string; rule: RuleInfo }
  pis_cofins: null | { cst: string; pis_rate: string; cofins_rate: string; revenue_nature?: string; rule: RuleInfo }
  ibs_cbs: null | { cst: string; class_trib: string; cbs_rate: string; ibs_uf_rate: string; ibs_mun_rate: string; rule: RuleInfo }
  errors: string[]
  warnings: string[]
  calculation?: Calculation
}
export interface SimulationInput { operation_id: string; branch_id: string; product_id: string; person_id?: string; destination_branch_id?: string; date?: string; quantity?: string; unit_price_cents?: number }

export const listOperations = () => data<{ operations: FiscalOperation[]; kinds: Record<string, string> }>({ method: 'GET', url: '/fiscal/operations' })
export const listRules = (params: { tax?: Tax; source?: Source } = {}) =>
  data<FiscalRule[]>({ method: 'GET', url: '/fiscal/rules', params: Object.fromEntries(Object.entries(params).filter(([, v]) => v)) })
export const saveRule = (input: FiscalRuleInput, id?: string) => data<FiscalRule>({ method: id ? 'PUT' : 'POST', url: id ? `/fiscal/rules/${id}` : '/fiscal/rules', data: input })
export const deleteRule = (id: string) => data<null>({ method: 'DELETE', url: `/fiscal/rules/${id}` })
export const simulate = (input: SimulationInput) => data<Determination>({ method: 'POST', url: '/fiscal/simulate', data: input })
export interface CstOption { code: string; description: string }
export const listCsts = (tax: 'icms' | 'csosn' | 'ipi' | 'pis_cofins') => data<CstOption[]>({ method: 'GET', url: '/fiscal/reference/csts', params: { tax } })

/** Cópia de uma regra da plataforma para virar exceção da empresa (o usuário ajusta e salva). */
export const copyOfRule = (rule: FiscalRule): FiscalRule => ({ ...rule, id: '', name: `${rule.name} (empresa)`, source: 'company', validated: false })

// ---------------------------------------------------------------- Cálculo (Fase 9.3)
export interface FiscalSettings { exclude_icms_from_pis_cofins: boolean; simples_credit_rates: Array<{ period: string; rate: string }> }
export interface CalculationRow { tax: string; code: string | null; base_cents: number; rate: string; amount_cents: number }
export interface Calculation { gross_cents: number; rows: CalculationRow[]; added_cents: number; memory: string[]; errors: string[] }
export const getFiscalSettings = () => data<FiscalSettings>({ method: 'GET', url: '/fiscal/settings' })
export const saveFiscalSettings = (input: { exclude_icms_from_pis_cofins: boolean }) => data<FiscalSettings>({ method: 'PUT', url: '/fiscal/settings', data: input })
export const saveCreditRate = (input: { period: string; rate: string }) => data<FiscalSettings>({ method: 'PUT', url: '/fiscal/simples-credit-rates', data: input })

/** Nomes dos tributos calculados (linhas de document_taxes). */
export const TAX_NAMES: Record<string, string> = {
  icms: 'ICMS', icms_st: 'ICMS-ST', fcp: 'FCP', fcp_st: 'FCP-ST', icms_sn_credit: 'Crédito ICMS (Simples)', difal: 'DIFAL', difal_fcp: 'FCP do destino',
  ipi: 'IPI', pis: 'PIS', cofins: 'COFINS', cbs: 'CBS', ibs_uf: 'IBS estadual', ibs_mun: 'IBS municipal',
}
