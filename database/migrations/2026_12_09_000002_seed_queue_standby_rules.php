<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $statuses = DB::table('queue_standby_status')->pluck('id');
        $rows = [];
        foreach ($statuses as $statusId) {
            foreach (['IN', 'OUT'] as $direction) {
                $rows[] = [
                    'standby_status_id' => $statusId,
                    'direction' => $direction,
                    'is_active' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        if ($rows !== []) {
            DB::table('queue_standby_rules')->upsert(
                $rows,
                ['standby_status_id', 'direction'],
                ['updated_at']
            );
        }
    }

    public function down(): void
    {
        DB::table('queue_standby_rules')->truncate();
    }
};
