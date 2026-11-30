<?php

namespace App\Support;

use App\Models\CompanyMailSetting;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class CompanyMail
{
    public function mailer(CompanyMailSetting $settings): Mailer
    {
        $host = $settings->host;
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(gethostbynamel($host) ?: [], array_column(dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
        if ($addresses === [] || collect($addresses)->contains(fn (string $ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            throw ValidationException::withMessages(['host' => 'Use a publicly reachable SMTP server hostname.']);
        }
        $mailer = Mail::build([
            'transport' => 'smtp', 'host' => $addresses[0], 'port' => $settings->port,
            'scheme' => $settings->encryption === 'ssl' ? 'smtps' : 'smtp',
            'auto_tls' => $settings->encryption !== 'none', 'require_tls' => $settings->encryption === 'tls',
            'username' => $settings->username, 'password' => $settings->password_encrypted,
            'timeout' => 10,
        ]);
        $stream = $mailer->getSymfonyTransport()->getStream();
        $options = $stream->getStreamOptions();
        $options['ssl']['peer_name'] = $host;
        $stream->setStreamOptions($options);
        $mailer->alwaysFrom($settings->from_address, $settings->from_name);

        return $mailer;
    }
}
