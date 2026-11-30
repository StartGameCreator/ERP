import type { HealthLevel } from './api'

export const levelLabel: Record<HealthLevel, string> = {
  operational: 'Operacional',
  degraded: 'Atenção',
  down: 'Crítico',
  disabled: 'Desativado',
  unknown: 'Indisponível',
}
