import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addPetRecord, createPet, dueVaccines, getPet, listPets } from '../../features/pet/api'
import type { Pet, PetDetail } from '../../features/pet/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import PetPage from './PetPage'
import PetsPage from './PetsPage'

vi.mock('../../features/pet/api', async (original) => ({
  ...(await original<typeof import('../../features/pet/api')>()),
  listPets: vi.fn(), createPet: vi.fn(), getPet: vi.fn(), updatePet: vi.fn(), addPetRecord: vi.fn(), dueVaccines: vi.fn(),
}))

const vet = { ...tenantUser(['pet.manage', 'pet.records']), modules: ['pet', 'agenda'] }
const groomer = { ...tenantUser(['pet.manage']), modules: ['pet', 'agenda'] }
const rex: Pet = { id: 'p1', tutor_id: 't1', name: 'Rex', species: 'dog', breed: 'SRD', sex: 'male', neutered: true, color: null, size: 'medium', microchip: null,
  allergies: 'Shampoo com perfume', notes: null, birth_date: '2023-01-10', deceased_on: null, weight_kg: '18.40', tutor: { id: 't1', name: 'Carla Dias', phone: '11944443333', email: null } }
const detail: PetDetail = { ...rex, appointments: [], records: [
  { id: 'r1', pet_id: 'p1', kind: 'vaccine', kind_label: 'Vacina', performed_on: '2026-12-01', next_due_on: '2027-12-01', created_at: '2026-12-01T12:00:00Z', body: { product: 'V10', batch: 'L1' }, signature: { name: 'Dr. Paulo', council: 'CRMV 999/SP' } },
] }

describe('Pet', () => {
  beforeEach(() => {
    vi.mocked(getPet).mockResolvedValue(detail)
    vi.mocked(addPetRecord).mockReset().mockResolvedValue(detail.records[0])
  })

  it('cadastra pet com tutor novo e lista vacinas a vencer com aviso pelo WhatsApp', async () => {
    vi.mocked(listPets).mockResolvedValue([rex])
    vi.mocked(createPet).mockResolvedValue(detail)
    vi.mocked(dueVaccines).mockResolvedValue([{ record_id: 'r1', kind: 'vaccine', product: 'Antirrábica', next_due_on: '2026-12-10', overdue: false, pet: rex }])
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/" element={<PetsPage />} /><Route path="/pet/pets/:id" element={<p>ficha do pet</p>} /></Routes>, { user: groomer })

    expect(await screen.findByRole('button', { name: /Rex/ })).toHaveTextContent('Carla Dias')
    await user.click(screen.getByRole('tab', { name: 'Vacinas a vencer' }))
    const due = await screen.findByRole('list', { name: 'Doses a vencer' })
    expect(within(due).getByRole('link', { name: 'Avisar pelo WhatsApp' })).toHaveAttribute('href', expect.stringContaining('wa.me/5511944443333'))

    await user.click(screen.getByRole('button', { name: 'Novo pet' }))
    const dialog = await screen.findByRole('dialog', { name: 'Novo pet' })
    await user.type(within(dialog).getByLabelText('Nome do pet'), 'Mia')
    await user.selectOptions(within(dialog).getByLabelText('Espécie'), 'cat')
    await user.type(within(dialog).getByLabelText('Tutor'), 'Zé')
    await user.type(within(dialog).getByLabelText('Celular do tutor'), '11900001111')
    await user.click(within(dialog).getByRole('button', { name: 'Cadastrar' }))
    await waitFor(() => expect(vi.mocked(createPet).mock.calls[0][0]).toMatchObject({ name: 'Mia', species: 'cat', tutor: { name: 'Zé', phone: '11900001111' } }))
    expect(await screen.findByText('ficha do pet')).toBeInTheDocument()
  })

  it('veterinário registra vacina com próxima dose; a equipe só vê tipos não clínicos', async () => {
    const user = userEvent.setup()
    const view = renderWithProviders(<Routes><Route path="/pet/pets/:id" element={<PetPage />} /></Routes>, { user: vet, route: '/pet/pets/p1' })

    expect(await screen.findByRole('alert')).toHaveTextContent('Shampoo com perfume')
    expect(within(screen.getByRole('table', { name: 'Carteira de vacinação' })).getByText('V10')).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Tipo'), 'vaccine')
    await user.type(screen.getByLabelText('Vacina'), 'Antirrábica')
    await user.type(screen.getByLabelText('Próxima dose'), '2027-12-07')
    await user.click(screen.getByRole('button', { name: 'Registrar' }))
    await waitFor(() => expect(vi.mocked(addPetRecord).mock.calls[0][1]).toMatchObject({ kind: 'vaccine', next_due_on: '2027-12-07', body: { product: 'Antirrábica' } }))
    view.unmount()

    renderWithProviders(<Routes><Route path="/pet/pets/:id" element={<PetPage />} /></Routes>, { user: groomer, route: '/pet/pets/p1' })
    const kinds = within(await screen.findByLabelText('Tipo')).getAllByRole('option').map((o) => o.textContent)
    expect(kinds).toEqual(['Banho e tosa', 'Anotação'])
  })
})
