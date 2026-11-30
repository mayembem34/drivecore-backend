<?php

namespace App\Notifications;

use App\Models\CompanyMailSetting;
use App\Support\CompanyMail;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class CompanyMailChannel extends MailChannel
{
    public function send($notifiable, Notification $notification)
    {
        $settings = CompanyMailSetting::where('company_id', $notification->companyId)->where('is_enabled', true)->first();
        if (! $settings) {
            return parent::send($notifiable, $notification);
        }
        $message = $notification->toMail($notifiable);

        try {
            return app(CompanyMail::class)->mailer($settings)->send($this->buildView($message), array_merge($message->data(), $this->additionalMessageData($notification)), $this->messageBuilder($notifiable, $notification, $message));
        } catch (TransportExceptionInterface $e) {
            throw new \RuntimeException('Company SMTP delivery failed. Verify the company mail settings and provider access.');
        }
    }
}
