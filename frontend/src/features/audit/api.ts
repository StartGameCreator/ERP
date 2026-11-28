import { request } from '../../lib/api'
import type { Pagination } from '../../lib/types'

export interface AuditLogRow {
  id: string
  occurred_at: string
  event: string
  user_id: string | null
  tenant_id: string | null
  ip_address: string | null
  request_id: string | null
}

export interface AuditFilters {
  event?: string
  from?: string
  to?: string
  page?: number
  per_page?: number
}

export async function listAuditLogs(filters: AuditFilters): Promise<{ rows: AuditLogRow[]; pagination?: Pagination }> {
  const params = Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== ''))
  const { data, meta } = await request<AuditLogRow[]>({ method: 'get', url: '/audit-logs', params })
  return { rows: data, pagination: meta.pagination }
}
