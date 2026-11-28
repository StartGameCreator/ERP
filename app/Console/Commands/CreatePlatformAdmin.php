<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Identity\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreatePlatformAdmin extends Command
{
    protected $signature = 'erp:create-admin {email} {--name=Administrador}';

    protected $description = 'Cria o administrador da plataforma (a senha é pedida de forma oculta)';

    public function handle(): int
    {
        $email = mb_strtolower($this->argument('email'));

        if (User::withTrashed()->where('email', $email)->exists()) {
            $this->error('Já existe um usuário com este e-mail.');

            return self::FAILURE;
        }

        $password = $this->secret('Senha (mín. 10 caracteres, maiúscula, minúscula e número)');
        $v = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['email'], 'password' => [Password::defaults()]]
        );
        if ($v->fails()) {
            $this->error(implode(' ', $v->errors()->all()));

            return self::FAILURE;
        }

        $user = new User(['name' => $this->option('name'), 'email' => $email, 'password' => $password]);
        $user->is_platform_admin = true;
        $user->email_verified_at = now();
        $user->save();

        $role = Role::where('slug', 'platform_admin')->whereNull('tenant_id')->first();
        if ($role) {
            $user->roles()->syncWithoutDetaching([$role->id]);
        } else {
            $this->warn('Papéis ainda não semeados. Rode: php artisan db:seed --class=RolesAndPermissionsSeeder');
        }

        $this->info("Administrador criado: {$email}");

        return self::SUCCESS;
    }
}
