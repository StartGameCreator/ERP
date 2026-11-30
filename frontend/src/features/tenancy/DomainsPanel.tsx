import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { CheckboxField, TextField } from '../../components/ui/FormField'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { createDomain, deleteDomain, listDomains, updateDomain, verifyDomain } from './api'
import type { Domain } from './types'

/** Registro DNS que comprova a posse do domínio, com botão de copiar. */
function DnsInstructions({ record }: { record: NonNullable<Domain['verification']> }) {
  const copy = (text: string) => {
    void navigator.clipboard?.writeText(text).then(() => toast.success('Copiado'))
  }
  return (
    <dl className="mt-2 grid gap-1 rounded-ctl bg-surface-2 p-2 text-xs sm:grid-cols-[auto_1fr_auto] sm:items-center sm:gap-x-3">
      <dt className="text-muted">Tipo</dt>
      <dd className="font-mono sm:col-span-2">{record.type}</dd>
      <dt className="text-muted">Nome</dt>
      <dd className="break-all font-mono">{record.name}</dd>
      <button type="button" className="text-left text-accent hover:underline" onClick={() => copy(record.name)} aria-label="Copiar nome do registro">
        Copiar
      </button>
      <dt className="text-muted">Valor</dt>
      <dd className="break-all font-mono">{record.value}</dd>
      <button type="button" className="text-left text-accent hover:underline" onClick={() => copy(record.value)} aria-label="Copiar valor do registro">
        Copiar
      </button>
    </dl>
  )
}

/**
 * Domínios do revendedor. Só domínio verificado identifica a marca. A posse é comprovada por um
 * registro DNS TXT (conferido em "Verificar agora" e a cada hora); a plataforma também pode marcar manualmente.
 */
export function DomainsPanel({ resellerId, isPlatform }: { resellerId: string; isPlatform: boolean }) {
  const client = useQueryClient()
  const key = ['domains', resellerId]
  const query = useQuery({ queryKey: key, queryFn: () => listDomains(resellerId) })
  const [hostname, setHostname] = useState('')
  const [primary, setPrimary] = useState(false)
  const [error, setError] = useState<string | undefined>()
  const [removing, setRemoving] = useState<Domain | null>(null)
  const refresh = () => void client.invalidateQueries({ queryKey: key })
  const onError = (e: unknown) => toast.error('Não foi possível concluir', toApiError(e).message)

  const add = useMutation({
    mutationFn: () => createDomain(resellerId, { hostname: hostname.trim(), is_primary: primary }),
    onSuccess: () => {
      setHostname('')
      setPrimary(false)
      setError(undefined)
      refresh()
      toast.success('Domínio cadastrado', 'Crie o registro DNS indicado e clique em “Verificar agora”.')
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      if (apiError.code === 'VALIDATION_ERROR') setError(apiError.details.hostname?.[0] ?? apiError.message)
      else onError(e)
    },
  })
  const verify = useMutation({
    mutationFn: (d: Domain) => verifyDomain(resellerId, d.id),
    onSuccess: (d) => {
      refresh()
      toast.success('Domínio verificado', `${d.hostname} já abre o sistema com a sua marca.`)
    },
    onError: (e: unknown) => {
      refresh()
      toast.error('Ainda não verificado', toApiError(e).message)
    },
  })
  const patch = useMutation({ mutationFn: (v: { id: string; is_primary?: boolean; verified?: boolean }) => updateDomain(resellerId, v.id, v), onSuccess: refresh, onError })
  const remove = useMutation({
    mutationFn: (d: Domain) => deleteDomain(resellerId, d.id),
    onSuccess: () => {
      setRemoving(null)
      refresh()
    },
    onError,
  })

  const columns: Column<Domain>[] = [
    {
      key: 'host',
      header: 'Domínio',
      render: (d) => (
        <div className="flex items-center gap-2">
          <span className="font-medium">{d.hostname}</span>
          {d.is_primary && <Badge tone="accent">Principal</Badge>}
        </div>
      ),
    },
    {
      key: 'dns',
      header: 'Registro DNS',
      className: 'px-4 py-3 align-top',
      render: (d) =>
        d.verification ? (
          <div className="max-w-md">
            <p className="text-xs text-muted">Crie este registro no provedor do domínio:</p>
            <DnsInstructions record={d.verification} />
          </div>
        ) : (
          <span className="text-xs text-muted">—</span>
        ),
    },
    { key: 'status', header: 'Situação', render: (d) => (d.verified ? <Badge tone="success">Verificado</Badge> : <Badge tone="warning">Aguardando verificação</Badge>) },
    {
      key: 'actions',
      header: 'Ações',
      render: (d) => (
        <div className="flex flex-wrap gap-2">
          {!d.is_primary && (
            <Button size="sm" onClick={() => patch.mutate({ id: d.id, is_primary: true })}>
              Tornar principal
            </Button>
          )}
          {!d.verified && (
            <Button size="sm" variant="primary" loading={verify.isPending && verify.variables?.id === d.id} onClick={() => verify.mutate(d)}>
              Verificar agora
            </Button>
          )}
          {isPlatform && (
            <Button size="sm" onClick={() => patch.mutate({ id: d.id, verified: !d.verified })}>
              {d.verified ? 'Revogar verificação' : 'Marcar como verificado'}
            </Button>
          )}
          <Button size="sm" variant="ghost" onClick={() => setRemoving(d)} aria-label={`Remover ${d.hostname}`}>
            Remover
          </Button>
        </div>
      ),
    },
  ]

  return (
    <div className="flex flex-col gap-4">
      <form
        noValidate
        className="grid gap-3 sm:grid-cols-[1fr_auto_auto] sm:items-end"
        onSubmit={(e) => {
          e.preventDefault()
          add.mutate()
        }}
      >
        <TextField label="Novo domínio" placeholder="erp.suaempresa.com.br" value={hostname} error={error} onChange={(e) => setHostname(e.target.value)} />
        <div className="flex h-10 items-center">
          <CheckboxField label="Principal" checked={primary} onChange={(e) => setPrimary(e.target.checked)} />
        </div>
        <Button type="submit" variant="primary" loading={add.isPending} disabled={hostname.trim() === ''}>
          Adicionar
        </Button>
      </form>
      <DataTable
        caption="Domínios"
        columns={columns}
        rows={query.data}
        getRowKey={(d) => d.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum domínio cadastrado"
        emptyDescription="Sem domínio próprio, o sistema usa a marca padrão da plataforma."
      />
      <ConfirmationDialog
        open={removing !== null}
        title="Remover domínio"
        description={`O endereço ${removing?.hostname ?? ''} deixará de abrir o sistema com a sua marca.`}
        confirmLabel="Remover"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
        onCancel={() => setRemoving(null)}
      />
    </div>
  )
}
