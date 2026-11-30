<?php

namespace App\Modules\Tenants\Services;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Tenants\Contracts\DnsResolver;
use App\Modules\Tenants\Models\Domain;

/**
 * Verificação de posse do domínio: o revendedor cria o registro TXT
 * `_erp-verify.<domínio>` com o valor `erp-verify=<código>`.
 */
class DomainVerifier
{
    public const PREFIX = '_erp-verify.';

    public function __construct(private DnsResolver $dns) {}

    public static function recordName(Domain $domain): string
    {
        return self::PREFIX.$domain->hostname;
    }

    public static function recordValue(Domain $domain): string
    {
        return 'erp-verify='.$domain->verification_token;
    }

    /** Confere o DNS e marca o domínio como verificado se o registro estiver correto. */
    public function check(Domain $domain): bool
    {
        if ($domain->verified_at !== null) {
            return true;
        }

        $found = in_array(self::recordValue($domain), array_map('trim', $this->dns->txtRecords(self::recordName($domain))), true);
        $domain->forceFill(['last_checked_at' => now()] + ($found ? ['verified_at' => now()] : []))->save();

        if ($found) {
            AuditService::record('domain.verified_by_dns', $domain);
        }

        return $found;
    }
}
