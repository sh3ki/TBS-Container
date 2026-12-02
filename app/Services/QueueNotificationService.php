<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class QueueNotificationService
{
    public function createForEntry(int $queueEntryId, string $status): void
    {
        $entry = DB::table('queue_entries')->where('id', $queueEntryId)->first(['id', 'standby_id']);
        if (!$entry) return;

        $message = null;
        $standbyStatusId = null;
        if ($status === 'standby' && $entry->standby_id) {
            $standbyStatusId = (int) $entry->standby_id;
            $message = DB::table('queue_standby_status')
                ->where('id', $standbyStatusId)
                ->where('notification_enabled', true)
                ->first(['notification_message']);
        } else {
            $message = DB::table('queue_status_messages')
                ->where('status', $status)
                ->where('notification_enabled', true)
                ->first(['notification_message']);
        }

        $messageText = trim((string) ($message?->notification_message ?? ''));
        if (!$message || $messageText === '') return;

        $title = (string) (DB::table('app_settings')->where('setting_id', 1)->value('queue_notification_title') ?? '');
        DB::table('queue_notifications')->insert([
            'queue_entry_id' => $queueEntryId,
            'queue_status' => $status,
            'standby_status_id' => $standbyStatusId,
            'title' => $this->cleanRichText($title),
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
