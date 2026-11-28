<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenants\Contracts\DnsResolver;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class DomainVerificationTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    /** @var array<string, array<int,string>> registros TXT por nome */
    private array $txt = [];

    private Reseller $reseller;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DnsResolver::class, new class($this->txt) implements DnsResolver
        {
            public function __construct(private array &$txt) {}

            public function txtRecords(string $name): array
            {
                return $this->txt[$name] ?? [];
            }
        });
        $this->reseller = Reseller::factory()->create();
        $this->domain = Domain::factory()->unverified()->for($this->reseller)->create(['hostname' => 'erp.lojaazul.com.br']);
    }

    private function verify(): TestResponse
    {
        return $this->actingAs($this->resellerUser($this->reseller, ['brand.manage']), 'sanctum')
            ->postJson("/api/v1/resellers/{$this->reseller->id}/domains/{$this->domain->id}/verify");
    }

    public function test_dominio_pendente_traz_as_instrucoes_de_dns(): void
    {
        $this->actingAs($this->resellerUser($this->reseller, ['brand.manage']), 'sanctum')
            ->getJson("/api/v1/resellers/{$this->reseller->id}/domains")
            ->assertOk()
            ->assertJsonPath('data.0.verification.type', 'TXT')
            ->assertJsonPath('data.0.verification.name', '_erp-verify.erp.lojaazul.com.br')
            ->assertJsonPath('data.0.verification.value', 'erp-verify='.$this->domain->verification_token);
    }

    public function test_registro_txt_correto_verifica_o_dominio(): void
    {
        $this->txt['_erp-verify.erp.lojaazul.com.br'] = ['outro-valor', 'erp-verify='.$this->domain->verification_token];

        $this->verify()->assertOk()->assertJsonPath('data.verified', true)->assertJsonPath('data.verification', null);

        $this->assertNotNull($this->domain->fresh()->verified_at);
        $this->assertSame($this->reseller->id, DB::selectOne('select erp_resolve_domain(?) as id', ['erp.lojaazul.com.br'])->id);
    }

    public function test_sem_registro_responde_422_com_o_registro_esperado(): void
    {
        $this->verify()
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_NOT_VERIFIED')
            ->assertJsonPath('error.details.record.value', 'erp-verify='.$this->domain->verification_token);

        $this->assertNull($this->domain->fresh()->verified_at);
        $this->assertNotNull($this->domain->fresh()->last_checked_at);
    }

    public function test_codigo_de_outro_dominio_nao_verifica(): void
    {
        $other = Domain::factory()->unverified()->create();
        $this->txt['_erp-verify.erp.lojaazul.com.br'] = ['erp-verify='.$other->verification_token];

        $this->verify()->assertStatus(422);
    }

    public function test_codigo_de_verificacao_nao_aparece_no_json_do_modelo(): void
    {
        $this->assertArrayNotHasKey('verification_token', $this->domain->toArray());
    }

    public function test_agendador_verifica_os_dominios_pendentes(): void
    {
        $this->txt['_erp-verify.erp.lojaazul.com.br'] = ['erp-verify='.$this->domain->verification_token];
        $pending = Domain::factory()->unverified()->create(['hostname' => 'sem-dns.example.com']);

        $this->artisan('erp:domains:verify')->expectsOutputToContain('Verificado: erp.lojaazul.com.br')->assertSuccessful();

        $this->assertNotNull($this->domain->fresh()->verified_at);
        $this->assertNull($pending->fresh()->verified_at);
    }

    public function test_dominio_de_outro_revendedor_responde_404(): void
    {
        $foreign = Domain::factory()->unverified()->create();

        $this->actingAs($this->resellerUser($this->reseller, ['brand.manage']), 'sanctum')
            ->postJson("/api/v1/resellers/{$this->reseller->id}/domains/{$foreign->id}/verify")
            ->assertStatus(404);
    }
}
