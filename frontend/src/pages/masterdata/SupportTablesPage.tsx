import { PageHeader } from '../../components/ui/PageHeader'
import { SupportSection } from '../../features/masterdata/SupportSection'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'

const PAYMENT_TYPES = [
  ['cash', 'Dinheiro'], ['pix', 'Pix'], ['credit_card', 'Cartão de crédito'], ['debit_card', 'Cartão de débito'],
  ['boleto', 'Boleto'], ['transfer', 'Transferência'], ['other', 'Outro'],
].map(([value, label]) => ({ value: value!, label: label! }))

/** Tabelas de apoio da empresa: unidades, categorias, formas e condições de pagamento. */
export default function SupportTablesPage() {
  const user = useAuthStore((s) => s.user)
  const products = can(user, 'products.manage')
  const settings = can(user, 'settings.manage')

  return (
    <>
      <PageHeader
        title="Tabelas de apoio"
        description="Listas usadas nos cadastros e nas vendas. Itens em uso não podem ser excluídos: desative-os."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cadastros' }, { label: 'Tabelas de apoio' }]}
      />
      <div className="grid gap-6 lg:grid-cols-2">
        <SupportSection
          resource="units"
          title="Unidades de medida"
          description="Ex.: UN, KG, CX. Casas decimais definem como a quantidade é digitada."
          canManage={products}
          fields={[{ name: 'code', label: 'Sigla (maiúsculas)', toApi: (v) => v.trim().toUpperCase() }, { name: 'name', label: 'Nome' }, { name: 'decimals', label: 'Casas decimais (0 a 4)', toApi: (v) => Number(v || 0) }]}
          describe={(r) => `${r.code as string} – ${r.name as string}`}
        />
        <SupportSection
          resource="categories"
          title="Categorias"
          description="Até dois níveis: categoria e subcategoria."
          canManage={products}
          fields={[
            { name: 'name', label: 'Nome' },
            {
              name: 'parent_id',
              label: 'Dentro de',
              type: 'select',
              options: (rows, editing) => [{ value: '', label: 'Nenhuma (primeiro nível)' }, ...rows.filter((r) => !r.parent_id && r.id !== editing?.id).map((r) => ({ value: r.id, label: r.name as string }))],
            },
          ]}
          describe={(r, rows) => {
            const parent = rows.find((p) => p.id === r.parent_id)
            return parent ? `${parent.name as string} › ${r.name as string}` : (r.name as string)
          }}
        />
        <SupportSection
          resource="payment-methods"
          title="Formas de pagamento"
          description="Como o cliente paga."
          canManage={settings}
          fields={[{ name: 'name', label: 'Nome' }, { name: 'type', label: 'Tipo', type: 'select', options: () => PAYMENT_TYPES }]}
          describe={(r) => r.name as string}
        />
        <SupportSection
          resource="payment-terms"
          title="Condições de pagamento"
          description="Dias de cada parcela a partir da venda, separados por barra (ex.: 30/60/90; 0 = à vista)."
          canManage={settings}
          fields={[
            { name: 'name', label: 'Nome' },
            {
              name: 'installments',
              label: 'Parcelas (dias)',
              toApi: (v) => v.split(/[/,; ]+/).filter(Boolean).map(Number),
              fromApi: (v) => (Array.isArray(v) ? v.join('/') : ''),
            },
          ]}
          describe={(r) => `${r.name as string} (${(r.installments as number[]).join('/')})`}
        />
      </div>
    </>
  )
}
