import { http, request } from '../../lib/api'
import type { Appointment } from '../agenda/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Clínicas (Fase 13): pacientes e prontuário
export type Sex = 'female' | 'male' | 'other'
export type RecordKind = 'anamnesis' | 'evolution' | 'prescription' | 'certificate' | 'exam_request' | 'addendum'
export interface PatientSummary { id: string; person_id: string; name: string; social_name: string | null; document: string | null; phone: string | null; email: string | null; birth_date: string | null; sex: Sex | null }
export interface Health { blood_type: string | null; allergies: string | null; conditions: string | null; medications: string | null; emergency_contact: { name?: string | null; phone?: string | null } | null; notes: string | null }
export interface PatientDetail extends PatientSummary { health: Health | null; appointments: Appointment[] }
export type PatientInput = Partial<Omit<PatientSummary, 'id' | 'person_id'>> & Partial<Health> & { person_id?: string }
export interface PrescriptionItem { medication: string; dosage: string; instructions: string }
export interface RecordBody { text?: string; items?: Array<PrescriptionItem | string>; days?: number; cid?: string | null }
export interface ClinicalRecord {
  id: string; patient_id: string; professional_id: string | null; appointment_id: string | null; amends_id: string | null; kind: RecordKind; kind_label: string
  body: RecordBody; signature: { name: string; council: string | null; specialty: string | null }; author_id: string; created_at: string
}
export interface PrintableRecord extends ClinicalRecord {
  company: { name: string; document: string | null; address: Record<string, string | null> | null; branch: string | null }
  patient: { name: string; document: string | null; birth_date: string | null }
}

export const listPatients = (q: string) => data<PatientSummary[]>({ method: 'GET', url: '/clinic/patients', params: { q: q || undefined } })
export const createPatient = (input: PatientInput) => data<PatientDetail>({ method: 'POST', url: '/clinic/patients', data: input })
export const getPatient = (id: string) => data<PatientDetail>({ method: 'GET', url: `/clinic/patients/${id}` })
export const updatePatient = (id: string, input: PatientInput) => data<PatientDetail>({ method: 'PUT', url: `/clinic/patients/${id}`, data: input })
export const patientFromAppointment = (appointmentId: string) => data<{ patient_id: string }>({ method: 'POST', url: `/clinic/appointments/${appointmentId}/patient` })
export const listRecords = (patientId: string) => data<ClinicalRecord[]>({ method: 'GET', url: `/clinic/patients/${patientId}/records` })
export const addRecord = (patientId: string, input: { kind: RecordKind; body: RecordBody; appointment_id?: string; amends_id?: string }) =>
  data<ClinicalRecord>({ method: 'POST', url: `/clinic/patients/${patientId}/records`, data: input })
export const getPrintable = (recordId: string) => data<PrintableRecord>({ method: 'GET', url: `/clinic/records/${recordId}` })

export const KIND_LABEL: Record<RecordKind, string> = { anamnesis: 'Anamnese', evolution: 'Evolução', prescription: 'Receita', certificate: 'Atestado', exam_request: 'Pedido de exames', addendum: 'Adendo' }
export const PRINTABLE: RecordKind[] = ['prescription', 'certificate', 'exam_request']
export const SEX_LABEL: Record<Sex, string> = { female: 'Feminino', male: 'Masculino', other: 'Outro' }

/** Idade em anos completos a partir de AAAA-MM-DD. */
export function age(birth: string | null, today: Date): number | null {
  if (!birth) return null
  const [y, m, d] = birth.split('-').map(Number)
  let years = today.getFullYear() - y
  if (today.getMonth() + 1 < m || (today.getMonth() + 1 === m && today.getDate() < d)) years--
  return years
}

// Convênios (13B)
export interface InsurerPriceRow { product_id: string; price_cents: number; copay_cents: number; tuss_code: string | null }
export interface Insurer { id: string; person_id: string; name: string; ans_code: string | null; payment_days: number; active: boolean; plans: Array<{ id: string; name: string; active: boolean }>; prices: InsurerPriceRow[] }
export interface PatientCard { id: string; patient_id: string; plan_id: string; number: string; active: boolean; valid_until: string | null; plan: string; insurer_id: string; insurer: string }
export type ClaimStatus = 'pending' | 'batched' | 'paid' | 'partial' | 'denied'
export interface Claim {
  id: string; insurer_id: string; appointment_id: string; batch_id: string | null; tuss_code: string | null; authorization: string | null; amount_cents: number; paid_cents: number
  status: ClaimStatus; status_label: string; denial_reason: string | null; service_date: string; patient: string | null; procedure: string | null; card_number: string | null
}
export interface ClaimBatch { id: string; insurer_id: string; insurer: string | null; number: number; status: 'sent' | 'settled'; total_cents: number; paid_cents: number; denied_cents: number; title_id: string | null; sent_at: string; settled_at: string | null; claims?: Claim[] }

export const listInsurers = () => data<Insurer[]>({ method: 'GET', url: '/clinic/insurers' })
export const createInsurer = (input: { name: string; ans_code?: string; document?: string; payment_days?: number }) => data<Insurer>({ method: 'POST', url: '/clinic/insurers', data: input })
export const updateInsurer = (id: string, input: Partial<Pick<Insurer, 'name' | 'ans_code' | 'payment_days' | 'active'>>) => data<Insurer>({ method: 'PATCH', url: `/clinic/insurers/${id}`, data: input })
export const createPlan = (insurerId: string, name: string) => data<Insurer>({ method: 'POST', url: `/clinic/insurers/${insurerId}/plans`, data: { name } })
export const updatePlan = (planId: string, input: { name?: string; active?: boolean }) => data<Insurer>({ method: 'PATCH', url: `/clinic/plans/${planId}`, data: input })
export const saveInsurerPrices = (insurerId: string, prices: InsurerPriceRow[]) => data<Insurer>({ method: 'PUT', url: `/clinic/insurers/${insurerId}/prices`, data: { prices } })
export const listCards = (patientId: string) => data<PatientCard[]>({ method: 'GET', url: `/clinic/patients/${patientId}/cards` })
export const cardsOfPerson = (personId: string) => data<PatientCard[]>({ method: 'GET', url: '/clinic/cards', params: { person_id: personId } })
export const createCard = (patientId: string, input: { plan_id: string; number: string; valid_until?: string | null }) => data<PatientCard>({ method: 'POST', url: `/clinic/patients/${patientId}/cards`, data: input })
export const updateCard = (cardId: string, input: { number?: string; valid_until?: string | null; active?: boolean }) => data<PatientCard>({ method: 'PATCH', url: `/clinic/cards/${cardId}`, data: input })
export const concludeByInsurance = (appointmentId: string) => data<Claim>({ method: 'POST', url: `/clinic/appointments/${appointmentId}/conclude` })
export const listClaims = (params: { insurer_id?: string; status?: ClaimStatus }) => data<Claim[]>({ method: 'GET', url: '/clinic/claims', params })
export const listBatches = () => data<ClaimBatch[]>({ method: 'GET', url: '/clinic/batches' })
export const createBatch = (insurerId: string, until?: string) => data<ClaimBatch>({ method: 'POST', url: '/clinic/batches', data: { insurer_id: insurerId, until: until || undefined } })
export const getBatch = (id: string) => data<ClaimBatch>({ method: 'GET', url: `/clinic/batches/${id}` })
export const settleBatch = (id: string, claims: Array<{ id: string; paid_cents: number; denial_reason?: string }>) => data<ClaimBatch>({ method: 'POST', url: `/clinic/batches/${id}/settle`, data: { claims } })
/** Baixa a planilha do lote (CSV com ponto e vírgula, para conferir e lançar no portal da operadora). */
export async function downloadBatch(batch: ClaimBatch): Promise<void> {
  const response = await http.get<Blob>(`/clinic/batches/${batch.id}/export`, { responseType: 'blob' })
  const url = URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = url
  link.download = `lote-${batch.number}.csv`
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}
