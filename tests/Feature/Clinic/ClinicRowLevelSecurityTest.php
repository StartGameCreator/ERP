<?php

namespace Tests\Feature\Clinic;

use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS da Clínica em SQL direto, com papel restrito: cada empresa vê só os próprios pacientes e prontuários. */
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
        return [['clinic_patients'], ['clinic_records']];
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
