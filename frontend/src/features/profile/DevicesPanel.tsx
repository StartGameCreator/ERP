import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { listDevices, revokeDevice, revokeOtherDevices } from './api'
import type { Device } from './api'

const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString('pt-BR') : '—')

export function DevicesPanel() {
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['devices'], queryFn: listDevices })
  const [target, setTarget] = useState<Device | null>(null)
  const [confirmAll, setConfirmAll] = useState(false)
  const refresh = () => client.invalidateQueries({ queryKey: ['devices'] })
  const onError = (e: unknown) => toast.error('Não foi possível concluir', toApiError(e).message)

  const revoke = useMutation({
    mutationFn: (id: number) => revokeDevice(id),
    onSuccess: () => {
      setTarget(null)
      toast.success('Dispositivo desconectado')
      return refresh()
    },
    onError,
  })
  const revokeOthers = useMutation({
    mutationFn: revokeOtherDevices,
    onSuccess: (count) => {
      setConfirmAll(false)
      toast.success('Dispositivos desconectados', `${count} sessão(ões) encerrada(s).`)
      return refresh()
    },
    onError,
  })

  const columns: Column<Device>[] = [
    { key: 'name', header: 'Dispositivo', render: (d) => (d.current ? `${d.name} (este)` : d.name) },
    { key: 'used', header: 'Último uso', render: (d) => fmt(d.last_used_at) },
    { key: 'created', header: 'Conectado em', render: (d) => fmt(d.created_at) },
    {
      key: 'action',
      header: 'Ação',
      render: (d) =>
        d.current ? (
          '—'
        ) : (
          <Button size="sm" variant="ghost" onClick={() => setTarget(d)}>
            Desconectar
          </Button>
        ),
    },
  ]

  return (
    <div className="flex flex-col gap-3">
      <DataTable
        caption="Dispositivos conectados"
        columns={columns}
        rows={query.data}
        getRowKey={(d) => String(d.id)}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum dispositivo de aplicativo conectado"
        emptyDescription="Sessões do navegador não aparecem nesta lista."
      />
      {query.data && query.data.length > 1 && (
        <div>
          <Button variant="danger" onClick={() => setConfirmAll(true)}>
            Desconectar os outros dispositivos
          </Button>
        </div>
      )}
      <ConfirmationDialog
        open={target !== null}
        title="Desconectar dispositivo"
        description={`O dispositivo "${target?.name ?? ''}" perderá o acesso imediatamente.`}
        confirmLabel="Desconectar"
        danger
        loading={revoke.isPending}
        onConfirm={() => target && revoke.mutate(target.id)}
        onCancel={() => setTarget(null)}
      />
      <ConfirmationDialog
        open={confirmAll}
        title="Desconectar outros dispositivos"
        description="Todos os dispositivos, exceto este, serão desconectados."
        confirmLabel="Desconectar todos"
        danger
        loading={revokeOthers.isPending}
        onConfirm={() => revokeOthers.mutate()}
        onCancel={() => setConfirmAll(false)}
      />
    </div>
  )
}
