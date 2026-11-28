import { request } from '../../lib/api'

export interface NotificationItem {
  id: string
  type: string
  data: { title?: string; message?: string } & Record<string, unknown>
  read_at: string | null
  created_at: string | null
}

export async function listNotifications(): Promise<{ items: NotificationItem[]; unread: number }> {
  const { data, meta } = await request<NotificationItem[]>({ method: 'get', url: '/me/notifications' })
  return { items: data, unread: meta.unread ?? 0 }
}

export async function markRead(id: string): Promise<void> {
  await request({ method: 'post', url: `/me/notifications/${id}/read` })
}

export async function markAllRead(): Promise<void> {
  await request({ method: 'post', url: '/me/notifications/read-all' })
}
