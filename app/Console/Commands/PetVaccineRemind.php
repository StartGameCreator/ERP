<?php

namespace App\Console\Commands;

use App\Modules\Pet\Models\PetRecord;
use App\Modules\Pet\Notifications\VaccineReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/** Avisa os tutores, uma vez, das vacinas e vermífugos cuja próxima dose vence nos próximos 7 dias. */
class PetVaccineRemind extends Command
{
    protected $signature = 'erp:pet:vaccine-remind {--days=7}';

    protected $description = 'Lembrete por e-mail das próximas doses de vacina e vermífugo (Pet)';

    public function handle(): int
    {
        $sent = 0;
        PetRecord::withoutGlobalScopes()->join('pets', 'pets.id', '=', 'pet_records.pet_id')->join('people', 'people.id', '=', 'pets.tutor_id')
            ->whereIn('pet_records.kind', ['vaccine', 'deworming'])->whereNull('pet_records.reminder_sent_at')->whereNull('pets.deceased_on')
            ->whereBetween('pet_records.next_due_on', [today()->toDateString(), today()->addDays((int) $this->option('days'))->toDateString()])
            ->whereNotNull('people.email')->where('people.email', '!=', '')
            ->select('pet_records.id', 'pet_records.pet_id', 'pet_records.performed_on', 'pet_records.body', 'people.email')->limit(500)->get()
            ->each(function ($row) use (&$sent) {
                // Já aplicaram uma dose mais nova do mesmo produto? Então este lembrete não vale mais.
                $product = mb_strtolower((string) ($row->body['product'] ?? ''));
                $newer = PetRecord::withoutGlobalScopes()->where('pet_id', $row->pet_id)->whereIn('kind', ['vaccine', 'deworming'])
                    ->where('performed_on', '>', $row->performed_on)->whereRaw("lower(body->>'product') = ?", [$product])->exists();
                if ($newer) {
                    PetRecord::withoutGlobalScopes()->whereKey($row->id)->update(['reminder_sent_at' => now()]);

                    return;
                }
                $claimed = PetRecord::withoutGlobalScopes()->whereKey($row->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]);
                if ($claimed === 1) {
                    Notification::route('mail', $row->email)->notify(new VaccineReminder($row->id));
                    $sent++;
                }
            });
        $this->info("Lembretes enviados: {$sent}.");

        return self::SUCCESS;
    }
}
