<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenants\Models\Tenant;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->admin = User::factory()->forTenant($this->tenant)->create();
        $this->admin->roles()->attach(Role::where('slug', 'tenant_admin')->value('id'));
    }

    public function test_empresa_cria_papel_proprio_com_as_permissoes_que_tem(): void
    {
        $id = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/roles', ['name' => 'Caixa', 'permissions' => ['branches.view']])
            ->assertCreated()
            ->assertJsonPath('data.scope', 'tenant')
            ->assertJsonPath('data.permissions', ['branches.view'])
            ->json('data.id');

        $this->assertDatabaseHas('roles', ['id' => $id, 'tenant_id' => $this->tenant->id, 'is_system' => false]);
    }

    public function test_recusa_permissao_que_o_usuario_atual_nao_tem(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/roles', ['name' => 'Golpe', 'permissions' => ['tenants.manage']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['permissions.0'], 'error.details');
    }

    public function test_lista_papeis_de_sistema_da_empresa_e_os_proprios_sem_os_de_outra(): void
    {
        Role::create(['name' => 'Alheio', 'slug' => 'alheio', 'scope' => 'tenant', 'tenant_id' => Tenant::factory()->create()->id]);
        Role::create(['name' => 'Meu', 'slug' => 'meu', 'scope' => 'tenant', 'tenant_id' => $this->tenant->id]);

        $names = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/roles')->assertOk()->json('data'))->pluck('name');

        $this->assertEqualsCanonicalizing(['Administrador da empresa', 'Gerente', 'Funcionário', 'Profissional de saúde', 'Meu'], $names->all());
    }

    public function test_papel_de_sistema_nao_pode_ser_alterado(): void
    {
        $id = Role::where('slug', 'employee')->value('id');

        $this->actingAs($this->admin, 'sanctum')->putJson("/api/v1/roles/{$id}", ['name' => 'Hack', 'permissions' => ['users.manage']])
            ->assertStatus(422);
        $this->assertDatabaseHas('roles', ['id' => $id, 'name' => 'Funcionário']);
    }

    public function test_papel_de_outra_empresa_responde_404(): void
    {
        $foreign = Role::create(['name' => 'Alheio', 'slug' => 'alheio', 'scope' => 'tenant', 'tenant_id' => Tenant::factory()->create()->id]);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/v1/roles/{$foreign->id}")->assertStatus(404);
        $this->assertDatabaseHas('roles', ['id' => $foreign->id]);
    }

    public function test_papel_em_uso_nao_e_excluido(): void
    {
        $role = Role::create(['name' => 'Caixa', 'slug' => 'caixa', 'scope' => 'tenant', 'tenant_id' => $this->tenant->id]);
        User::factory()->forTenant($this->tenant)->create()->roles()->attach($role->id);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/v1/roles/{$role->id}")->assertStatus(422);
    }

    public function test_lista_de_permissoes_mostra_so_as_que_o_usuario_tem(): void
    {
        $codes = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/permissions')->assertOk()->json('data'))->pluck('code');

        $this->assertContains('branches.manage', $codes->all());
        $this->assertNotContains('tenants.manage', $codes->all());
        $this->assertNotContains('platform.manage', $codes->all());
    }
}
