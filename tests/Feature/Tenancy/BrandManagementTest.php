<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class BrandManagementTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
        Brand::factory()->for($this->reseller)->create();
    }

    /** @return array<string,mixed> */
    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'display_name' => 'Loja Azul',
            'support_email' => 'suporte@lojaazul.com.br',
            'default_theme' => 'dark',
            'colors' => ['accent' => '#0033aa', 'accent_fg' => '#ffffff'],
        ], $overrides);
    }

    public function test_revendedor_personaliza_a_propria_marca(): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')->putJson("/api/v1/resellers/{$this->reseller->id}/brand", $this->payload())
            ->assertOk()
            ->assertJsonPath('data.display_name', 'Loja Azul')
            ->assertJsonPath('data.colors.accent', '#0033AA')
            ->assertJsonPath('data.default_theme', 'dark');

        $brand = Brand::where('reseller_id', $this->reseller->id)->sole();
        $this->assertSame(['accent' => '#0033AA', 'accent_fg' => '#FFFFFF'], $brand->colors);
    }

    public function test_recusa_cor_de_texto_sem_contraste_suficiente(): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/resellers/{$this->reseller->id}/brand", $this->payload(['colors' => ['accent' => '#FFFF00', 'accent_fg' => '#FFFFFF']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['colors.accent_fg' => 'Contraste insuficiente entre a cor de destaque e o texto (1.1:1; mínimo 4,5:1).'], 'error.details');
    }

    public function test_recusa_cor_fora_do_formato_hexadecimal(): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/resellers/{$this->reseller->id}/brand", $this->payload(['colors' => ['accent' => 'red; background:url(x)']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['colors.accent' => 'O formato do campo cor de destaque é inválido.'], 'error.details');
    }

    public function test_recusa_chave_de_cor_desconhecida(): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/resellers/{$this->reseller->id}/brand", $this->payload(['colors' => ['danger' => '#FF0000']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['colors'], 'error.details');
    }

    public function test_marca_de_outro_revendedor_responde_404(): void
    {
        $other = Reseller::factory()->create();
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')->putJson("/api/v1/resellers/{$other->id}/brand", $this->payload())->assertStatus(404);
        $this->assertDatabaseMissing('brands', ['reseller_id' => $other->id]);
    }

    public function test_usuario_de_empresa_sem_permissao_de_marca_responde_403(): void
    {
        $user = $this->tenantUser(Tenant::factory()->for($this->reseller)->create());

        $this->actingAs($user, 'sanctum')->putJson("/api/v1/resellers/{$this->reseller->id}/brand", $this->payload())->assertStatus(403);
    }

    public function test_envia_logotipo_e_substitui_o_anterior(): void
    {
        Storage::fake('public');
        $user = $this->resellerUser($this->reseller, ['brand.manage']);
        $this->actingAs($user, 'sanctum');

        $first = $this->postJson("/api/v1/resellers/{$this->reseller->id}/brand/logo", ['file' => UploadedFile::fake()->image('logo.png', 400, 120)])->assertOk();
        $firstPath = Brand::where('reseller_id', $this->reseller->id)->value('logo_path');
        Storage::disk('public')->assertExists($firstPath);
        $this->assertNotNull($first->json('data.logo_url'));

        $this->postJson("/api/v1/resellers/{$this->reseller->id}/brand/logo", ['file' => UploadedFile::fake()->image('novo.webp', 400, 120)])->assertOk();

        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists(Brand::where('reseller_id', $this->reseller->id)->value('logo_path'));
    }

    public function test_recusa_logotipo_svg(): void
    {
        Storage::fake('public');
        $user = $this->resellerUser($this->reseller, ['brand.manage']);
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/resellers/{$this->reseller->id}/brand/logo", ['file' => $svg])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file'], 'error.details');
        $this->assertNull(Brand::where('reseller_id', $this->reseller->id)->value('logo_path'));
    }

    public function test_tipo_de_arquivo_de_marca_desconhecido_responde_404(): void
    {
        $user = $this->resellerUser($this->reseller, ['brand.manage']);

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/resellers/{$this->reseller->id}/brand/script", [])->assertStatus(404);
    }
}
