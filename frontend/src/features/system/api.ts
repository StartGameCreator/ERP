import { request } from '../../lib/api'

export type HealthLevel = 'operational' | 'degraded' | 'down' | 'disabled' | 'unknown'

export interface Percentish {
  percent: number | null
  status?: HealthLevel
}

export interface HostInfo {
  available: boolean
  reason?: string
  hostname?: string | null
  os?: string | null
  kernel?: string | null
  virtualization?: string | null
  uptime_seconds?: number | null
  cpu?: Percentish & { cores: number | null; load: { '1m': number; '5m': number; '15m': number } | null; model: string | null }
  memory?: (Percentish & { total_bytes: number; used_bytes: number; available_bytes: number; swap_total_bytes: number; swap_used_bytes: number }) | null
  disk?: (Percentish & { path: string; total_bytes: number; used_bytes: number; free_bytes: number }) | null
  network?: { rx_bytes_per_sec: number; tx_bytes_per_sec: number; rx_total_bytes: number; tx_total_bytes: number } | null
}

export interface ServiceCheck {
  key: string
  name: string
  status: HealthLevel
  message: string
  metrics: { label: string; value: string }[]
}

export interface ContainerItem {
  id: string
  name: string
  image: string
  service: string | null
  project: string | null
  state: string
  status: string
  running: boolean
  health: 'healthy' | 'unhealthy' | 'starting' | null
  created_at: string | null
  ports: string[]
  cpu_percent: number | null
  memory_bytes: number | null
  memory_limit_bytes: number | null
  memory_percent: number | null
}

export interface ContainersInfo {
  available: boolean
  reason: string | null
  engine?: { version: string; api: string } | null
  items: ContainerItem[]
  summary: { total: number; running: number; stopped: number; unhealthy: number; memory_bytes: number } | null
}

export interface ProjectInfo {
  name: string
  environment: string
  debug: boolean
  laravel: string
  php: string
  database: string
  queue: string
  cache: string
  session: string
  timezone: string
  url: string
  opcache: boolean
  config_cached: boolean
  routes_cached: boolean
  maintenance: boolean
  migrations: { applied: number; pending: number } | null
  php_memory_limit: string | null
  extensions: string[]
}

export interface HealthReport {
  status: { level: 'operational' | 'degraded' | 'down'; issues: { severity: HealthLevel; message: string }[] }
  collected_at: string
  host: HostInfo
  services: ServiceCheck[]
  containers: ContainersInfo
  project: ProjectInfo
  logs: { errors: number; warnings: number }
}

export const LOG_LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as const
export type LogLevel = (typeof LOG_LEVELS)[number]

export interface LogEntry {
  id: string
  time: string | null
  env: string
  level: LogLevel
  message: string
  context: string | null
}

export interface LogsResult {
  file: string | null
  size_bytes: number
  truncated: boolean
  entries: LogEntry[]
  counts: Partial<Record<LogLevel, number>>
}

export interface LogFilters {
  level?: LogLevel | ''
  search?: string
  limit?: number
}

export interface ContainerLogLine {
  time: string | null
  stream: 'stdout' | 'stderr'
  message: string
}

export async function getHealth(): Promise<HealthReport> {
  const { data } = await request<HealthReport>({ method: 'get', url: '/system/health' })
  return data
}

export async function getLogs(filters: LogFilters): Promise<LogsResult> {
  const params = Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== ''))
  const { data } = await request<LogsResult>({ method: 'get', url: '/system/logs', params })
  return data
}

export async function getContainerLogs(id: string, tail = 300): Promise<ContainerLogLine[]> {
  const { data } = await request<{ container: string; lines: ContainerLogLine[] }>({
    method: 'get',
    url: `/system/containers/${encodeURIComponent(id)}/logs`,
    params: { tail },
  })
  return data.lines
}
