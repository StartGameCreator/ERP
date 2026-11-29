<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 15 — Agro (lavoura): fazendas, talhões, safras, plantios, caderno de campo e resultado da safra.
 *
 * agro_farms: propriedades (filial onde ficam o estoque de insumos e a produção; área, CAR, inscrição de produtor).
 * agro_fields: talhões da fazenda (área em ha).
 * agro_seasons: safra de uma cultura (ex.: Soja 2026/27), com o produto colhido (estoque) e a meta de produtividade.
 * agro_plantings: o que foi plantado em cada talhão na safra (área, cultivar, datas).
 * agro_operations: caderno de campo — preparo, plantio, adubação, pulverização, irrigação, colheita e outras; custo de
 *   serviços (máquina, mão de obra), carência (pulverização) e quantidade colhida (colheita).
 * agro_operation_inputs: insumos usados (baixam do estoque da fazenda) com o custo unitário do momento.
 */
return new class extends Migration
{
    private const TABLES = ['agro_farms', 'agro_fields', 'agro_seasons', 'agro_plantings', 'agro_operations', 'agro_operation_inputs'];

    public function up(): void
    {
        Schema::create('agro_farms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->string('name', 120);
            $t->decimal('area_ha', 12, 4)->nullable();
            $t->string('city', 80)->nullable();
            $t->string('uf', 2)->nullable();
            $t->string('car_code', 60)->nullable();           // Cadastro Ambiental Rural
            $t->string('state_registration', 20)->nullable(); // inscrição estadual de produtor rural
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('agro_fields', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('farm_id')->constrained('agro_farms')->cascadeOnDelete();
            $t->string('name', 60);
            $t->decimal('area_ha', 12, 4);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['farm_id', 'name']);
        });
        Schema::create('agro_seasons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('farm_id')->constrained('agro_farms')->restrictOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete(); // o que se colhe (ex.: Soja em grão, saca 60 kg)
            $t->string('name', 80);
            $t->string('crop', 30);                             // soja, milho, café…
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->decimal('target_yield', 10, 2)->nullable();     // unidades do produto por ha (ex.: sacas/ha)
            $t->string('status', 10)->default('active');        // active | closed
            $t->timestamps();
        });
        Schema::create('agro_plantings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('season_id')->constrained('agro_seasons')->cascadeOnDelete();
            $t->foreignUuid('field_id')->constrained('agro_fields')->restrictOnDelete();
            $t->decimal('area_ha', 12, 4);
            $t->string('variety', 80)->nullable();              // cultivar
            $t->date('planted_on')->nullable();
            $t->timestamps();
            $t->unique(['season_id', 'field_id']);
        });
        Schema::create('agro_operations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('planting_id')->constrained('agro_plantings')->restrictOnDelete();
            $t->string('kind', 14);                            // soil_prep | planting | fertilizing | spraying | irrigation | harvest | other
            $t->date('performed_on');
            $t->decimal('area_ha', 12, 4);
            $t->unsignedBigInteger('service_cost_cents')->default(0);
            $t->unsignedSmallInteger('safety_interval_days')->nullable(); // carência (pulverização)
            $t->decimal('harvested_quantity', 14, 3)->nullable();         // colheita, na unidade do produto da safra
            $t->string('operator', 80)->nullable();
            $t->string('agronomist', 120)->nullable();         // responsável técnico / receituário agronômico
            $t->string('notes', 1000)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['planting_id', 'performed_on']);
        });
        Schema::create('agro_operation_inputs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('operation_id')->constrained('agro_operations')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->decimal('quantity', 14, 3);
            $t->unsignedBigInteger('unit_cost_cents');
            $t->timestamps();
        });

        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        foreach (self::TABLES as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY; CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
