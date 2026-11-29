<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use NFePHP\Common\Certificate;
use NFePHP\NFe\Tools;
use Throwable;

/**
 * Configuração de emissão por filial: certificado A1, séries e numeração, CSC e o objeto Tools da NFePHP.
 * Nesta fase só existe ambiente de HOMOLOGAÇÃO (tpAmb 2): produção depende da validação do contador.
 */
class EmitterService
{
    /** Leiaute da NF-e 4.00 com os grupos da reforma tributária (NT 2025.002 e seguintes). */
    public const SCHEMA = 'PL_010_V1.30';

    public function for(Branch $branch): FiscalEmitter
    {
        return FiscalEmitter::withoutGlobalScopes()->firstOrCreate(['branch_id' => $branch->id], ['tenant_id' => $branch->tenant_id, 'environment' => 2]);
    }

    /** Lê o .pfx, confere senha, validade e CNPJ e guarda tudo criptografado. */
    public function storeCertificate(FiscalEmitter $emitter, string $pfx, string $password): FiscalEmitter
    {
        try {
            $certificate = Certificate::readPfx($pfx, $password);
        } catch (Throwable) {
            throw ValidationException::withMessages(['certificate' => 'Não foi possível abrir o certificado: confira o arquivo .pfx e a senha.']);
        }
        if ($certificate->isExpired()) {
            throw ValidationException::withMessages(['certificate' => 'Certificado vencido em '.$certificate->getValidTo()->format('d/m/Y').'.']);
        }
        $cnpj = $certificate->getCnpj() ?: null;
        $branchCnpj = $emitter->branch->cnpj;
        // O A1 é da pessoa jurídica: a raiz do CNPJ (8 dígitos) tem de ser a da filial.
        if ($cnpj !== null && $branchCnpj !== null && substr($cnpj, 0, 8) !== substr($branchCnpj, 0, 8)) {
            throw ValidationException::withMessages(['certificate' => "O certificado é do CNPJ {$cnpj}, que não é da empresa desta filial ({$branchCnpj})."]);
        }
        $emitter->forceFill([
            'certificate_pfx' => base64_encode($pfx),
            'certificate_password' => $password,
            'certificate_subject' => mb_substr((string) $certificate->getCompanyName(), 0, 255),
            'certificate_cnpj' => $cnpj,
            'certificate_valid_from' => Carbon::instance($certificate->getValidFrom()),
            'certificate_valid_until' => Carbon::instance($certificate->getValidTo()),
        ])->save();

        return $emitter;
    }

    /**
     * Certificado AUTOASSINADO de teste no padrão ICP-Brasil (CNPJ no OID 2.16.76.1.3.3), para validar assinatura,
     * XML e DANFE sem um A1 real. A SEFAZ recusa este certificado: serve só para testes locais.
     *
     * @return array{pfx: string, password: string}
     */
    public static function testCertificate(string $cnpj, string $name): array
    {
        $config = tempnam(sys_get_temp_dir(), 'erp-cert');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=otherName:2.16.76.1.3.3;UTF8:{$cnpj}\n"
            ."keyUsage=digitalSignature,nonRepudiation,keyEncipherment\nbasicConstraints=CA:FALSE\n");
        try {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = openssl_csr_new(['commonName' => mb_substr("{$name}:{$cnpj}", 0, 64), 'countryName' => 'BR', 'organizationName' => 'TESTE - SEM VALOR'], $key, ['config' => $config, 'digest_alg' => 'sha256']);
            $crt = openssl_csr_sign($csr, null, $key, 365, ['config' => $config, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
            $password = bin2hex(random_bytes(8));
            openssl_pkcs12_export($crt, $pfx, $key, $password);
        } finally {
            @unlink($config);
        }

        return ['pfx' => $pfx, 'password' => $password];
    }

    /** Reserva o próximo número do modelo (atômico: duas notas nunca recebem o mesmo número). @return array{series: int, number: int} */
    public function nextNumber(FiscalEmitter $emitter, int $model): array
    {
        [$series, $next] = $model === 65 ? ['nfce_series', 'nfce_next_number'] : ['nfe_series', 'nfe_next_number'];
        $row = DB::selectOne("UPDATE fiscal_emitters SET {$next} = {$next} + 1, updated_at = now() WHERE id = ? RETURNING {$series} AS series, {$next} - 1 AS number", [$emitter->id]);

        return ['series' => (int) $row->series, 'number' => (int) $row->number];
    }

    public function tools(FiscalEmitter $emitter, int $model): Tools
    {
        if (! $emitter->hasCertificate()) {
            throw ValidationException::withMessages(['certificate' => "A filial {$emitter->branch->name} não tem certificado digital A1 cadastrado."]);
        }
        $branch = $emitter->branch;
        $tenant = Tenant::withoutGlobalScopes()->find($branch->tenant_id);
        $config = [
            'atualizacao' => now()->format('Y-m-d H:i:s'),
            'tpAmb' => $emitter->environment,
            'razaosocial' => $tenant->legal_name,
            'siglaUF' => $branch->uf,
            'cnpj' => $branch->cnpj,
            'schemes' => self::SCHEMA,
            'versao' => '4.00',
            'tokenIBPT' => '',
            'CSC' => $model === 65 ? (string) $emitter->csc_token : '',
            'CSCid' => $model === 65 ? (string) $emitter->csc_id : '',
        ];
        $tools = new Tools(json_encode($config), Certificate::readPfx(base64_decode($emitter->certificate_pfx), $emitter->certificate_password));
        $tools->model((string) $model);

        return $tools;
    }

    /** CRT vigente da empresa na data (1/2/4 Simples/MEI, 3 regime normal). */
    public static function crt(string $tenantId, Carbon $date): ?int
    {
        return app(FiscalProfileService::class)->current($tenantId, $date)?->crt;
    }

    /** @return array<string, mixed> situação da configuração, sem segredos */
    public static function present(FiscalEmitter $e): array
    {
        $days = $e->certificate_valid_until ? (int) now()->diffInDays($e->certificate_valid_until, false) : null;

        return [
            'branch_id' => $e->branch_id, 'environment' => $e->environment,
            'nfe_series' => $e->nfe_series, 'nfe_next_number' => $e->nfe_next_number, 'nfce_series' => $e->nfce_series, 'nfce_next_number' => $e->nfce_next_number,
            'nfse_series' => (int) $e->nfse_series, 'nfse_next_number' => (int) $e->nfse_next_number,
            'csc_id' => $e->csc_id, 'has_csc' => $e->getRawOriginal('csc_token') !== null,
            'certificate' => $e->hasCertificate() ? [
                'subject' => $e->certificate_subject, 'cnpj' => $e->certificate_cnpj,
                'valid_from' => $e->certificate_valid_from?->toDateString(), 'valid_until' => $e->certificate_valid_until?->toDateString(),
                'days_left' => $days, 'expiring' => $days !== null && $days <= 30,
            ] : null,
            // NF-e: 4 EPEC, 6 SVC-AN, 7 SVC-RS · NFC-e: off-line.
            'contingency' => $e->contingency_type ? ['type' => $e->contingency_type, 'mode' => $e->contingency_type === 4 ? 'epec' : 'svc',
                'reason' => $e->contingency_reason, 'started_at' => $e->contingency_started_at?->toIso8601String()] : null,
            'nfce_offline' => $e->nfce_offline_since ? ['reason' => $e->nfce_offline_reason, 'started_at' => $e->nfce_offline_since->toIso8601String()] : null,
        ];
    }
}
