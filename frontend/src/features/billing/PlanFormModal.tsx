import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { centsToField, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { limitField, parseLimit } from '../tenancy/format'
import { CYCLES, LIMIT_FIELDS, createPlan, listModules, updatePlan } from './api'
import type { Cycle, Plan } from './api'

interface Props {
  open: boolean
  plan?: Plan | null
  audience: 'reseller' | 'tenant'
  onClose: () => void
}

export function PlanFormModal({ open, ...rest }: Props) {
  return open ? <PlanForm key={rest.plan?.id ?? 'new'} {...rest} /> : null
}

function PlanForm({ plan, audience, onClose }: Omit<Props, 'open'>) {
  const client = useQueryClient()
  const formId = useId()
  const modules = useQuery({ queryKey: ['billing', 'modules'], queryFn: listModules })
  const [name, setName] = useState(plan?.name ?? '')
  const [description, setDescription] = useState(plan?.description ?? '')
  const [status, setStatus] = useState<Plan['status']>(plan?.status ?? 'active')
  const [trialDays, setTrialDays] = useState(String(plan?.trial_days ?? 0))
  const [prices, setPrices] = useState<Record<Cycle, string>>({
    monthly: centsToField(plan?.prices.monthly),
    quarterly: centsToField(plan?.prices.quarterly),
    yearly: centsToField(plan?.prices.yearly),
  })
  const [limits, setLimits] = useState<Record<string, string>>(
    Object.fromEntries(LIMIT_FIELDS[audience].map(({ key }) => [key, limitField(plan?.limits[key] ?? null)])),
  )
  const [selected, setSelected] = useState<string[]>(plan?.modules ?? [])
  const [errors, setErrors] = useState<Record<string, string>>({})

  const parsedPrices = Object.fromEntries(CYCLES.map(({ value }) => [value, parseMoney(prices[value])])) as Record<Cycle, number | null>
  const invalidPrice = Object.values(parsedPrices).some((v) => Number.isNaN(v))

  const mutation = useMutation({
    mutationFn: () => {
      const input = {
        name: name.trim(),
        description: description.trim() || null,
        status,
        trial_days: Number(trialDays) || 0,
        prices: parsedPrices,
        limits: Object.fromEntries(Object.entries(limits).map(([k, v]) => [k, parseLimit(v)])),
        modules: selected,
      }
      return plan ? updatePlan(plan.id, input) : createPlan(input)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['billing', 'plans'] })
      toast.success(plan ? 'Plano atualizado' : 'Plano criado', plan ? 'Assinaturas existentes mantêm o valor contratado.' : undefined)
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k.split('.')[0]!, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={plan ? 'Editar plano' : 'Novo plano'}
      size="lg"
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button type="submit" form={formId} variant="primary" loading={mutation.isPending} disabled={name.trim() === '' || invalidPrice}>
            Salvar
          </Button>
        </>
      }
    >
      <form
        id={formId}
        noValidate
        className="flex flex-col gap-5"
        onSubmit={(e) => {
          e.preventDefault()
          setErrors({})
          mutation.mutate()
        }}
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Nome do plano" value={name} error={errors.name} onChange={(e) => setName(e.target.value)} />
          <TextField label="Descrição" value={description} error={errors.description} onChange={(e) => setDescription(e.target.value)} />
          <TextField label="Dias de teste grátis" inputMode="numeric" value={trialDays} hint="0 = sem teste grátis" error={errors.trial_days} onChange={(e) => setTrialDays(e.target.value.replace(/\D/g, ''))} />
          {plan && (
            <SelectField label="Situação" value={status} onChange={(e) => setStatus(e.target.value as Plan['status'])} options={[{ value: 'active', label: 'Ativo (disponível para assinar)' }, { value: 'archived', label: 'Arquivado (não aceita novas assinaturas)' }]} />
          )}
        </div>

        <fieldset className="grid gap-4 sm:grid-cols-3">
          <legend className="mb-2 text-sm font-medium">Preços (deixe vazio o ciclo que não for oferecido)</legend>
          {CYCLES.map(({ value, label }) => (
            <TextField
              key={value}
              label={`${label} (R$)`}
              inputMode="decimal"
              placeholder="0,00"
              value={prices[value]}
              error={Number.isNaN(parsedPrices[value]) ? 'Use o formato 99,90.' : undefined}
              onChange={(e) => setPrices((p) => ({ ...p, [value]: e.target.value }))}
            />
          ))}
          {errors.prices && (
            <p role="alert" className="text-xs text-danger sm:col-span-3">
              {errors.prices}
            </p>
          )}
        </fieldset>

        <fieldset className="grid gap-4 sm:grid-cols-3">
          <legend className="mb-2 text-sm font-medium">Limites (vazio = sem limite)</legend>
          {LIMIT_FIELDS[audience].map(({ key, label }) => (
            <TextField key={key} label={label} inputMode="numeric" value={limits[key] ?? ''} onChange={(e) => setLimits((l) => ({ ...l, [key]: e.target.value.replace(/\D/g, '') }))} />
          ))}
        </fieldset>

        <fieldset className="flex flex-col gap-2">
          <legend className="mb-1 text-sm font-medium">Módulos incluídos</legend>
          {modules.data?.length === 0 && <p className="text-sm text-muted">Nenhum módulo disponível: o seu plano não libera módulos para revenda.</p>}
          <div className="grid gap-2 sm:grid-cols-2">
            {modules.data?.map((m) => (
              <CheckboxField key={m.code} label={m.name} checked={selected.includes(m.code)} onChange={(e) => setSelected((s) => (e.target.checked ? [...s, m.code] : s.filter((c) => c !== m.code)))} />
            ))}
          </div>
          {errors.modules && (
            <p role="alert" className="text-xs text-danger">
              {errors.modules}
            </p>
          )}
        </fieldset>
      </form>
    </Modal>
  )
}
