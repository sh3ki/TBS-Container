<?php

namespace App\Console\Commands;

use App\Models\EdiProfile;
use App\Services\EdiProfileDispatchService;
use Illuminate\Console\Command;

class SendEdiProfile extends Command
{
    protected $signature = 'edi:send
        {profile : EDI profile ID}
        {--direction=BOTH : IN, OUT, or BOTH}
        {--file-type=EDI : EDI or TXT}
        {--start-date= : Manila start date, YYYY-MM-DD}
        {--end-date= : Manila end date, YYYY-MM-DD}
        {--start-time= : Start time, HH:MM}
        {--end-time= : End time, HH:MM}';

    protected $description = 'Manually generate and deliver one EDI profile from the CLI';

    public function handle(EdiProfileDispatchService $dispatch): int
    {
        $profile = EdiProfile::find($this->argument('profile'));
        if (! $profile) {
            $this->error('EDI profile not found.');
            return self::FAILURE;
        }

        $direction = strtoupper((string) $this->option('direction'));
        $fileType = strtoupper((string) $this->option('file-type'));
        if (! in_array($direction, ['IN', 'OUT', 'BOTH'], true)) {
            $this->error('Direction must be IN, OUT, or BOTH.');
            return self::FAILURE;
        }
        if (! in_array($fileType, ['EDI', 'TXT'], true)) {
            $this->error('File type must be EDI or TXT.');
            return self::FAILURE;
        }

        $filters = [
            'direction' => $direction,
            'file_type' => $fileType,
        ];
        foreach (['start_date', 'end_date', 'start_time', 'end_time'] as $option) {
            $value = $this->option($option);
            if ($value !== null && $value !== '') $filters[$option] = $value;
        }

        try {
            $result = $dispatch->dispatch($profile, 'manual-cli', null, $filters);
            $this->info('EDI dispatch completed.');
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }
}
