<?php

namespace App\Modules\Identity\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notification;

/** Alerta de segurança exibido na área de notificações do usuário (processado pela fila). */
class SecurityAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $event,
        public string $title,
        public string $message,
        public array $context = [],
    ) {}

    public static function notify(User $user, string $event, string $title, string $message, ?Request $request = null): void
    {
        $user->notify(new self($event, $title, $message, [
            'ip' => $request?->ip(),
            'at' => now()->toIso8601String(),
        ]));
    }

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string,mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'event' => $this->event,
            'context' => $this->context,
        ];
    }
}
