import { request } from '../../lib/api'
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
