import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Section } from '../../components/ui/Section'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { useBranches } from '../trade/hooks'
import { addTerminal, listTerminals, updateTerminal } from './api'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)

/** Maquininhas Point da conta Mercado Pago: ligar cada uma à filial cujo PDV vai usá-la. */
export function TerminalsSection() {
  const client = useQueryClient()
  const branches = useBranches()
  const query = useQuery({ queryKey: ['payments', 'terminals'], queryFn: listTerminals })
  const [draft, setDraft] = useState<Record<string, { name: string; branch_id: string }>>({})
  const done = (message: string) => { void client.invalidateQueries({ queryKey: ['payments', 'terminals'] }); toast.success(message) }
  const add = useMutation({ mutationFn: addTerminal, onSuccess: () => done('Maquininha vinculada'), onError: fail('Não foi possível vincular') })
  const toggle = useMutation({ mutationFn: (t: { id: string; active: boolean }) => updateTerminal(t.id, { active: t.active }), onSuccess: () => done('Maquininha atualizada'), onError: fail('Não foi possível atualizar') })
  const branchOptions = (branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))
  const branchName = (id: string) => branches.data?.find((b) => b.id === id)?.name ?? '—'
  const data = query.data
  const free = (data?.devices ?? []).filter((d) => !d.linked)

  return (
    <Section title="Maquininhas (Mercado Pago Point)" description="Ligue cada maquininha à filial do caixa. No Mercado Pago, a maquininha precisa estar no modo PDV (integrado).">
      <div className="flex flex-col gap-4 text-sm">
        {data?.devices_error && <p role="alert" className="text-danger">{data.devices_error}</p>}
        {(data?.terminals ?? []).length > 0 && (
          <table className="w-full text-left">
            <caption className="sr-only">Maquininhas vinculadas</caption>
            <thead className="text-xs text-muted"><tr><th scope="col">Nome</th><th scope="col">Filial</th><th scope="col">Aparelho</th><th scope="col">Situação</th><th scope="col"><span className="sr-only">Ações</span></th></tr></thead>
            <tbody>
              {data!.terminals.map((t) => (
                <tr key={t.id} className="border-t border-line">
                  <td className="font-medium">{t.name}</td><td>{branchName(t.branch_id)}</td><td className="font-mono text-xs">{t.device_id}</td>
                  <td><Badge tone={t.active ? 'success' : 'neutral'}>{t.active ? 'Ativa' : 'Desativada'}</Badge></td>
                  <td className="text-right"><Button size="sm" variant="ghost" onClick={() => toggle.mutate({ id: t.id, active: !t.active })}>{t.active ? 'Desativar' : 'Ativar'}</Button></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {free.map((d) => {
          const v = draft[d.id] ?? { name: '', branch_id: branchOptions[0]?.value ?? '' }
          const set = (k: 'name' | 'branch_id', value: string) => setDraft((s) => ({ ...s, [d.id]: { ...v, [k]: value } }))
          return (
            <div key={d.id} className="grid items-end gap-3 rounded-ctl border border-line p-3 sm:grid-cols-4">
              <div><span className="text-xs text-muted">Aparelho</span><p className="font-mono text-xs">{d.id}</p>{d.operating_mode && d.operating_mode !== 'PDV' && <p className="text-xs text-warning">Modo {d.operating_mode}: mude para PDV no Mercado Pago.</p>}</div>
              <TextField label={`Nome — ${d.id}`} placeholder="Ex.: Caixa 1" value={v.name} onChange={(e) => set('name', e.target.value)} />
              <SelectField label={`Filial — ${d.id}`} value={v.branch_id} onChange={(e) => set('branch_id', e.target.value)} options={branchOptions} />
              <Button variant="primary" disabled={!v.name.trim() || !v.branch_id} loading={add.isPending && add.variables?.device_id === d.id}
                onClick={() => add.mutate({ device_id: d.id, branch_id: v.branch_id, name: v.name.trim() })}>Vincular</Button>
            </div>
          )
        })}
        {data && free.length === 0 && data.terminals.length === 0 && !data.devices_error && <p className="text-muted">Nenhuma maquininha Point encontrada nesta conta do Mercado Pago.</p>}
      </div>
    </Section>
  )
}
