import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { Section } from '../../components/ui/Section'
import { toApiError } from '../../lib/api'
import { formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { listParameters, saveParameter } from './api'

/** Parâmetros fiscais com vigência mantidos pela plataforma (hoje: salário mínimo, base do DAS-MEI). */
export function ParametersSection({ canEdit }: { canEdit: boolean }) {
  const client = useQueryClient()
  const params = useQuery({ queryKey: ['fiscal', 'parameters'], queryFn: listParameters })
  const [d, setD] = useState(() => ({ valid_from: `${new Date().getFullYear()}-01-01`, value: '', legal_act: '' }))
  const save = useMutation({
    mutationFn: () => saveParameter({ key: 'minimum_wage', valid_from: d.valid_from, value: parseMoney(d.value) ?? 0, legal_act: d.legal_act.trim() }),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['fiscal', 'parameters'] }); setD((s) => ({ ...s, value: '', legal_act: '' })); toast.success('Parâmetro salvo') },
    onError: (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  return (
    <Section title="Parâmetros" description="Valores com vigência usados nos cálculos (o salário mínimo é a base do DAS-MEI).">
      <ul aria-label="Salário mínimo por vigência" className="mb-3 text-sm">
        {params.data?.values.filter((v) => v.key === 'minimum_wage').map((v) => (
          <li key={v.id}>Salário mínimo desde {new Date(`${v.valid_from}T12:00:00`).toLocaleDateString('pt-BR')}: <strong>{formatCents(v.value)}</strong> — {v.legal_act}</li>
        ))}
      </ul>
      {canEdit && (
        <form noValidate className="grid gap-3 sm:grid-cols-4 sm:items-end" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
          <TextField label="Vale a partir de" type="date" value={d.valid_from} onChange={(e) => setD({ ...d, valid_from: e.target.value })} />
          <TextField label="Salário mínimo (R$)" inputMode="decimal" value={d.value} onChange={(e) => setD({ ...d, value: e.target.value })} />
          <TextField label="Norma (decreto)" value={d.legal_act} onChange={(e) => setD({ ...d, legal_act: e.target.value })} />
          <Button type="submit" variant="primary" disabled={!d.value || !d.legal_act.trim()} loading={save.isPending}>Salvar</Button>
        </form>
      )}
    </Section>
  )
}
