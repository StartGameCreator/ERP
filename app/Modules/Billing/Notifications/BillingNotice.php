<?php

namespace App\Modules\Billing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Aviso de cobrança na área de notificações (fatura emitida, atraso, suspensão). */
class BillingNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $event, public string $title, public string $message) {}

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string,mixed> */
    public function toDatabase(object $notifiable): array
    {
        return ['title' => $this->title, 'message' => $this->message, 'event' => $this->event, 'context' => ['at' => now()->toIso8601String()]];
    }
}
