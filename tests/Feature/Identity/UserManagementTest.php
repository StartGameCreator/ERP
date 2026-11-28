<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Notifications\UserInvitation;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Notification::fake();
        $this->reseller = Reseller::factory()->create();
        $this->tenant = Tenant::factory()->for($this->reseller)->create();
        $this->admin = User::factory()->forTenant($this->tenant)->create();
        $this->admin->roles()->attach($this->systemRole('tenant_admin'));
    }

    private function systemRole(string $slug): string
    {
        return Role::where('slug', $slug)->where('is_system', true)->value('id');
    }

    private function invite(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/users', $overrides + [
            'name' => 'Bruno Lima', 'email' => 'Bruno@Example.com', 'role_ids' => [$this->systemRole('employee')],
        ]);
    }

    public function test_administrador_da_empresa_convida_usuario_para_a_propria_empresa(): void
    {
        $other = Tenant::factory()->for($this->reseller)->create();

        $id = $this->invite(['tenant_id' => $other->id])->assertCreated()
            ->assertJsonPath('data.status', 'invited')
            ->assertJsonPath('data.roles.0.name', 'Funcionário')
            ->json('data.id');

        $invited = User::find($id);
        $this->assertSame($this->tenant->id, $invited->tenant_id);
        $this->assertSame('bruno@example.com', $invited->email);
        Notification::assertSentTo($invited, UserInvitation::class);
    }

    public function test_convite_aceito_ativa_a_conta_e_permite_entrar(): void
    {
        $this->invite()->assertCreated();
        $invited = User::where('email', 'bruno@example.com')->sole();
        $token = null;
        Notification::assertSentTo($invited, UserInvitation::class, function (UserInvitation $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->postJson('/api/v1/auth/invitation/accept', [
            'token' => $token, 'email' => 'bruno@example.com', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertOk();

        $this->assertSame('active', $invited->fresh()->status);
        $this->assertNotNull($invited->fresh()->email_verified_at);
        $this->postJson('/api/v1/auth/token', ['email' => 'bruno@example.com', 'password' => 'NovaSenha123', 'device_name' => 'Teste'])->assertCreated();
    }

    public function test_usuario_convidado_nao_entra_antes_de_aceitar(): void
    {
        $this->invite()->assertCreated();

        $this->postJson('/api/v1/auth/token', ['email' => 'bruno@example.com', 'password' => 'qualquer', 'device_name' => 'Teste'])
            ->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_convite_com_token_invalido_responde_422(): void
    {
        $this->invite()->assertCreated();

        $this->postJson('/api/v1/auth/invitation/accept', [
            'token' => 'falso', 'email' => 'bruno@example.com', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_INVITATION');
    }

    public function test_convite_nao_redefine_senha_de_conta_ja_ativa(): void
    {
        $active = User::factory()->forTenant($this->tenant)->create();

        $this->postJson('/api/v1/auth/invitation/accept', [
            'token' => 'qualquer', 'email' => $active->email, 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_INVITATION');
    }

    public function test_link_do_convite_usa_o_dominio_verificado_do_revendedor(): void
    {
        Domain::factory()->for($this->reseller)->create(['hostname' => 'erp.lojaazul.com.br', 'is_primary' => true]);

        $this->invite()->assertCreated();

        $invited = User::where('email', 'bruno@example.com')->sole();
        Notification::assertSentTo($invited, UserInvitation::class, fn (UserInvitation $n) => str_starts_with($n->acceptUrl($invited), 'https://erp.lojaazul.com.br/accept-invitation?token='));
    }

    public function test_nao_concede_papel_com_permissoes_que_o_usuario_atual_nao_tem(): void
    {
        $this->invite(['role_ids' => [$this->systemRole('reseller_admin')]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role_ids'], 'error.details');

        $this->assertDatabaseMissing('users', ['email' => 'bruno@example.com']);
    }

    public function test_nao_atribui_papel_personalizado_de_outra_empresa(): void
    {
        $foreign = Role::create(['name' => 'Caixa', 'slug' => 'caixa-x', 'scope' => 'tenant', 'tenant_id' => Tenant::factory()->create()->id]);

        $this->invite(['role_ids' => [$foreign->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role_ids' => 'O papel "Caixa" não pode ser atribuído a este usuário.'], 'error.details');
    }

    public function test_papel_de_administrador_da_plataforma_nunca_e_atribuido(): void
    {
        $this->invite(['role_ids' => [$this->systemRole('platform_admin')]])->assertStatus(422);
    }

    public function test_limite_de_usuarios_da_empresa_bloqueia_convite(): void
    {
        $this->tenant->update(['max_users' => 1]);

        $this->invite()->assertStatus(422)->assertJsonPath('error.code', 'LIMIT_REACHED');
    }

    public function test_e_mail_ja_cadastrado_e_recusado(): void
    {
        User::factory()->create(['email' => 'bruno@example.com']);

        $this->invite()->assertStatus(422)->assertJsonValidationErrors(['email'], 'error.details');
    }

    public function test_usuarios_de_outra_empresa_ficam_invisiveis(): void
    {
        $foreign = User::factory()->forTenant(Tenant::factory()->for($this->reseller)->create())->create();
        User::factory()->platformAdmin()->create();
        $this->actingAs($this->admin, 'sanctum');

        $this->getJson('/api/v1/users')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->admin->id);
        $this->getJson("/api/v1/users/{$foreign->id}")->assertStatus(404);
        $this->patchJson("/api/v1/users/{$foreign->id}", ['status' => 'suspended'])->assertStatus(404);
        $this->assertSame('active', $foreign->fresh()->status);
    }

    public function test_revendedor_ve_usuarios_das_suas_empresas_e_nao_de_outro_revendedor(): void
    {
        $resellerAdmin = User::factory()->forReseller($this->reseller)->create();
        $resellerAdmin->roles()->attach($this->systemRole('reseller_admin'));
        User::factory()->forTenant(Tenant::factory()->create())->create();

        $ids = collect($this->actingAs($resellerAdmin, 'sanctum')->getJson('/api/v1/users')->assertOk()->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$this->admin->id, $resellerAdmin->id], $ids->all());
    }

    public function test_nao_altera_a_propria_situacao_nem_os_proprios_papeis(): void
    {
        $this->actingAs($this->admin, 'sanctum')->patchJson("/api/v1/users/{$this->admin->id}", ['status' => 'suspended'])
            ->assertStatus(422);

        $this->assertSame('active', $this->admin->fresh()->status);
    }

    public function test_suspender_usuario_encerra_os_acessos_dele(): void
    {
        $employee = User::factory()->forTenant($this->tenant)->create();
        $employee->createToken('celular');

        $this->actingAs($this->admin, 'sanctum')->patchJson("/api/v1/users/{$employee->id}", ['status' => 'suspended'])->assertOk();

        $this->assertSame(0, $employee->tokens()->count());
    }

    public function test_altera_papeis_dentro_do_permitido(): void
    {
        $employee = User::factory()->forTenant($this->tenant)->create();

        $this->actingAs($this->admin, 'sanctum')->patchJson("/api/v1/users/{$employee->id}", ['role_ids' => [$this->systemRole('manager')]])
            ->assertOk()->assertJsonPath('data.roles.0.name', 'Gerente');
    }

    public function test_sem_permissao_de_usuarios_responde_403(): void
    {
        $employee = User::factory()->forTenant($this->tenant)->create();

        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/users')->assertStatus(403);
    }
}
