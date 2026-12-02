<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

class QueueDisplayController extends Controller
{
    private const COOKIE = 'queue_display_token';

    public function session(Request $request)
    {
        $session = $this->findSession($request);
        if (!$session) return response()->json(['authenticated' => false]);

        DB::table('queue_display_sessions')->where('id', $session->id)->update([
            'last_used_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['authenticated' => true, 'plate_no' => $session->plate_no, 'full_access' => (bool) $session->full_access]);
    }

    public function login(Request $request)
    {
        $validated = $request->validate(['plate_no' => ['required', 'string', 'max:5000']]);
        $credential = trim((string) $validated['plate_no']);
        $queuePassword = DB::table('app_settings')->where('setting_id', 1)->value('queue_internal_password');
        $fullAccess = false;
        if (is_string($queuePassword) && $queuePassword !== '') {
            try {
                $fullAccess = hash_equals(strtoupper((string) decrypt($queuePassword)), strtoupper($credential));
            } catch (\Throwable) {
                $fullAccess = Hash::check($credential, $queuePassword) || Hash::check(strtolower($credential), $queuePassword);
            }
        }
        $plateNo = strtoupper(preg_replace('/[\s-]+/', '', $credential) ?? '');
        $entry = DB::table('queue_entries')
            ->whereRaw('UPPER(plate_no) = ?', [$plateNo])
            ->whereIn('status', ['waiting', 'calling', 'floating', 'serving'])
            ->whereNull('completed_at')
            ->orderByDesc('updated_at')
            ->first(['id', 'plate_no']);

        if (!$fullAccess && !$entry) return response()->json(['message' => 'Enter an active plate number.'], 422);

        $rawToken = Str::random(64);
        $now = Carbon::now();
        DB::table('queue_display_sessions')->insert([
            'token_hash' => hash('sha256', $rawToken),
            'plate_no' => $fullAccess ? null : strtoupper(preg_replace('/[\s-]+/', '', (string) $entry->plate_no) ?? ''),
            'full_access' => $fullAccess,
            'expires_at' => $fullAccess ? null : $now->copy()->addMinutes(30),
            'last_used_at' => $now,
            'ip_address' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $cookie = new Cookie(self::COOKIE, $rawToken, 0, '/', null, $request->isSecure(), true, false, 'lax');

        return response()->json(['authenticated' => true, 'plate_no' => $fullAccess ? null : $plateNo, 'full_access' => $fullAccess])->cookie($cookie);
    }

    public function logout(Request $request)
    {
        $token = (string) $request->cookie(self::COOKIE, '');
        if ($token !== '') {
            DB::table('queue_display_sessions')->where('token_hash', hash('sha256', $token))->delete();
        }

        return response()->json(['authenticated' => false])->withoutCookie(self::COOKIE);
    }

    public function notifications(Request $request)
    {
        $session = $this->findSession($request);
        if (!$session) return response()->json(['message' => 'Queue access session expired.'], 401);
        if ($session->full_access || !filled($session->plate_no)) {
            return response()->json(['success' => true, 'data' => [], 'count' => 0]);
        }

        $plateNo = strtoupper(preg_replace('/[\s-]+/', '', (string) $session->plate_no) ?? '');
        $queueEntryAlias = DB::getTablePrefix() . 'qe';
        $query = DB::table('queue_notifications')
            ->join('queue_entries as qe', 'qe.id', '=', 'queue_notifications.queue_entry_id')
            ->leftJoin('queue_standby_status', 'queue_standby_status.id', '=', 'queue_notifications.standby_status_id')
            ->whereRaw("REPLACE(REPLACE(UPPER(`{$queueEntryAlias}`.`plate_no`), ' ', ''), '-', '') = ?", [$plateNo]);

        $count = (clone $query)->count();
        $notifications = $query->orderByDesc('queue_notifications.created_at')
            ->limit(100)
            ->get([
                'queue_notifications.id',
                'queue_notifications.title',
                'queue_notifications.message',
                'queue_notifications.queue_status',
                'queue_notifications.created_at',
                'queue_standby_status.code as standby_code',
            ]);

        DB::table('queue_display_sessions')->where('id', $session->id)->update([
            'last_used_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => $notifications, 'count' => (int) $count]);
    }

    private function findSession(Request $request): ?object
    {
        $token = (string) $request->cookie(self::COOKIE, '');
        if ($token === '') return null;

        $session = DB::table('queue_display_sessions')->where('token_hash', hash('sha256', $token))->first();
        if (!$session || ($session->expires_at !== null && Carbon::parse($session->expires_at)->isPast())) {
            if ($session) DB::table('queue_display_sessions')->where('id', $session->id)->delete();
            return null;
        }

        return $session;
    }
}
