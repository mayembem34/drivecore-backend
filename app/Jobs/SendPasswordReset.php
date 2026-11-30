<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\CompanyPasswordReset;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;

class SendPasswordReset implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email, public ?int $companyId = null) {}

    public function handle(): void
    {
        $account = User::where('email', $this->email)->first();
        if (! $account || ! $account->is_active || ($this->companyId !== null && ! $account->companies()->whereKey($this->companyId)->exists())) {
            return;
        }
        Password::sendResetLink(['email' => $this->email], function (User $user, string $token): void {
            if (! $user->is_active) {
                return;
            }
            $ids = $user->companies()->pluck('companies.id');
            $companyId = $this->companyId;
            if ($companyId !== null && ! $ids->contains($companyId)) {
                return;
            }
            $companyId ??= $ids->count() === 1 ? $ids->first() : null;
            $user->notify(new CompanyPasswordReset($token, $companyId));
        });
    }
}
