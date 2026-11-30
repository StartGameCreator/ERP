import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { listResellers, listTenants } from '../tenancy/api'
import { CYCLES, changeSubscription, createSubscription, listPlans } from './api'
import type { Cycle, Subscription } from './api'

interface Props {
  open: boolean
  /** Com assinatura: troca de plano/ciclo. Sem: nova assinatura. */
  subscription?: Subscription | null
  audience: 'reseller' | 'tenant'
  onClose: () => void
}

export function SubscribeModal({ open, ...rest }: Props) {
  return open ? <SubscribeForm key={rest.subscription?.id ?? 'new'} {...rest} /> : null
}

function SubscribeForm({ subscription, audience, onClose }: Omit<Props, 'open'>) {
  const client = useQueryClient()
  const formId = useId()
  const editing = Boolean(subscription)
  const [customerId, setCustomerId] = useState(subscription?.customer.id ?? '')
  const [planId, setPlanId] = useState(subscription?.plan.id ?? '')
  const [cycle, setCycle] = useState<Cycle>(subscription?.cycle ?? 'monthly')
  const [errors, setErrors] = useState<Record<string, string>>({})

  const plans = useQuery({ queryKey: ['billing', 'plans', 'active'], queryFn: () => listPlans('active') })
  const customers = useQuery({
    queryKey: ['billing', 'customers', audience],
    enabled: !editing,
    queryFn: async () =>
      audience === 'reseller'
        ? (await listResellers({ per_page: 100 })).rows.map((r) => ({ id: r.id, name: r.name }))
        : (await listTenants({ per_page: 100 })).rows.map((t) => ({ id: t.id, name: t.trade_name || t.legal_name })),
  })
  const plan = plans.data?.find((p) => p.id === planId)
  const cycles = CYCLES.filter(({ value }) => plan?.prices[value] !== undefined)

  const mutation = useMutation({
    mutationFn: () => (subscription ? changeSubscription(subscription.id, { plan_id: planId, cycle }) : createSubscription({ customer_id: customerId, plan_id: planId, cycle })),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['billing'] })
      toast.success(editing ? 'Plano alterado' : 'Assinatura criada', editing ? 'Limites e módulos já valem; o novo valor entra na próxima fatura.' : undefined)
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={editing ? 'Trocar plano' : 'Nova assinatura'}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button type="submit" form={formId} variant="primary" loading={mutation.isPending} disabled={!planId || (!editing && !customerId) || !plan?.prices[cycle]}>
            {editing ? 'Trocar plano' : 'Assinar'}
          </Button>
        </>
      }
    >
      <form
        id={formId}
        noValidate
        className="flex flex-col gap-4"
        onSubmit={(e) => {
          e.preventDefault()
          setErrors({})
          mutation.mutate()
        }}
      >
        {editing ? (
          <p className="text-sm">
            Cliente: <strong>{subscription?.customer.name}</strong>
          </p>
        ) : (
          <SelectField
            label={audience === 'reseller' ? 'Revendedor' : 'Empresa'}
            value={customerId}
            error={errors.customer_id}
            onChange={(e) => setCustomerId(e.target.value)}
            options={[{ value: '', label: customers.isPending ? 'Carregando…' : 'Selecione' }, ...(customers.data ?? []).map((c) => ({ value: c.id, label: c.name }))]}
          />
        )}
        <SelectField
          label="Plano"
          value={planId}
          error={errors.plan_id}
          onChange={(e) => setPlanId(e.target.value)}
          options={[{ value: '', label: plans.isPending ? 'Carregando…' : 'Selecione' }, ...(plans.data ?? []).map((p) => ({ value: p.id, label: p.trial_days > 0 ? `${p.name} (${p.trial_days} dias grátis)` : p.name }))]}
        />
        <SelectField
          label="Ciclo de cobrança"
          value={cycle}
          error={errors.cycle}
          onChange={(e) => setCycle(e.target.value as Cycle)}
          options={(cycles.length ? cycles : CYCLES).map(({ value, label }) => ({ value, label: plan?.prices[value] !== undefined ? `${label} — ${formatCents(plan.prices[value]!)}` : label }))}
        />
        {!editing && plan && plan.trial_days > 0 && <p className="text-xs text-muted">O teste grátis só vale na primeira assinatura do cliente.</p>}
      </form>
    </Modal>
  )
}
