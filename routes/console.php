<?php

use App\Modules\Identity\Jobs\PurgeExpiredTokensJob;
use Illuminate\Support\Facades\Schedule;

// Agendador (rodando via `php artisan schedule:work` em dev ou cron `schedule:run` em produção).
Schedule::job(new PurgeExpiredTokensJob)->name('purge-expired-tokens')->dailyAt('03:00');
Schedule::command('erp:domains:verify')->hourly()->withoutOverlapping();
Schedule::command('erp:billing:run')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('erp:fiscal:transmit')->everyMinute()->withoutOverlapping(); // notas pendentes de envio à SEFAZ (9.4B)
Schedule::command('erp:payments:sync')->everyMinute()->withoutOverlapping(); // consulta de segurança das cobranças (Fase 10)
Schedule::command('erp:agenda:remind')->everyFiveMinutes()->withoutOverlapping(); // lembretes dos agendamentos (Fase 12B)
