import { request } from '../../lib/api'
import type { PosBootstrap, PosSaleInput } from '../pos/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Agenda (Fase 12): profissionais, expediente, serviços, agendamentos e atendimento
export type AppointmentStatus = 'booked' | 'confirmed' | 'arrived' | 'in_service' | 'ready' | 'done' | 'canceled' | 'no_show'
export interface Appointment {
  id: string; branch_id: string; professional_id: string; product_id: string; customer_id: string | null; customer_name: string; customer_phone: string | null; customer_email?: string | null
  card_id?: string | null; authorization?: string | null; insurer_price_cents?: number | null; pet_id?: string | null; pet?: string | null; ready_at?: string | null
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
export interface AppointmentInput { professional_id: string; product_id: string; starts_at: string; customer_id?: string | null; customer_name?: string; customer_phone?: string; customer_email?: string; card_id?: string | null; authorization?: string; pet_id?: string | null; notes?: string; price_cents?: number; outside_hours?: boolean }
export interface WorkingHour { weekday: number; starts: string; ends: string }
export interface Professional { id: string; branch_id: string; user_id: string | null; name: string; color: string; active: boolean; online: boolean; position: number;
  council?: string | null; council_number?: string | null; council_uf?: string | null; specialty?: string | null; hours: WorkingHour[]; services: Array<{ product_id: string; duration_minutes: number | null; price_cents: number | null }> }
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
export const updateProfessional = (id: string, input: Partial<Pick<Professional, 'name' | 'color' | 'active' | 'online' | 'position' | 'user_id' | 'council' | 'council_number' | 'council_uf' | 'specialty'>>) => data<Professional>({ method: 'PATCH', url: `/agenda/professionals/${id}`, data: input })
export const saveHours = (id: string, hours: WorkingHour[]) => data<Professional>({ method: 'PUT', url: `/agenda/professionals/${id}/hours`, data: { hours } })
export const saveProfessionalServices = (id: string, services: Professional['services']) => data<Professional>({ method: 'PUT', url: `/agenda/professionals/${id}/services`, data: { services } })
export const listBlocks = (id: string) => data<Array<Period & { id: string; reason: string | null }>>({ method: 'GET', url: `/agenda/professionals/${id}/blocks` })
export const createBlock = (id: string, input: Period & { reason?: string }) => data<Period & { id: string }>({ method: 'POST', url: `/agenda/professionals/${id}/blocks`, data: input })
export const deleteBlock = (blockId: string) => data<{ deleted: boolean }>({ method: 'DELETE', url: `/agenda/blocks/${blockId}` })
export const saveServiceDuration = (productId: string, minutes: number) => data<{ id: string; duration_minutes: number }>({ method: 'PUT', url: `/agenda/services/${productId}/duration`, data: { duration_minutes: minutes } })
export const listAgendaUsers = () => data<Array<{ id: string; name: string; email: string }>>({ method: 'GET', url: '/agenda/users' })
export const saveSlot = (minutes: number) => data<{ slot_minutes: number }>({ method: 'PUT', url: '/agenda/slot', data: { slot_minutes: minutes } })

export const STATUS_LABEL: Record<AppointmentStatus, string> = {
  booked: 'Agendado', confirmed: 'Confirmado', arrived: 'Chegou', in_service: 'Em atendimento', ready: 'Pronto para buscar', done: 'Concluído', canceled: 'Cancelado', no_show: 'Não compareceu',
}
export const STATUS_TONE: Record<AppointmentStatus, 'neutral' | 'success' | 'warning' | 'danger' | 'accent'> = {
  booked: 'neutral', confirmed: 'accent', arrived: 'warning', in_service: 'warning', ready: 'success', done: 'success', canceled: 'neutral', no_show: 'danger',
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

// Agendamento online (12B): página pública da filial, sem login
export interface PublicAgenda {
  company: string; branch: { name: string; city: string | null; uf: string | null }; timezone: string
  rules: OnlineRules
  services: Array<{ id: string; name: string; description: string | null; duration_minutes: number; price_cents: number }>
  professionals: Array<{ id: string; name: string; service_ids: string[] }>
}
export interface OnlineRules { min_notice_minutes: number; max_days: number; cancel_until_minutes: number }
export interface PublicSlot { starts_at: string; professional_id: string; professional: string }
export interface PublicBooking { token: string; status: AppointmentStatus; customer_name: string; service: string; professional: string; price_cents: number; starts_at: string; ends_at: string; company: string; timezone: string; can_cancel: boolean }
export interface OnlineSettings extends OnlineRules { enabled: boolean; slug: string | null; url: string | null; reminder_hours: number }

export const getPublicAgenda = (slug: string) => data<PublicAgenda>({ method: 'GET', url: `/public/agenda/${slug}` })
export const getPublicSlots = (slug: string, productId: string, date: string, professionalId?: string) =>
  data<PublicSlot[]>({ method: 'GET', url: `/public/agenda/${slug}/slots`, params: { product_id: productId, date, professional_id: professionalId || undefined } })
export const bookOnline = (slug: string, input: { product_id: string; professional_id?: string; starts_at: string; name: string; phone: string; email?: string; notes?: string }) =>
  data<PublicBooking>({ method: 'POST', url: `/public/agenda/${slug}/appointments`, data: input })
export const getPublicBooking = (token: string) => data<PublicBooking>({ method: 'GET', url: `/public/agenda/bookings/${token}` })
export const cancelPublicBooking = (token: string) => data<PublicBooking>({ method: 'POST', url: `/public/agenda/bookings/${token}/cancel` })
export const getOnlineSettings = (branchId: string) => data<OnlineSettings>({ method: 'GET', url: '/agenda/online', params: { branch_id: branchId } })
export const saveOnlineSettings = (input: Partial<OnlineRules> & { branch_id: string; enabled: boolean; slug?: string; reminder_hours?: number }) =>
  data<OnlineSettings>({ method: 'PUT', url: '/agenda/online', data: input })

/** Link do WhatsApp com a mensagem de confirmação (o atendente envia pelo próprio WhatsApp). */
export function whatsappLink(phone: string, text: string): string | null {
  let digits = phone.replace(/\D/g, '')
  if (digits.length < 10) return null
  if (digits.length <= 11) digits = `55${digits}`
  return `https://wa.me/${digits}?text=${encodeURIComponent(text)}`
}
