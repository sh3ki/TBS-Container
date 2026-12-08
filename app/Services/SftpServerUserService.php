<?php

namespace App\Services;

use App\Models\SftpServerUser;
use App\Models\SftpServerSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

class SftpServerUserService
{
    public function syncExistingUsers(): void
    {
        if ($this->isWindows()) return;
        SftpServerUser::query()->each(function (SftpServerUser $user) {
            $this->ensureClientFolder($user->client_code);
            $this->syncSystemUser($user);
        });
        $this->syncSshConfig();
    }

    public function port(): int
    {
        return (int) (SftpServerSetting::query()->whereKey(1)->value('port') ?: 22);
    }

    public function updatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) throw new RuntimeException('SFTP port must be between 1 and 65535.');
        SftpServerSetting::query()->updateOrCreate(['setting_id' => 1], ['port' => $port]);
        if (! $this->isWindows()) $this->syncSshConfig($port);
        return $port;
    }

    public function create(array $data, int $createdBy): array
    {
        $username = $this->safeUsername($data['username']);
        $clientCode = $this->safeClientCode($data['client_code']);
        $this->ensureClientFolder($clientCode);
        $password = $this->password();

        $record = DB::transaction(function () use ($username, $clientCode, $createdBy, $password) {
            $record = SftpServerUser::create([
                'username' => $username,
                'client_code' => $clientCode,
                'password_encrypted' => Crypt::encryptString($password),
                'is_active' => true,
                'created_by' => $createdBy,
                'password_generated_at' => now(),
            ]);
            if (! $this->isWindows()) {
                $this->syncSystemUser($record);
                $this->syncSshConfig();
            }
            return $record;
        });

        if (! $this->isWindows()) $this->setPassword($username, $password);
        return ['user' => $record->fresh(), 'password' => $password];
    }

    /** Create or reuse the single restricted account assigned to a client. */
    public function createForClient(string $clientCode, int $createdBy): array
    {
        $clientCode = $this->safeClientCode($clientCode);
        $username = $this->safeUsername(substr($clientCode.'_edi', 0, 32));
        $existing = SftpServerUser::query()->where('client_code', $clientCode)->first();
        if ($existing) {
            $this->ensureClientFolder($clientCode);
            if (! $this->isWindows()) {
                $this->syncSystemUser($existing);
                $this->syncSshConfig();
            }
            return ['user' => $existing->fresh(), 'password' => $this->ensurePassword($existing), 'created' => false];
        }

        return $this->create(['username' => $username, 'client_code' => $clientCode], $createdBy) + ['created' => true];
    }

    public function resetPassword(SftpServerUser $user): string
    {
        $password = $this->password();
        if (! $this->isWindows()) $this->setPassword($user->username, $password);
        $user->update([
            'password_encrypted' => Crypt::encryptString($password),
            'password_generated_at' => now(),
        ]);
        return $password;
    }

    public function ensurePassword(SftpServerUser $user): string
    {
        if ($user->password_encrypted) {
            try {
                $password = Crypt::decryptString($user->password_encrypted);
                if ($password !== '') return $password;
            } catch (\Throwable) {
                // Repair records encrypted with a missing/changed application key.
            }
        }
        return $this->resetPassword($user);
    }

    public function setActive(SftpServerUser $user, bool $active): void
    {
        $user->update(['is_active' => $active]);
        if (! $this->isWindows()) $this->run('/usr/sbin/usermod', $active ? '-U' : '-L', $user->username);
    }

    public function delete(SftpServerUser $user): void
    {
        if (! $this->isWindows()) $this->run('/usr/sbin/userdel', $user->username);
        $user->delete();
        if (! $this->isWindows()) $this->syncSshConfig();
    }

    private function syncSystemUser(SftpServerUser $user): void
    {
        $home = $this->clientFolder($user->client_code);
        $exists = $this->run('/usr/bin/id', '-u', $user->username, false);
        if ($exists['code'] === 0) {
            $this->run('/usr/sbin/usermod', '-d', $home, '-s', '/usr/sbin/nologin', '-g', config('sftp.group'), $user->username);
        } else {
            $this->run('/usr/sbin/useradd', '-M', '-d', $home, '-s', '/usr/sbin/nologin', '-g', config('sftp.group'), $user->username);
        }
        $this->run('/usr/sbin/usermod', $user->is_active ? '-U' : '-L', $user->username);
    }

    private function syncSshConfig(?int $port = null): void
    {
        $port ??= $this->port();
        $lines = [
            '# Managed by TBS Laravel EDI SFTP user management.',
            'Port '.$port,
            'Match Group '.config('sftp.group'),
            '    ChrootDirectory %h',
            '    ForceCommand internal-sftp -d /',
            '    PasswordAuthentication yes',
            '    PubkeyAuthentication no',
            '    AllowTcpForwarding no',
            '    X11Forwarding no',
            '    PermitTunnel no',
        ];
        $content = implode("\n", $lines)."\n";
        $temporary = tempnam(sys_get_temp_dir(), 'tbs-sshd-');
        file_put_contents($temporary, $content);
        $this->run('/usr/bin/install', '-o', 'root', '-g', 'root', '-m', '0644', $temporary, config('sftp.sshd_config'));
        @unlink($temporary);
        $this->run('/usr/sbin/sshd', '-t');
        $this->run('/bin/systemctl', 'reload', 'ssh');
    }

    private function ensureClientFolder(string $clientCode): void
    {
        $root = rtrim(config('sftp.root'), '/');
        $folder = $this->clientFolder($clientCode);
        if (! is_dir($folder)) {
            if ($this->isWindows()) {
                if (! mkdir($folder, 0755, true) && ! is_dir($folder)) throw new RuntimeException('Unable to create the local SFTP client folder.');
            } else {
                $this->run('/bin/mkdir', '-p', $folder);
            }
        }
        if (! $this->isWindows()) {
            $this->run('/bin/chown', 'root:root', $root, $folder);
            $this->run('/bin/chmod', '0755', $root, $folder);
            // Keep the chroot root safe for sshd while allowing Laravel to
            // create EDI files directly inside the client folder.
            $this->run('/usr/bin/setfacl', '-m', 'u:www-data:rwx', $folder);
            $this->run('/usr/bin/setfacl', '-d', '-m', 'u:www-data:rwx,g::r-x,o::r-x', $folder);
        }
    }

    private function setPassword(string $username, string $password): void
    {
        $this->runWithInput('/usr/sbin/chpasswd', $username.':'.$password."\n");
    }

    private function run(string $binary, ...$arguments): array
    {
        $allowFailure = false;
        if ($arguments && end($arguments) === false) {
            array_pop($arguments);
            $allowFailure = true;
        }
        $command = implode(' ', array_map('escapeshellarg', array_merge(['/usr/bin/sudo', $binary], $arguments)));
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) throw new RuntimeException('Unable to run SFTP server command.');
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 && ! $allowFailure) throw new RuntimeException(trim($error) ?: 'SFTP server command failed.');
        return ['code' => $code, 'error' => $error];
    }

    private function runWithInput(string $binary, string $input): void
    {
        $process = proc_open(escapeshellarg('/usr/bin/sudo').' '.escapeshellarg($binary), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) throw new RuntimeException('Unable to set SFTP password.');
        fwrite($pipes[0], $input); fclose($pipes[0]);
        $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0) throw new RuntimeException(trim($error) ?: 'Unable to set SFTP password.');
    }

    private function clientFolder(string $clientCode): string
    {
        return rtrim(config('sftp.root'), '/').'/'.$clientCode;
    }

    private function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    private function safeUsername(string $value): string
    {
        $value = strtolower(trim($value));
        if (! preg_match('/^[a-z][a-z0-9_-]{2,31}$/', $value)) throw new RuntimeException('Username must contain 3-32 lowercase letters, numbers, underscores, or hyphens.');
        return $value;
    }

    private function safeClientCode(string $value): string
    {
        $value = strtolower(trim($value));
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $value)) throw new RuntimeException('Client code contains invalid characters.');
        return $value;
    }

    private function password(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
}
