import { useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, Pause, Play, RefreshCw, ScrollText } from 'lucide-react'
import { useDeferredValue, useState } from 'react'
import type { ReactNode } from 'react'
import { Button } from '../components/ui/Button'
import { Modal } from '../components/ui/Modal'
import { PageHeader } from '../components/ui/PageHeader'
import { SearchInput } from '../components/ui/SearchInput'
import { EmptyState, ErrorState, LoadingState } from '../components/ui/States'
import { getContainerLogs, getHealth, getLogs, LOG_LEVELS } from '../features/system/api'
import type { ContainerItem, HealthLevel, HealthReport, LogEntry, LogLevel } from '../features/system/api'
import { KeyValues, MetricCard, Panel, ProgressBar, StatusBadge, StatusDot } from '../features/system/components'
import { levelLabel } from '../features/system/labels'
import { bytes, dateTime, percent, rate, uptime } from '../features/system/format'
import { toApiError } from '../lib/api'
import { cn } from '../lib/cn'

const REFRESH_MS = 15_000
type Tab = 'overview' | 'vps' | 'containers' | 'project' | 'logs'

const pctLevel = (s: HealthLevel | undefined): HealthLevel => s ?? 'unknown'

export default function SystemHealthPage() {
  const client = useQueryClient()
  const [tab, setTab] = useState<Tab>('overview')
  const [live, setLive] = useState(true)
  const health = useQuery({
    queryKey: ['system', 'health'],
    queryFn: getHealth,
    refetchInterval: live ? REFRESH_MS : false,
    refetchIntervalInBackground: false,
  })

  const refresh = () => void client.invalidateQueries({ queryKey: ['system'] })
  const data = health.data

  return (
    <>
      <PageHeader
        title="Saúde do sistema"
        description="Servidor, serviços, containers, projeto e logs em tempo real."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Saúde do sistema' }]}
        actions={
          <>
            <Button size="sm" variant="ghost" onClick={() => setLive((v) => !v)} aria-pressed={live}>
              {live ? <Pause className="size-4" aria-hidden="true" /> : <Play className="size-4" aria-hidden="true" />}
              {live ? 'Pausar atualização' : 'Atualização automática'}
            </Button>
            <Button size="sm" onClick={refresh} loading={health.isFetching && !health.isPending}>
              <RefreshCw className="size-4" aria-hidden="true" />
              Atualizar
            </Button>
          </>
        }
      />

      {health.isPending && <LoadingState label="Coletando métricas…" />}
      {health.isError && !data && <ErrorState message={toApiError(health.error).message} onRetry={() => void health.refetch()} />}

      {data && (
        <div className="flex flex-col gap-4">
          <SummaryStrip data={data} live={live} />
          {data.status.issues.length > 0 && <IssuesList issues={data.status.issues} />}

          <div role="tablist" aria-label="Seções" className="flex flex-wrap gap-1 rounded-card border border-line bg-surface p-1.5 shadow-card">
            <TabButton id="overview" current={tab} onSelect={setTab}>Visão geral</TabButton>
            <TabButton id="vps" current={tab} onSelect={setTab}>VPS e VM</TabButton>
            <TabButton id="containers" current={tab} onSelect={setTab} count={data.containers.summary?.total}>Containers</TabButton>
            <TabButton id="project" current={tab} onSelect={setTab}>Projeto</TabButton>
            <TabButton id="logs" current={tab} onSelect={setTab} count={data.logs.errors} danger={data.logs.errors > 0}>Logs</TabButton>
          </div>

          <div role="tabpanel">
            {tab === 'overview' && <Overview data={data} onNavigate={setTab} />}
            {tab === 'vps' && <VpsTab data={data} />}
            {tab === 'containers' && <ContainersTab data={data} />}
            {tab === 'project' && <ProjectTab data={data} />}
            {tab === 'logs' && <LogsTab live={live} />}
          </div>

          <p className="text-center text-xs text-muted">
            Painel administrativo restrito ao administrador da plataforma. Senhas, tokens e chaves presentes nos logs são mascarados antes de chegar ao navegador.
          </p>
        </div>
      )}
    </>
  )
}

function TabButton({ id, current, onSelect, count, danger, children }: { id: Tab; current: Tab; onSelect: (t: Tab) => void; count?: number; danger?: boolean; children: ReactNode }) {
  const active = id === current
  return (
    <button
      type="button"
      role="tab"
      aria-selected={active}
      onClick={() => onSelect(id)}
      className={cn(
        'inline-flex h-9 items-center gap-2 rounded-ctl px-3.5 text-sm font-medium transition-colors',
        active ? 'bg-accent text-accent-fg' : 'text-muted hover:bg-surface-2 hover:text-fg',
      )}
    >
      {children}
      {count !== undefined && (
        <span className={cn('rounded-full px-1.5 text-[11px] tabular-nums', active ? 'bg-black/15' : danger ? 'bg-danger-soft text-danger' : 'bg-surface-2')}>{count}</span>
      )}
    </button>
  )
}

function SummaryStrip({ data, live }: { data: HealthReport; live: boolean }) {
  const { host, containers } = data
  const items: { label: string; value: ReactNode }[] = [
    { label: 'CPU da VPS', value: percent(host.cpu?.percent) },
    { label: 'Memória', value: percent(host.memory?.percent) },
    { label: 'Disco', value: percent(host.disk?.percent) },
    { label: 'Containers', value: containers.summary ? `${containers.summary.running}/${containers.summary.total}` : '—' },
    { label: live ? 'Coleta (ao vivo)' : 'Coleta', value: <span className="text-base">{dateTime(data.collected_at)}</span> },
  ]
  return (
    <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
      <div className="col-span-2 flex flex-col justify-center gap-1 rounded-card border border-line bg-surface px-4 py-3 shadow-card md:col-span-1 xl:col-span-1">
        <span className="text-[11px] font-medium uppercase tracking-wide text-muted">Estado geral</span>
        <span className="flex items-center gap-2 text-lg font-semibold" aria-live="polite">
          <StatusDot level={data.status.level} className="size-3" />
          {levelLabel[data.status.level]}
        </span>
      </div>
      {items.map((i) => (
        <div key={i.label} className="flex flex-col justify-center gap-1 rounded-card border border-line bg-surface px-4 py-3 shadow-card">
          <span className="text-[11px] font-medium uppercase tracking-wide text-muted">{i.label}</span>
          <span className="text-lg font-semibold tabular-nums">{i.value}</span>
        </div>
      ))}
    </div>
  )
}

function IssuesList({ issues }: { issues: HealthReport['status']['issues'] }) {
  const critical = issues.some((i) => i.severity === 'down')
  return (
    <div role="alert" className={cn('flex gap-3 rounded-card border p-3 text-sm', critical ? 'border-danger/40 bg-danger-soft' : 'border-warning/40 bg-warning-soft')}>
      <AlertTriangle className={cn('mt-0.5 size-5 shrink-0', critical ? 'text-danger' : 'text-warning')} aria-hidden="true" />
      <ul className="flex flex-col gap-1">
        {issues.map((i, idx) => (
          <li key={idx} className="flex items-center gap-2">
            <StatusDot level={i.severity} />
            {i.message}
          </li>
        ))}
      </ul>
    </div>
  )
}

function Unavailable({ reason }: { reason?: string | null }) {
  return <EmptyState title="Fonte indisponível" description={reason ?? 'Sem dados.'} />
}

function Overview({ data, onNavigate }: { data: HealthReport; onNavigate: (t: Tab) => void }) {
  const { host, containers, project, services } = data
  const s = containers.summary
  const containerLevel: HealthLevel = !containers.available ? 'unknown' : s && (s.unhealthy > 0 ? 'down' : s.stopped > 0 ? 'degraded' : 'operational') || 'unknown'

  return (
    <div className="flex flex-col gap-4">
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <MetricCard
          title="Processador"
          level={pctLevel(host.cpu?.status)}
          value={percent(host.cpu?.percent)}
          percent={host.cpu?.percent}
          hint={host.cpu ? `${host.cpu.cores ?? '?'} vCPU · carga ${host.cpu.load?.['1m'].toFixed(2) ?? '—'}` : host.reason}
        />
        <MetricCard
          title="Memória RAM"
          level={pctLevel(host.memory?.status)}
          value={bytes(host.memory?.used_bytes)}
          percent={host.memory?.percent}
          hint={host.memory ? `de ${bytes(host.memory.total_bytes)} · ${percent(host.memory.percent)}` : host.reason}
        />
        <MetricCard
          title="Disco da VPS"
          level={pctLevel(host.disk?.status)}
          value={bytes(host.disk?.used_bytes)}
          percent={host.disk?.percent}
          hint={host.disk ? `de ${bytes(host.disk.total_bytes)} · ${percent(host.disk.percent)}` : host.reason}
        />
        <MetricCard
          title="Containers"
          level={containerLevel}
          value={s ? `${s.running} ativos` : '—'}
          percent={s && s.total ? (100 * s.running) / s.total : undefined}
          hint={s ? `${s.unhealthy} não saudáveis · ${bytes(s.memory_bytes)}` : containers.reason}
        />
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5">
        {services.map((svc) => (
          <section key={svc.key} aria-label={svc.name} className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4 shadow-card">
            <div className="flex items-center justify-between gap-2">
              <h3 className="flex items-center gap-2 text-sm font-semibold">
                <StatusDot level={svc.status} />
                {svc.name}
              </h3>
              <StatusBadge level={svc.status} />
            </div>
            <p className="text-xs text-muted">{svc.message}</p>
            {svc.metrics.length > 0 && (
              <dl className="mt-auto flex flex-col gap-0.5 pt-2 text-xs">
                {svc.metrics.map((m) => (
                  <div key={m.label} className="flex justify-between gap-2">
                    <dt className="text-muted">{m.label}</dt>
                    <dd className="font-semibold tabular-nums">{m.value}</dd>
                  </div>
                ))}
              </dl>
            )}
          </section>
        ))}
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel title="VPS e máquina virtual" subtitle={host.hostname ?? undefined} action={<DetailsLink onClick={() => onNavigate('vps')} />}>
          {host.available ? (
            <KeyValues
              rows={[
                ['Sistema', host.os],
                ['Virtualização', host.virtualization],
                ['Tempo ligada', uptime(host.uptime_seconds)],
                ['Rede agora', host.network ? `↓ ${rate(host.network.rx_bytes_per_sec)} · ↑ ${rate(host.network.tx_bytes_per_sec)}` : '—'],
              ]}
            />
          ) : (
            <Unavailable reason={host.reason} />
          )}
        </Panel>
        <Panel title="Projeto em produção" subtitle={project.name} action={<DetailsLink onClick={() => onNavigate('project')} />}>
          <KeyValues
            rows={[
              ['Laravel / PHP', `${project.laravel} / ${project.php}`],
              ['Banco', `${project.database}${dbSize(data) ? ` · ${dbSize(data)}` : ''}`],
              ['Migrações', project.migrations ? `${project.migrations.applied} aplicadas · ${project.migrations.pending} pendentes` : '—'],
              ['Filas / cache', `${project.queue} / ${project.cache}`],
            ]}
          />
        </Panel>
      </div>
    </div>
  )
}

function dbSize(data: HealthReport): string | undefined {
  return data.services.find((s) => s.key === 'database')?.metrics.find((m) => m.label === 'Tamanho')?.value
}

function DetailsLink({ onClick }: { onClick: () => void }) {
  return (
    <button type="button" onClick={onClick} className="shrink-0 text-xs font-medium text-accent hover:underline">
      Ver detalhes
    </button>
  )
}

function VpsTab({ data }: { data: HealthReport }) {
  const h = data.host
  if (!h.available) return <Panel><Unavailable reason={h.reason} /></Panel>
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Panel title="Identificação" subtitle={h.hostname ?? undefined}>
        <KeyValues
          rows={[
            ['Hostname', h.hostname],
            ['Sistema operacional', h.os],
            ['Kernel', h.kernel],
            ['Virtualização', h.virtualization],
            ['Tempo ligada', uptime(h.uptime_seconds)],
          ]}
        />
      </Panel>
      <Panel title="Processador">
        <KeyValues
          rows={[
            ['Uso', percent(h.cpu?.percent)],
            ['Modelo', h.cpu?.model],
            ['vCPUs', h.cpu?.cores],
            ['Carga 1 / 5 / 15 min', h.cpu?.load ? `${h.cpu.load['1m']} / ${h.cpu.load['5m']} / ${h.cpu.load['15m']}` : '—'],
          ]}
        />
        <div className="mt-3"><ProgressBar value={h.cpu?.percent} level={pctLevel(h.cpu?.status)} label="Uso de CPU" /></div>
      </Panel>
      <Panel title="Memória">
        <KeyValues
          rows={[
            ['Em uso', `${bytes(h.memory?.used_bytes)} (${percent(h.memory?.percent)})`],
            ['Disponível', bytes(h.memory?.available_bytes)],
            ['Total', bytes(h.memory?.total_bytes)],
            ['Swap', h.memory?.swap_total_bytes ? `${bytes(h.memory.swap_used_bytes)} de ${bytes(h.memory.swap_total_bytes)}` : 'Sem swap'],
          ]}
        />
        <div className="mt-3"><ProgressBar value={h.memory?.percent} level={pctLevel(h.memory?.status)} label="Uso de memória" /></div>
      </Panel>
      <Panel title="Disco e rede">
        <KeyValues
          rows={[
            ['Partição', h.disk?.path],
            ['Usado / total', h.disk ? `${bytes(h.disk.used_bytes)} / ${bytes(h.disk.total_bytes)}` : '—'],
            ['Livre', bytes(h.disk?.free_bytes)],
            ['Rede agora', h.network ? `↓ ${rate(h.network.rx_bytes_per_sec)} · ↑ ${rate(h.network.tx_bytes_per_sec)}` : '—'],
            ['Tráfego desde o boot', h.network ? `↓ ${bytes(h.network.rx_total_bytes)} · ↑ ${bytes(h.network.tx_total_bytes)}` : '—'],
          ]}
        />
        <div className="mt-3"><ProgressBar value={h.disk?.percent} level={pctLevel(h.disk?.status)} label="Uso de disco" /></div>
      </Panel>
    </div>
  )
}

function containerLevel(c: ContainerItem): HealthLevel {
  if (c.health === 'unhealthy' || c.state === 'restarting' || c.state === 'dead') return 'down'
  if (!c.running || c.health === 'starting') return 'degraded'
  return 'operational'
}

const NO_PROJECT = 'sem projeto'

function ContainersTab({ data }: { data: HealthReport }) {
  const [selected, setSelected] = useState<ContainerItem | null>(null)
  const [project, setProject] = useState('')
  const c = data.containers
  if (!c.available) return <Panel><Unavailable reason={c.reason} /></Panel>
  if (c.items.length === 0) return <Panel><EmptyState title="Nenhum container encontrado" /></Panel>

  // A VPS pode hospedar vários projetos (compose): permite ver um de cada vez.
  const projects = [...new Set(c.items.map((i) => i.project ?? NO_PROJECT))].sort()
  const items = project ? c.items.filter((i) => (i.project ?? NO_PROJECT) === project) : c.items

  return (
    <Panel
      title="Containers"
      subtitle={c.engine ? `Docker ${c.engine.version} · API ${c.engine.api}` : undefined}
      action={
        projects.length > 1 && (
          <select aria-label="Projeto" value={project} onChange={(e) => setProject(e.target.value)} className="h-8 rounded-ctl border border-line bg-surface px-2 text-sm">
            <option value="">Todos os projetos ({c.items.length})</option>
            {projects.map((p) => (
              <option key={p} value={p}>{p} ({c.items.filter((i) => (i.project ?? NO_PROJECT) === p).length})</option>
            ))}
          </select>
        )
      }
    >
      <div className="-mx-4 overflow-x-auto">
        <table className="w-full min-w-[760px] text-sm">
          <caption className="sr-only">Containers Docker</caption>
          <thead>
            <tr className="border-b border-line text-left text-xs uppercase tracking-wide text-muted">
              <th className="px-4 py-2 font-medium">Container</th>
              <th className="px-4 py-2 font-medium">Estado</th>
              <th className="px-4 py-2 text-right font-medium">CPU</th>
              <th className="px-4 py-2 text-right font-medium">Memória</th>
              <th className="px-4 py-2 font-medium">Portas</th>
              <th className="px-4 py-2"><span className="sr-only">Ações</span></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-line">
            {items.map((item) => (
              <tr key={item.id} className="hover:bg-surface-2">
                <td className="px-4 py-2.5">
                  <div className="flex items-center gap-2 font-medium">
                    <StatusDot level={containerLevel(item)} />
                    {item.name}
                  </div>
                  <div className="max-w-xs truncate pl-4.5 text-xs text-muted" title={item.image}>
                    {item.project && projects.length > 1 ? `${item.project} · ` : ''}
                    {item.image}
                  </div>
                </td>
                <td className="px-4 py-2.5">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <StatusBadge level={containerLevel(item)}>{item.health ?? item.state}</StatusBadge>
                  </div>
                  <div className="text-xs text-muted">{item.status}</div>
                </td>
                <td className="px-4 py-2.5 text-right tabular-nums">{item.running ? percent(item.cpu_percent) : '—'}</td>
                <td className="px-4 py-2.5 text-right tabular-nums">
                  {item.running ? bytes(item.memory_bytes) : '—'}
                  {item.running && item.memory_percent != null && <div className="text-xs text-muted">{percent(item.memory_percent)} do limite</div>}
                </td>
                <td className="px-4 py-2.5 text-xs text-muted">{item.ports.length ? item.ports.join(', ') : '—'}</td>
                <td className="px-4 py-2.5 text-right">
                  <Button size="sm" variant="ghost" onClick={() => setSelected(item)}>
                    <ScrollText className="size-4" aria-hidden="true" />
                    Logs
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <ContainerLogsModal container={selected} onClose={() => setSelected(null)} />
    </Panel>
  )
}

function ContainerLogsModal({ container, onClose }: { container: ContainerItem | null; onClose: () => void }) {
  const [tail, setTail] = useState(300)
  const [onlyErrors, setOnlyErrors] = useState(false)
  const logs = useQuery({
    queryKey: ['system', 'container-logs', container?.name, tail],
    queryFn: () => getContainerLogs(container!.name, tail),
    enabled: !!container,
  })
  const lines = (logs.data ?? []).filter((l) => !onlyErrors || l.stream === 'stderr')

  return (
    <Modal
      open={!!container}
      onClose={onClose}
      title={container ? `Logs · ${container.name}` : 'Logs'}
      size="lg"
      footer={
        <>
          <label className="mr-auto flex items-center gap-2 text-sm">
            <input type="checkbox" checked={onlyErrors} onChange={(e) => setOnlyErrors(e.target.checked)} />
            Só stderr
          </label>
          <select aria-label="Linhas" value={tail} onChange={(e) => setTail(Number(e.target.value))} className="h-8 rounded-ctl border border-line bg-surface px-2 text-sm">
            {[100, 300, 1000, 2000].map((n) => <option key={n} value={n}>{n} linhas</option>)}
          </select>
          <Button size="sm" onClick={() => void logs.refetch()} loading={logs.isFetching}>Recarregar</Button>
        </>
      }
    >
      {logs.isPending && <LoadingState />}
      {logs.isError && <ErrorState message={toApiError(logs.error).message} onRetry={() => void logs.refetch()} />}
      {logs.data && lines.length === 0 && <EmptyState title="Sem linhas de log" />}
      {lines.length > 0 && (
        <pre className="max-h-[60vh] overflow-auto rounded-ctl bg-surface-2 p-3 font-mono text-xs leading-relaxed">
          {lines.map((l, i) => (
            <div key={i} className={cn('whitespace-pre-wrap break-all', l.stream === 'stderr' && 'text-danger')}>
              {l.time && <span className="text-muted">{dateTime(l.time)} </span>}
              {l.message}
            </div>
          ))}
        </pre>
      )}
    </Modal>
  )
}

function ProjectTab({ data }: { data: HealthReport }) {
  const p = data.project
  const flag = (ok: boolean, yes = 'Sim', no = 'Não') => <span className={ok ? 'text-success' : 'text-muted'}>{ok ? yes : no}</span>
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Panel title="Aplicação" subtitle={p.url}>
        <KeyValues
          rows={[
            ['Nome', p.name],
            ['Ambiente', p.environment],
            ['Debug', <span key="debug" className={p.debug && p.environment === 'production' ? 'text-danger' : undefined}>{p.debug ? 'Ligado' : 'Desligado'}</span>],
            ['Laravel', p.laravel],
            ['PHP', `${p.php}${p.php_memory_limit ? ` · memory_limit ${p.php_memory_limit}` : ''}`],
            ['Fuso horário', p.timezone],
            ['Manutenção', flag(!p.maintenance, 'Não', 'Em manutenção')],
          ]}
        />
      </Panel>
      <Panel title="Infraestrutura da aplicação">
        <KeyValues
          rows={[
            ['Banco', `${p.database}${dbSize(data) ? ` · ${dbSize(data)}` : ''}`],
            ['Migrações', p.migrations ? `${p.migrations.applied} aplicadas · ${p.migrations.pending} pendentes` : '—'],
            ['Filas', p.queue],
            ['Cache / sessão', `${p.cache} / ${p.session}`],
            ['OPcache', flag(p.opcache, 'Ativo', 'Inativo')],
            ['Config em cache', flag(p.config_cached)],
            ['Rotas em cache', flag(p.routes_cached)],
          ]}
        />
        <div className="mt-3 flex flex-wrap gap-1.5">
          {p.extensions.map((e) => (
            <span key={e} className="rounded-ctl bg-surface-2 px-2 py-0.5 font-mono text-xs">{e}</span>
          ))}
        </div>
      </Panel>
    </div>
  )
}

const levelTone: Record<LogLevel, HealthLevel> = {
  debug: 'disabled',
  info: 'operational',
  notice: 'operational',
  warning: 'degraded',
  error: 'down',
  critical: 'down',
  alert: 'down',
  emergency: 'down',
}

function LogsTab({ live }: { live: boolean }) {
  const [level, setLevel] = useState<LogLevel | ''>('')
  const [search, setSearch] = useState('')
  const deferredSearch = useDeferredValue(search)
  const [limit, setLimit] = useState(200)
  const logs = useQuery({
    queryKey: ['system', 'logs', level, deferredSearch, limit],
    queryFn: () => getLogs({ level, search: deferredSearch, limit }),
    refetchInterval: live ? REFRESH_MS : false,
    placeholderData: (prev) => prev,
  })

  return (
    <Panel
      title="Log do Laravel"
      subtitle={logs.data?.file ? `${logs.data.file} · ${bytes(logs.data.size_bytes)}${logs.data.truncated ? ' · exibindo o trecho final' : ''}` : undefined}
    >
      <div className="mb-3 grid gap-2 sm:grid-cols-[1fr_auto_auto]">
        <SearchInput label="Buscar nos logs" placeholder="Buscar mensagem…" value={search} onChange={setSearch} />
        <select aria-label="Nível mínimo" value={level} onChange={(e) => setLevel(e.target.value as LogLevel | '')} className="h-10 rounded-ctl border border-line bg-surface px-3 text-sm">
          <option value="">Todos os níveis</option>
          {LOG_LEVELS.map((l) => <option key={l} value={l}>{l} ou mais grave</option>)}
        </select>
        <select aria-label="Quantidade" value={limit} onChange={(e) => setLimit(Number(e.target.value))} className="h-10 rounded-ctl border border-line bg-surface px-3 text-sm">
          {[50, 200, 500].map((n) => <option key={n} value={n}>{n} entradas</option>)}
        </select>
      </div>

      {logs.data && Object.keys(logs.data.counts).length > 0 && (
        <div className="mb-3 flex flex-wrap gap-1.5">
          {LOG_LEVELS.filter((l) => logs.data.counts[l]).map((l) => (
            <button key={l} type="button" onClick={() => setLevel(l)} className="focus-visible:outline-2">
              <StatusBadge level={levelTone[l]}>{l} · {logs.data.counts[l]}</StatusBadge>
            </button>
          ))}
        </div>
      )}

      {logs.isPending && <LoadingState />}
      {logs.isError && <ErrorState message={toApiError(logs.error).message} onRetry={() => void logs.refetch()} />}
      {logs.data && logs.data.entries.length === 0 && (
        <EmptyState title="Nenhuma entrada" description={logs.data.file ? 'Nada corresponde aos filtros.' : 'O Laravel ainda não gravou nenhum log.'} />
      )}
      {logs.data && logs.data.entries.length > 0 && (
        <ol className="flex flex-col divide-y divide-line rounded-ctl border border-line">
          {logs.data.entries.map((e) => <LogRow key={e.id + (e.time ?? '')} entry={e} />)}
        </ol>
      )}
    </Panel>
  )
}

function LogRow({ entry }: { entry: LogEntry }) {
  const body = (
    <div className="flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-start sm:gap-3">
      <span className="shrink-0 font-mono text-xs text-muted tabular-nums">{dateTime(entry.time)}</span>
      <span className="shrink-0"><StatusBadge level={levelTone[entry.level]}>{entry.level}</StatusBadge></span>
      <span className="min-w-0 break-words font-mono text-xs">{entry.message}</span>
    </div>
  )
  return (
    <li className="px-3 py-2">
      {entry.context ? (
        <details>
          <summary className="flex cursor-pointer list-none gap-2">{body}</summary>
          <pre className="mt-2 max-h-80 overflow-auto whitespace-pre-wrap break-all rounded-ctl bg-surface-2 p-3 font-mono text-[11px] leading-relaxed text-muted">{entry.context}</pre>
        </details>
      ) : (
        body
      )}
    </li>
  )
}
