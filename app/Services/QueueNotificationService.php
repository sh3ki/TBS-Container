<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class QueueNotificationService
{
    public function createForEntry(int $queueEntryId, string $status): void
    {
        $entry = DB::table('queue_entries')->where('id', $queueEntryId)->first(['id', 'standby_id', 'plate_no', 'completed_at', 'forfeited_at']);
        if (!$entry) return;

        if (in_array($status, ['completed', 'forfeited'], true)) {
            $eventTime = $status === 'completed' ? $entry->completed_at : $entry->forfeited_at;
            if ($eventTime) {
                $normalizedPlate = strtoupper(preg_replace('/[\s-]+/', '', (string) $entry->plate_no) ?? '');
                DB::table('queue_display_sessions')
                    ->where('full_access', false)
                    ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$normalizedPlate])
                    ->update([
                        'expires_at' => Carbon::parse($eventTime)->addMinutes(30),
                        'updated_at' => now(),
                    ]);
            }
        }

        $message = null;
        $standbyStatusId = null;
        if ($status === 'standby' && $entry->standby_id) {
            $standbyStatusId = (int) $entry->standby_id;
            $message = DB::table('queue_standby_status')
                ->where('id', $standbyStatusId)
                ->where('notification_enabled', true)
                ->first(['notification_title', 'notification_message']);
        } else {
            $message = DB::table('queue_status_messages')
                ->where('status', $status)
                ->where('notification_enabled', true)
                ->first(['notification_title', 'notification_message']);
        }

        $messageText = trim((string) ($message?->notification_message ?? ''));
        if (!$message || $messageText === '') return;

        DB::table('queue_notifications')->insert([
            'queue_entry_id' => $queueEntryId,
            'queue_status' => $status,
            'standby_status_id' => $standbyStatusId,
            'title' => $this->cleanRichText((string) ($message->notification_title ?? 'Queue Notification')),
            'message' => $messageText,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function cleanRichText(string $value): string
    {
        return strip_tags($value, '<strong><b><em><i><u><br>');
    }
}
