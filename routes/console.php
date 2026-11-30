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
// Backup diário às 3h de Brasília, quando BACKUP_ENABLED=true (transversal de segurança).
Schedule::command('erp:backup')->dailyAt('06:00')->withoutOverlapping()->when(fn () => (bool) config('erp.backup.enabled'));
// Retenção de dados (LGPD), todo dia às 4h de Brasília.
Schedule::command('erp:retention:purge')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('erp:pet:vaccine-remind')->dailyAt('11:00')->withoutOverlapping(); // próximas doses de vacina/vermífugo (Fase 14; 08:00 em Brasília)
