import type { ReactNode } from 'react'
import { cn } from '../../lib/cn'

type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'accent'

const tones: Record<Tone, string> = {
  neutral: 'bg-surface-2 text-muted',
  success: 'bg-success-soft text-success',
  warning: 'bg-warning-soft text-warning',
  danger: 'bg-danger-soft text-danger',
  accent: 'bg-accent-soft text-accent',
}

export function Badge({ tone = 'neutral', children }: { tone?: Tone; children: ReactNode }) {
  return <span className={cn('inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium', tones[tone])}>{children}</span>
}

const statusLabels: Record<string, [string, Tone]> = {
  active: ['Ativo', 'success'],
  suspended: ['Suspenso', 'danger'],
  inactive: ['Inativa', 'neutral'],
  invited: ['Convite pendente', 'warning'],
  trialing: ['Teste grátis', 'accent'],
  past_due: ['Em atraso', 'warning'],
  canceled: ['Cancelada', 'neutral'],
  open: ['Em aberto', 'neutral'],
  paid: ['Paga', 'success'],
  void: ['Anulada', 'neutral'],
  overdue: ['Vencida', 'danger'],
  archived: ['Arquivado', 'neutral'],
  draft: ['Rascunho', 'neutral'],
  confirmed: ['Confirmado', 'accent'],
  invoiced: ['Faturado', 'success'],
  approved: ['Aprovado', 'success'],
  rejected: ['Recusado', 'neutral'],
  converted: ['Virou pedido', 'accent'],
  sent: ['Enviado', 'accent'],
  received: ['Recebido', 'success'],
  partial: ['Parcial', 'accent'],
  closed: ['Fechado', 'neutral'],
  matched: ['Conciliado', 'success'],
  unmatched: ['Pendente', 'warning'],
  ignored: ['Ignorado', 'neutral'],
}

export function StatusBadge({ status }: { status: string }) {
  const [label, tone] = statusLabels[status] ?? [status, 'neutral']
  return <Badge tone={tone}>{label}</Badge>
}
