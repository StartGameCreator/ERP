<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Segredos (ADR 0029): diagnóstico de produção e rotação da APP_KEY com recriptografia. */
class SecretsTest extends TestCase
{
    use RefreshDatabase;

    public function test_diagnostico_aponta_erros_de_producao(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => true, 'app.url' => 'http://erp.example.com', 'session.secure' => false, 'erp.backup.enabled' => true, 'erp.backup.passphrase' => 'curta']);
        $this->artisan('erp:secrets:check')->expectsOutputToContain('erro(s): corrija antes de ir para produção')->assertFailed();
    }

    public function test_rotacao_da_chave_regrava_os_campos_e_os_antigos_continuam_abrindo(): void
    {
        $user = User::factory()->create(['mfa_secret' => 'SEGREDO-MFA-123']);
        $oldKey = config('app.key');
        $newKey = 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
        $this->rotate($newKey, [$oldKey]);

        // Com a chave anterior em APP_PREVIOUS_KEYS, o dado antigo abre; o diagnóstico passa.
        $this->assertSame('SEGREDO-MFA-123', User::query()->find($user->id)->mfa_secret);
        $this->artisan('erp:secrets:check')->expectsOutputToContain('Nenhum erro.')->assertSuccessful();

        $this->artisan('erp:secrets:reencrypt')->expectsOutputToContain('User: 1 registro(s)')->assertSuccessful();
        // Sem a chave anterior, o dado regravado abre só com a nova.
        $this->rotate($newKey, []);
        $this->assertSame('SEGREDO-MFA-123', User::query()->find($user->id)->mfa_secret);
        $this->assertNotSame('SEGREDO-MFA-123', DB::table('users')->where('id', $user->id)->value('mfa_secret'));
    }

    /** @param  list<string>  $previous */
    private function rotate(string $key, array $previous): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        $this->app->forgetInstance('encrypter');
        $this->app->forgetScopedInstances();
        Model::$encrypter = null;
    }
}
