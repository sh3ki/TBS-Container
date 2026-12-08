<?php

namespace App\Services;

use App\Models\EdiProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class EdiDeliveryService
{
    public function deliver(EdiProfile $profile, string $payload, string $filename, string $payloadPath): array
    {
        $config = $profile->destination_config ?? [];
        $credentials = $this->credentials($profile->credentials);

        return match ($profile->destination_type) {
            'manual' => [
                'destination' => 'manual',
                'message' => 'Payload generated and saved for manual delivery.',
            ],
            'file' => $this->toFile($profile, $config, $payload, $filename),
            'http', 'https', 'cache_csp' => $this->toHttp($profile, $config, $credentials, $payload, $filename),
            'sftp', 'own_sftp', 'ftp', 'ftps' => $this->toFileTransfer($profile->destination_type === 'own_sftp' ? 'sftp' : $profile->destination_type, $config, $credentials, $payload, $filename),
            'email' => $this->toEmail($config, $credentials, $payload, $filename),
            default => throw new RuntimeException('Unsupported EDI destination: ' . $profile->destination_type),
        };
    }

    private function credentials($value): array
    {
        if (is_array($value)) return $value;
        if (! is_string($value) || trim($value) === '') return [];
        try {
            return (array) json_decode(Crypt::decryptString($value), true);
        } catch (\Throwable) {
            return (array) json_decode($value, true);
        }
    }

    private function toFile(EdiProfile $profile, array $config, string $payload, string $filename): array
    {
        $clientCode = $profile->client?->client_code ?: ($config['client_code'] ?? 'unassigned');
        $clientCode = strtolower((string) $clientCode);
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $clientCode)) {
            throw new RuntimeException('EDI client code is not valid for an SFTP folder.');
        }
        // The client code is the only allowed directory. EDI files are placed
        // directly in /sftp/edi/{client_code}; there is no outbound folder.
        $path = $clientCode . '/' . basename($filename);
        Storage::disk('edi_sftp')->put($path, $payload);

        return ['destination' => 'file', 'path' => $path, 'message' => 'EDI file saved to the SFTP client folder.'];
    }

    private function toHttp(EdiProfile $profile, array $config, array $credentials, string $payload, string $filename): array
    {
        $endpoint = trim((string) ($config['endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new RuntimeException('EDI HTTP/CSP destination endpoint is not configured.');
        }

        $request = Http::timeout((int) ($config['timeout_seconds'] ?? 60))
            ->withHeaders(array_filter([
                'Content-Type' => 'text/plain; charset=UTF-8',
                'X-EDI-Filename' => $filename,
                'X-EDI-Profile' => $profile->legacy_key ?: $profile->profile_name,
                'Authorization' => ! empty($credentials['api_key']) ? 'Bearer ' . $credentials['api_key'] : null,
            ]));

        if (! empty($credentials['username'])) {
            $request = $request->withBasicAuth($credentials['username'], (string) ($credentials['password'] ?? ''));
        }

        $response = strtolower((string) ($config['method'] ?? 'post')) === 'get'
            ? $request->get($endpoint, ['filename' => $filename, 'payload' => $payload])
            : $request->withBody($payload, 'text/plain')->post($endpoint);

        if ($response->failed()) {
            throw new RuntimeException('EDI HTTP/CSP delivery failed with status ' . $response->status() . ': ' . str($response->body())->limit(500));
        }

        return ['destination' => $profile->destination_type, 'status_code' => $response->status(), 'message' => 'EDI payload delivered over HTTP.'];
    }

    private function toFileTransfer(string $type, array $config, array $credentials, string $payload, string $filename): array
    {
        if (! function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL is required for file-transfer delivery.');
        }

        $host = trim((string) ($config['host'] ?? $config['endpoint'] ?? $credentials['host'] ?? ''));
        // Administrators may paste MSC's browser-style URL. SFTP uses the
        // hostname only; the selected destination type determines the
        // transport protocol.
        if (filter_var($host, FILTER_VALIDATE_URL)) {
            $parsedHost = parse_url($host, PHP_URL_HOST);
            $parsedPath = parse_url($host, PHP_URL_PATH);
            $host = (string) ($parsedHost ?: $host);
            if (empty($config['remote_path']) && $parsedPath && $parsedPath !== '/') {
                $config['remote_path'] = $parsedPath;
            }
        }
        $host = preg_replace('#^s?ftps?://#i', '', $host);
        $host = trim((string) $host, " /\t\n\r\0\x0B");
        $username = (string) ($credentials['username'] ?? '');
        $password = (string) ($credentials['password'] ?? '');
        $remotePath = trim((string) ($config['remote_path'] ?? ''), '/');
        if (filter_var($remotePath, FILTER_VALIDATE_URL)) {
            $remotePath = trim((string) (parse_url($remotePath, PHP_URL_PATH) ?: ''), '/');
        }
        if ($host === '' || $username === '' || $password === '' || $remotePath === '') {
            throw new RuntimeException('EDI SFTP host, username, password, and remote path are required.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'edi_');
        if ($temporaryPath === false || file_put_contents($temporaryPath, $payload) === false) {
            throw new RuntimeException('Unable to create the temporary EDI upload file.');
        }

        try {
            $handle = fopen($temporaryPath, 'rb');
            $scheme = $type === 'ftp' ? 'ftp' : ($type === 'ftps' ? 'ftps' : 'sftp');
            $remoteUrl = $scheme . '://' . $host . '/' . $remotePath . '/' . rawurlencode($filename);
            $curl = curl_init($remoteUrl);
            curl_setopt_array($curl, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $handle,
                CURLOPT_INFILESIZE => filesize($temporaryPath),
                CURLOPT_USERPWD => $username . ':' . $password,
                CURLOPT_PORT => (int) ($config['port'] ?? $credentials['port'] ?? ($type === 'sftp' ? 22 : 21)),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_TIMEOUT => (int) ($config['timeout_seconds'] ?? 120),
            ]);
            if ($type === 'sftp' && defined('CURLOPT_SSH_AUTH_TYPES') && defined('CURLSSH_AUTH_PASSWORD')) {
                curl_setopt($curl, CURLOPT_SSH_AUTH_TYPES, CURLSSH_AUTH_PASSWORD);
            }
            if ($type === 'sftp') {
                $knownHostsPath = trim((string) ($config['ssh_known_hosts'] ?? ''))
                    ?: trim((string) config('edi.sftp.known_hosts', ''));
                $hostKeySha256 = trim((string) ($config['ssh_host_public_key_sha256'] ?? ''))
                    ?: trim((string) config('edi.sftp.host_public_key_sha256', ''));

                if ($knownHostsPath !== '' && defined('CURLOPT_SSH_KNOWNHOSTS')) {
                    if (! is_file($knownHostsPath) || ! is_readable($knownHostsPath)) {
                        throw new RuntimeException('EDI SFTP known-hosts file is missing or not readable: '.$knownHostsPath);
                    }
                    curl_setopt($curl, CURLOPT_SSH_KNOWNHOSTS, $knownHostsPath);
                }
                if ($hostKeySha256 !== '' && defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
                    curl_setopt($curl, CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256, $hostKeySha256);
                }
            }
            $result = curl_exec($curl);
            $errno = curl_errno($curl);
            $error = curl_error($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $primaryIp = (string) curl_getinfo($curl, CURLINFO_PRIMARY_IP);
            $osError = defined('CURLINFO_OS_ERRNO') ? (int) curl_getinfo($curl, CURLINFO_OS_ERRNO) : 0;
            curl_close($curl);
            fclose($handle);

            if ($result === false || $error !== '') {
                $detail = trim($error);
                if ($detail === '') {
                    $detail = 'cURL error '.$errno.($errno && function_exists('curl_strerror') ? ': '.curl_strerror($errno) : '');
                }
                if ($osError) $detail .= ' (OS error '.$osError.')';
                if ($type === 'sftp' && $errno === 60) {
                    $detail .= ' Configure MSC\'s approved SSH host key using ssh_host_public_key_sha256 or ssh_known_hosts.';
                }
                throw new RuntimeException('EDI '.strtoupper($type).' delivery failed: '.$detail.' [host='.$host.', ip='.($primaryIp ?: 'unresolved').', port='.(int) ($config['port'] ?? $credentials['port'] ?? ($type === 'sftp' ? 22 : 21)).']');
            }

            return ['destination' => $type, 'status_code' => $code ?: 200, 'remote_path' => '/' . $remotePath . '/' . $filename, 'message' => 'EDI file uploaded successfully.'];
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function toEmail(array $config, array $credentials, string $payload, string $filename): array
    {
        $to = trim((string) ($config['receiver_emails'] ?? $config['to'] ?? ''));
        if ($to === '') {
            throw new RuntimeException('EDI email destination address is not configured.');
        }

        $appSettings = DB::table('app_settings')->where('setting_id', 1)->first([
            'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password',
            'smtp_from_email', 'smtp_from_name',
        ]);
        $decrypt = static function (?string $value): string {
            if (! $value) return '';
            try {
                return (string) decrypt($value);
            } catch (\Throwable) {
                return '';
            }
        };

        $profileSenderEmail = trim((string) ($config['sender_email'] ?? ''));
        $senderEmail = $profileSenderEmail !== ''
            ? $profileSenderEmail
            : trim((string) ($appSettings?->smtp_from_email ?? config('mail.from.address', '')));
        $senderName = (string) ($config['sender_name'] ?? $appSettings?->smtp_from_name ?? config('mail.from.name', ''));
        $profilePassword = trim((string) ($credentials['sender_password'] ?? ''));
        $appPassword = $decrypt($appSettings?->smtp_password);
        $smtpConfig = is_array(config('mail.mailers.smtp')) ? config('mail.mailers.smtp') : [];
        $smtpHost = trim((string) ($appSettings?->smtp_host ?? '')) ?: (string) ($smtpConfig['host'] ?? '');
        $smtpPort = (int) ($appSettings?->smtp_port ?: ($smtpConfig['port'] ?? 587));
        $smtpUsername = $profilePassword !== ''
            ? ($profileSenderEmail ?: $senderEmail)
            : trim((string) ($appSettings?->smtp_username ?? ''));
        $smtpPassword = $profilePassword !== '' ? $profilePassword : $appPassword;
        $encryption = (string) ($appSettings?->smtp_encryption ?? '');
        $scheme = in_array($encryption, ['ssl', 'smtps'], true) ? 'smtps' : ($encryption === 'tls' ? 'tls' : null);

        if ($smtpHost === '') {
            throw new RuntimeException('SMTP host is not configured. Set it in App Settings > SMTP.');
        }
        if ($senderEmail === '') {
            throw new RuntimeException('Sender email is not configured in the EDI profile or App Settings > SMTP.');
        }

        $mailer = Mail::build([
            'transport' => 'smtp',
            'host' => $smtpHost,
            'port' => $smtpPort,
            'scheme' => $scheme,
            'username' => $smtpUsername ?: null,
            'password' => $smtpPassword ?: null,
            'timeout' => 30,
            'from' => ['address' => $senderEmail, 'name' => $senderName],
        ]);
        $mailer->raw((string) ($config['content'] ?? '').$payload.(string) ($config['signature'] ?? ''), function ($message) use ($config, $to, $filename, $payload, $senderEmail, $senderName) {
            $message->to(array_filter(array_map('trim', preg_split('/[,;]+/', $to))))
                ->subject((string) ($config['subject'] ?? 'EDI Inventory Export'))
                ->from($senderEmail, $senderName)
                ->attachData($payload, $filename, ['mime' => 'text/plain']);
            if (! empty($config['cc_emails'])) $message->cc(array_filter(array_map('trim', preg_split('/[,;]+/', (string) $config['cc_emails']))));
        });

        return ['destination' => 'email', 'message' => 'EDI file sent by email.'];
    }
}
