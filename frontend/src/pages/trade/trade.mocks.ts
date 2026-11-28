import { vi } from 'vitest'
import { listPeople, listPriceTables, listProducts, listSupport, getProductPrice } from '../../features/masterdata/api'
import type { Person, Product } from '../../features/masterdata/api'
import { listBranches } from '../../features/tenancy/api'
import { TENANT_ID } from '../../test/fixtures'

export const bolo = { id: 'prod-bolo', type: 'product', code: 'BOLO', name: 'Bolo', unit_code: 'UN', unit_id: 'u1', price_cents: 3000, cost_cents: 1000, active: true } as Product
export const ana = { id: 'cust-ana', name: 'Ana Cliente', trade_name: null, roles: ['customer'] } as unknown as Person

/** Respostas padrão dos cadastros usados pelas telas de estoque, vendas e compras. */
export function mockCatalogs(): void {
  vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'br1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' }, { id: 'br2', tenant_id: TENANT_ID, name: 'Loja 2', code: 'F02', is_headquarters: false, address: null, status: 'active' }] })
  vi.mocked(listPeople).mockResolvedValue({ rows: [ana] })
  vi.mocked(listProducts).mockResolvedValue({ rows: [bolo] })
  vi.mocked(listPriceTables).mockResolvedValue([{ id: 'pt1', name: 'Varejo', is_default: true, active: true, valid_from: null, valid_until: null, items_count: 0 }])
  vi.mocked(listSupport).mockResolvedValue([])
  vi.mocked(getProductPrice).mockResolvedValue({ price_cents: 2800, source: 'price_table' })
}
