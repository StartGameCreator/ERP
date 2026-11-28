<?php

namespace App\Modules\Tenants\Services;

use App\Modules\Tenants\Contracts\DnsResolver;

class SystemDnsResolver implements DnsResolver
{
    public function txtRecords(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);

        return is_array($records) ? array_values(array_filter(array_map(fn (array $r) => $r['txt'] ?? null, $records))) : [];
    }
}
