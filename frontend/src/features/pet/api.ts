import { request } from '../../lib/api'
import type { Appointment } from '../agenda/api'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data

// Pet (Fase 14): pets e tutores, prontuário veterinário e vacinas
export type Species = 'dog' | 'cat' | 'bird' | 'rodent' | 'reptile' | 'other'
export type PetRecordKind = 'consultation' | 'vaccine' | 'deworming' | 'exam' | 'surgery' | 'prescription' | 'grooming' | 'note'
export interface Tutor { id: string; name: string; phone: string | null; email: string | null }
export interface Pet {
  id: string; tutor_id: string; name: string; species: Species; breed: string | null; sex: 'male' | 'female' | null; neutered: boolean; color: string | null
  size: 'small' | 'medium' | 'large' | 'giant' | null; microchip: string | null; allergies: string | null; notes: string | null; birth_date: string | null; deceased_on: string | null
  weight_kg: string | null; tutor: Tutor | null
}
export interface PetRecord {
  id: string; pet_id: string; kind: PetRecordKind; kind_label: string; performed_on: string; next_due_on: string | null; created_at: string
  body: { text?: string; product?: string; batch?: string | null; weight_kg?: number; items?: Array<{ medication: string; dosage: string; instructions: string }> }
  signature: { name: string; council: string | null }
}
export interface PetDetail extends Pet { records: PetRecord[]; appointments: Appointment[] }
export type PetInput = Partial<Omit<Pet, 'id' | 'tutor' | 'tutor_id' | 'weight_kg'>> & { tutor_id?: string; tutor?: { name: string; phone?: string; email?: string }; weight_kg?: number | null }
export interface DueVaccine { record_id: string; kind: 'vaccine' | 'deworming'; product: string | null; next_due_on: string; overdue: boolean; pet: Pet }

export const listPets = (params: { q?: string; tutor_id?: string }) => data<Pet[]>({ method: 'GET', url: '/pet/pets', params })
export const createPet = (input: PetInput) => data<PetDetail>({ method: 'POST', url: '/pet/pets', data: input })
export const getPet = (id: string) => data<PetDetail>({ method: 'GET', url: `/pet/pets/${id}` })
export const updatePet = (id: string, input: PetInput) => data<PetDetail>({ method: 'PUT', url: `/pet/pets/${id}`, data: input })
export const addPetRecord = (id: string, input: { kind: PetRecordKind; performed_on?: string; next_due_on?: string; appointment_id?: string; body: PetRecord['body'] }) =>
  data<PetRecord>({ method: 'POST', url: `/pet/pets/${id}/records`, data: input })
export const dueVaccines = (days: number) => data<DueVaccine[]>({ method: 'GET', url: '/pet/vaccines/due', params: { days } })

export const SPECIES: Record<Species, string> = { dog: 'Cão', cat: 'Gato', bird: 'Ave', rodent: 'Roedor', reptile: 'Réptil', other: 'Outro' }
export const SIZES = { small: 'Pequeno', medium: 'Médio', large: 'Grande', giant: 'Gigante' } as const
export const RECORD_KINDS: Record<PetRecordKind, string> = {
  consultation: 'Consulta', vaccine: 'Vacina', deworming: 'Vermífugo', exam: 'Exame', surgery: 'Cirurgia', prescription: 'Receita', grooming: 'Banho e tosa', note: 'Anotação',
}
export const CLINICAL: PetRecordKind[] = ['consultation', 'vaccine', 'deworming', 'exam', 'surgery', 'prescription']
export const dateBR = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('pt-BR')

/** Idade aproximada ("2 anos", "5 meses"). */
export function petAge(birth: string | null, today: Date): string | null {
  if (!birth) return null
  const [y, m] = birth.split('-').map(Number)
  const months = (today.getFullYear() - y) * 12 + (today.getMonth() + 1 - m)
  return months >= 12 ? `${Math.floor(months / 12)} ano(s)` : `${Math.max(0, months)} mês(es)`
}
