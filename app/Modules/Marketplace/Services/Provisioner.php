<?php

namespace App\Modules\Marketplace\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Notifications\UserInvitation;
use App\Modules\Marketplace\Http\Middleware\EnsureMarketplaceToken;
use App\Modules\Marketplace\Models\MarketplaceLink;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\TenancyLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Cria (ou reconecta) a empresa do ERP de uma loja do marketplace.
 * Idempotente por store_ref: chamar de novo devolve a mesma empresa e um token novo (o anterior é revogado).
 */
class Provisioner
{
    public const BRANCH_CODE = 'LOJA';

    public const PERMISSION = 'marketplace.integrate';

    public function __construct(private TenancyLimits $limits) {}

    /**
     * @param  array{store_ref: string, store_name: string, legal_name?: ?string, tax_id?: ?string, owner_name: string, owner_email: string, webhook_url: string}  $data
     * @return array{tenant_id: string, branch_id: string, token: string, created: bool, owner_invited: bool}
     */
    public function provision(array $data): array
    {
        $reseller = Reseller::query()->find((string) config('marketplace.reseller_id'));
        if ($reseller === null || $reseller->status !== 'active') {
            throw new HttpException(503, 'Revendedor do marketplace não configurado (MARKETPLACE_RESELLER_ID).');
        }

        return DB::transaction(function () use ($data, $reseller) {
            $link = MarketplaceLink::query()->where('store_ref', $data['store_ref'])->lockForUpdate()->first();
            $created = $link === null;

            if ($created) {
                $this->limits->ensureCanAddTenant($reseller);
                $this->ensureUniqueTaxId($data['tax_id'] ?? null, $reseller->id);
                $tenant = Tenant::create([
                    'reseller_id' => $reseller->id,
                    'legal_name' => ($data['legal_name'] ?? null) ?: $data['store_name'],
                    'trade_name' => $data['store_name'],
                    'tax_id' => $data['tax_id'] ?? null,
                    'status' => 'active',
                ]);
                $tenant->forceFill(['modules' => config('marketplace.modules')])->save();
                $user = $this->integrationUser($tenant);
                $link = MarketplaceLink::create([
                    'tenant_id' => $tenant->id,
                    'store_ref' => $data['store_ref'],
                    'integration_user_id' => $user->id,
                    'webhook_url' => $data['webhook_url'],
                    'active' => true,
                ]);
            } else {
                $tenant = Tenant::query()->findOrFail($link->tenant_id);
                $user = $link->integrationUser ?? $this->integrationUser($tenant);
                $link->update(['integration_user_id' => $user->id, 'webhook_url' => $data['webhook_url'], 'active' => true, 'last_error' => null]);
            }

            $branch = $this->branch($tenant);
            $user->roles()->sync([$this->integrationRole()->id]);
            $user->flushPermissionCache();

            // Um token vivo por loja: reconectar revoga o anterior.
            $user->tokens()->delete();
            $token = $user->createToken(config('marketplace.name'), [EnsureMarketplaceToken::ABILITY])->plainTextToken;

            $invited = $created && $this->inviteOwner($tenant, $data['owner_name'], $data['owner_email']);

            AuditService::record($created ? 'marketplace.provisioned' : 'marketplace.reconnected', $tenant, [], [], ['store_ref' => $data['store_ref']]);

            return ['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'token' => $token, 'created' => $created, 'owner_invited' => $invited];
        });
    }

    /** Usuário técnico da integração: só o papel da integração (o token não serve no resto do ERP) e sem senha conhecida. */
    private function integrationUser(Tenant $tenant): User
    {
        $user = new User([
            'name' => 'Integração '.config('marketplace.name'),
            'email' => 'integracao+'.$tenant->id.'@marketplace.invalid',
            'tenant_id' => $tenant->id,
            'reseller_id' => $tenant->reseller_id,
        ]);
        $user->password = Str::password(64);
        $user->status = 'active';
        $user->save();

        return $user;
    }

    /** Papel de sistema só com a permissão da integração (o seeder cria; aqui garante mesmo sem ele). */
    private function integrationRole(): Role
    {
        $permission = Permission::firstOrCreate(['code' => self::PERMISSION], ['module' => 'marketplace', 'description' => 'Integração com o marketplace (só o usuário técnico)']);
        $role = Role::firstOrCreate(
            ['slug' => 'marketplace_integration', 'tenant_id' => null, 'reseller_id' => null],
            ['name' => 'Integração do marketplace', 'scope' => 'tenant', 'is_system' => true],
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        return $role;
    }

    private function branch(Tenant $tenant): Branch
    {
        return Branch::query()->where('tenant_id', $tenant->id)->where('is_headquarters', true)->first()
            ?? Branch::create(['tenant_id' => $tenant->id, 'name' => 'Loja virtual', 'code' => self::BRANCH_CODE, 'is_headquarters' => true, 'status' => 'active']);
    }

    /** Convida o dono da loja como administrador da empresa; se o e-mail já tem conta no ERP, não convida. */
    private function inviteOwner(Tenant $tenant, string $name, string $email): bool
    {
        $email = mb_strtolower(trim($email));
        if (User::query()->withoutGlobalScopes()->where('email', $email)->exists()) {
            return false;
        }
        $role = Role::query()->whereNull('tenant_id')->whereNull('reseller_id')->where('slug', 'tenant_admin')->first();

        $owner = new User(['name' => $name, 'email' => $email, 'tenant_id' => $tenant->id, 'reseller_id' => $tenant->reseller_id]);
        $owner->password = Str::password(40);
        $owner->status = 'invited';
        $owner->save();
        if ($role) {
            $owner->roles()->sync([$role->id]);
        }

        DB::afterCommit(function () use ($owner) {
            $token = Password::broker('invitations')->createToken($owner);
            $owner->notify(new UserInvitation($token, config('marketplace.name')));
        });

        return true;
    }

    private function ensureUniqueTaxId(?string $taxId, string $resellerId): void
    {
        if ($taxId && Tenant::query()->where('reseller_id', $resellerId)->where('tax_id', $taxId)->exists()) {
            throw ValidationException::withMessages(['tax_id' => 'Já existe uma empresa com este CPF/CNPJ neste revendedor.']);
        }
    }
}
