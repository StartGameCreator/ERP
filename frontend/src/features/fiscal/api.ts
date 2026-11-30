import { http, request } from '../../lib/api'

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
export type Tax = 'cfop' | 'icms' | 'icms_st' | 'ipi' | 'pis_cofins' | 'ibs_cbs' | 'iss'
export const TAX_LABELS: Record<Tax, string> = { cfop: 'CFOP', icms: 'ICMS', icms_st: 'ICMS-ST', ipi: 'IPI', pis_cofins: 'PIS/COFINS', ibs_cbs: 'CBS/IBS', iss: 'ISS' }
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
  item_nature?: 'resale' | 'production' | 'service' | null
  product_id?: string | null
  /** ISS: município de incidência (IBGE, 7 dígitos) e item da LC 116. */
  municipality?: string | null
  service_code?: string | null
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
export type Presumption = { goods_irpj: string; goods_csll: string; services_irpj: string; services_csll: string }
export interface FiscalSettings { exclude_icms_from_pis_cofins: boolean; presumption: Presumption; presumption_customized: boolean; simples_credit_rates: Array<{ period: string; rate: string }> }
export interface CalculationRow { tax: string; code: string | null; base_cents: number; rate: string; amount_cents: number }
export interface Calculation { gross_cents: number; rows: CalculationRow[]; added_cents: number; memory: string[]; errors: string[] }
export const getFiscalSettings = () => data<FiscalSettings>({ method: 'GET', url: '/fiscal/settings' })
export const saveFiscalSettings = (input: { exclude_icms_from_pis_cofins: boolean; presumption?: Presumption }) => data<FiscalSettings>({ method: 'PUT', url: '/fiscal/settings', data: input })
export const saveCreditRate = (input: { period: string; rate: string }) => data<FiscalSettings>({ method: 'PUT', url: '/fiscal/simples-credit-rates', data: input })

/** Nomes dos tributos calculados (linhas de document_taxes). */
export const TAX_NAMES: Record<string, string> = {
  icms: 'ICMS', icms_st: 'ICMS-ST', fcp: 'FCP', fcp_st: 'FCP-ST', icms_sn_credit: 'Crédito ICMS (Simples)', difal: 'DIFAL', difal_fcp: 'FCP do destino',
  ipi: 'IPI', pis: 'PIS', cofins: 'COFINS', cbs: 'CBS', ibs_uf: 'IBS estadual', ibs_mun: 'IBS municipal',
  iss: 'ISS', ret_pis: 'PIS retido', ret_cofins: 'COFINS retida', ret_csll: 'CSLL retida', ret_irrf: 'IRRF retido', ret_inss: 'INSS retido',
}

// ---------------------------------------------------------------- Documentos eletrônicos (Fase 9.4)
export interface Emitter {
  branch_id: string
  environment: 1 | 2
  nfe_series: number
  nfe_next_number: number
  nfce_series: number
  nfce_next_number: number
  csc_id: string | null
  has_csc: boolean
  certificate: null | { subject: string | null; cnpj: string | null; valid_from: string | null; valid_until: string | null; days_left: number | null; expiring: boolean }
  /** NF-e: 4 EPEC, 6 SVC-AN, 7 SVC-RS. */
  contingency: null | { type: number; mode: 'svc' | 'epec'; reason: string | null; started_at: string | null }
  nfce_offline: null | { reason: string | null; started_at: string | null }
  /** Série e próximo número da DPS (NFS-e nacional). */
  nfse_series?: number
  nfse_next_number?: number
}
export interface EmitterInput { nfe_series: number; nfe_next_number: number; nfce_series: number; nfce_next_number: number; csc_id: string | null; csc_token?: string; nfse_series?: number; nfse_next_number?: number }
export type DocumentStatus = 'signed' | 'processing' | 'authorized' | 'rejected' | 'denied' | 'canceled' | 'contingency'
export interface FiscalDocumentRow {
  id: string
  model: 55 | 65 | 99
  series: number
  number: number
  access_key: string
  environment: 1 | 2
  status: DocumentStatus
  status_label: string
  source_type: string | null
  source_id: string | null
  recipient_name: string | null
  total_cents: number
  protocol: string | null
  status_code: number | null
  status_message: string | null
  branch: { id: string; name: string | null }
  issued_at: string | null
  authorized_at: string | null
  canceled_at: string | null
  emission_type?: number
  attempts?: number
  last_error?: string | null
  previous_access_key?: string | null
  next_attempt_at?: string | null
  /** Até quando pode cancelar (NF-e 24 h, NFC-e 30 min da autorização). */
  cancel_until?: string | null
}

export const getEmitter = (branchId: string) => data<Emitter>({ method: 'GET', url: `/fiscal/emitters/${branchId}` })
export const saveEmitter = (branchId: string, input: EmitterInput) => data<Emitter>({ method: 'PUT', url: `/fiscal/emitters/${branchId}`, data: input })
export const uploadCertificate = (branchId: string, file: File, password: string) => {
  const form = new FormData()
  form.append('certificate', file)
  form.append('password', password)
  return data<Emitter>({ method: 'POST', url: `/fiscal/emitters/${branchId}/certificate`, data: form })
}
export const createTestCertificate = (branchId: string) => data<Emitter>({ method: 'POST', url: `/fiscal/emitters/${branchId}/test-certificate` })
export const listDocuments = async (params: { status?: string; model?: number; sales_order_id?: string; page?: number } = {}) => {
  const { data: rows, meta } = await request<FiscalDocumentRow[]>({ method: 'GET', url: '/fiscal/documents', params: Object.fromEntries(Object.entries(params).filter(([, v]) => v)) })
  return { rows, pagination: meta.pagination }
}
/** NFS-e: uma nota por código de tributação nacional dos serviços do pedido. */
export const issueServiceDocuments = (salesOrderId: string) => data<FiscalDocumentRow[]>({ method: 'POST', url: '/fiscal/documents', data: { sales_order_id: salesOrderId, model: 99 } })
export const cancelServiceDocument = (id: string, reason: '1' | '2' | '9', justification: string) => data<FiscalDocumentRow>({ method: 'POST', url: `/fiscal/documents/${id}/cancel`, data: { reason, justification } })
/** Nome do modelo da nota: 55 NF-e, 65 NFC-e, 99 NFS-e (código interno). */
export const modelLabel = (model: number) => (model === 65 ? 'NFC-e' : model === 99 ? 'NFS-e' : 'NF-e')
export const issueDocument = (salesOrderId: string, model: 55 | 65) => data<FiscalDocumentRow>({ method: 'POST', url: '/fiscal/documents', data: { sales_order_id: salesOrderId, model } })
/** Baixa o arquivo pela API (com a sessão) e abre/salva no navegador. */
export async function openDocumentFile(id: string, kind: 'xml' | 'danfe', filename: string): Promise<void> {
  const response = await http.get<Blob>(`/fiscal/documents/${id}/${kind}`, { responseType: 'blob' })
  const url = URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = url
  if (kind === 'xml') link.download = filename
  else link.target = '_blank'
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

/** Cor do selo de situação da nota. */
export const STATUS_TONE: Record<DocumentStatus, 'neutral' | 'success' | 'warning' | 'danger' | 'accent'> = {
  signed: 'accent', processing: 'warning', authorized: 'success', rejected: 'danger', denied: 'danger', canceled: 'neutral', contingency: 'warning',
}

// ---------------------------------------------------------------- Notas de entrada (Fase 9.5)
export type InboundStatus = 'pending' | 'received' | 'discarded'
export interface InboundSummary {
  id: string
  access_key: string
  series: number
  number: number
  supplier_name: string
  supplier_document: string
  total_cents: number
  status: InboundStatus
  status_label: string
  authorized: boolean
  purchase_order_id: string | null
  issued_at: string | null
  branch: { id: string; name: string | null }
  divergences_count: number
}
export interface InboundCredits { icms: number; ipi: number; pis: number; cofins: number; icms_ciap: number; cbs: number; ibs: number; pis_cofins_base: number; nature: string | null; item_type: string }
export interface InboundItem {
  id: string
  position: number
  supplier_code: string
  description: string
  gtin: string | null
  ncm: string | null
  cfop: string
  unit: string
  quantity: string
  conversion_factor: string
  gross_cents: number
  discount_cents: number
  credits: InboundCredits | null
  cost_cents: number | null
  product: { id: string; code: string; name: string; unit: string | null; sped_item_type: string | null } | null
}
export interface InboundDetail extends InboundSummary {
  operation_name: string | null
  protocol: string | null
  supplier_id: string
  supplier_uf: string | null
  products_cents: number
  totals: Record<string, number>
  installments: Array<{ number: string | null; due_date: string | null; amount_cents: number }>
  divergences: string[]
  received_at: string | null
  open_purchase_orders: Array<{ id: string; number: number; issue_date: string | null; total_cents: number }>
  items: InboundItem[]
}
export interface ImportResult { file: string; status: 'imported' | 'error'; id?: string; number?: number; supplier?: string; message?: string }

export const listInbound = async (params: { status?: string; page?: number } = {}) => {
  const { data: rows, meta } = await request<InboundSummary[]>({ method: 'GET', url: '/fiscal/inbound', params: Object.fromEntries(Object.entries(params).filter(([, v]) => v)) })
  return { rows, pagination: meta.pagination }
}
export const uploadInbound = (files: File[]) => {
  const form = new FormData()
  files.forEach((f) => form.append('files[]', f))
  return data<{ results: ImportResult[]; imported: number }>({ method: 'POST', url: '/fiscal/inbound', data: form })
}
export const getInbound = (id: string) => data<InboundDetail>({ method: 'GET', url: `/fiscal/inbound/${id}` })
export const updateInbound = (id: string, input: { purchase_order_id: string | null; items: Array<{ item_id: string; product_id: string | null; conversion_factor?: string }> }) =>
  data<InboundDetail>({ method: 'PUT', url: `/fiscal/inbound/${id}`, data: input })
export const receiveInbound = (id: string, acceptDivergences: boolean) => data<InboundDetail>({ method: 'POST', url: `/fiscal/inbound/${id}/receive`, data: { accept_divergences: acceptDivergences } })
export const discardInbound = (id: string) => data<InboundDetail>({ method: 'POST', url: `/fiscal/inbound/${id}/discard` })

// ---------------------------------------------------------------- Apurações (Fase 9.6: Simples, MEI, Presumido)
export type AssessmentKind = 'simples' | 'mei' | 'icms' | 'ipi' | 'pis_cofins' | 'irpj_csll' | 'irpj_csll_estimate'
export interface SimplesAnnexLine { annex: string; annex_name: string; bracket: number; nominal_rate: string; deduction_cents: number; effective_rate: string; revenue_cents: number; st_substituted_cents: number; das_cents: number }
export interface Guide { code: string; label: string; amount_cents: number; due_date: string }
export interface AssessmentItem {
  kind: AssessmentKind
  label: string
  branch?: { id: string; name: string; uf: string | null }
  amount_cents: number
  due_date: string
  guides: Guide[]
  errors: string[]
  warnings: string[]
  details: Record<string, unknown>
  legal_act: string
  closed: { id: string; closed_at: string; amount_cents: number; title_id: string | null } | null
}
export interface AssessmentPreview { regime: string; period: string; assessments: AssessmentItem[] }
export interface AssessmentHistoryRow { id: string; kind: string; branch_id: string | null; period: string; period_label: string; status: 'closed' | 'reopened'; amount_cents: number; due_date: string; reopen_reason: string | null }
export interface MonthlyInput { period: string; external_revenue_cents: number; payroll_cents: number; other_revenue_cents: number }

export const getAssessment = (period: string) => data<AssessmentPreview>({ method: 'GET', url: '/fiscal/assessments', params: { period } })
export const closeAssessment = (input: { period: string; kind: AssessmentKind; branch_id?: string | null }) => data<AssessmentPreview>({ method: 'POST', url: '/fiscal/assessments/close', data: input })
export const reopenAssessment = (id: string, reason: string) => data<null>({ method: 'POST', url: `/fiscal/assessments/${id}/reopen`, data: { reason } })
export const assessmentHistory = () => data<AssessmentHistoryRow[]>({ method: 'GET', url: '/fiscal/assessments/history' })
export const getMonthlyInputs = () => data<MonthlyInput[]>({ method: 'GET', url: '/fiscal/assessments/inputs' })
export const saveMonthlyInputs = (months: MonthlyInput[]) => data<MonthlyInput[]>({ method: 'PUT', url: '/fiscal/assessments/inputs', data: { months } })
export interface FiscalParameter { id: number; key: string; valid_from: string; value: number; legal_act: string | null }
export const listParameters = () => data<{ keys: Record<string, string>; values: FiscalParameter[] }>({ method: 'GET', url: '/fiscal/parameters' })
export const saveParameter = (input: { key: string; valid_from: string; value: number; legal_act: string }) => data<{ keys: Record<string, string>; values: FiscalParameter[] }>({ method: 'POST', url: '/fiscal/parameters', data: input })

// LALUR/LACS (Lucro Real)
export type LalurKind = 'accounting_profit' | 'addition' | 'exclusion' | 'part_b_opening'
export interface LalurEntry { id: string; period: string; kind: LalurKind; applies_to: 'irpj' | 'csll' | 'both'; description: string; amount_cents: number; legal_basis: string | null }
export const listLalur = (from: string, to: string) => data<{ entries: LalurEntry[]; kinds: Record<LalurKind, string> }>({ method: 'GET', url: '/fiscal/assessments/lalur', params: { from, to } })
export const addLalur = (input: Omit<LalurEntry, 'id'>) => data<{ id: string }>({ method: 'POST', url: '/fiscal/assessments/lalur', data: input })
export const deleteLalur = (id: string) => data<null>({ method: 'DELETE', url: `/fiscal/assessments/lalur/${id}` })

// SPED (Fase 9.7)
export type SpedKind = 'icms_ipi' | 'contribuicoes'
export interface SpedReport { errors: string[]; warnings: string[]; totals: Record<string, number> }
export interface SpedFile {
  id: string
  kind: SpedKind
  branch: { id: string; name: string } | null
  period: string
  hash: string
  lines: number
  report: SpedReport
  status: 'ok' | 'errors'
  created_at: string
}
export type SpedCodeKey = 'icms_rec' | 'fcp_rec' | 'st_rec' | 'difal_rec' | 'ciap_adjustment'
export interface SpedAccountant { name: string; cpf: string; crc: string; email: string; cnpj?: string | null; phone?: string | null; city_ibge?: string | null; zip?: string | null; street?: string | null; number?: string | null; complement?: string | null; district?: string | null }
export interface SpedEstablishment { branch_id: string; name: string; uf: string; efd_profile: 'A' | 'B' | 'C'; efd_activity: 0 | 1 }
export interface SpedSettings {
  accountant: SpedAccountant | null
  inventory_account: string | null
  codes: Record<string, Record<SpedCodeKey, string | null>>
  establishments: SpedEstablishment[]
}
export const listSpedFiles = () => data<{ files: SpedFile[] }>({ method: 'GET', url: '/fiscal/sped' })
export const generateSped = (input: { kind: SpedKind; period: string; branch_id?: string; inventory_date?: string }) => data<SpedFile>({ method: 'POST', url: '/fiscal/sped', data: input })
export const getSpedSettings = () => data<SpedSettings>({ method: 'GET', url: '/fiscal/sped/settings' })
export const saveSpedSettings = (input: { accountant: SpedAccountant; inventory_account: string | null; codes: SpedSettings['codes']; establishments: Array<Omit<SpedEstablishment, 'name' | 'uf'>> }) =>
  data<SpedSettings>({ method: 'PUT', url: '/fiscal/sped/settings', data: input })
/** Baixa o arquivo (ISO-8859-1, pronto para importar no PVA). */
export async function downloadSpedFile(file: SpedFile): Promise<void> {
  const response = await http.get<Blob>(`/fiscal/sped/${file.id}/download`, { responseType: 'blob' })
  const disposition = String(response.headers?.['content-disposition'] ?? '')
  const url = URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = url
  link.download = /filename="([^"]+)"/.exec(disposition)?.[1] ?? `SPED_${file.kind}_${file.period}.txt`
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

// Transmissão à SEFAZ e eventos (Fase 9.4B)
export const transmitDocument = (id: string) => data<FiscalDocumentRow>({ method: 'POST', url: `/fiscal/documents/${id}/transmit` })
export const consultDocument = (id: string) => data<FiscalDocumentRow>({ method: 'POST', url: `/fiscal/documents/${id}/consult` })
export const cancelDocument = (id: string, justification: string) => data<FiscalDocumentRow>({ method: 'POST', url: `/fiscal/documents/${id}/cancel`, data: { justification } })
export const correctDocument = (id: string, text: string) => data<{ id: string; sequence: number; protocol: string | null }>({ method: 'POST', url: `/fiscal/documents/${id}/correction`, data: { text } })
export interface SefazStatus { online: boolean; code: string; message: string; suggestion: string | null }
export const sefazStatus = (branchId: string, model: 55 | 65) => data<SefazStatus>({ method: 'GET', url: `/fiscal/emitters/${branchId}/status`, params: { model } })
export const activateContingency = (branchId: string, input: { model: 55 | 65; mode: 'svc' | 'epec' | 'offline'; reason: string }) =>
  data<Emitter>({ method: 'POST', url: `/fiscal/emitters/${branchId}/contingency`, data: input })
export const deactivateContingency = (branchId: string, model: 55 | 65) => data<Emitter>({ method: 'DELETE', url: `/fiscal/emitters/${branchId}/contingency`, params: { model } })
export interface NumberGap { id: string; branch_id: string; branch_name: string; model: 55 | 65; series: number; number_from: number; number_to: number; reason: string; status: 'pending' | 'voided' | 'refused'; status_message: string | null; protocol: string | null; created_at: string }
export const listNumberGaps = () => data<NumberGap[]>({ method: 'GET', url: '/fiscal/number-gaps' })
export const voidNumbers = (input: { branch_id: string; model: 55 | 65; series: number; number_from: number; number_to: number; justification: string }) =>
  data<NumberGap>({ method: 'POST', url: '/fiscal/number-gaps', data: input })
