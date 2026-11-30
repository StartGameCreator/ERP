import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { listSessions, revokeOtherSessions, revokeSession } from './api'
import type { BrowserSession } from './api'

function browserName(agent: string): string {
  if (/Edg\//.test(agent)) return 'Microsoft Edge'
  if (/OPR\/|Opera/.test(agent)) return 'Opera'
  if (/Firefox\//.test(agent)) return 'Firefox'
  if (/Chrome\//.test(agent)) return 'Google Chrome'
  if (/Safari\//.test(agent)) return 'Safari'
  return agent ? 'Navegador' : 'Desconhecido'
}

const fmt = (iso: string) => new Date(iso).toLocaleString('pt-BR')

export function SessionsPanel() {
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['sessions'], queryFn: listSessions })
  const [target, setTarget] = useState<BrowserSession | null>(null)
  const [confirmAll, setConfirmAll] = useState(false)
  const refresh = () => client.invalidateQueries({ queryKey: ['sessions'] })
  const onError = (e: unknown) => toast.error('Não foi possível concluir', toApiError(e).message)

  const revoke = useMutation({
    mutationFn: (ref: string) => revokeSession(ref),
    onSuccess: () => {
      setTarget(null)
      toast.success('Sessão encerrada')
      return refresh()
    },
    onError,
  })
  const revokeOthers = useMutation({
    mutationFn: revokeOtherSessions,
    onSuccess: (count) => {
      setConfirmAll(false)
      toast.success('Sessões encerradas', `${count} sessão(ões) encerrada(s).`)
      return refresh()
    },
    onError,
  })

  const columns: Column<BrowserSession>[] = [
    { key: 'browser', header: 'Navegador', render: (s) => (s.current ? `${browserName(s.agent)} (esta sessão)` : browserName(s.agent)) },
    { key: 'ip', header: 'IP', render: (s) => s.ip ?? '—' },
    { key: 'since', header: 'Iniciada em', render: (s) => fmt(s.created_at) },
    {
      key: 'action',
      header: 'Ação',
      render: (s) =>
        s.current ? (
          '—'
        ) : (
          <Button size="sm" variant="ghost" onClick={() => setTarget(s)}>
            Encerrar
          </Button>
        ),
    },
  ]

  return (
    <div className="flex flex-col gap-3">
      <DataTable
        caption="Sessões do navegador"
        columns={columns}
        rows={query.data}
        getRowKey={(s) => s.ref}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhuma sessão registrada"
        emptyDescription="Sessões iniciadas antes desta atualização podem não aparecer aqui."
      />
      {query.data && query.data.filter((s) => !s.current).length > 0 && (
        <div>
          <Button variant="danger" onClick={() => setConfirmAll(true)}>
            Encerrar as outras sessões
          </Button>
        </div>
      )}
      <ConfirmationDialog
        open={target !== null}
        title="Encerrar sessão"
        description={`A sessão em ${target ? browserName(target.agent) : ''} (IP ${target?.ip ?? '—'}) será encerrada imediatamente.`}
        confirmLabel="Encerrar sessão"
        danger
        loading={revoke.isPending}
        onConfirm={() => target && revoke.mutate(target.ref)}
        onCancel={() => setTarget(null)}
      />
      <ConfirmationDialog
        open={confirmAll}
        title="Encerrar outras sessões"
        description="Todas as sessões de navegador, exceto esta, serão encerradas."
        confirmLabel="Encerrar todas"
        danger
        loading={revokeOthers.isPending}
        onConfirm={() => revokeOthers.mutate()}
        onCancel={() => setConfirmAll(false)}
      />
    </div>
  )
}
