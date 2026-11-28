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
import { createDomain, deleteDomain, listDomains, updateDomain } from './api'
import type { Domain } from './types'

/**
 * Domínios do revendedor. Só domínio verificado identifica a marca; a verificação é feita
 * pela administração da plataforma (depois de conferir o DNS apontando para o sistema).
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
      toast.success('Domínio cadastrado', isPlatform ? undefined : 'Aguarde a verificação pela administração da plataforma.')
    },
    onError: (e: unknown) => {
      const apiError = toApiError(e)
      if (apiError.code === 'VALIDATION_ERROR') setError(apiError.details.hostname?.[0] ?? apiError.message)
      else onError(e)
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
