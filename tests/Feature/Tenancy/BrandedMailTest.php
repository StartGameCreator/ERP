<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Identity\Notifications\ResetPasswordNotification;
use App\Modules\Identity\Notifications\UserInvitation;
use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** E-mails com a marca e o domínio do revendedor do destinatário. */
class BrandedMailTest extends TestCase
{
    use RefreshDatabase;

    private Reseller $reseller;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
        Brand::factory()->for($this->reseller)->create([
            'display_name' => 'Loja Azul',
            'support_email' => 'suporte@lojaazul.com.br',
            'colors' => ['accent' => '#0033AA', 'accent_fg' => '#FFFFFF'],
        ]);
        Domain::factory()->for($this->reseller)->create(['hostname' => 'erp.lojaazul.com.br', 'is_primary' => true]);
        $this->user = User::factory()->forTenant(Tenant::factory()->for($this->reseller)->create())->create(['name' => 'Bruno']);
    }

    public function test_convite_sai_com_nome_cores_suporte_e_dominio_do_revendedor(): void
    {
        $mail = (new UserInvitation('tok123', 'Ana'))->toMail($this->user);
        $html = (string) $mail->render();

        $this->assertSame('Convite para acessar Loja Azul', $mail->subject);
        $this->assertSame([config('mail.from.address'), 'Loja Azul'], $mail->from);
        $this->assertSame([['suporte@lojaazul.com.br', 'Loja Azul']], $mail->replyTo);
        $this->assertStringContainsString('background:#0033AA', $html);
        $this->assertStringContainsString('https://erp.lojaazul.com.br/accept-invitation?token=tok123', $html);
        $this->assertStringContainsString('Equipe Loja Azul', $html);
    }

    public function test_redefinicao_de_senha_aponta_para_o_dominio_do_revendedor(): void
    {
        $html = (string) (new ResetPasswordNotification('tok456'))->toMail($this->user)->render();

        $this->assertStringContainsString('https://erp.lojaazul.com.br/reset-password?token=tok456', $html);
        $this->assertStringContainsString('Loja Azul', $html);
    }

    public function test_sem_revendedor_usa_a_identidade_e_o_endereco_padrao(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $mail = (new ResetPasswordNotification('tok789'))->toMail($admin);
        $html = (string) $mail->render();

        $this->assertSame([config('mail.from.address'), config('app.name')], $mail->from);
        $this->assertSame([], $mail->replyTo);
        $this->assertStringContainsString(rtrim(config('erp.frontend_url'), '/').'/reset-password?token=tok789', $html);
    }

    public function test_nome_da_marca_e_escapado_no_html(): void
    {
        Brand::where('reseller_id', $this->reseller->id)->update(['display_name' => 'Loja <script>alert(1)</script>']);

        $html = (string) (new UserInvitation('tok', 'Ana'))->toMail($this->user)->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_confirmacao_de_e_mail_volta_para_o_dominio_do_revendedor(): void
    {
        $this->user->forceFill(['email_verified_at' => null])->save();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $this->user->id, 'hash' => sha1($this->user->email)]);

        $this->get($url)->assertRedirect('https://erp.lojaazul.com.br/email-verified');
    }
}
