import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { createFoodTables, getFloor, listFoodTables, productOptions, saveDeliveryFee, saveProductOptions, saveServiceFee, searchMenu, updateFoodTable } from '../../features/food/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { centsToField, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
interface DraftGroup { name: string; min: string; max: string; options: Array<{ name: string; price: string }> }

/** Editor das opções/adicionais de um produto (grupos com mínimo/máximo e opções com acréscimo). */
function OptionsEditor() {
  const client = useQueryClient()
  const [q, setQ] = useState('')
  const menu = useQuery({ queryKey: ['food', 'menu', q], queryFn: () => searchMenu(q) })
  const [productId, setProductId] = useState('')
  const [groups, setGroups] = useState<DraftGroup[] | null>(null)
  const load = async (id: string) => {
    setProductId(id)
    const current = await productOptions(id)
    setGroups(current.map((g) => ({ name: g.name, min: String(g.min_choices), max: String(g.max_choices), options: g.options.map((o) => ({ name: o.name, price: centsToField(o.price_cents) })) })))
  }
  const save = useMutation({
    mutationFn: () => saveProductOptions(productId, (groups ?? []).map((g) => ({ name: g.name.trim(), min_choices: Number(g.min), max_choices: Number(g.max),
      options: g.options.filter((o) => o.name.trim()).map((o) => ({ name: o.name.trim(), price_cents: parseMoney(o.price) || 0 })) }))),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['food'] }); toast.success('Opções salvas') },
    onError: fail('Não foi possível salvar as opções'),
  })
  const patch = (gi: number, values: Partial<DraftGroup>) => setGroups((list) => (list ?? []).map((g, i) => (i === gi ? { ...g, ...values } : g)))
  return (
    <Section title="Opções e adicionais dos produtos" description="Ex.: “Ponto da carne” (escolha 1) ou “Adicionais” (0 a 3, cada um com acréscimo).">
      <div className="flex flex-col gap-4">
        <div className="grid gap-3 sm:grid-cols-2">
          <TextField label="Buscar produto" value={q} onChange={(e) => setQ(e.target.value)} />
          <SelectField label="Produto" value={productId} onChange={(e) => void load(e.target.value)} options={[{ value: '', label: 'Selecione' }, ...(menu.data ?? []).map((p) => ({ value: p.id, label: p.name }))]} />
        </div>
        {groups && (
          <>
            {groups.map((g, gi) => (
              <fieldset key={gi} className="flex flex-col gap-2 rounded-ctl border border-line p-3">
                <legend className="text-sm font-medium">Grupo {gi + 1}</legend>
                <div className="grid gap-2 sm:grid-cols-3">
                  <TextField label={`Nome do grupo ${gi + 1}`} value={g.name} onChange={(e) => patch(gi, { name: e.target.value })} />
                  <TextField label="Mínimo" inputMode="numeric" value={g.min} onChange={(e) => patch(gi, { min: e.target.value })} />
                  <TextField label="Máximo" inputMode="numeric" value={g.max} onChange={(e) => patch(gi, { max: e.target.value })} />
                </div>
                {g.options.map((o, oi) => (
                  <div key={oi} className="grid gap-2 sm:grid-cols-2">
                    <TextField label={`Opção ${oi + 1} do grupo ${gi + 1}`} value={o.name} onChange={(e) => patch(gi, { options: g.options.map((x, j) => (j === oi ? { ...x, name: e.target.value } : x)) })} />
                    <TextField label={`Acréscimo (R$) da opção ${oi + 1}`} inputMode="decimal" value={o.price} onChange={(e) => patch(gi, { options: g.options.map((x, j) => (j === oi ? { ...x, price: e.target.value } : x)) })} />
                  </div>
                ))}
                <div className="flex gap-2">
                  <Button size="sm" onClick={() => patch(gi, { options: [...g.options, { name: '', price: '' }] })}>+ Opção</Button>
                  <Button size="sm" variant="ghost" onClick={() => setGroups((list) => (list ?? []).filter((_, i) => i !== gi))}>Remover grupo</Button>
                </div>
              </fieldset>
            ))}
            <div className="flex gap-2">
              <Button onClick={() => setGroups((list) => [...(list ?? []), { name: '', min: '0', max: '1', options: [{ name: '', price: '' }] }])}>+ Grupo de opções</Button>
              <Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Salvar opções</Button>
            </div>
          </>
        )}
      </div>
    </Section>
  )
}

/** Configuração do restaurante: mesas por filial, taxa de serviço, taxa de entrega e opções dos produtos. */
export default function FoodSettingsPage() {
  const client = useQueryClient()
  const branches = useBranches()
  const [branch, setBranch] = useState('')
  const branchId = branch || branches.data?.[0]?.id || ''
  const tables = useQuery({ queryKey: ['food', 'tables', branchId], queryFn: () => listFoodTables(branchId), enabled: branchId !== '' })
  const [from, setFrom] = useState('1')
  const [to, setTo] = useState('10')
  const [fee, setFee] = useState('10')
  const done = (m: string) => { void client.invalidateQueries({ queryKey: ['food'] }); toast.success(m) }
  const create = useMutation({ mutationFn: () => createFoodTables({ branch_id: branchId, from: Number(from), to: Number(to) || undefined }), onSuccess: () => done('Mesas criadas'), onError: fail('Não foi possível criar as mesas') })
  const toggle = useMutation({ mutationFn: (t: { id: string; active: boolean }) => updateFoodTable(t.id, { active: t.active }), onSuccess: () => done('Mesa atualizada'), onError: fail('Não foi possível atualizar') })
  const floor = useQuery({ queryKey: ['food', 'floor', branchId], queryFn: () => getFloor(branchId), enabled: branchId !== '' })
  const [deliveryFee, setDeliveryFee] = useState<string | null>(null)
  const deliveryValue = deliveryFee ?? centsToField(floor.data?.delivery_fee_cents ?? 0)
  const saveDelivery = useMutation({
    mutationFn: () => { const cents = parseMoney(deliveryValue); if (cents === null || Number.isNaN(cents)) throw new Error('Informe um valor válido.'); return saveDeliveryFee(cents) },
    onSuccess: () => done('Taxa de entrega salva'), onError: fail('Não foi possível salvar a taxa de entrega'),
  })
  const saveFee = useMutation({ mutationFn: () => saveServiceFee(Number(fee.replace(',', '.'))), onSuccess: () => done('Taxa de serviço salva'), onError: fail('Não foi possível salvar a taxa') })
  return (
    <>
      <PageHeader title="Configurações do restaurante" breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Food' }, { label: 'Configurações' }]} />
      <div className="flex max-w-4xl flex-col gap-6">
        <Section title="Mesas">
          <div className="flex flex-col gap-3">
            <div className="grid items-end gap-3 sm:grid-cols-4">
              <SelectField label="Filial" value={branchId} onChange={(e) => setBranch(e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
              <TextField label="Da mesa" inputMode="numeric" value={from} onChange={(e) => setFrom(e.target.value)} />
              <TextField label="Até a mesa" inputMode="numeric" value={to} onChange={(e) => setTo(e.target.value)} />
              <Button variant="primary" loading={create.isPending} onClick={() => create.mutate()}>Criar mesas</Button>
            </div>
            <ul aria-label="Mesas cadastradas" className="flex flex-wrap gap-2">
              {(tables.data ?? []).map((t) => (
                <li key={t.id}><button type="button" onClick={() => toggle.mutate({ id: t.id, active: !t.active })} aria-label={`Mesa ${t.number}: ${t.active ? 'desativar' : 'ativar'}`}
                  className="rounded-ctl border border-line px-3 py-1 text-sm hover:bg-surface-2">{t.number} {!t.active && <Badge tone="neutral">inativa</Badge>}</button></li>
              ))}
            </ul>
          </div>
        </Section>
        <Section title="Taxa de serviço" description="Percentual sugerido na conta (gorjeta, Lei 13.419/2017). Cobrada junto, fora da nota fiscal; o cliente pode recusar.">
          <form className="flex items-end gap-3" onSubmit={(e) => { e.preventDefault(); saveFee.mutate() }}>
            <TextField label="Taxa (%)" inputMode="decimal" value={fee} onChange={(e) => setFee(e.target.value)} />
            <Button type="submit" variant="primary" loading={saveFee.isPending}>Salvar</Button>
          </form>
        </Section>
        <Section title="Taxa de entrega" description="Valor padrão dos pedidos de entrega (pode ser ajustado em cada pedido). Cobrada junto, fora da nota fiscal.">
          <form className="flex items-end gap-3" onSubmit={(e) => { e.preventDefault(); saveDelivery.mutate() }}>
            <TextField label="Taxa (R$)" inputMode="decimal" value={deliveryValue} onChange={(e) => setDeliveryFee(e.target.value)} />
            <Button type="submit" variant="primary" loading={saveDelivery.isPending}>Salvar</Button>
          </form>
        </Section>
        <OptionsEditor />
      </div>
    </>
  )
}
