<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class SmtpMailerService
{
    public function build(string $senderEmail, string $senderPassword, string $senderName = '')
    {
        $settings = DB::table('app_settings')->where('setting_id', 1)->first([
            'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password',
        ]);

        $decrypt = static function (?string $value): string {
            if (! $value) return '';
            try {
                return (string) decrypt($value);
            } catch (\Throwable) {
                return '';
            }
        };

        $smtpConfig = is_array(config('mail.mailers.smtp')) ? config('mail.mailers.smtp') : [];
        $host = trim((string) ($settings?->smtp_host ?? '')) ?: (string) ($smtpConfig['host'] ?? '');
        $port = (int) ($settings?->smtp_port ?: ($smtpConfig['port'] ?? 587));
        $encryption = (string) ($settings?->smtp_encryption ?? '');
        $scheme = in_array($encryption, ['ssl', 'smtps'], true) ? 'smtps' : ($encryption === 'tls' ? 'tls' : null);
        $password = trim($senderPassword) !== '' ? $senderPassword : $decrypt($settings?->smtp_password);
        $username = trim($senderPassword) !== ''
            ? $senderEmail
            : trim((string) ($settings?->smtp_username ?? ''));

        if ($host === '') {
            throw new RuntimeException('SMTP host is not configured. Set it in App Settings > SMTP.');
        }

        return Mail::build([
            'transport' => 'smtp',
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
            'username' => $username ?: null,
            'password' => $password ?: null,
            'timeout' => 30,
            'from' => ['address' => $senderEmail, 'name' => $senderName],
        ]);
    }
}
