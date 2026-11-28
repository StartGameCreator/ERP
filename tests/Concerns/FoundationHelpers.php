<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use Illuminate\Support\Str;

trait FoundationHelpers
{
    /**
     * Simula requisição do SPA: origem autorizada no Sanctum (=> sessão por cookie)
     * e token CSRF válido (como o frontend faz com o cookie XSRF-TOKEN).
     */
    protected function spa(): static
    {
        return $this->withSession(['_token' => 'csrf-teste'])->withHeaders([
            'Referer' => 'http://localhost:5173/login',
            'Origin' => 'http://localhost:5173',
            'X-CSRF-TOKEN' => 'csrf-teste',
        ]);
    }

    /** Dá ao usuário um papel com as permissões informadas. */
    protected function grant(User $user, array $codes): User
    {
        $role = Role::create(['name' => 'Teste', 'slug' => 'teste-'.Str::lower(Str::random(8)), 'scope' => 'tenant']);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['module' => explode('.', $code)[0]]);
            $role->permissions()->attach($perm->id);
        }
        $user->roles()->attach($role->id);
        $user->flushPermissionCache();

        return $user;
    }
}
