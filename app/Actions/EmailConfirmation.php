<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\SendConfirmationEmail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class EmailConfirmation
{
    private function __construct(private readonly User $user) {}

    public static function forUser(User $user): self
    {
        return new self($user);
    }

    public function send(): void
    {
        if ($this->shouldSend()) {
            $this->dispatch();
        }
    }

    public function resend(): void
    {
        $this->send();
    }

    public function confirm(): void
    {
        if ($this->user->isConfirmed()) {
            return;
        }

        $this->user->update([
            'email_confirmation_code' => null,
            'email_confirmed'         => true,
            'status'                  => true,
        ]);

        $this->unlock();
    }

    private function unlock(): void
    {
        Cache::forget($this->lockKey());
    }

    private function dispatch(): void
    {
        try {
            SendConfirmationEmail::dispatch($this->user);
        } catch (Throwable $e) {
            // Mail transport failures (e.g. SMTP timeout on the sync queue)
            // must not fail user creation/registration, and must not leave
            // the resend lock in place.
            $this->unlock();
            Log::warning('Confirmation email dispatch failed', [
                'user_id' => $this->user->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    public function shouldSend(): bool
    {
        $key = $this->lockKey();

        if (cache()->has($key)) {
            return false;
        }

        return Cache::remember($key, now()->addHour(), function () {
            return true;
        });
    }

    private function lockKey(): string
    {
        return 'send_confirmation_email_' . $this->user->id;
    }
}
