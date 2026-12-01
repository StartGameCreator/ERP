import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getContainerLogs, getHealth, getLogs } from '../features/system/api'
import type { HealthReport } from '../features/system/api'
import { bytes, percent, uptime } from '../features/system/format'
import SystemHealthPage from './SystemHealthPage'

vi.mock('../features/system/api', async (orig) => ({
  ...(await orig<typeof import('../features/system/api')>()),
  getHealth: vi.fn(),
  getLogs: vi.fn(),
  getContainerLogs: vi.fn(),
}))

const report: HealthReport = {
  status: { level: 'degraded', issues: [{ severity: 'degraded', message: 'Container erp_worker parado (Exited (1))' }] },
  collected_at: '2026-11-30T09:30:12-03:00',
  host: {
    available: true,
    hostname: 'srv2179676',
    os: 'Debian GNU/Linux 13 (trixie)',
    kernel: '6.12.0',
    virtualization: 'KVM / QEMU',
    uptime_seconds: 10 * 86400 + 15 * 3600,
    cpu: { percent: 3.9, status: 'operational', cores: 2, load: { '1m': 0.02, '5m': 0.05, '15m': 0.01 }, model: 'AMD EPYC' },
    memory: { percent: 22, status: 'operational', total_bytes: 8_332_000_000, used_bytes: 1_836_000_000, available_bytes: 6_496_000_000, swap_total_bytes: 0, swap_used_bytes: 0 },
    disk: { percent: 16.1, status: 'operational', path: '/', total_bytes: 105_000_000_000, used_bytes: 17_000_000_000, free_bytes: 88_000_000_000 },
    network: { rx_bytes_per_sec: 307, tx_bytes_per_sec: 14_643, rx_total_bytes: 1, tx_total_bytes: 1 },
  },
  services: [
    { key: 'database', name: 'Banco de dados', status: 'operational', message: 'Conexão ativa (pgsql)', metrics: [{ label: 'Latência', value: '0,1 ms' }, { label: 'Tamanho', value: '59,3 MB' }] },
    { key: 'queue', name: 'Filas', status: 'operational', message: 'Sem falhas registradas', metrics: [{ label: 'Pendentes', value: '0' }] },
  ],
  containers: {
    available: true,
    reason: null,
    engine: { version: '29.0.0', api: '1.52' },
    summary: { total: 2, running: 1, stopped: 1, unhealthy: 0, memory_bytes: 393_000_000 },
    items: [
      { id: 'a1', name: 'erp_app', image: 'erp/app', service: 'app', project: 'erp', state: 'running', status: 'Up 2 hours (healthy)', running: true, health: 'healthy', created_at: null, ports: [], cpu_percent: 1.2, memory_bytes: 393_000_000, memory_limit_bytes: null, memory_percent: null },
      { id: 'b2', name: 'erp_worker', image: 'erp/app', service: 'worker', project: 'erp', state: 'exited', status: 'Exited (1)', running: false, health: null, created_at: null, ports: [], cpu_percent: null, memory_bytes: null, memory_limit_bytes: null, memory_percent: null },
    ],
  },
  project: {
    name: 'IntelbrasTech ERP', environment: 'production', debug: false, laravel: '13.19.0', php: '8.4.28', database: 'pgsql', queue: 'redis', cache: 'redis',
    session: 'redis', timezone: 'America/Sao_Paulo', url: 'https://exemplo.com', opcache: true, config_cached: true, routes_cached: true, maintenance: false,
    migrations: { applied: 89, pending: 0 }, php_memory_limit: '256M', extensions: ['pdo_pgsql', 'redis'],
  },
  logs: { errors: 1, warnings: 0 },
}

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <SystemHealthPage />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('saúde do sistema', () => {
  beforeEach(() => {
    vi.mocked(getHealth).mockReset().mockResolvedValue(report)
    vi.mocked(getLogs).mockReset()
    vi.mocked(getContainerLogs).mockReset()
  })

  it('mostra estado geral, métricas, serviços e alertas', async () => {
    renderPage()
    expect(await screen.findByText('Atenção')).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent('erp_worker parado')
    expect(screen.getByRole('region', { name: 'Banco de dados' })).toHaveTextContent('0,1 ms')
    expect(screen.getByText('Debian GNU/Linux 13 (trixie)')).toBeInTheDocument()
    expect(screen.getByText('89 aplicadas · 0 pendentes')).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /Containers/ })).toHaveTextContent('2')
  })

  it('lista containers e abre os logs de um deles', async () => {
    vi.mocked(getContainerLogs).mockResolvedValue([
      { time: '2026-11-30T12:00:00Z', stream: 'stdout', message: 'servidor iniciado' },
      { time: '2026-11-30T12:00:01Z', stream: 'stderr', message: 'falha DB_PASSWORD=[mascarado]' },
    ])
    const user = userEvent.setup()
    renderPage()
    await user.click(await screen.findByRole('tab', { name: /Containers/ }))

    const row = screen.getByText('erp_worker').closest('tr')!
    expect(within(row).getByText('exited')).toBeInTheDocument()
    await user.click(within(row).getByRole('button', { name: /Logs/ }))

    expect(await screen.findByText('servidor iniciado')).toBeInTheDocument()
    expect(getContainerLogs).toHaveBeenCalledWith('erp_worker', 300)
    await user.click(screen.getByLabelText('Só stderr'))
    expect(screen.queryByText('servidor iniciado')).not.toBeInTheDocument()
  })

  it('separa containers de projetos diferentes na mesma VPS', async () => {
    const other = { ...report.containers.items[0], id: 'c3', name: 'loja_app', project: 'lojanarua' }
    vi.mocked(getHealth).mockResolvedValue({ ...report, containers: { ...report.containers, items: [...report.containers.items, other] } })
    const user = userEvent.setup()
    renderPage()
    await user.click(await screen.findByRole('tab', { name: /Containers/ }))

    await user.selectOptions(screen.getByLabelText('Projeto'), 'lojanarua')
    expect(screen.getByText('loja_app')).toBeInTheDocument()
    expect(screen.queryByText('erp_worker')).not.toBeInTheDocument()
  })

  it('filtra logs do Laravel por nível', async () => {
    vi.mocked(getLogs).mockResolvedValue({
      file: 'laravel.log', size_bytes: 1000, truncated: false, counts: { error: 1 },
      entries: [{ id: '1', time: '2026-11-30T12:00:00Z', env: 'production', level: 'error', message: 'Falha ao conectar', context: '#0 {main}' }],
    })
    const user = userEvent.setup()
    renderPage()
    await user.click(await screen.findByRole('tab', { name: /Logs/ }))
    expect(await screen.findByText('Falha ao conectar')).toBeInTheDocument()

    await user.selectOptions(screen.getByLabelText('Nível mínimo'), 'error')
    expect(vi.mocked(getLogs).mock.lastCall?.[0]).toMatchObject({ level: 'error' })
  })
})

describe('formatação', () => {
  it('formata bytes, percentuais e uptime em pt-BR', () => {
    expect(bytes(1_836_000_000)).toBe('1,7 GB')
    expect(percent(3.94)).toBe('3,9%')
    expect(uptime(10 * 86400 + 15 * 3600)).toBe('10d 15h 0min')
    expect(percent(null)).toBe('—')
  })
})
