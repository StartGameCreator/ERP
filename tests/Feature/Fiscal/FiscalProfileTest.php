<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Fiscal\Models\FiscalProfile;
use App\Modules\Fiscal\Services\FiscalProfileService;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/** Regime tributário da empresa com vigência: CRT e PIS/COFINS derivados do regime; histórico preservado. */
class FiscalProfileTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->actingAs($this->tenantUser($this->tenant, ['fiscal.view', 'fiscal.manage']), 'sanctum');
    }

    public function test_cada_regime_deriva_crt_pis_cofins_e_apuracao_do_irpj(): void
    {
        $cases = [
            ['mei', [], [4, 'mei', 'none', null]],
            ['simples', ['simples_annexes' => ['I', 'III']], [1, 'simples', 'none', null]],
            ['simples', ['simples_annexes' => ['I'], 'simples_sublimit_exceeded' => true], [2, 'simples', 'none', null]],
            ['presumido', [], [3, 'cumulative', 'quarterly', null]],
            ['real', ['irpj_period' => 'quarterly'], [3, 'non_cumulative', 'quarterly', null]],
            ['real', ['irpj_period' => 'annual_estimate', 'estimate_method' => 'balance'], [3, 'non_cumulative', 'annual_estimate', 'balance']],
        ];
        foreach ($cases as $i => [$regime, $extra, $expected]) {
            $response = $this->postJson('/api/v1/fiscal/profile', ['regime' => $regime, 'valid_from' => sprintf('2026-%02d-01', $i + 1)] + $extra)->assertCreated();
            $this->assertSame($expected, [$response->json('data.crt'), $response->json('data.pis_cofins_regime'), $response->json('data.irpj_period'), $response->json('data.estimate_method')], "{$regime} #{$i}");
        }
    }

    public function test_novo_regime_encerra_o_anterior_na_vespera_e_o_passado_continua_consultavel(): void
    {
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'simples', 'simples_annexes' => ['I'], 'valid_from' => '2025-01-01'])->assertCreated();
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'real', 'irpj_period' => 'quarterly', 'valid_from' => '2026-01-01'])->assertCreated();

        $this->travelTo('2026-11-28');
        $this->getJson('/api/v1/fiscal/profile')->assertOk()
            ->assertJsonPath('data.current.regime', 'real')
            ->assertJsonPath('data.history.1.valid_until', '2025-12-31');
        $service = app(FiscalProfileService::class);
        $this->assertSame('simples', $service->current($this->tenant->id, Carbon::parse('2025-12-31'))->regime);
        $this->assertNull($service->current($this->tenant->id, Carbon::parse('2024-12-31')));
    }

    public function test_regras_de_coerencia_do_regime(): void
    {
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'real', 'valid_from' => '2026-01-15'])
            ->assertStatus(422)->assertJsonValidationErrors(['valid_from' => 'O regime vale a partir do 1º dia de um mês.'], 'error.details');
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'real', 'valid_from' => '2026-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['irpj_period' => 'No Lucro Real, escolha a apuração do IRPJ/CSLL: trimestral ou anual por estimativa.'], 'error.details');
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'real', 'irpj_period' => 'annual_estimate', 'valid_from' => '2026-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['estimate_method' => 'Na estimativa mensal, escolha a base: receita bruta ou balancete de suspensão/redução.'], 'error.details');
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'simples', 'valid_from' => '2026-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['simples_annexes' => 'Informe o(s) anexo(s) do Simples Nacional das atividades da empresa.'], 'error.details');
        $this->assertSame(0, FiscalProfile::query()->count());
    }

    public function test_nova_vigencia_nao_pode_comecar_antes_da_atual(): void
    {
        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'presumido', 'valid_from' => '2026-03-01'])->assertCreated();

        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'mei', 'valid_from' => '2026-03-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['valid_from' => 'A nova vigência deve começar depois de 01/03/2026 (início do regime atual).'], 'error.details');
        $this->assertNull(FiscalProfile::query()->sole()->valid_until);
    }

    public function test_sem_permissao_de_gestao_nao_define_regime(): void
    {
        $this->actingAs($this->tenantUser($this->tenant, ['fiscal.view']), 'sanctum');

        $this->postJson('/api/v1/fiscal/profile', ['regime' => 'mei', 'valid_from' => '2026-01-01'])->assertForbidden();
        $this->getJson('/api/v1/fiscal/profile')->assertOk();
    }

    public function test_empresa_nao_ve_o_regime_de_outra(): void
    {
        $other = Tenant::factory()->create();
        app(FiscalProfileService::class)->define($other->id, ['regime' => 'mei', 'valid_from' => '2026-01-01']);

        $this->getJson('/api/v1/fiscal/profile')->assertOk()->assertJsonPath('data.current', null)->assertJsonPath('data.history', []);

        // RLS: no SQL direto, com papel restrito, só aparecem os perfis da empresa do contexto.
        app(FiscalProfileService::class)->define($this->tenant->id, ['regime' => 'presumido', 'valid_from' => '2026-01-01']);
        $role = 'erp_rls_fis_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT ON tenant_fiscal_profiles, tenants TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->tenant->id, $this->tenant->reseller_id]);
        $this->assertSame([$this->tenant->id], DB::table('tenant_fiscal_profiles')->pluck('tenant_id')->all());
    }
}
