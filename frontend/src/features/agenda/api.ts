import { request } from '../../lib/api'
import type { PosBootstrap, PosSaleInput } from '../pos/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Agenda (Fase 12): profissionais, expediente, serviços, agendamentos e atendimento
export type AppointmentStatus = 'booked' | 'confirmed' | 'arrived' | 'in_service' | 'done' | 'canceled' | 'no_show'
export interface Appointment {
  id: string; branch_id: string; professional_id: string; product_id: string; customer_id: string | null; customer_name: string; customer_phone: string | null
  price_cents: number; status: AppointmentStatus; source: 'internal' | 'online'; notes: string | null; cancel_reason: string | null; sales_order_id: string | null
  service: string | null; starts_at: string; ends_at: string
}
export interface Period { starts_at: string; ends_at: string }
export interface DayProfessional { id: string; name: string; color: string; service_ids: string[]; hours: Period[]; appointments: Appointment[]; blocks: Array<Period & { id: string; reason: string | null }> }
export interface AgendaDay {
  date: string; timezone: string; slot_minutes: number; professionals: DayProfessional[]
  checkout: Pick<PosBootstrap, 'payment_methods' | 'cash_sessions' | 'requires_cash_session' | 'fiscal' | 'online_payments'>
}
export interface AgendaService { id: string; code: string; name: string; duration_minutes: number; price_cents: number }
export interface AgendaCustomer { id: string; name: string; phone: string | null; document: string | null; email: string | null }
export interface AppointmentInput { professional_id: string; product_id: string; starts_at: string; customer_id?: string | null; customer_name?: string; customer_phone?: string; notes?: string; price_cents?: number; outside_hours?: boolean }
export interface WorkingHour { weekday: number; starts: string; ends: string }
export interface Professional { id: string; branch_id: string; user_id: string | null; name: string; color: string; active: boolean; position: number; hours: WorkingHour[]; services: Array<{ product_id: string; duration_minutes: number | null; price_cents: number | null }> }
export type CheckoutInput = Pick<PosSaleInput, 'cash_session_id' | 'payments' | 'customer_document' | 'customer_name'> & { appointment_ids: string[]; document: 'nfse' | 'none' }

export const getDay = (branchId: string, date: string) => data<AgendaDay>({ method: 'GET', url: '/agenda/day', params: { branch_id: branchId, date } })
export const listServices = () => data<AgendaService[]>({ method: 'GET', url: '/agenda/services' })
export const searchCustomers = (q: string) => data<AgendaCustomer[]>({ method: 'GET', url: '/agenda/customers', params: { q } })
export const getAvailability = (professionalId: string, productId: string, date: string) =>
  data<{ slots: string[]; duration_minutes: number; price_cents: number }>({ method: 'GET', url: '/agenda/availability', params: { professional_id: professionalId, product_id: productId, date } })
export const createAppointment = (input: AppointmentInput) => data<Appointment>({ method: 'POST', url: '/agenda/appointments', data: input })
export const updateAppointment = (id: string, input: AppointmentInput) => data<Appointment>({ method: 'PUT', url: `/agenda/appointments/${id}`, data: input })
export const setAppointmentStatus = (id: string, status: Exclude<AppointmentStatus, 'booked' | 'done'>, reason?: string) =>
  data<Appointment>({ method: 'POST', url: `/agenda/appointments/${id}/status`, data: { status, reason } })
export const checkoutAppointments = (input: CheckoutInput) =>
  data<{ order_id: string; order_number: number; change_cents: number; documents: Array<{ id: string; number: number; status: string }>; document_error: string | null }>({ method: 'POST', url: '/agenda/checkout', data: input })

export const listProfessionals = (branchId: string) => data<Professional[]>({ method: 'GET', url: '/agenda/professionals', params: { branch_id: branchId } })
export const createProfessional = (input: { branch_id: string; name: string; color?: string }) => data<Professional>({ method: 'POST', url: '/agenda/professionals', data: input })
export const updateProfessional = (id: string, input: Partial<Pick<Professional, 'name' | 'color' | 'active' | 'position'>>) => data<Professional>({ method: 'PATCH', url: `/agenda/professionals/${id}`, data: input })
export const saveHours = (id: string, hours: WorkingHour[]) => data<Professional>({ method: 'PUT', url: `/agenda/professionals/${id}/hours`, data: { hours } })
export const saveProfessionalServices = (id: string, services: Professional['services']) => data<Professional>({ method: 'PUT', url: `/agenda/professionals/${id}/services`, data: { services } })
export const listBlocks = (id: string) => data<Array<Period & { id: string; reason: string | null }>>({ method: 'GET', url: `/agenda/professionals/${id}/blocks` })
export const createBlock = (id: string, input: Period & { reason?: string }) => data<Period & { id: string }>({ method: 'POST', url: `/agenda/professionals/${id}/blocks`, data: input })
export const deleteBlock = (blockId: string) => data<{ deleted: boolean }>({ method: 'DELETE', url: `/agenda/blocks/${blockId}` })
export const saveServiceDuration = (productId: string, minutes: number) => data<{ id: string; duration_minutes: number }>({ method: 'PUT', url: `/agenda/services/${productId}/duration`, data: { duration_minutes: minutes } })
export const saveSlot = (minutes: number) => data<{ slot_minutes: number }>({ method: 'PUT', url: '/agenda/slot', data: { slot_minutes: minutes } })

export const STATUS_LABEL: Record<AppointmentStatus, string> = {
  booked: 'Agendado', confirmed: 'Confirmado', arrived: 'Chegou', in_service: 'Em atendimento', done: 'Concluído', canceled: 'Cancelado', no_show: 'Não compareceu',
}
export const STATUS_TONE: Record<AppointmentStatus, 'neutral' | 'success' | 'warning' | 'danger' | 'accent'> = {
  booked: 'neutral', confirmed: 'accent', arrived: 'warning', in_service: 'warning', done: 'success', canceled: 'neutral', no_show: 'danger',
}
export const WEEKDAYS = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado']

/** Hora local "HH:MM" de um instante, no fuso indicado (o da empresa). */
export const clock = (iso: string, timeZone: string) => new Intl.DateTimeFormat('pt-BR', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone }).format(new Date(iso))
/** Minutos desde a meia-noite local (no fuso da empresa). */
export const minutesOfDay = (iso: string, timeZone: string) => { const [h, m] = clock(iso, timeZone).split(':').map(Number); return h * 60 + m }
/** Instante (ISO) de "data local + HH:MM" no fuso da empresa. */
export function zonedIso(date: string, time: string, timeZone: string): string {
  const guess = new Date(`${date}T${time}:00Z`)
  const shown = new Date(guess.toLocaleString('en-US', { timeZone }))
  const asUtc = new Date(guess.toLocaleString('en-US', { timeZone: 'UTC' }))
  return new Date(guess.getTime() + (asUtc.getTime() - shown.getTime())).toISOString()
}
