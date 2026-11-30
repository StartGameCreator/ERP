<?php

namespace Tests\Feature\Clinic;

use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS da Clínica em SQL direto, com papel restrito: cada empresa vê só os próprios pacientes, prontuários e convênios. */
class ClinicRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->a = Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            $person = Person::factory()->create(['tenant_id' => $tenant->id]);
            $patient = (string) Str::uuid();
            DB::table('clinic_patients')->insert(['id' => $patient, 'tenant_id' => $tenant->id, 'person_id' => $person->id, 'created_at' => now(), 'updated_at' => now()]);
            $insurer = (string) Str::uuid();
            $plan = (string) Str::uuid();
            $card = (string) Str::uuid();
            $batch = (string) Str::uuid();
            $stamp = ['tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()];
            $service = Product::factory()->create(['tenant_id' => $tenant->id, 'type' => 'service']);
            DB::table('clinic_insurers')->insert($stamp + ['id' => $insurer, 'person_id' => $person->id, 'name' => 'o']);
            DB::table('clinic_insurance_plans')->insert($stamp + ['id' => $plan, 'insurer_id' => $insurer, 'name' => 'p']);
            DB::table('clinic_insurer_prices')->insert($stamp + ['id' => (string) Str::uuid(), 'insurer_id' => $insurer, 'product_id' => $service->id, 'price_cents' => 1]);
            DB::table('clinic_patient_cards')->insert($stamp + ['id' => $card, 'patient_id' => $patient, 'plan_id' => $plan, 'number' => '1']);
            DB::table('clinic_claim_batches')->insert($stamp + ['id' => $batch, 'insurer_id' => $insurer, 'number' => 1, 'total_cents' => 1, 'sent_at' => now()]);
            DB::table('clinic_records')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'patient_id' => $patient, 'kind' => 'evolution',
                'body' => 'x', 'signature' => 'x', 'author_id' => (string) Str::uuid(), 'created_at' => now()]);
        }
        $role = 'erp_rls_clinic_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['clinic_patients', 'clinic_records', 'clinic_insurers', 'clinic_insurance_plans', 'clinic_insurer_prices', 'clinic_patient_cards', 'clinic_claim_batches']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
