<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class DomainManagementTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
    }

    public function test_revendedor_cadastra_dominio_que_fica_pendente_de_verificacao(): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/resellers/{$this->reseller->id}/domains", ['hostname' => ' ERP.LojaAzul.com.br ', 'verified' => true])
            ->assertCreated()
            ->assertJsonPath('data.hostname', 'erp.lojaazul.com.br')
            ->assertJsonPath('data.verified', false);
    }

    public function test_somente_a_plataforma_verifica_dominio(): void
    {
        $domain = Domain::factory()->unverified()->for($this->reseller)->create();
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/resellers/{$this->reseller->id}/domains/{$domain->id}", ['verified' => true])
            ->assertStatus(403);
        $this->assertNull($domain->fresh()->verified_at);

        $this->actingAs($this->platformAdmin(), 'sanctum')
            ->patchJson("/api/v1/resellers/{$this->reseller->id}/domains/{$domain->id}", ['verified' => true])
            ->assertOk()->assertJsonPath('data.verified', true);
    }

    public function test_dominio_ja_usado_por_outro_revendedor_e_recusado(): void
    {
        Domain::factory()->create(['hostname' => 'erp.disputado.com']);
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/resellers/{$this->reseller->id}/domains", ['hostname' => 'erp.disputado.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['hostname' => 'O valor informado em domínio já está em uso.'], 'error.details');
    }

    #[TestWith(['localhost'])]
    #[TestWith(['-erro.com'])]
    #[TestWith(['http://site.com'])]
    #[TestWith(['site.com/caminho'])]
    public function test_recusa_hostname_invalido(string $hostname): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/resellers/{$this->reseller->id}/domains", ['hostname' => $hostname])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['hostname' => 'O formato do campo domínio é inválido.'], 'error.details');
    }

    public function test_apenas_um_dominio_principal_por_revendedor(): void
    {
        $old = Domain::factory()->for($this->reseller)->create(['is_primary' => true]);
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/resellers/{$this->reseller->id}/domains", ['hostname' => 'novo.example.com', 'is_primary' => true])
            ->assertCreated();

        $this->assertFalse($old->fresh()->is_primary);
    }

    public function test_dominio_de_outro_revendedor_responde_404(): void
    {
        $foreign = Domain::factory()->create();
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')->deleteJson("/api/v1/resellers/{$foreign->reseller_id}/domains/{$foreign->id}")->assertStatus(404);
        $this->actingAs($user, 'sanctum')->deleteJson("/api/v1/resellers/{$this->reseller->id}/domains/{$foreign->id}")->assertStatus(404);
        $this->assertDatabaseHas('domains', ['id' => $foreign->id]);
    }
}
