import { Bell } from 'lucide-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { listNotifications, markAllRead, markRead } from '../../features/notifications/api'
import { Button } from '../ui/Button'
import { Popover } from '../ui/Popover'
import { EmptyState, ErrorState, LoadingState } from '../ui/States'

export function NotificationsMenu() {
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['notifications'], queryFn: listNotifications, refetchInterval: 60_000 })
  const refresh = () => client.invalidateQueries({ queryKey: ['notifications'] })
  const readAll = useMutation({ mutationFn: markAllRead, onSuccess: refresh })
  const readOne = useMutation({ mutationFn: markRead, onSuccess: refresh })
  const unread = query.data?.unread ?? 0

  return (
    <Popover
      label={unread > 0 ? `Notificações (${unread} não lidas)` : 'Notificações'}
      buttonClassName="relative size-10 justify-center"
      panelClassName="w-80 max-w-[calc(100vw-2rem)]"
      button={
        <>
          <Bell className="size-5" aria-hidden="true" />
          {unread > 0 && (
            <span className="absolute right-1 top-1 inline-flex min-w-4 items-center justify-center rounded-full bg-danger px-1 text-[10px] font-semibold leading-4 text-white">
              {unread > 9 ? '9+' : unread}
            </span>
          )}
        </>
      }
    >
      {() => (
        <div className="flex flex-col">
          <div className="flex items-center justify-between border-b border-line px-4 py-3">
            <h2 className="text-sm font-semibold">Notificações</h2>
            <Button size="sm" variant="ghost" disabled={unread === 0} loading={readAll.isPending} onClick={() => readAll.mutate()}>
              Marcar todas como lidas
            </Button>
          </div>
          <div className="max-h-80 overflow-y-auto">
            {query.isPending && <LoadingState label="Carregando…" />}
            {query.isError && <ErrorState message="Não foi possível carregar as notificações." onRetry={() => void query.refetch()} />}
            {query.data && query.data.items.length === 0 && (
              <EmptyState title="Sem notificações" description="Você está em dia." />
            )}
            {query.data && query.data.items.length > 0 && (
              <ul>
                {query.data.items.map((n) => (
                  <li key={n.id} className="border-b border-line last:border-0">
                    <button
                      type="button"
                      onClick={() => !n.read_at && readOne.mutate(n.id)}
                      className="flex w-full flex-col gap-0.5 px-4 py-3 text-left hover:bg-surface-2"
                    >
                      <span className={n.read_at ? 'text-sm text-muted' : 'text-sm font-medium'}>
                        {n.data.title ?? n.type}
                      </span>
                      {n.data.message && <span className="text-xs text-muted">{n.data.message}</span>}
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
    </Popover>
  )
}
