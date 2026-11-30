<?php

namespace Tests\Feature\Marketing;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/** Marketing (ADR 0031): IDs por nível, validação, leitura pública por página e o que os buscadores leem no servidor. */
class MarketingTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
        Domain::factory()->create(['reseller_id' => $this->reseller->id, 'hostname' => 'marca.exemplo.com', 'verified_at' => now()]);
        $this->tenant = Tenant::factory()->create(['reseller_id' => $this->reseller->id, 'modules' => ['agenda']]);
        Branch::factory()->for($this->tenant)->create()->forceFill(['agenda_booking_slug' => 'salao-da-ana'])->save();
    }

    public function test_cada_nivel_configura_o_seu_com_ids_validados(): void
    {
        $tenantAdmin = $this->tenantUser($this->tenant, ['settings.manage']);
        $this->actingAs($tenantAdmin, 'sanctum')->putJson('/api/v1/marketing', ['tags' => ['meta_pixel_id' => 'abc']])
            ->assertStatus(422)->assertJsonValidationErrors(['tags.meta_pixel_id'], 'error.details');
        $this->putJson('/api/v1/marketing', ['tags' => ['ga4_id' => '<script>alert(1)</script>']])->assertStatus(422);
        $this->putJson('/api/v1/marketing', ['tags' => ['google_ads_label' => 'AbC-D_efG12']])->assertStatus(422)->assertJsonValidationErrors(['tags.google_ads_label'], 'error.details');
        $saved = $this->putJson('/api/v1/marketing', ['tags' => ['meta_pixel_id' => '123456789012345', 'ga4_id' => 'G-AB12CD34EF', 'tiktok_pixel_id' => ''],
            'verifications' => ['google_meta' => 'aBcDeFgHiJkLmNoPqRsTuVwXyZ012345'], 'consent' => ['policy_url' => 'https://salao.com.br/privacidade']])->assertOk()->json('data');
        $this->assertSame(['tenant', '123456789012345', 'G-AB12CD34EF'], [$saved['level'], $saved['tags']['meta_pixel_id'], $saved['tags']['ga4_id']]);
        $this->assertSame([], (array) $saved['verifications']); // verificação de site é do dono do domínio
        $this->assertArrayNotHasKey('tiktok_pixel_id', $saved['tags']);

        // Outra empresa não vê nem herda.
        $other = $this->tenantUser(Tenant::factory()->create(), ['settings.manage']);
        $this->actingAs($other, 'sanctum')->getJson('/api/v1/marketing')->assertOk()->assertJsonPath('data.tags', []);

        // Revendedor e plataforma: o próprio nível, com verificações.
        $resellerUser = $this->resellerUser($this->reseller, ['settings.manage']);
        $this->actingAs($resellerUser, 'sanctum')->putJson('/api/v1/marketing', ['tags' => ['gtm_id' => 'GTM-AB12CD3'],
            'verifications' => ['google_file' => 'google1a2b3c4d5e6f7a8b.html', 'bing' => '0123456789ABCDEF0123456789ABCDEF']])->assertOk()->assertJsonPath('data.level', 'reseller');
        $this->actingAs($this->platformAdmin(), 'sanctum')->putJson('/api/v1/marketing', ['tags' => ['clarity_id' => 'abc123defg'],
            'verifications' => ['google_meta' => 'PlataformaVerif1234567890abc']])->assertOk()->assertJsonPath('data.level', 'platform');
        $this->actingAs($this->tenantUser($this->tenant, ['pos.sell']), 'sanctum')->getJson('/api/v1/marketing')->assertForbidden();
    }

    public function test_paginas_publicas_carregam_so_as_tags_do_dono_da_pagina(): void
    {
        $this->test_cada_nivel_configura_o_seu_com_ids_validados();
        $this->app['auth']->forgetGuards();

        // Agendamento online da empresa: só as tags da empresa.
        $page = $this->getJson('/api/v1/public/marketing?slug=salao-da-ana')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['meta_pixel_id' => '123456789012345', 'ga4_id' => 'G-AB12CD34EF'], $page['tags']);
        $this->assertSame('https://salao.com.br/privacidade', $page['consent']['policy_url']);
        // Login no domínio do revendedor: as do revendedor; no domínio da plataforma: as da plataforma.
        $this->assertSame(['gtm_id' => 'GTM-AB12CD3'], $this->getJson('http://marca.exemplo.com/api/v1/public/marketing')->json('data.tags'));
        $this->assertSame(['clarity_id' => 'abc123defg'], $this->getJson('http://localhost/api/v1/public/marketing')->json('data.tags'));
        // Empresa suspensa: nada.
        $this->tenant->forceFill(['status' => 'suspended'])->save();
        $this->assertSame([], $this->getJson('http://localhost/api/v1/public/marketing?slug=salao-da-ana')->json('data.tags'));
    }

    public function test_buscadores_leem_verificacoes_robots_e_sitemap_no_servidor(): void
    {
        $this->test_cada_nivel_configura_o_seu_com_ids_validados();
        $this->app['auth']->forgetGuards();
        $index = tempnam(sys_get_temp_dir(), 'idx');
        file_put_contents($index, '<!doctype html><html><head><title>App</title></head><body></body></html>');
        config(['erp.frontend_index' => $index]);

        $this->get('/')->assertOk()->assertSee('<meta name="google-site-verification" content="PlataformaVerif1234567890abc">', false);
        $this->get('http://marca.exemplo.com/')->assertOk()->assertSee('<meta name="msvalidate.01" content="0123456789ABCDEF0123456789ABCDEF">', false)
            ->assertDontSee('PlataformaVerif', false);
        $this->get('http://marca.exemplo.com/google1a2b3c4d5e6f7a8b.html')->assertOk()->assertSee('google-site-verification: google1a2b3c4d5e6f7a8b.html');
        $this->get('http://marca.exemplo.com/google0000000000000000.html')->assertNotFound();
        $this->get('http://marca.exemplo.com/BingSiteAuth.xml')->assertOk()->assertSee('<user>0123456789ABCDEF0123456789ABCDEF</user>', false);
        // URL completa: o cliente de teste reaproveita o último domínio nas URLs relativas.
        $this->get('http://localhost/BingSiteAuth.xml')->assertNotFound();
        $this->get('http://localhost/robots.txt')->assertOk()->assertSee('Disallow: /')->assertSee('Allow: /agendar/');
        $this->get('http://marca.exemplo.com/sitemap.xml')->assertOk()->assertSee('<loc>http://marca.exemplo.com/agendar/salao-da-ana</loc>', false);
        $this->get('http://localhost/sitemap.xml')->assertOk()->assertDontSee('salao-da-ana'); // o revendedor tem domínio próprio
        unlink($index);
    }
}
