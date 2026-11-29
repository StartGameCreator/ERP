import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { listAccounts } from '../../features/finance/api'
import { TerminalsSection } from '../../features/payments/TerminalsSection'
import { checkPaymentAccount, getPaymentAccount, METHOD_LABELS, savePaymentAccount } from '../../features/payments/api'
import type { AccountMethod, PaymentAccountState } from '../../features/payments/api'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'

function AccountForm({ state }: { state: PaymentAccountState }) {
  const client = useQueryClient()
  const a = state.account
  const tenant = state.owner === 'tenant'
  const finance = useQuery({ queryKey: ['finance', 'accounts'], queryFn: listAccounts, enabled: tenant })
  const [d, setD] = useState({
    environment: a?.environment ?? 'sandbox', access_token: '', public_key: a?.public_key ?? '', webhook_secret: '',
    financial_account_id: a?.financial_account_id ?? '', boleto_days: String(a?.boleto_days ?? 3), pix_hours: String(Math.round((a?.pix_minutes ?? 1440) / 60)),
    active: a?.active ?? true,
  })
  const [methods, setMethods] = useState<AccountMethod[]>(a?.methods ?? ['pix', 'boleto', 'card_link'])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: keyof typeof d, v: string | boolean) => setD((s) => ({ ...s, [k]: v }))
  const done = (s: PaymentAccountState) => {
    client.setQueryData(['payments', 'account'], s)
    setD((x) => ({ ...x, access_token: '', webhook_secret: '' }))
    if (s.account?.last_check?.status === 'ok') toast.success('Conta salva e conectada', s.account.last_check.message)
    else toast.error('Conta salva, mas a conexão falhou', s.account?.last_check?.message ?? '')
  }
  const save = useMutation({
    mutationFn: () => savePaymentAccount({
      environment: d.environment as 'sandbox' | 'production', public_key: d.public_key.trim() || null, methods, boleto_days: Number(d.boleto_days),
      pix_minutes: Number(d.pix_hours) * 60, active: d.active,
      ...(d.access_token.trim() ? { access_token: d.access_token.trim() } : {}), ...(d.webhook_secret.trim() ? { webhook_secret: d.webhook_secret.trim() } : {}),
      ...(tenant ? { financial_account_id: d.financial_account_id || null } : {}),
    }),
    onSuccess: (s) => { setErrors({}); done(s) },
    onError: (e: unknown) => {
      setErrors(Object.fromEntries(Object.entries(toApiError(e).details).map(([k, v]) => [k, v[0] ?? ''])))
      toast.error('Não foi possível salvar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
    },
  })
  const check = useMutation({ mutationFn: checkPaymentAccount, onSuccess: done, onError: (e: unknown) => toast.error('Não foi possível testar', toApiError(e).message) })
  const toggle = (m: AccountMethod, on: boolean) => setMethods((list) => (on ? [...new Set([...list, m])] : list.filter((x) => x !== m)))

  return (
    <div className="flex max-w-3xl flex-col gap-6">
      {a?.last_check && (
        <p role="status" className={`rounded-ctl p-3 text-sm ${a.last_check.status === 'ok' ? 'bg-success-soft' : 'bg-danger-soft'}`}>
          <Badge tone={a.last_check.status === 'ok' ? 'success' : 'danger'}>{a.last_check.status === 'ok' ? 'Conectado' : 'Falha na conexão'}</Badge> {a.last_check.message}
        </p>
      )}
      <Section title="Credenciais do Mercado Pago" description="No painel do Mercado Pago: Suas integrações → sua aplicação → Credenciais. Use as de teste até validar tudo.">
        <form noValidate className="grid gap-4 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
          <SelectField label="Ambiente" value={d.environment} onChange={(e) => set('environment', e.target.value)}
            options={[{ value: 'sandbox', label: 'Testes (sandbox)' }, { value: 'production', label: 'Produção (dinheiro real)' }]} />
          <TextField label="Public key" value={d.public_key} error={errors.public_key} onChange={(e) => set('public_key', e.target.value)} />
          <TextField label={a?.has_access_token ? 'Access token (vazio = manter o atual)' : 'Access token'} type="password" autoComplete="off" value={d.access_token}
            error={errors.access_token} onChange={(e) => set('access_token', e.target.value)} />
          <TextField label={a?.has_webhook_secret ? 'Chave secreta do webhook (vazio = manter)' : 'Chave secreta do webhook'} type="password" autoComplete="off" value={d.webhook_secret}
            error={errors.webhook_secret} onChange={(e) => set('webhook_secret', e.target.value)} hint="Em Webhooks → Configurar notificações; confere que o aviso veio do Mercado Pago." />
          {tenant && (
            <SelectField label="Conta financeira dos recebimentos" value={d.financial_account_id} error={errors.financial_account_id} onChange={(e) => set('financial_account_id', e.target.value)}
              options={[{ value: '', label: 'Selecione' }, ...(finance.data ?? []).filter((x) => x.type !== 'cash').map((x) => ({ value: x.id, label: x.name }))]} />
          )}
          <fieldset className="flex flex-col gap-2 sm:col-span-2">
            <legend className="mb-1 text-sm font-medium">Meios de pagamento oferecidos</legend>
            {errors.methods && <p role="alert" className="text-xs text-danger">{errors.methods}</p>}
            {(Object.keys(METHOD_LABELS) as AccountMethod[]).map((m) => <CheckboxField key={m} label={METHOD_LABELS[m]} checked={methods.includes(m)} onChange={(e) => toggle(m, e.target.checked)} />)}
          </fieldset>
          <TextField label="Validade do Pix (horas)" inputMode="numeric" value={d.pix_hours} error={errors.pix_minutes} onChange={(e) => set('pix_hours', e.target.value)} />
          <TextField label="Prazo do boleto (dias)" inputMode="numeric" hint="Quando o título já venceu" value={d.boleto_days} error={errors.boleto_days} onChange={(e) => set('boleto_days', e.target.value)} />
          <CheckboxField label="Conta ativa" checked={d.active} onChange={(e) => set('active', e.target.checked)} />
          <div className="flex flex-wrap gap-2 sm:col-span-2">
            <Button type="submit" variant="primary" loading={save.isPending}>Salvar e testar</Button>
            {a && <Button loading={check.isPending} onClick={() => check.mutate()}>Testar conexão</Button>}
          </div>
        </form>
      </Section>
      {a && (
        <Section title="Aviso de pagamento (webhook)" description="Cadastre este endereço no painel do Mercado Pago (Webhooks, evento Pagamentos). Sem ele, o sistema confere as cobranças sozinho a cada poucos minutos.">
          <code className="block break-all rounded-ctl bg-surface-2 p-3 text-xs" data-testid="webhook-url">{a.webhook_url}</code>
        </Section>
      )}
    </div>
  )
}

/** Conta de recebimento (Mercado Pago): onde caem os pagamentos das cobranças geradas pelo sistema. */
export default function PaymentAccountPage() {
  const query = useQuery({ queryKey: ['payments', 'account'], queryFn: getPaymentAccount })
  const owner = query.data?.owner
  return (
    <>
      <PageHeader title="Pagamentos" description={owner === 'tenant' ? 'Receba as contas dos seus clientes por Pix, boleto ou cartão, com baixa automática.'
        : 'Receba as faturas dos seus clientes por Pix, boleto ou cartão, com baixa automática.'} breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Pagamentos' }]} />
      {query.isLoading ? <LoadingState /> : query.isError || !query.data ? <ErrorState onRetry={() => void query.refetch()} /> : (
        <div className="flex flex-col gap-6">
          <AccountForm state={query.data} />
          {owner === 'tenant' && query.data.account?.has_access_token && <div className="max-w-3xl"><TerminalsSection /></div>}
        </div>
      )}
    </>
  )
}
