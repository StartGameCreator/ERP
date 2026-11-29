<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Payments\Models\PaymentAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rotação da APP_KEY (ADR 0029): depois de trocar a chave e pôr a antiga em APP_PREVIOUS_KEYS, regrava os campos
 * criptografados com a chave nova. O prontuário (clinic_records) é imutável e NÃO é regravado: continua legível pela
 * chave antiga, que por isso nunca pode sair de APP_PREVIOUS_KEYS enquanto houver prontuário cifrado com ela.
 */
class SecretsReencrypt extends Command
{
    protected $signature = 'erp:secrets:reencrypt';

    protected $description = 'Regrava os campos criptografados com a APP_KEY atual (após a rotação)';

    /** @var array<class-string, list<string>> */
    private const FIELDS = [
        User::class => ['mfa_secret', 'mfa_recovery_codes'],
        FiscalEmitter::class => ['csc_token', 'certificate_pfx', 'certificate_password'],
        PaymentAccount::class => ['access_token', 'webhook_secret'],
        Patient::class => ['allergies', 'conditions', 'medications', 'emergency_contact', 'notes'],
    ];

    public function handle(): int
    {
        $total = 0;
        foreach (self::FIELDS as $model => $fields) {
            $count = 0;
            $instance = new $model;
            $model::withoutGlobalScopes()->chunkById(200, function ($rows) use ($fields, $instance, &$count) {
                DB::transaction(function () use ($rows, $fields, $instance, &$count) {
                    foreach ($rows as $row) {
                        $raw = [];
                        foreach ($fields as $field) {
                            if ($row->getRawOriginal($field) === null) {
                                continue;
                            }
                            // Decifra (chave atual ou anterior) e cifra de novo com a atual, pelo próprio cast do modelo.
                            $fresh = (new $instance)->setAttribute($field, $row->getAttribute($field));
                            $raw[$field] = $fresh->getAttributes()[$field];
                        }
                        if ($raw !== []) {
                            DB::table($instance->getTable())->where($instance->getKeyName(), $row->getKey())->update($raw);
                            $count++;
                        }
                    }
                });
            });
            $this->line(class_basename($model).": {$count} registro(s)");
            $total += $count;
        }
        $this->info("Regravados {$total} registro(s) com a chave atual. Prontuários continuam com a chave anterior (mantenha-a em APP_PREVIOUS_KEYS).");

        return self::SUCCESS;
    }
}
