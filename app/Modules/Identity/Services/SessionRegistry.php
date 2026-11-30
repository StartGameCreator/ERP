<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use SessionHandlerInterface;

/**
 * Registro de sessões de navegador por usuário (a sessão em si fica no Redis).
 * O cliente nunca recebe o ID real da sessão: recebe uma referência opaca (HMAC).
 */
class SessionRegistry
{
    public static function ref(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 32);
    }

    public function register(User $user, Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $sid = $request->session()->getId();
        $ref = self::ref($sid);
        $all = $this->all($user);
        $all[$ref] = [
            'ref' => $ref,
            'sid' => $sid,
            'ip' => $request->ip(),
            'agent' => mb_substr((string) $request->userAgent(), 0, 200),
            'created_at' => now()->toIso8601String(),
        ];
        $this->store($user, $all);
    }

    /** @return array<int,array<string,mixed>> */
    public function list(User $user, ?string $currentSid): array
    {
        $all = $this->all($user);
        $alive = [];
        $out = [];
        foreach ($all as $ref => $s) {
            if (! $this->exists($s['sid'])) {
                continue;
            }
            $alive[$ref] = $s;
            $out[] = [
                'ref' => $ref,
                'ip' => $s['ip'],
                'agent' => $s['agent'],
                'created_at' => $s['created_at'],
                'current' => $currentSid !== null && hash_equals($s['sid'], $currentSid),
            ];
        }
        if (count($alive) !== count($all)) {
            $this->store($user, $alive);
        }
        usort($out, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return $out;
    }

    /** Encerra uma sessão (não permite encerrar a própria por aqui: use o logout). */
    public function revoke(User $user, string $ref, ?string $currentSid): bool
    {
        $all = $this->all($user);
        if (! isset($all[$ref])) {
            return false;
        }
        $sid = $all[$ref]['sid'];
        if ($currentSid !== null && hash_equals($sid, $currentSid)) {
            return false;
        }
        $this->destroy($sid);
        unset($all[$ref]);
        $this->store($user, $all);

        return true;
    }

    public function revokeOthers(User $user, ?string $currentSid): int
    {
        $count = 0;
        $keep = [];
        foreach ($this->all($user) as $ref => $s) {
            if ($currentSid !== null && hash_equals($s['sid'], $currentSid)) {
                $keep[$ref] = $s;

                continue;
            }
            $this->destroy($s['sid']);
            $count++;
        }
        $this->store($user, $keep);

        return $count;
    }

    public function revokeAll(User $user): int
    {
        return $this->revokeOthers($user, null);
    }

    public function forget(User $user, string $sessionId): void
    {
        $all = $this->all($user);
        unset($all[self::ref($sessionId)]);
        $this->store($user, $all);
    }

    /** @return array<string,array<string,mixed>> */
    private function all(User $user): array
    {
        return (array) Cache::get($this->key($user), []);
    }

    /** @param  array<string,array<string,mixed>>  $all */
    private function store(User $user, array $all): void
    {
        if ($all === []) {
            Cache::forget($this->key($user));

            return;
        }
        Cache::put($this->key($user), $all, now()->addMinutes((int) config('session.lifetime', 120)));
    }

    private function key(User $user): string
    {
        return 'user_sessions:'.$user->getKey();
    }

    private function exists(string $sid): bool
    {
        $payload = $this->handler()->read($sid);

        return ! in_array($payload, ['', false, null], true);
    }

    private function destroy(string $sid): void
    {
        $this->handler()->destroy($sid);
    }

    private function handler(): SessionHandlerInterface
    {
        return app('session')->driver()->getHandler();
    }
}
