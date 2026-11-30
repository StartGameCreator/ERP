<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Gera o dicionário de dados (docs/database/dicionario-de-dados.md) a partir do banco: tabelas por módulo, colunas,
 * tipos, obrigatoriedade, padrão, chaves estrangeiras e se a tabela tem isolamento por empresa (RLS). Rodar depois de
 * novas migrations para manter o documento em dia.
 */
class DataDictionary extends Command
{
    protected $signature = 'erp:docs:data-dictionary {--output=docs/database/dicionario-de-dados.md}';

    protected $description = 'Gera o dicionário de dados a partir do esquema do banco';

    /** Prefixo da tabela → módulo (o primeiro que casar). */
    private const MODULES = [
        // Específicos primeiro (o primeiro prefixo que casar vence).
        'payment_methods' => 'Cadastros', 'payment_terms' => 'Cadastros', 'supplier_products' => 'Cadastros', 'returns' => 'Vendas e compras',
        'plan_prices' => 'Cobrança da plataforma', 'lalur_' => 'Fiscal', 'simples_' => 'Fiscal', 'tenant_fiscal' => 'Fiscal', 'ibge_' => 'Fiscal',
        'agenda_' => 'Agenda', 'agro_' => 'Agro', 'clinic_' => 'Clínicas', 'pet' => 'Pet', 'food_' => 'Food', 'product_modifier' => 'Food',
        'pos_' => 'PDV', 'payment_' => 'Pagamentos', 'fiscal_' => 'Fiscal', 'document_taxes' => 'Fiscal', 'sped_' => 'Fiscal', 'tax_' => 'Fiscal', 'inbound_' => 'Fiscal',
        'titles' => 'Financeiro', 'title_' => 'Financeiro', 'financial_' => 'Financeiro', 'cash_' => 'Financeiro', 'settlement' => 'Financeiro', 'bank_' => 'Financeiro', 'statement' => 'Financeiro', 'finance_' => 'Financeiro',
        'sales_' => 'Vendas e compras', 'purchase_' => 'Vendas e compras', 'return_' => 'Vendas e compras', 'quote' => 'Vendas e compras', 'document_sequences' => 'Vendas e compras',
        'stock_' => 'Estoque', 'people' => 'Cadastros', 'products' => 'Cadastros', 'units' => 'Cadastros', 'categories' => 'Cadastros', 'price_' => 'Cadastros', 'payment_methods' => 'Cadastros', 'payment_terms' => 'Cadastros',
        'plans' => 'Cobrança da plataforma', 'subscriptions' => 'Cobrança da plataforma', 'invoices' => 'Cobrança da plataforma', 'billing_' => 'Cobrança da plataforma',
        'tenants' => 'Empresas e revendedores', 'resellers' => 'Empresas e revendedores', 'branches' => 'Empresas e revendedores', 'domains' => 'Empresas e revendedores', 'brands' => 'Empresas e revendedores',
        'users' => 'Identidade e acesso', 'user_' => 'Identidade e acesso', 'roles' => 'Identidade e acesso', 'role_' => 'Identidade e acesso', 'permission' => 'Identidade e acesso',
        'personal_access_tokens' => 'Identidade e acesso', 'password_' => 'Identidade e acesso', 'sessions' => 'Identidade e acesso', 'invitations' => 'Identidade e acesso', 'mfa_' => 'Identidade e acesso',
        'audit_' => 'Auditoria', 'notifications' => 'Plataforma (infraestrutura)',
    ];

    public function handle(): int
    {
        $db = DB::connection('pgsql_owner');
        $tables = collect($db->select("SELECT c.relname AS name, c.relrowsecurity AS rls, obj_description(c.oid) AS comment
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r' ORDER BY c.relname"));
        $columns = collect($db->select("SELECT table_name, column_name, data_type, character_maximum_length AS len, numeric_precision AS prec, numeric_scale AS scale,
            is_nullable, column_default, col_description((quote_ident(table_name))::regclass, ordinal_position) AS comment
            FROM information_schema.columns WHERE table_schema = 'public' ORDER BY table_name, ordinal_position"))->groupBy('table_name');
        $fks = collect($db->select("SELECT tc.table_name, kcu.column_name, ccu.table_name AS ref FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema
            JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
            WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = 'public'"))->groupBy(fn ($r) => $r->table_name.'.'.$r->column_name);

        $groups = $tables->groupBy(fn ($t) => $this->module($t->name))->sortKeys();
        $md = ['# Dicionário de dados', '', '> Gerado por `php artisan erp:docs:data-dictionary` a partir do banco ('.now()->format('d/m/Y').'). Não edite à mão: rode o comando de novo após novas migrations.', '',
            'Convenções: chaves são UUID; valores em dinheiro em **centavos** (`*_cents`); datas/horas em UTC; **RLS** = a tabela só mostra as linhas da empresa da sessão (ver ADR 0005/3A).', '',
            sprintf('%d tabelas em %d grupos.', $tables->count(), $groups->count()), ''];
        foreach ($groups as $module => $list) {
            $md[] = "- [{$module}](#".str($module)->slug().') — '.$list->count().' tabela(s)';
        }
        foreach ($groups as $module => $list) {
            $md[] = '';
            $md[] = "## {$module}";
            foreach ($list as $t) {
                $md[] = '';
                $md[] = "### `{$t->name}`".($t->rls ? ' · RLS' : '');
                if ($t->comment) {
                    $md[] = '';
                    $md[] = $t->comment;
                }
                $md[] = '';
                $md[] = '| Coluna | Tipo | Obrigatória | Padrão | Referência |';
                $md[] = '|---|---|---|---|---|';
                foreach ($columns[$t->name] ?? [] as $c) {
                    $ref = isset($fks[$t->name.'.'.$c->column_name]) ? '→ `'.$fks[$t->name.'.'.$c->column_name][0]->ref.'`' : '';
                    $default = $c->column_default !== null ? '`'.str($c->column_default)->limit(30)->replace('|', '\|').'`' : '';
                    $md[] = sprintf('| `%s` | %s | %s | %s | %s |', $c->column_name, $this->type($c), $c->is_nullable === 'NO' ? 'sim' : '', $default, $ref);
                }
            }
        }
        $path = base_path($this->option('output'));
        File::ensureDirectoryExists(dirname($path));
        File::put($path, implode("\n", $md)."\n");
        $this->info("Dicionário gerado: {$this->option('output')} ({$tables->count()} tabelas).");

        return self::SUCCESS;
    }

    private function module(string $table): string
    {
        foreach (self::MODULES as $prefix => $module) {
            if (str_starts_with($table, $prefix)) {
                return $module;
            }
        }

        return 'Plataforma (infraestrutura)';
    }

    private function type(object $c): string
    {
        return match ($c->data_type) {
            'character varying' => 'texto'.($c->len ? "({$c->len})" : ''),
            'text' => 'texto longo', 'uuid' => 'uuid', 'boolean' => 'sim/não', 'jsonb', 'json' => 'json',
            'bigint', 'integer', 'smallint' => 'inteiro', 'numeric' => "decimal({$c->prec},{$c->scale})",
            'date' => 'data', 'timestamp without time zone', 'timestamp with time zone' => 'data e hora', 'time without time zone' => 'hora',
            default => $c->data_type,
        };
    }
}
