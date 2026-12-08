<?php

namespace App\Console\Commands;

use App\Services\SftpServerUserService;
use Illuminate\Console\Command;

class SyncSftpServerUsers extends Command
{
    protected $signature = 'sftp:sync-users';
    protected $description = 'Synchronize restricted Linux SFTP users with the EDI configuration';

    public function handle(SftpServerUserService $service): int
    {
        $service->syncExistingUsers();
        $this->info('SFTP users synchronized.');
        return self::SUCCESS;
    }
}
