import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { getFinanceSettings, saveFinanceSettings } from '../../features/finance/api'
import { SupportSection } from '../../features/masterdata/SupportSection'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const pct = (bp: number) => (bp / 100).toString().replace('.', ',')
const toBp = (v: string) => Math.round(Number(v.replace(',', '.')) * 100)

function ChargesForm({ initial, canManage }: { initial: { interest_monthly_bp: number; fine_bp: number }; canManage: boolean }) {
  const client = useQueryClient()
  const [interest, setInterest] = useState(pct(initial.interest_monthly_bp))
  const [fine, setFine] = useState(pct(initial.fine_bp))
  const invalid = [interest, fine].some((v) => !/^\d+([.,]\d{1,2})?$/.test(v.trim()))
  const save = useMutation({
    mutationFn: () => saveFinanceSettings({ interest_monthly_bp: toBp(interest), fine_bp: toBp(fine) }),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['finance', 'settings'] }); toast.success('Encargos atualizados') },
    onError: (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })
  return (
    <form noValidate className="grid gap-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <TextField label="Juros ao mês (%)" inputMode="decimal" disabled={!canManage} value={interest} onChange={(e) => setInterest(e.target.value)} />
      <TextField label="Multa por atraso (%)" inputMode="decimal" disabled={!canManage} value={fine} onChange={(e) => setFine(e.target.value)} />
      {canManage && <Button type="submit" variant="primary" disabled={invalid} loading={save.isPending}>Salvar</Button>}
    </form>
  )
}

/** Plano de contas e encargos por atraso (sugeridos na baixa de títulos a receber). */
export default function FinanceSettingsPage() {
  const canManage = can(useAuthStore((s) => s.user), 'finance.manage')
  const settings = useQuery({ queryKey: ['finance', 'settings'], queryFn: getFinanceSettings })
  return (
    <>
      <PageHeader title="Plano de contas" description="Categorias de receita e despesa e os encargos por atraso." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Financeiro' }, { label: 'Plano de contas' }]} />
      <div className="flex max-w-4xl flex-col gap-6">
        <Section title="Encargos por atraso" description="Sugeridos na baixa de títulos a receber vencidos: multa fixa + juros mensais proporcionais aos dias de atraso.">
          {settings.data && <ChargesForm key={`${settings.data.interest_monthly_bp}-${settings.data.fine_bp}`} initial={settings.data} canManage={canManage} />}
        </Section>
        <SupportSection
          resource="finance/categories"
          title="Categorias"
          description="Até dois níveis. Categorias usadas pela geração automática (vendas, compras…) não podem ser excluídas."
          canManage={canManage}
          fields={[
            { name: 'name', label: 'Nome' },
            { name: 'type', label: 'Tipo', type: 'select', options: () => [{ value: 'expense', label: 'Despesa' }, { value: 'income', label: 'Receita' }] },
            { name: 'parent_id', label: 'Dentro de', type: 'select', options: (rows, editing) => [{ value: '', label: 'Nenhuma (primeiro nível)' }, ...rows.filter((r) => !r.parent_id && r.id !== editing?.id).map((r) => ({ value: r.id, label: r.name as string }))] },
          ]}
          describe={(r, rows) => {
            const parent = rows.find((p) => p.id === r.parent_id)
            const name = parent ? `${parent.name as string} › ${r.name as string}` : (r.name as string)
            return `${r.type === 'income' ? 'Receita' : 'Despesa'} · ${name}`
          }}
        />
      </div>
    </>
  )
}
