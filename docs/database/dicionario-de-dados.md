# Dicionário de dados

> Gerado por `php artisan erp:docs:data-dictionary` a partir do banco (29/11/2026). Não edite à mão: rode o comando de novo após novas migrations.

Convenções: chaves são UUID; valores em dinheiro em **centavos** (`*_cents`); datas/horas em UTC; **RLS** = a tabela só mostra as linhas da empresa da sessão (ver ADR 0005/3A).

108 tabelas em 17 grupos.

- [Agenda](#agenda) — 5 tabela(s)
- [Agro](#agro) — 6 tabela(s)
- [Auditoria](#auditoria) — 1 tabela(s)
- [Cadastros](#cadastros) — 9 tabela(s)
- [Clínicas](#clinicas) — 8 tabela(s)
- [Cobrança da plataforma](#cobranca-da-plataforma) — 4 tabela(s)
- [Empresas e revendedores](#empresas-e-revendedores) — 5 tabela(s)
- [Estoque](#estoque) — 2 tabela(s)
- [Financeiro](#financeiro) — 8 tabela(s)
- [Fiscal](#fiscal) — 24 tabela(s)
- [Food](#food) — 6 tabela(s)
- [Identidade e acesso](#identidade-e-acesso) — 9 tabela(s)
- [PDV](#pdv) — 1 tabela(s)
- [Pagamentos](#pagamentos) — 4 tabela(s)
- [Pet](#pet) — 2 tabela(s)
- [Plataforma (infraestrutura)](#plataforma-infraestrutura) — 7 tabela(s)
- [Vendas e compras](#vendas-e-compras) — 7 tabela(s)

## Agenda

### `agenda_appointments` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `professional_id` | uuid | sim |  | → `agenda_professionals` |
| `product_id` | uuid | sim |  | → `products` |
| `customer_id` | uuid |  |  | → `people` |
| `customer_name` | texto(120) | sim |  |  |
| `customer_phone` | texto(20) |  |  |  |
| `starts_at` | data e hora | sim |  |  |
| `ends_at` | data e hora | sim |  |  |
| `price_cents` | inteiro | sim |  |  |
| `status` | texto(12) | sim | `'booked'::character varying` |  |
| `source` | texto(10) | sim | `'internal'::character varying` |  |
| `notes` | texto(255) |  |  |  |
| `cancel_reason` | texto(255) |  |  |  |
| `sales_order_id` | uuid |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `customer_email` | texto(160) |  |  |  |
| `public_token` | texto(40) |  |  |  |
| `reminder_sent_at` | data e hora |  |  |  |
| `card_id` | uuid |  |  | → `clinic_patient_cards` |
| `authorization` | texto(30) |  |  |  |
| `insurer_price_cents` | inteiro |  |  |  |
| `pet_id` | uuid |  |  | → `pets` |
| `ready_at` | data e hora |  |  |  |

### `agenda_blocks` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `professional_id` | uuid | sim |  | → `agenda_professionals` |
| `starts_at` | data e hora | sim |  |  |
| `ends_at` | data e hora | sim |  |  |
| `reason` | texto(120) |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `agenda_professional_services` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `professional_id` | uuid | sim |  | → `agenda_professionals` |
| `product_id` | uuid | sim |  | → `products` |
| `duration_minutes` | inteiro |  |  |  |
| `price_cents` | inteiro |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `agenda_professionals` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `user_id` | uuid |  |  |  |
| `name` | texto(120) | sim |  |  |
| `color` | texto(7) | sim | `'#2563eb'::character varying` |  |
| `active` | sim/não | sim | `true` |  |
| `position` | inteiro | sim | `'0'::smallint` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `online` | sim/não | sim | `true` |  |
| `council` | texto(10) |  |  |  |
| `council_number` | texto(20) |  |  |  |
| `council_uf` | texto(2) |  |  |  |
| `specialty` | texto(80) |  |  |  |

### `agenda_working_hours` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `professional_id` | uuid | sim |  | → `agenda_professionals` |
| `weekday` | inteiro | sim |  |  |
| `starts` | hora | sim |  |  |
| `ends` | hora | sim |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Agro

### `agro_farms` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `name` | texto(120) | sim |  |  |
| `area_ha` | decimal(12,4) |  |  |  |
| `city` | texto(80) |  |  |  |
| `uf` | texto(2) |  |  |  |
| `car_code` | texto(60) |  |  |  |
| `state_registration` | texto(20) |  |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `agro_fields` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `farm_id` | uuid | sim |  | → `agro_farms` |
| `name` | texto(60) | sim |  |  |
| `area_ha` | decimal(12,4) | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `agro_operation_inputs` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `operation_id` | uuid | sim |  | → `agro_operations` |
| `product_id` | uuid | sim |  | → `products` |
| `quantity` | decimal(14,3) | sim |  |  |
| `unit_cost_cents` | inteiro | sim |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `agro_operations` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `planting_id` | uuid | sim |  | → `agro_plantings` |
| `kind` | texto(14) | sim |  |  |
| `performed_on` | data | sim |  |  |
| `area_ha` | decimal(12,4) | sim |  |  |
| `service_cost_cents` | inteiro | sim | `'0'::bigint` |  |
| `safety_interval_days` | inteiro |  |  |  |
| `harvested_quantity` | decimal(14,3) |  |  |  |
| `operator` | texto(80) |  |  |  |
| `agronomist` | texto(120) |  |  |  |
| `notes` | texto(1000) |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `canceled_at` | data e hora |  |  |  |
| `cancel_reason` | texto(255) |  |  |  |

### `agro_plantings` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `season_id` | uuid | sim |  | → `agro_seasons` |
| `field_id` | uuid | sim |  | → `agro_fields` |
| `area_ha` | decimal(12,4) | sim |  |  |
| `variety` | texto(80) |  |  |  |
| `planted_on` | data |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `agro_seasons` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `farm_id` | uuid | sim |  | → `agro_farms` |
| `product_id` | uuid | sim |  | → `products` |
| `name` | texto(80) | sim |  |  |
| `crop` | texto(30) | sim |  |  |
| `starts_on` | data | sim |  |  |
| `ends_on` | data |  |  |  |
| `target_yield` | decimal(10,2) |  |  |  |
| `status` | texto(10) | sim | `'active'::character varying` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Auditoria

### `audit_logs` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `occurred_at` | data e hora | sim | `CURRENT_TIMESTAMP` |  |
| `user_id` | uuid |  |  |  |
| `tenant_id` | uuid |  |  |  |
| `reseller_id` | uuid |  |  |  |
| `event` | texto(100) | sim |  |  |
| `auditable_type` | texto(255) |  |  |  |
| `auditable_id` | texto(64) |  |  |  |
| `old_values` | json |  |  |  |
| `new_values` | json |  |  |  |
| `metadata` | json |  |  |  |
| `ip_address` | texto(45) |  |  |  |
| `user_agent` | texto(512) |  |  |  |
| `request_id` | texto(64) |  |  |  |

## Cadastros

### `categories` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `parent_id` | uuid |  |  | → `categories` |
| `name` | texto(80) | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `payment_methods` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `name` | texto(60) | sim |  |  |
| `type` | texto(20) | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `payment_terms` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `name` | texto(60) | sim |  |  |
| `installments` | json | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `people` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `kind` | texto(10) | sim |  |  |
| `name` | texto(200) | sim |  |  |
| `trade_name` | texto(200) |  |  |  |
| `document` | texto(14) |  |  |  |
| `state_registration` | texto(20) |  |  |  |
| `municipal_registration` | texto(20) |  |  |  |
| `roles` | json | sim |  |  |
| `email` | texto(255) |  |  |  |
| `phone` | texto(30) |  |  |  |
| `zip` | texto(8) |  |  |  |
| `street` | texto(150) |  |  |  |
| `number` | texto(20) |  |  |  |
| `complement` | texto(100) |  |  |  |
| `district` | texto(100) |  |  |  |
| `city` | texto(100) |  |  |  |
| `city_ibge` | texto(7) |  |  |  |
| `state` | texto(2) |  |  |  |
| `notes` | texto(1000) |  |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `deleted_at` | data e hora |  |  |  |
| `ie_indicator` | inteiro |  |  |  |
| `final_consumer` | sim/não | sim | `false` |  |
| `simples_optant` | sim/não | sim | `false` |  |
| `suframa` | texto(9) |  |  |  |

### `price_table_items` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `price_table_id` | uuid | sim |  | → `price_tables` |
| `product_id` | uuid | sim |  | → `products` |
| `price_cents` | inteiro | sim |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `price_tables` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `name` | texto(60) | sim |  |  |
| `is_default` | sim/não | sim | `false` |  |
| `valid_from` | data |  |  |  |
| `valid_until` | data |  |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `products` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `type` | texto(10) | sim |  |  |
| `code` | texto(40) | sim |  |  |
| `name` | texto(200) | sim |  |  |
| `description` | texto(1000) |  |  |  |
| `unit_id` | uuid | sim |  | → `units` |
| `category_id` | uuid |  |  | → `categories` |
| `barcode` | texto(14) |  |  |  |
| `ncm` | texto(8) |  |  |  |
| `cest` | texto(7) |  |  |  |
| `origin` | inteiro | sim | `'0'::smallint` |  |
| `cost_cents` | inteiro |  |  |  |
| `price_cents` | inteiro | sim | `'0'::bigint` |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `deleted_at` | data e hora |  |  |  |
| `ex_tipi` | texto(3) |  |  |  |
| `sped_item_type` | texto(2) |  |  |  |
| `class_trib` | texto(6) |  |  |  |
| `service_code` | texto(5) |  |  |  |
| `national_tax_code` | texto(6) |  |  |  |
| `nbs` | texto(9) |  |  |  |
| `federal_retentions` | json |  |  |  |
| `kitchen_station` | texto(20) |  |  |  |
| `duration_minutes` | inteiro |  |  |  |

### `supplier_products` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `supplier_id` | uuid | sim |  | → `people` |
| `supplier_code` | texto(60) | sim |  |  |
| `product_id` | uuid | sim |  | → `products` |
| `conversion_factor` | decimal(12,6) | sim | `'1'::numeric` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `units` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `code` | texto(10) | sim |  |  |
| `name` | texto(60) | sim |  |  |
| `decimals` | inteiro | sim | `'0'::smallint` |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Clínicas

### `clinic_claim_batches` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `insurer_id` | uuid | sim |  | → `clinic_insurers` |
| `number` | inteiro | sim |  |  |
| `status` | texto(10) | sim | `'sent'::character varying` |  |
| `total_cents` | inteiro | sim |  |  |
| `paid_cents` | inteiro | sim | `'0'::bigint` |  |
| `denied_cents` | inteiro | sim | `'0'::bigint` |  |
| `title_id` | uuid |  |  |  |
| `user_id` | uuid |  |  |  |
| `sent_at` | data e hora | sim |  |  |
| `settled_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_claims` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `insurer_id` | uuid | sim |  | → `clinic_insurers` |
| `appointment_id` | uuid | sim |  | → `agenda_appointments` |
| `card_id` | uuid | sim |  | → `clinic_patient_cards` |
| `batch_id` | uuid |  |  | → `clinic_claim_batches` |
| `product_id` | uuid | sim |  | → `products` |
| `tuss_code` | texto(10) |  |  |  |
| `authorization` | texto(30) |  |  |  |
| `service_date` | data | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `paid_cents` | inteiro | sim | `'0'::bigint` |  |
| `status` | texto(10) | sim | `'pending'::character varying` |  |
| `denial_reason` | texto(255) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_insurance_plans` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `insurer_id` | uuid | sim |  | → `clinic_insurers` |
| `name` | texto(120) | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_insurer_prices` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `insurer_id` | uuid | sim |  | → `clinic_insurers` |
| `product_id` | uuid | sim |  | → `products` |
| `price_cents` | inteiro | sim |  |  |
| `copay_cents` | inteiro | sim | `'0'::bigint` |  |
| `tuss_code` | texto(10) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_insurers` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `person_id` | uuid | sim |  | → `people` |
| `name` | texto(120) | sim |  |  |
| `ans_code` | texto(6) |  |  |  |
| `payment_days` | inteiro | sim | `'30'::smallint` |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_patient_cards` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `patient_id` | uuid | sim |  | → `clinic_patients` |
| `plan_id` | uuid | sim |  | → `clinic_insurance_plans` |
| `number` | texto(30) | sim |  |  |
| `valid_until` | data |  |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_patients` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `person_id` | uuid | sim |  | → `people` |
| `birth_date` | data |  |  |  |
| `sex` | texto(10) |  |  |  |
| `social_name` | texto(120) |  |  |  |
| `blood_type` | texto(3) |  |  |  |
| `allergies` | texto longo |  |  |  |
| `conditions` | texto longo |  |  |  |
| `medications` | texto longo |  |  |  |
| `emergency_contact` | texto longo |  |  |  |
| `notes` | texto longo |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `clinic_records` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `patient_id` | uuid | sim |  | → `clinic_patients` |
| `professional_id` | uuid |  |  | → `agenda_professionals` |
| `appointment_id` | uuid |  |  | → `agenda_appointments` |
| `amends_id` | uuid |  |  | → `clinic_records` |
| `kind` | texto(20) | sim |  |  |
| `body` | texto longo | sim |  |  |
| `signature` | texto longo | sim |  |  |
| `author_id` | uuid | sim |  |  |
| `created_at` | data e hora | sim |  |  |

## Cobrança da plataforma

### `invoices` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `number` | texto(20) | sim |  |  |
| `subscription_id` | uuid | sim |  | → `subscriptions` |
| `reseller_id` | uuid | sim |  | → `resellers` |
| `tenant_id` | uuid |  |  | → `tenants` |
| `amount_cents` | inteiro | sim |  |  |
| `currency` | texto(3) | sim | `'BRL'::character varying` |  |
| `status` | texto(20) | sim | `'open'::character varying` |  |
| `period_start` | data e hora | sim |  |  |
| `period_end` | data e hora | sim |  |  |
| `due_at` | data e hora | sim |  |  |
| `paid_at` | data e hora |  |  |  |
| `payment_method` | texto(30) |  |  |  |
| `notes` | texto(255) |  |  |  |
| `paid_by` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `plan_prices` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `plan_id` | uuid | sim |  | → `plans` |
| `cycle` | texto(20) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `plans` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid |  |  | → `resellers` |
| `name` | texto(100) | sim |  |  |
| `description` | texto(255) |  |  |  |
| `status` | texto(20) | sim | `'active'::character varying` |  |
| `trial_days` | inteiro | sim | `'0'::smallint` |  |
| `limits` | json |  |  |  |
| `modules` | json |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `subscriptions` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid | sim |  | → `resellers` |
| `tenant_id` | uuid |  |  | → `tenants` |
| `plan_id` | uuid | sim |  | → `plans` |
| `cycle` | texto(20) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `status` | texto(20) | sim |  |  |
| `trial_ends_at` | data e hora |  |  |  |
| `current_period_start` | data e hora |  |  |  |
| `current_period_end` | data e hora |  |  |  |
| `canceled_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Empresas e revendedores

### `branches` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `name` | texto(255) | sim |  |  |
| `code` | texto(30) | sim |  |  |
| `is_headquarters` | sim/não | sim | `false` |  |
| `address` | json |  |  |  |
| `status` | texto(20) | sim | `'active'::character varying` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `deleted_at` | data e hora |  |  |  |
| `cnpj` | texto(14) |  |  |  |
| `state_registration` | texto(14) |  |  |  |
| `municipal_registration` | texto(20) |  |  |  |
| `uf` | texto(2) |  |  |  |
| `city_ibge` | texto(7) |  |  |  |
| `pos_customer_id` | uuid |  |  | → `people` |
| `agenda_booking_slug` | texto(40) |  |  |  |

### `brands` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid | sim |  | → `resellers` |
| `display_name` | texto(255) | sim |  |  |
| `logo_path` | texto(255) |  |  |  |
| `favicon_path` | texto(255) |  |  |  |
| `colors` | json |  |  |  |
| `support_email` | texto(255) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `default_theme` | texto(10) | sim | `'system'::character varying` |  |

### `domains` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid | sim |  | → `resellers` |
| `hostname` | texto(255) | sim |  |  |
| `is_primary` | sim/não | sim | `false` |  |
| `verified_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `verification_token` | texto(64) |  |  |  |
| `last_checked_at` | data e hora |  |  |  |

### `resellers` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `name` | texto(255) | sim |  |  |
| `slug` | texto(100) | sim |  |  |
| `status` | texto(20) | sim | `'active'::character varying` |  |
| `contact_email` | texto(255) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `deleted_at` | data e hora |  |  |  |
| `max_tenants` | inteiro |  |  |  |
| `modules` | json |  |  |  |
| `suspended_reason` | texto(20) |  |  |  |
| `uf` | character |  |  |  |
| `city_ibge` | texto(7) |  |  |  |

### `tenants` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid | sim |  | → `resellers` |
| `legal_name` | texto(255) | sim |  |  |
| `trade_name` | texto(255) |  |  |  |
| `tax_id` | texto(20) |  |  |  |
| `status` | texto(20) | sim | `'active'::character varying` |  |
| `timezone` | texto(64) | sim | `'America/Sao_Paulo'::character...` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `deleted_at` | data e hora |  |  |  |
| `max_users` | inteiro |  |  |  |
| `max_branches` | inteiro |  |  |  |
| `modules` | json |  |  |  |
| `suspended_reason` | texto(20) |  |  |  |
| `allow_negative_stock` | sim/não | sim | `false` |  |
| `fin_interest_monthly_bp` | inteiro | sim | `100` |  |
| `fin_fine_bp` | inteiro | sim | `200` |  |
| `fiscal_exclude_icms_from_pis_cofins` | sim/não | sim | `true` |  |
| `pos_scale_prefix` | texto(1) | sim | `'2'::character varying` |  |
| `pos_scale_code_digits` | inteiro | sim | `'5'::smallint` |  |
| `pos_scale_mode` | texto(6) | sim | `'price'::character varying` |  |
| `fiscal_presumption` | json |  |  |  |
| `fiscal_sped` | json |  |  |  |
| `food_service_fee_pct` | decimal(5,2) | sim | `'10'::numeric` |  |
| `food_delivery_fee_cents` | inteiro | sim | `'0'::bigint` |  |
| `agenda_slot_minutes` | inteiro | sim | `'15'::smallint` |  |
| `agenda_booking` | json |  |  |  |
| `agenda_reminder_hours` | inteiro | sim | `'24'::smallint` |  |

## Estoque

### `stock_balances` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `product_id` | uuid | sim |  | → `products` |
| `quantity` | decimal(15,3) | sim | `'0'::numeric` |  |
| `reserved` | decimal(15,3) | sim | `'0'::numeric` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `stock_movements` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `product_id` | uuid | sim |  | → `products` |
| `direction` | texto(3) | sim |  |  |
| `reason` | texto(30) | sim |  |  |
| `quantity` | decimal(15,3) | sim |  |  |
| `balance_after` | decimal(15,3) | sim |  |  |
| `unit_cost_cents` | inteiro |  |  |  |
| `document_type` | texto(30) |  |  |  |
| `document_id` | uuid |  |  |  |
| `notes` | texto(255) |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora | sim | `CURRENT_TIMESTAMP` |  |
| `seq` | inteiro | sim |  |  |

## Financeiro

### `cash_sessions` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `account_id` | uuid | sim |  | → `financial_accounts` |
| `status` | texto(10) | sim | `'open'::character varying` |  |
| `opening_balance_cents` | inteiro | sim |  |  |
| `opened_by` | uuid |  |  |  |
| `opened_at` | data e hora | sim |  |  |
| `expected_cents` | inteiro |  |  |  |
| `counted_cents` | inteiro |  |  |  |
| `difference_cents` | inteiro |  |  |  |
| `closed_by` | uuid |  |  |  |
| `closed_at` | data e hora |  |  |  |
| `notes` | texto(255) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `financial_accounts` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid |  |  | → `branches` |
| `type` | texto(10) | sim |  |  |
| `name` | texto(80) | sim |  |  |
| `bank_code` | texto(5) |  |  |  |
| `agency` | texto(10) |  |  |  |
| `number` | texto(20) |  |  |  |
| `opening_balance_cents` | inteiro | sim | `'0'::bigint` |  |
| `opening_date` | data | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `financial_categories` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `parent_id` | uuid |  |  | → `financial_categories` |
| `type` | texto(10) | sim |  |  |
| `name` | texto(80) | sim |  |  |
| `system_key` | texto(30) |  |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `financial_entries` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `account_id` | uuid | sim |  | → `financial_accounts` |
| `direction` | texto(3) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `entry_date` | data | sim |  |  |
| `category_id` | uuid |  |  | → `financial_categories` |
| `title_id` | uuid |  |  | → `titles` |
| `cash_session_id` | uuid |  |  | → `cash_sessions` |
| `transfer_id` | uuid |  |  |  |
| `reverses_entry_id` | uuid |  |  |  |
| `origin` | texto(20) | sim |  |  |
| `description` | texto(200) | sim |  |  |
| `reconciled_at` | data e hora |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `seq` | inteiro | sim |  |  |

### `settlements` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `title_id` | uuid | sim |  | → `titles` |
| `entry_id` | uuid | sim |  | → `financial_entries` |
| `payment_method_id` | uuid |  |  | → `payment_methods` |
| `paid_at` | data | sim |  |  |
| `principal_cents` | inteiro | sim |  |  |
| `interest_cents` | inteiro | sim | `'0'::bigint` |  |
| `fine_cents` | inteiro | sim | `'0'::bigint` |  |
| `discount_cents` | inteiro | sim | `'0'::bigint` |  |
| `total_cents` | inteiro | sim |  |  |
| `reversed_at` | data e hora |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `statement_imports` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `account_id` | uuid | sim |  | → `financial_accounts` |
| `file_name` | texto(200) | sim |  |  |
| `period_start` | data |  |  |  |
| `period_end` | data |  |  |  |
| `lines_count` | inteiro | sim | `0` |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `statement_lines` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `statement_import_id` | uuid | sim |  | → `statement_imports` |
| `account_id` | uuid | sim |  | → `financial_accounts` |
| `fitid` | texto(100) | sim |  |  |
| `posted_at` | data | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `memo` | texto(255) |  |  |  |
| `status` | texto(10) | sim | `'unmatched'::character varying` |  |
| `entry_id` | uuid |  |  | → `financial_entries` |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `titles` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid |  |  | → `branches` |
| `kind` | texto(12) | sim |  |  |
| `number` | inteiro | sim |  |  |
| `person_id` | uuid |  |  | → `people` |
| `category_id` | uuid |  |  | → `financial_categories` |
| `description` | texto(200) | sim |  |  |
| `document_type` | texto(30) |  |  |  |
| `document_id` | uuid |  |  |  |
| `installment` | inteiro | sim | `'1'::smallint` |  |
| `installments` | inteiro | sim | `'1'::smallint` |  |
| `issue_date` | data | sim |  |  |
| `due_date` | data | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `paid_cents` | inteiro | sim | `'0'::bigint` |  |
| `deducted_cents` | inteiro | sim | `'0'::bigint` |  |
| `interest_cents` | inteiro | sim | `'0'::bigint` |  |
| `fine_cents` | inteiro | sim | `'0'::bigint` |  |
| `discount_cents` | inteiro | sim | `'0'::bigint` |  |
| `status` | texto(10) | sim | `'open'::character varying` |  |
| `notes` | texto(500) |  |  |  |
| `canceled_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Fiscal

### `document_taxes` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `document_type` | texto(20) | sim |  |  |
| `document_id` | uuid | sim |  |  |
| `item_id` | uuid | sim |  |  |
| `tax` | texto(16) | sim |  |  |
| `code` | texto(4) |  |  |  |
| `base_cents` | inteiro | sim |  |  |
| `rate` | decimal(9,4) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `details` | json |  |  |  |
| `rule_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `fiscal_cests`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_cests_id_seq':...` |  |
| `code` | texto(7) | sim |  |  |
| `segment` | texto(200) |  |  |  |
| `description` | texto(1000) | sim |  |  |
| `ncm_prefixes` | json | sim |  |  |
| `valid_from` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(100) |  |  |  |

### `fiscal_cfops`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `code` | texto(4) | sim |  |  |
| `description` | texto(500) | sim |  |  |
| `direction` | texto(3) | sim |  |  |
| `scope` | texto(12) | sim |  |  |
| `valid_from` | data |  |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(100) |  |  |  |

### `fiscal_class_trib`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_class_trib_id_...` |  |
| `code` | texto(6) | sim |  |  |
| `cst` | texto(3) | sim |  |  |
| `description` | texto(1000) | sim |  |  |
| `ibs_reduction_pct` | decimal(7,4) | sim | `'0'::numeric` |  |
| `cbs_reduction_pct` | decimal(7,4) | sim | `'0'::numeric` |  |
| `attributes` | json |  |  |  |
| `valid_from` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(200) |  |  |  |

### `fiscal_csts`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_csts_id_seq'::...` |  |
| `tax` | texto(10) | sim |  |  |
| `code` | texto(3) | sim |  |  |
| `description` | texto(500) | sim |  |  |
| `direction` | texto(4) |  |  |  |
| `valid_from` | data |  |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(100) |  |  |  |

### `fiscal_document_events` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `document_id` | uuid | sim |  | → `fiscal_documents` |
| `type` | texto(12) | sim |  |  |
| `sequence` | inteiro | sim | `'1'::smallint` |  |
| `payload` | json |  |  |  |
| `request_xml` | texto longo |  |  |  |
| `response_xml` | texto longo |  |  |  |
| `status` | texto(12) | sim |  |  |
| `status_code` | inteiro |  |  |  |
| `status_message` | texto(255) |  |  |  |
| `protocol` | texto(20) |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `fiscal_documents` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `model` | inteiro | sim |  |  |
| `series` | inteiro | sim |  |  |
| `number` | inteiro | sim |  |  |
| `access_key` | texto(50) | sim |  |  |
| `environment` | inteiro | sim |  |  |
| `emission_type` | inteiro | sim | `'1'::smallint` |  |
| `status` | texto(12) | sim |  |  |
| `source_type` | texto(20) |  |  |  |
| `source_id` | uuid |  |  |  |
| `operation_id` | uuid |  |  | → `fiscal_operations` |
| `recipient_name` | texto(200) |  |  |  |
| `recipient_document` | texto(14) |  |  |  |
| `total_cents` | inteiro | sim |  |  |
| `issued_at` | data e hora | sim |  |  |
| `xml` | texto longo | sim |  |  |
| `authorized_xml` | texto longo |  |  |  |
| `receipt` | texto(20) |  |  |  |
| `protocol` | texto(20) |  |  |  |
| `status_code` | inteiro |  |  |  |
| `status_message` | texto(255) |  |  |  |
| `authorized_at` | data e hora |  |  |  |
| `canceled_at` | data e hora |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `attempts` | inteiro | sim | `'0'::smallint` |  |
| `next_attempt_at` | data e hora |  |  |  |
| `last_error` | texto(1000) |  |  |  |
| `previous_access_key` | texto(50) |  |  |  |

### `fiscal_emitters` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `environment` | inteiro | sim | `'2'::smallint` |  |
| `nfe_series` | inteiro | sim | `'1'::smallint` |  |
| `nfe_next_number` | inteiro | sim | `'1'::bigint` |  |
| `nfce_series` | inteiro | sim | `'1'::smallint` |  |
| `nfce_next_number` | inteiro | sim | `'1'::bigint` |  |
| `csc_id` | texto(6) |  |  |  |
| `csc_token` | texto longo |  |  |  |
| `certificate_pfx` | texto longo |  |  |  |
| `certificate_password` | texto longo |  |  |  |
| `certificate_subject` | texto(255) |  |  |  |
| `certificate_cnpj` | texto(14) |  |  |  |
| `certificate_valid_from` | data e hora |  |  |  |
| `certificate_valid_until` | data e hora |  |  |  |
| `contingency_type` | inteiro |  |  |  |
| `contingency_reason` | texto(256) |  |  |  |
| `contingency_started_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `efd_profile` | character | sim | `'A'::bpchar` |  |
| `efd_activity` | inteiro | sim | `'1'::smallint` |  |
| `nfce_offline_since` | data e hora |  |  |  |
| `nfce_offline_reason` | texto(255) |  |  |  |
| `nfse_series` | inteiro | sim | `1` |  |
| `nfse_next_number` | inteiro | sim | `'1'::bigint` |  |

### `fiscal_icms_rates`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_icms_rates_id_...` |  |
| `kind` | texto(20) | sim |  |  |
| `uf_origin` | texto(2) | sim |  |  |
| `uf_destination` | texto(2) |  |  |  |
| `rate` | decimal(7,4) | sim |  |  |
| `valid_from` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(200) | sim |  |  |
| `validated` | sim/não | sim | `false` |  |
| `notes` | texto(500) |  |  |  |

### `fiscal_monthly_inputs` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `period` | data | sim |  |  |
| `external_revenue_cents` | inteiro | sim | `'0'::bigint` |  |
| `payroll_cents` | inteiro | sim | `'0'::bigint` |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `other_revenue_cents` | inteiro | sim | `'0'::bigint` |  |

### `fiscal_ncms`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_ncms_id_seq'::...` |  |
| `code` | texto(8) | sim |  |  |
| `level` | inteiro | sim |  |  |
| `description` | texto(1000) | sim |  |  |
| `valid_from` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(100) |  |  |  |

### `fiscal_number_gaps` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `model` | inteiro | sim |  |  |
| `series` | inteiro | sim |  |  |
| `number_from` | inteiro | sim |  |  |
| `number_to` | inteiro | sim |  |  |
| `reason` | texto(255) | sim |  |  |
| `status` | texto(12) | sim |  |  |
| `status_code` | inteiro |  |  |  |
| `status_message` | texto(255) |  |  |  |
| `protocol` | texto(20) |  |  |  |
| `response_xml` | texto longo |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `fiscal_operations` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid |  |  | → `tenants` |
| `kind` | texto(30) | sim |  |  |
| `name` | texto(120) | sim |  |  |
| `direction` | texto(3) | sim |  |  |
| `purpose` | inteiro | sim |  |  |
| `is_revenue` | sim/não | sim |  |  |
| `cfops` | json | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `notes` | texto(500) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `fiscal_parameters`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_parameters_id_...` |  |
| `key` | texto(40) | sim |  |  |
| `valid_from` | data | sim |  |  |
| `value` | inteiro | sim |  |  |
| `legal_act` | texto(200) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `fiscal_reference_imports`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('fiscal_reference_impo...` |  |
| `dataset` | texto(30) | sim |  |  |
| `source` | texto(500) | sim |  |  |
| `version` | texto(200) |  |  |  |
| `rows` | inteiro | sim |  |  |
| `imported_at` | data e hora | sim |  |  |

### `fiscal_rules` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid |  |  | → `tenants` |
| `tax` | texto(12) | sim |  |  |
| `name` | texto(150) | sim |  |  |
| `operation_kind` | texto(30) |  |  |  |
| `operation_id` | uuid |  |  | → `fiscal_operations` |
| `issuer_regime` | texto(10) |  |  |  |
| `uf_origin` | texto(2) |  |  |  |
| `uf_destination` | texto(2) |  |  |  |
| `scope` | texto(12) |  |  |  |
| `recipient_type` | texto(16) |  |  |  |
| `final_consumer` | sim/não |  |  |  |
| `ncm_prefix` | texto(8) |  |  |  |
| `cest` | texto(7) |  |  |  |
| `product_origin` | inteiro |  |  |  |
| `item_nature` | texto(12) |  |  |  |
| `product_id` | uuid |  |  | → `products` |
| `result` | json | sim |  |  |
| `valid_from` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `legal_act` | texto(300) |  |  |  |
| `validated` | sim/não | sim | `false` |  |
| `active` | sim/não | sim | `true` |  |
| `notes` | texto(500) |  |  |  |
| `user_id` | uuid |  |  |  |
| `seed_key` | texto(80) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `municipality` | texto(7) |  |  |  |
| `service_code` | texto(5) |  |  |  |

### `ibge_municipalities`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `code` | texto(7) | sim |  |  |
| `name` | texto(120) | sim |  |  |
| `uf` | texto(2) | sim |  |  |

### `inbound_document_items` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `inbound_document_id` | uuid | sim |  | → `inbound_documents` |
| `position` | inteiro | sim |  |  |
| `supplier_code` | texto(60) | sim |  |  |
| `description` | texto(120) | sim |  |  |
| `gtin` | texto(14) |  |  |  |
| `ncm` | texto(8) |  |  |  |
| `cest` | texto(7) |  |  |  |
| `cfop` | texto(4) | sim |  |  |
| `unit` | texto(6) | sim |  |  |
| `quantity` | decimal(15,4) | sim |  |  |
| `gross_cents` | inteiro | sim |  |  |
| `discount_cents` | inteiro | sim | `'0'::bigint` |  |
| `freight_cents` | inteiro | sim | `'0'::bigint` |  |
| `insurance_cents` | inteiro | sim | `'0'::bigint` |  |
| `other_cents` | inteiro | sim | `'0'::bigint` |  |
| `taxes` | json | sim |  |  |
| `product_id` | uuid |  |  | → `products` |
| `conversion_factor` | decimal(12,6) | sim | `'1'::numeric` |  |
| `credits` | json |  |  |  |
| `cost_cents` | inteiro |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `inbound_documents` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `access_key` | texto(44) | sim |  |  |
| `model` | inteiro | sim |  |  |
| `series` | inteiro | sim |  |  |
| `number` | inteiro | sim |  |  |
| `issued_at` | data e hora | sim |  |  |
| `operation_name` | texto(60) |  |  |  |
| `supplier_id` | uuid | sim |  | → `people` |
| `supplier_document` | texto(14) | sim |  |  |
| `supplier_name` | texto(200) | sim |  |  |
| `supplier_uf` | texto(2) |  |  |  |
| `supplier_crt` | inteiro |  |  |  |
| `products_cents` | inteiro | sim |  |  |
| `total_cents` | inteiro | sim |  |  |
| `totals` | json |  |  |  |
| `installments` | json |  |  |  |
| `protocol` | texto(20) |  |  |  |
| `authorized` | sim/não | sim | `false` |  |
| `status` | texto(10) | sim | `'pending'::character varying` |  |
| `purchase_order_id` | uuid |  |  | → `purchase_orders` |
| `divergences` | json |  |  |  |
| `xml` | texto longo | sim |  |  |
| `user_id` | uuid |  |  |  |
| `received_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `lalur_entries` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `period` | data | sim |  |  |
| `kind` | texto(20) | sim |  |  |
| `applies_to` | texto(6) | sim |  |  |
| `description` | texto(200) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `legal_basis` | texto(200) |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `simples_credit_rates` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `period` | data | sim |  |  |
| `rate` | decimal(7,4) | sim |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `sped_files` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `kind` | texto(14) | sim |  |  |
| `branch_id` | uuid |  |  | → `branches` |
| `period` | data | sim |  |  |
| `content` | texto longo | sim |  |  |
| `hash` | texto(64) | sim |  |  |
| `lines` | inteiro | sim |  |  |
| `report` | json | sim |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `tax_assessments` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `kind` | texto(12) | sim |  |  |
| `period` | data | sim |  |  |
| `status` | texto(8) | sim | `'closed'::character varying` |  |
| `result` | json | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `due_date` | data | sim |  |  |
| `title_id` | uuid |  |  | → `titles` |
| `closed_by` | uuid |  |  |  |
| `closed_at` | data e hora |  |  |  |
| `reopened_by` | uuid |  |  |  |
| `reopened_at` | data e hora |  |  |  |
| `reopen_reason` | texto(255) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `branch_id` | uuid |  |  | → `branches` |

### `tenant_fiscal_profiles` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `valid_from` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `regime` | texto(10) | sim |  |  |
| `crt` | inteiro | sim |  |  |
| `pis_cofins_regime` | texto(15) | sim |  |  |
| `irpj_period` | texto(15) | sim |  |  |
| `estimate_method` | texto(20) |  |  |  |
| `simples_annexes` | json |  |  |  |
| `simples_sublimit_exceeded` | sim/não | sim | `false` |  |
| `main_cnae` | texto(7) |  |  |  |
| `secondary_cnaes` | json |  |  |  |
| `notes` | texto(500) |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Food

### `food_reservations` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `table_id` | uuid |  |  | → `food_tables` |
| `name` | texto(120) | sim |  |  |
| `phone` | texto(20) |  |  |  |
| `people` | inteiro | sim | `'2'::smallint` |  |
| `reserved_for` | data e hora | sim |  |  |
| `status` | texto(10) | sim | `'booked'::character varying` |  |
| `notes` | texto(255) |  |  |  |
| `tab_id` | uuid |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `food_tab_items` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `tab_id` | uuid | sim |  | → `food_tabs` |
| `product_id` | uuid | sim |  | → `products` |
| `description` | texto(200) | sim |  |  |
| `quantity` | decimal(12,3) | sim |  |  |
| `unit_price_cents` | inteiro | sim |  |  |
| `modifiers` | json |  |  |  |
| `notes` | texto(200) |  |  |  |
| `station` | texto(20) | sim |  |  |
| `status` | texto(10) | sim | `'pending'::character varying` |  |
| `cancel_reason` | texto(255) |  |  |  |
| `sent_at` | data e hora |  |  |  |
| `ready_at` | data e hora |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `food_tables` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `number` | inteiro | sim |  |  |
| `name` | texto(40) |  |  |  |
| `seats` | inteiro | sim | `'4'::smallint` |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `food_tabs` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `number` | inteiro | sim |  |  |
| `table_id` | uuid |  |  | → `food_tables` |
| `label` | texto(80) |  |  |  |
| `people` | inteiro | sim | `'1'::smallint` |  |
| `status` | texto(10) | sim | `'open'::character varying` |  |
| `service_fee_pct` | decimal(5,2) | sim | `'10'::numeric` |  |
| `sales_order_id` | uuid |  |  |  |
| `cancel_reason` | texto(255) |  |  |  |
| `opened_by` | uuid |  |  |  |
| `opened_at` | data e hora | sim |  |  |
| `closed_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `kind` | texto(10) | sim | `'table'::character varying` |  |
| `customer_name` | texto(120) |  |  |  |
| `customer_phone` | texto(20) |  |  |  |
| `address` | json |  |  |  |
| `delivery_fee_cents` | inteiro | sim | `'0'::bigint` |  |
| `delivery_status` | texto(12) |  |  |  |
| `driver` | texto(80) |  |  |  |
| `dispatched_at` | data e hora |  |  |  |
| `delivered_at` | data e hora |  |  |  |

### `product_modifier_groups` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `product_id` | uuid | sim |  | → `products` |
| `name` | texto(80) | sim |  |  |
| `min_choices` | inteiro | sim | `'0'::smallint` |  |
| `max_choices` | inteiro | sim | `'1'::smallint` |  |
| `position` | inteiro | sim | `'0'::smallint` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `product_modifiers` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `group_id` | uuid | sim |  | → `product_modifier_groups` |
| `name` | texto(80) | sim |  |  |
| `price_cents` | inteiro | sim | `'0'::bigint` |  |
| `active` | sim/não | sim | `true` |  |
| `position` | inteiro | sim | `'0'::smallint` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Identidade e acesso

### `password_reset_tokens`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `email` | texto(255) | sim |  |  |
| `token` | texto(255) | sim |  |  |
| `created_at` | data e hora |  |  |  |

### `permissions`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `code` | texto(100) | sim |  |  |
| `module` | texto(50) | sim |  |  |
| `description` | texto(255) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `personal_access_tokens`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('personal_access_token...` |  |
| `tokenable_type` | texto(255) | sim |  |  |
| `tokenable_id` | uuid | sim |  |  |
| `name` | texto longo | sim |  |  |
| `token` | texto(64) | sim |  |  |
| `abilities` | texto longo |  |  |  |
| `last_used_at` | data e hora |  |  |  |
| `expires_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `role_permissions`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `role_id` | uuid | sim |  | → `roles` |
| `permission_id` | uuid | sim |  | → `permissions` |

### `roles`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid |  |  | → `resellers` |
| `tenant_id` | uuid |  |  | → `tenants` |
| `name` | texto(255) | sim |  |  |
| `slug` | texto(100) | sim |  |  |
| `scope` | texto(20) | sim | `'tenant'::character varying` |  |
| `description` | texto(255) |  |  |  |
| `is_system` | sim/não | sim | `false` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `sessions`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | texto(255) | sim |  |  |
| `user_id` | uuid |  |  |  |
| `ip_address` | texto(45) |  |  |  |
| `user_agent` | texto longo |  |  |  |
| `payload` | texto longo | sim |  |  |
| `last_activity` | inteiro | sim |  |  |

### `user_profiles`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `user_id` | uuid | sim |  | → `users` |
| `phone` | texto(30) |  |  |  |
| `locale` | texto(10) | sim | `'pt_BR'::character varying` |  |
| `timezone` | texto(64) | sim | `'America/Sao_Paulo'::character...` |  |
| `avatar_path` | texto(255) |  |  |  |
| `preferences` | json |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `user_roles`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `user_id` | uuid | sim |  | → `users` |
| `role_id` | uuid | sim |  | → `roles` |

### `users`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `reseller_id` | uuid |  |  | → `resellers` |
| `tenant_id` | uuid |  |  | → `tenants` |
| `name` | texto(255) | sim |  |  |
| `email` | texto(255) | sim |  |  |
| `email_verified_at` | data e hora |  |  |  |
| `password` | texto(255) | sim |  |  |
| `mfa_secret` | texto longo |  |  |  |
| `mfa_recovery_codes` | texto longo |  |  |  |
| `mfa_enabled_at` | data e hora |  |  |  |
| `mfa_last_used_step` | inteiro |  |  |  |
| `is_platform_admin` | sim/não | sim | `false` |  |
| `status` | texto(20) | sim | `'active'::character varying` |  |
| `last_login_at` | data e hora |  |  |  |
| `last_login_ip` | texto(45) |  |  |  |
| `remember_token` | texto(100) |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `deleted_at` | data e hora |  |  |  |

## PDV

### `pos_payments` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `sales_order_id` | uuid | sim |  | → `sales_orders` |
| `payment_method_id` | uuid | sim |  | → `payment_methods` |
| `method_type` | texto(12) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `change_cents` | inteiro | sim | `'0'::bigint` |  |
| `cash_session_id` | uuid |  |  | → `cash_sessions` |
| `title_id` | uuid |  |  | → `titles` |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `charge_id` | uuid |  |  |  |

## Pagamentos

### `payment_accounts` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid |  |  | → `tenants` |
| `reseller_id` | uuid |  |  | → `resellers` |
| `provider` | texto(20) | sim |  |  |
| `environment` | texto(10) | sim | `'sandbox'::character varying` |  |
| `access_token` | texto longo |  |  |  |
| `public_key` | texto(120) |  |  |  |
| `webhook_secret` | texto longo |  |  |  |
| `financial_account_id` | uuid |  |  | → `financial_accounts` |
| `methods` | json | sim |  |  |
| `boleto_days` | inteiro | sim | `'3'::smallint` |  |
| `pix_minutes` | inteiro | sim | `'1440'::smallint` |  |
| `active` | sim/não | sim | `true` |  |
| `last_check_status` | texto(20) |  |  |  |
| `last_check_message` | texto(255) |  |  |  |
| `last_check_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `payment_charges` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid |  |  | → `tenants` |
| `reseller_id` | uuid |  |  | → `resellers` |
| `account_id` | uuid | sim |  | → `payment_accounts` |
| `payable_type` | texto(20) | sim |  |  |
| `payable_id` | uuid | sim |  |  |
| `customer_tenant_id` | uuid |  |  |  |
| `customer_reseller_id` | uuid |  |  |  |
| `method` | texto(12) | sim |  |  |
| `amount_cents` | inteiro | sim |  |  |
| `status` | texto(12) | sim | `'pending'::character varying` |  |
| `provider_id` | texto(80) |  |  |  |
| `provider_status` | texto(40) |  |  |  |
| `pix_code` | texto longo |  |  |  |
| `pix_qr_base64` | texto longo |  |  |  |
| `boleto_url` | texto(500) |  |  |  |
| `boleto_barcode` | texto(80) |  |  |  |
| `checkout_url` | texto(500) |  |  |  |
| `expires_at` | data e hora |  |  |  |
| `paid_at` | data e hora |  |  |  |
| `paid_cents` | inteiro |  |  |  |
| `fee_cents` | inteiro |  |  |  |
| `settlement_id` | uuid |  |  |  |
| `error` | texto(500) |  |  |  |
| `next_check_at` | data e hora |  |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `terminal_id` | uuid |  |  |  |

### `payment_terminals` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `account_id` | uuid | sim |  | → `payment_accounts` |
| `device_id` | texto(120) | sim |  |  |
| `name` | texto(80) | sim |  |  |
| `active` | sim/não | sim | `true` |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `payment_webhooks`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `provider` | texto(20) | sim |  |  |
| `account_id` | uuid |  |  |  |
| `headers` | json | sim |  |  |
| `query` | json | sim |  |  |
| `body` | texto longo | sim |  |  |
| `status` | texto(12) | sim | `'received'::character varying` |  |
| `message` | texto(500) |  |  |  |
| `processed_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Pet

### `pet_records` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `pet_id` | uuid | sim |  | → `pets` |
| `professional_id` | uuid |  |  | → `agenda_professionals` |
| `appointment_id` | uuid |  |  | → `agenda_appointments` |
| `kind` | texto(12) | sim |  |  |
| `performed_on` | data | sim |  |  |
| `body` | json | sim |  |  |
| `next_due_on` | data |  |  |  |
| `reminder_sent_at` | data e hora |  |  |  |
| `signature` | json | sim |  |  |
| `author_id` | uuid | sim |  |  |
| `created_at` | data e hora | sim |  |  |

### `pets` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `tutor_id` | uuid | sim |  | → `people` |
| `name` | texto(80) | sim |  |  |
| `species` | texto(10) | sim |  |  |
| `breed` | texto(80) |  |  |  |
| `sex` | texto(6) |  |  |  |
| `birth_date` | data |  |  |  |
| `neutered` | sim/não | sim | `false` |  |
| `color` | texto(60) |  |  |  |
| `size` | texto(6) |  |  |  |
| `microchip` | texto(20) |  |  |  |
| `weight_kg` | decimal(6,2) |  |  |  |
| `allergies` | texto(500) |  |  |  |
| `notes` | texto(2000) |  |  |  |
| `deceased_on` | data |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Plataforma (infraestrutura)

### `cache`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `key` | texto(255) | sim |  |  |
| `value` | texto longo | sim |  |  |
| `expiration` | inteiro | sim |  |  |

### `cache_locks`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `key` | texto(255) | sim |  |  |
| `owner` | texto(255) | sim |  |  |
| `expiration` | inteiro | sim |  |  |

### `failed_jobs`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('failed_jobs_id_seq'::...` |  |
| `uuid` | texto(255) | sim |  |  |
| `connection` | texto(255) | sim |  |  |
| `queue` | texto(255) | sim |  |  |
| `payload` | texto longo | sim |  |  |
| `exception` | texto longo | sim |  |  |
| `failed_at` | data e hora | sim | `CURRENT_TIMESTAMP` |  |

### `job_batches`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | texto(255) | sim |  |  |
| `name` | texto(255) | sim |  |  |
| `total_jobs` | inteiro | sim |  |  |
| `pending_jobs` | inteiro | sim |  |  |
| `failed_jobs` | inteiro | sim |  |  |
| `failed_job_ids` | texto longo | sim |  |  |
| `options` | texto longo |  |  |  |
| `cancelled_at` | inteiro |  |  |  |
| `created_at` | inteiro | sim |  |  |
| `finished_at` | inteiro |  |  |  |

### `jobs`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('jobs_id_seq'::regclas...` |  |
| `queue` | texto(255) | sim |  |  |
| `payload` | texto longo | sim |  |  |
| `attempts` | inteiro | sim |  |  |
| `reserved_at` | inteiro |  |  |  |
| `available_at` | inteiro | sim |  |  |
| `created_at` | inteiro | sim |  |  |

### `migrations`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | inteiro | sim | `nextval('migrations_id_seq'::r...` |  |
| `migration` | texto(255) | sim |  |  |
| `batch` | inteiro | sim |  |  |

### `notifications`

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `type` | texto(255) | sim |  |  |
| `notifiable_type` | texto(255) | sim |  |  |
| `notifiable_id` | uuid | sim |  |  |
| `data` | texto longo | sim |  |  |
| `read_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

## Vendas e compras

### `document_sequences` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `tenant_id` | uuid | sim |  | → `tenants` |
| `key` | texto(30) | sim |  |  |
| `last_number` | inteiro | sim | `'0'::bigint` |  |

### `purchase_order_items` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `purchase_order_id` | uuid | sim |  | → `purchase_orders` |
| `product_id` | uuid | sim |  | → `products` |
| `description` | texto(200) | sim |  |  |
| `quantity` | decimal(15,3) | sim |  |  |
| `unit_cost_cents` | inteiro | sim |  |  |
| `total_cents` | inteiro | sim |  |  |
| `position` | inteiro | sim |  |  |

### `purchase_orders` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `number` | inteiro | sim |  |  |
| `status` | texto(20) | sim | `'draft'::character varying` |  |
| `supplier_id` | uuid | sim |  | → `people` |
| `payment_term_id` | uuid |  |  | → `payment_terms` |
| `issue_date` | data | sim |  |  |
| `expected_date` | data |  |  |  |
| `total_cents` | inteiro | sim | `'0'::bigint` |  |
| `notes` | texto(1000) |  |  |  |
| `user_id` | uuid |  |  |  |
| `received_at` | data e hora |  |  |  |
| `canceled_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `source` | texto(6) | sim | `'manual'::character varying` |  |
| `invoice_key` | texto(44) |  |  |  |
| `payable_cents` | inteiro |  |  |  |

### `return_items` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `return_id` | uuid | sim |  | → `returns` |
| `product_id` | uuid | sim |  | → `products` |
| `quantity` | decimal(15,3) | sim |  |  |
| `unit_amount_cents` | inteiro | sim |  |  |
| `total_cents` | inteiro | sim |  |  |

### `returns` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `kind` | texto(10) | sim |  |  |
| `number` | inteiro | sim |  |  |
| `sales_order_id` | uuid |  |  | → `sales_orders` |
| `purchase_order_id` | uuid |  |  | → `purchase_orders` |
| `total_cents` | inteiro | sim |  |  |
| `reason` | texto(255) | sim |  |  |
| `user_id` | uuid |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |

### `sales_order_items` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `sales_order_id` | uuid | sim |  | → `sales_orders` |
| `product_id` | uuid | sim |  | → `products` |
| `description` | texto(200) | sim |  |  |
| `quantity` | decimal(15,3) | sim |  |  |
| `unit_price_cents` | inteiro | sim |  |  |
| `discount_cents` | inteiro | sim | `'0'::bigint` |  |
| `total_cents` | inteiro | sim |  |  |
| `position` | inteiro | sim |  |  |
| `cfop` | texto(4) |  |  |  |
| `order_discount_cents` | inteiro | sim | `'0'::bigint` |  |
| `taxes_added_cents` | inteiro | sim | `'0'::bigint` |  |
| `tax_memory` | json |  |  |  |

### `sales_orders` · RLS

| Coluna | Tipo | Obrigatória | Padrão | Referência |
|---|---|---|---|---|
| `id` | uuid | sim |  |  |
| `tenant_id` | uuid | sim |  | → `tenants` |
| `branch_id` | uuid | sim |  | → `branches` |
| `type` | texto(10) | sim |  |  |
| `number` | inteiro | sim |  |  |
| `status` | texto(20) | sim | `'draft'::character varying` |  |
| `customer_id` | uuid | sim |  | → `people` |
| `price_table_id` | uuid |  |  | → `price_tables` |
| `payment_method_id` | uuid |  |  | → `payment_methods` |
| `payment_term_id` | uuid |  |  | → `payment_terms` |
| `quote_id` | uuid |  |  |  |
| `issue_date` | data | sim |  |  |
| `valid_until` | data |  |  |  |
| `subtotal_cents` | inteiro | sim | `'0'::bigint` |  |
| `discount_cents` | inteiro | sim | `'0'::bigint` |  |
| `total_cents` | inteiro | sim | `'0'::bigint` |  |
| `notes` | texto(1000) |  |  |  |
| `user_id` | uuid |  |  |  |
| `confirmed_at` | data e hora |  |  |  |
| `invoiced_at` | data e hora |  |  |  |
| `canceled_at` | data e hora |  |  |  |
| `created_at` | data e hora |  |  |  |
| `updated_at` | data e hora |  |  |  |
| `fiscal_operation_id` | uuid |  |  | → `fiscal_operations` |
| `fiscal_status` | texto(10) | sim | `'none'::character varying` |  |
| `fiscal_messages` | json |  |  |  |
| `tax_totals` | json |  |  |  |
| `taxes_added_cents` | inteiro | sim | `'0'::bigint` |  |
| `taxes_frozen_at` | data e hora |  |  |  |
| `channel` | texto(10) | sim | `'backoffice'::character varyin...` |  |
| `withheld_cents` | inteiro | sim | `'0'::bigint` |  |
| `service_fee_cents` | inteiro | sim | `'0'::bigint` |  |
| `delivery_fee_cents` | inteiro | sim | `'0'::bigint` |  |
| `client_ref` | texto(40) |  |  |  |
| `offline_sold_at` | data e hora |  |  |  |
