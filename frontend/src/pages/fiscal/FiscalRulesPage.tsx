import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { copyOfRule, deleteRule, listOperations, listRules, TAX_LABELS } from '../../features/fiscal/api'
import type { FiscalRule, Source, Tax } from '../../features/fiscal/api'
import { ParametersSection } from '../../features/fiscal/ParametersSection'
import { RuleFormModal } from '../../features/fiscal/RuleFormModal'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const CONDITION_LABELS: Record<string, (v: unknown) => string> = {
  operation_kind: (v) => `operação ${String(v)}`,
  issuer_regime: (v) => `regime ${String(v)}`,
  uf_origin: (v) => `de ${String(v)}`,
  uf_destination: (v) => `para ${String(v)}`,
  scope: (v) => (v === 'state' ? 'interna' : 'interestadual'),
  recipient_type: (v) => ({ contributor: 'contribuinte', exempt: 'isento', non_contributor: 'não contribuinte' })[String(v)] ?? String(v),
  final_consumer: (v) => (v ? 'consumidor final' : 'não consumidor final'),
  ncm_prefix: (v) => `NCM ${String(v)}…`,
  cest: (v) => `CEST ${String(v)}`,
  product_origin: (v) => `origem ${String(v)}`,
  item_nature: (v) => (v === 'production' ? 'produção própria' : 'revenda'),
  product_id: () => 'produto específico',
}

const conditions = (r: FiscalRule) =>
  Object.entries(CONDITION_LABELS).filter(([k]) => r[k as keyof FiscalRule] !== null && r[k as keyof FiscalRule] !== undefined)
    .map(([k, label]) => (k === 'operation_kind' && r.operation_name ? `natureza ${r.operation_name}` : label(r[k as keyof FiscalRule])))
    .join(' · ') || 'Sempre'

const summary = (r: FiscalRule) => Object.entries(r.result).map(([k, v]) => `${k}: ${String(v)}`).join(' · ')

/** Regras fiscais: as da plataforma (base GO/DF) e as exceções da empresa, que vencem as da plataforma. */
export default function FiscalRulesPage() {
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'fiscal.manage')
  const isPlatform = user?.tenant_id === null && user?.reseller_id === null
  const client = useQueryClient()
  const [tax, setTax] = useState<Tax>('icms')
  const [source, setSource] = useState<'' | Source>('')
  const [editing, setEditing] = useState<{ rule: FiscalRule | null; readOnly: boolean } | null>(null)
  const [removing, setRemoving] = useState<FiscalRule | null>(null)
  const rules = useQuery({ queryKey: ['fiscal', 'rules', tax, source], queryFn: () => listRules({ tax, source: source || undefined }) })
  const operations = useQuery({ queryKey: ['fiscal', 'operations'], queryFn: listOperations })
  const remove = useMutation({
    mutationFn: (id: string) => deleteRule(id),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['fiscal', 'rules'] }); toast.success('Regra excluída'); setRemoving(null) },
    onError: (e: unknown) => toast.error('Não foi possível excluir', toApiError(e).message),
  })
  const ownsRule = (r: FiscalRule) => (isPlatform ? r.source === 'platform' : r.source === 'company')

  const columns: Column<FiscalRule>[] = [
    { key: 'name', header: 'Regra', render: (r) => <span className="font-medium">{r.name}</span> },
    { key: 'when', header: 'Quando', render: (r) => <span className="text-sm">{conditions(r)}</span> },
    { key: 'result', header: 'Resultado', render: (r) => <span className="text-sm">{summary(r)}</span> },
    { key: 'validity', header: 'Vigência', render: (r) => `${new Date(`${r.valid_from}T12:00:00`).toLocaleDateString('pt-BR')}${r.valid_until ? ` a ${new Date(`${r.valid_until}T12:00:00`).toLocaleDateString('pt-BR')}` : ''}` },
    {
      key: 'status', header: 'Situação', render: (r) => (
        <span className="flex flex-wrap gap-1">
          <Badge tone={r.source === 'company' ? 'accent' : 'neutral'}>{r.source === 'company' ? 'Empresa' : 'Plataforma'}</Badge>
          <Badge tone={r.validated ? 'success' : 'warning'}>{r.validated ? 'Conferida' : 'A conferir'}</Badge>
          {!r.active && <Badge tone="danger">Inativa</Badge>}
        </span>
      ),
    },
    {
      key: 'actions', header: 'Ações', render: (r) => (
        <span className="flex gap-2">
          <Button size="sm" aria-label={`Abrir ${r.name}`} onClick={() => setEditing({ rule: r, readOnly: !canManage || !ownsRule(r) })}>{canManage && ownsRule(r) ? 'Editar' : 'Ver'}</Button>
          {canManage && ownsRule(r) && <Button size="sm" variant="danger" aria-label={`Excluir ${r.name}`} onClick={() => setRemoving(r)}>Excluir</Button>}
        </span>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Regras fiscais"
        description="Para cada tributo vale a regra mais específica; a regra da empresa vence a da plataforma. Empate é apontado como erro."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Regras fiscais' }]}
        actions={canManage && <Button variant="primary" onClick={() => setEditing({ rule: null, readOnly: false })}>Nova regra</Button>}
      />
      <div className="mb-4 grid max-w-xl gap-4 sm:grid-cols-2">
        <SelectField label="Tributo" value={tax} onChange={(e) => setTax(e.target.value as Tax)} options={Object.entries(TAX_LABELS).map(([value, label]) => ({ value, label }))} />
        {!isPlatform && <SelectField label="Origem da regra" value={source} onChange={(e) => setSource(e.target.value as '' | Source)} options={[{ value: '', label: 'Plataforma e empresa' }, { value: 'platform', label: 'Só da plataforma' }, { value: 'company', label: 'Só da empresa' }]} />}
      </div>
      <DataTable
        caption={`Regras de ${TAX_LABELS[tax]}`}
        columns={columns}
        rows={rules.data}
        getRowKey={(r) => r.id}
        loading={rules.isLoading}
        error={rules.isError ? 'Não foi possível carregar as regras.' : null}
        onRetry={() => void rules.refetch()}
        emptyTitle="Nenhuma regra"
        emptyDescription="Sem regra, o simulador aponta o que falta configurar."
      />
      {isPlatform && <div className="mt-6"><ParametersSection canEdit /></div>}
      {editing && operations.data && (
        <RuleFormModal
          key={editing.rule?.id ?? `new-${editing.readOnly}`}
          rule={editing.rule}
          tax={editing.rule?.tax ?? tax}
          operations={operations.data.operations}
          kinds={operations.data.kinds}
          readOnly={editing.readOnly}
          onCopy={canManage && !isPlatform && editing.rule ? () => setEditing({ rule: copyOfRule(editing.rule!), readOnly: false }) : undefined}
          onClose={() => setEditing(null)}
        />
      )}
      <ConfirmationDialog
        open={removing !== null}
        title="Excluir regra"
        description={`Excluir a regra "${removing?.name ?? ''}"? Para encerrar um benefício e manter o histórico, prefira informar a data final da vigência.`}
        confirmLabel="Excluir"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing.id)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
