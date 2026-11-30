<?php

namespace App\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\UserProfile;
use App\Modules\Identity\Notifications\ResetPasswordNotification;
use App\Modules\Identity\Notifications\VerifyEmailNotification;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\TenancyLimits;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use Auditable, HasApiTokens, HasFactory, HasUuids, Notifiable, SoftDeletes;

    // is_platform_admin NÃO é mass-assignable de propósito.
    protected $fillable = ['name', 'email', 'password', 'reseller_id', 'tenant_id', 'status'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes'];

    protected ?Collection $permissionCodesCache = null;

    /**
     * Ao criar usuário de empresa, respeita o limite de usuários contratado.
     * Usuário de empresa sempre carrega o revendedor da empresa (usado no login por domínio).
     */
    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if ($user->tenant_id !== null) {
                $tenant = Tenant::withoutGlobalScopes()->find($user->tenant_id);
                if ($tenant !== null) {
                    app(TenancyLimits::class)->ensureCanAddUser($tenant);
                }
            }
        });

        static::saving(function (User $user) {
            if ($user->tenant_id !== null && $user->isDirty('tenant_id')) {
                $user->reseller_id = Tenant::withoutGlobalScopes()->whereKey($user->tenant_id)->value('reseller_id');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_enabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_platform_admin' => 'boolean',
        ];
    }

    public function setEmailAttribute(string $value): void
    {
        $this->attributes['email'] = mb_strtolower(trim($value));
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    /** Redefinição de senha com a marca e o domínio do revendedor. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /** Confirmação de e-mail com a marca do revendedor. */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    public function hasMfa(): bool
    {
        return $this->mfa_enabled_at !== null && $this->mfa_secret !== null;
    }

    public function permissionCodes(): Collection
    {
        return $this->permissionCodesCache ??= Permission::query()
            ->whereIn('id', DB::table('role_permissions')
                ->whereIn('role_id', DB::table('user_roles')->where('user_id', $this->getKey())->select('role_id'))
                ->select('permission_id'))
            ->pluck('code');
    }

    public function flushPermissionCache(): void
    {
        $this->permissionCodesCache = null;
    }

    public function hasPermission(string $code): bool
    {
        return $this->is_platform_admin || $this->permissionCodes()->contains($code);
    }

    /** @param  array<int,string>  $codes */
    public function hasAnyPermission(array $codes): bool
    {
        return $this->is_platform_admin || $this->permissionCodes()->intersect($codes)->isNotEmpty();
    }
}
