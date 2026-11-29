import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addRecord, createPatient, getPatient, getPrintable, listPatients, listRecords } from '../../features/clinic/api'
import type { ClinicalRecord, PatientDetail } from '../../features/clinic/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import PatientPage from './PatientPage'
import PatientsPage from './PatientsPage'
import PrintRecordPage from './PrintRecordPage'

vi.mock('../../features/clinic/api', async (original) => ({
  ...(await original<typeof import('../../features/clinic/api')>()),
  listPatients: vi.fn(), createPatient: vi.fn(), getPatient: vi.fn(), updatePatient: vi.fn(), listRecords: vi.fn(), addRecord: vi.fn(), getPrintable: vi.fn(),
  listCards: vi.fn().mockResolvedValue([]), listInsurers: vi.fn().mockResolvedValue([]), createCard: vi.fn(), updateCard: vi.fn(),
}))

const doctor = { ...tenantUser(['clinic.patients', 'clinic.records']), modules: ['clinicas', 'agenda'] }
const reception = { ...tenantUser(['clinic.patients']), modules: ['clinicas', 'agenda'] }
const patient: PatientDetail = {
  id: 'pt1', person_id: 'pe1', name: 'Maria Silva', social_name: null, document: '52998224725', phone: '11977776666', email: null, birth_date: '1980-05-10', sex: 'female',
  health: { blood_type: 'O+', allergies: 'Dipirona', conditions: null, medications: null, emergency_contact: null, notes: null }, appointments: [],
}
const evolution: ClinicalRecord = { id: 'r1', patient_id: 'pt1', professional_id: null, appointment_id: null, amends_id: null, kind: 'evolution', kind_label: 'Evolução',
  body: { text: 'PA 14x9.' }, signature: { name: 'Dra. Ana', council: 'CRM 12345/SP', specialty: null }, author_id: 'u', created_at: '2026-12-07T13:00:00Z' }

describe('Clínicas', () => {
  beforeEach(() => {
    vi.mocked(getPatient).mockResolvedValue(patient)
    vi.mocked(listRecords).mockResolvedValue([evolution, { ...evolution, id: 'r2', kind: 'addendum', kind_label: 'Adendo', amends_id: 'r1', body: { text: 'Correção: PA 13x9.' } }])
    vi.mocked(addRecord).mockReset().mockResolvedValue(evolution)
  })

  it('pacientes: busca e cadastro abrem a ficha', async () => {
    vi.mocked(listPatients).mockResolvedValue([{ ...patient }])
    vi.mocked(createPatient).mockResolvedValue({ ...patient, id: 'novo' })
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/" element={<PatientsPage />} /><Route path="/clinic/patients/:id" element={<p>ficha aberta</p>} /></Routes>, { user: reception })

    expect(await screen.findByRole('button', { name: /Maria Silva/ })).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Novo paciente' }))
    const dialog = await screen.findByRole('dialog', { name: 'Novo paciente' })
    await user.type(within(dialog).getByLabelText('Nome completo'), 'Pedro Lima')
    await user.click(within(dialog).getByRole('button', { name: 'Cadastrar' }))
    await waitFor(() => expect(vi.mocked(createPatient).mock.calls[0][0]).toMatchObject({ name: 'Pedro Lima' }))
    expect(await screen.findByText('ficha aberta')).toBeInTheDocument()
  })

  it('profissional: alergia em destaque, prontuário com adendo e receita registrada', async () => {
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/clinic/patients/:id" element={<PatientPage />} /></Routes>, { user: doctor, route: '/clinic/patients/pt1?appointment=ap1' })

    expect(await screen.findByRole('alert')).toHaveTextContent('Alergias: Dipirona')
    const timeline = await screen.findByRole('list', { name: 'Prontuário' })
    expect(within(timeline).getByText('Correção: PA 13x9.')).toBeInTheDocument()
    expect(within(timeline).getByText(/CRM 12345\/SP/)).toBeInTheDocument()

    await user.selectOptions(screen.getByLabelText('Tipo'), 'prescription')
    await user.type(screen.getByLabelText('Medicamento 1'), 'Losartana 50 mg')
    await user.type(screen.getByLabelText('Como usar'), '1 ao dia')
    await user.click(screen.getByRole('button', { name: 'Registrar' }))
    await waitFor(() => expect(vi.mocked(addRecord)).toHaveBeenCalledWith('pt1', { kind: 'prescription', appointment_id: 'ap1',
      body: { items: [{ medication: 'Losartana 50 mg', dosage: '', instructions: '1 ao dia' }], text: '' } }))

    await user.click(within(timeline).getByRole('button', { name: 'Adendo' }))
    await user.type(within(timeline).getByLabelText('Adendo'), 'Retorno em 30 dias.')
    await user.click(within(timeline).getByRole('button', { name: 'Registrar adendo' }))
    await waitFor(() => expect(vi.mocked(addRecord)).toHaveBeenLastCalledWith('pt1', { kind: 'addendum', amends_id: 'r1', body: { text: 'Retorno em 30 dias.' } }))
  })

  it('recepção não vê prontuário nem dados de saúde', async () => {
    vi.mocked(getPatient).mockResolvedValue({ ...patient, health: null })
    renderWithProviders(<Routes><Route path="/clinic/patients/:id" element={<PatientPage />} /></Routes>, { user: reception, route: '/clinic/patients/pt1' })

    expect(await screen.findByRole('button', { name: 'Salvar ficha' })).toBeInTheDocument()
    expect(screen.queryByRole('list', { name: 'Prontuário' })).not.toBeInTheDocument()
    expect(screen.queryByText('Saúde (sigiloso)')).not.toBeInTheDocument()
    expect(vi.mocked(listRecords)).not.toHaveBeenCalled()
  })

  it('impressão do atestado com dias, CID e assinatura', async () => {
    vi.mocked(getPrintable).mockResolvedValue({ ...evolution, kind: 'certificate', kind_label: 'Atestado', body: { days: 2, cid: 'J11', text: '' },
      company: { name: 'Clínica Vida', document: null, address: { city: 'São Paulo', state: 'SP' }, branch: 'Matriz' }, patient: { name: 'Maria Silva', document: '52998224725', birth_date: null } })
    renderWithProviders(<Routes><Route path="/clinic/records/:id/print" element={<PrintRecordPage />} /></Routes>, { user: doctor, route: '/clinic/records/r1/print' })

    expect(await screen.findByRole('heading', { name: 'Atestado' })).toBeInTheDocument()
    expect(screen.getByText(/CPF 529\.982\.247-25/)).toBeInTheDocument()
    expect(screen.getByText('2 dia(s)')).toBeInTheDocument()
    expect(screen.getByText(/CID: J11/)).toBeInTheDocument()
    expect(screen.getByText('CRM 12345/SP')).toBeInTheDocument()
  })
})
