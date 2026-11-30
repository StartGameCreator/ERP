# ADR 0007 – Cadastros-base da empresa (Fase 6)

Escopo definido com o usuário em 28/11/2026.

- **Por empresa:** pessoas, produtos, tabelas de apoio e de preço pertencem à empresa (`tenant_id`) e valem em todas as filiais. Preço e estoque por filial ficam para a Fase 7.
- **Só usuários de empresa** (middleware `tenant`, erro `TENANT_REQUIRED`); revendedor e plataforma não operam cadastros de uma empresa nesta fase.
- **Isolamento:** `BelongsToTenant` + RLS em `units`, `categories`, `payment_methods`, `payment_terms`, `people`, `products`, `price_tables`, `price_table_items`.
- **Pessoas:** cadastro único (física/jurídica) com papéis `customer`, `supplier`, `carrier`; CPF/CNPJ validados pelos dígitos e únicos na empresa (exclusão lógica libera o documento).
- **Produtos/serviços:** código único na empresa (sem diferenciar maiúsculas), unidade obrigatória, categoria em até 2 níveis, GTIN com dígito verificador, NCM/CEST/origem (sem cálculo de impostos — Fase 9), custo e preço base em centavos.
- **Preço de venda:** tabela informada (ou a padrão), se vigente e com o item; senão o preço base (`PriceResolver`). Uma tabela padrão por empresa.
- **Cadastro padrão** de toda empresa nova (unidades, formas e condições de pagamento, tabela "Varejo"); para as existentes: `php artisan erp:master-data:defaults`.
- **BrasilAPI** (CNPJ e CEP) só para preencher; resultados em cache por 1 dia; falha → `503 LOOKUP_UNAVAILABLE` e o cadastro manual segue. O CNPJ consultado é enviado a esse serviço público.
- **Importação CSV** de pessoas e produtos: modelo baixável, `;` ou `,`, UTF-8 ou Windows-1252 (Excel), até 5.000 linhas/2 MB; mesmas regras da API; prévia com linha/coluna/motivo; gravação tudo ou nada.
