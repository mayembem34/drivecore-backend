<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;

class CompanyPasswordReset extends ResetPassword
{
    public function __construct(string $token, public ?int $companyId)
    {
        parent::__construct($token);
    }

    public function via($notifiable): array
    {
        return [CompanyMailChannel::class];
    }
}
