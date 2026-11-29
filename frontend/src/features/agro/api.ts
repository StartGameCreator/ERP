import { request } from '../../lib/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Agro (Fase 15): fazendas, talhões, safras, plantios e caderno de campo
export type OperationKind = 'soil_prep' | 'planting' | 'fertilizing' | 'spraying' | 'irrigation' | 'harvest' | 'other'
export interface FieldPlot { id: string; name: string; area_ha: string; active: boolean }
export interface Farm { id: string; branch_id: string; name: string; area_ha: string | null; city: string | null; uf: string | null; car_code: string | null; state_registration: string | null; active: boolean; fields: FieldPlot[] }
export interface SeasonSummary {
  area_ha: string; inputs_cost_cents: number; services_cost_cents: number; total_cost_cents: number; cost_per_ha_cents: number; harvested_quantity: string
  yield_per_ha: string | null; target_yield: string | null; cost_per_unit_cents: number | null
}
export interface SeasonRow { id: string; farm_id: string; product_id: string; name: string; crop: string; status: 'active' | 'closed'; starts_on: string; ends_on: string | null; target_yield: string | null; summary: SeasonSummary }
export interface Operation {
  id: string; planting_id: string; kind: OperationKind; kind_label: string; performed_on: string; area_ha: string; service_cost_cents: number; safety_interval_days: number | null
  safe_from: string | null; harvested_quantity: string | null; operator: string | null; agronomist: string | null; notes: string | null; canceled_at: string | null; cancel_reason: string | null
  inputs: Array<{ product_id: string; product: string | null; unit: string | null; quantity: string; unit_cost_cents: number }>
}
export interface SeasonDetail extends Omit<SeasonRow, 'summary'> {
  product: { id: string; name: string | null; unit: string | null }
  plantings: Array<{ id: string; field_id: string; field: string; area_ha: string; variety: string | null; planted_on: string | null }>
  operations: Operation[]
  summary: SeasonSummary & { plantings: Array<{ planting_id: string; field: string; area_ha: string; total_cost_cents: number; harvested_quantity: string; yield_per_ha: string | null }>; by_kind: Partial<Record<OperationKind, number>> }
}
export interface AgroProduct { id: string; code: string; name: string; unit: string | null; cost_cents: number; stock: string | null }
export interface OperationInput {
  kind: OperationKind; performed_on: string; area_ha?: number; service_cost_cents?: number; safety_interval_days?: number; harvested_quantity?: number
  operator?: string; agronomist?: string; notes?: string; override_reason?: string; inputs?: Array<{ product_id: string; quantity: number }>
}

export const listFarms = () => data<Farm[]>({ method: 'GET', url: '/agro/farms' })
export const createFarm = (input: { branch_id: string; name: string; area_ha?: number; city?: string; uf?: string; car_code?: string; state_registration?: string }) =>
  data<Farm>({ method: 'POST', url: '/agro/farms', data: input })
export const createField = (farmId: string, input: { name: string; area_ha: number }) => data<Farm>({ method: 'POST', url: `/agro/farms/${farmId}/fields`, data: input })
export const updateField = (fieldId: string, input: { name?: string; area_ha?: number; active?: boolean }) => data<Farm>({ method: 'PATCH', url: `/agro/fields/${fieldId}`, data: input })
export const agroProducts = (q: string, farmId?: string) => data<AgroProduct[]>({ method: 'GET', url: '/agro/products', params: { q: q || undefined, farm_id: farmId } })
export const listSeasons = (farmId?: string) => data<SeasonRow[]>({ method: 'GET', url: '/agro/seasons', params: { farm_id: farmId } })
export const createSeason = (input: { farm_id: string; product_id: string; name: string; crop: string; starts_on: string; target_yield?: number }) =>
  data<SeasonDetail>({ method: 'POST', url: '/agro/seasons', data: input })
export const getSeason = (id: string) => data<SeasonDetail>({ method: 'GET', url: `/agro/seasons/${id}` })
export const updateSeason = (id: string, input: { status?: 'active' | 'closed'; ends_on?: string | null; target_yield?: number | null; name?: string }) =>
  data<SeasonDetail>({ method: 'PATCH', url: `/agro/seasons/${id}`, data: input })
export const addPlanting = (seasonId: string, input: { field_id: string; area_ha: number; variety?: string; planted_on?: string }) =>
  data<SeasonDetail>({ method: 'POST', url: `/agro/seasons/${seasonId}/plantings`, data: input })
export const recordOperation = (plantingId: string, input: OperationInput) => data<SeasonDetail>({ method: 'POST', url: `/agro/plantings/${plantingId}/operations`, data: input })
export const cancelOperation = (operationId: string, reason: string) => data<SeasonDetail>({ method: 'POST', url: `/agro/operations/${operationId}/cancel`, data: { reason } })

export const KINDS: Record<OperationKind, string> = {
  soil_prep: 'Preparo do solo', planting: 'Plantio', fertilizing: 'Adubação', spraying: 'Pulverização', irrigation: 'Irrigação', harvest: 'Colheita', other: 'Outra',
}
export const num = (value: string | number | null | undefined, digits = 2) => (value === null || value === undefined ? '—' : Number(value).toLocaleString('pt-BR', { maximumFractionDigits: digits }))
export const dateBR = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('pt-BR')
