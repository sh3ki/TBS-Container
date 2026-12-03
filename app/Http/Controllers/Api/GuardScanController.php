<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class GuardScanController extends Controller
{
    public function heartbeat(Request $request)
    {
        $userId = $this->guardUserId($request);
        abort_unless($userId, 401, 'Guard session is invalid.');

        DB::table('guard_presence')->updateOrInsert(
            ['user_id' => $userId],
            ['last_seen_at' => now(), 'ip_address' => $request->ip(), 'user_agent' => (string) $request->userAgent(), 'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json(['success' => true]);
    }

    public function queueDisplay(Request $request)
    {
        $guardUserId = $this->guardUserId($request);
        $activeStatuses = ['waiting', 'standby', 'calling', 'arrived', 'floating'];
        $servingCapacity = (int) (DB::table('app_settings')->where('setting_id', 1)->value('serving_capacity') ?? 0);
        $waitingIn = DB::table('queue_entries')->leftJoin('pre_inventory as queue_pre', 'queue_pre.p_id', '=', 'queue_entries.pre_inventory_id')->leftJoin('container_size_type as queue_size', 'queue_size.s_id', '=', 'queue_pre.size_type')->leftJoin('queue_standby_status as queue_standby', 'queue_standby.id', '=', 'queue_entries.standby_id')->where('queue_entries.direction', 'IN')->whereIn('queue_entries.status', $activeStatuses)->whereNull('queue_entries.completed_at')->orderBy('queue_entries.waiting_number')->orderBy('queue_entries.id')->get(['queue_entries.id', 'queue_entries.plate_no', 'queue_entries.direction', 'queue_entries.status', 'queue_entries.waiting_number', 'queue_entries.booking_time', 'queue_entries.manual_reason', 'queue_entries.calling_at', 'queue_entries.floating_at', 'queue_entries.standby_at', 'queue_standby.code as standby_code', 'queue_size.size as size_type_size', 'queue_size.type as size_type_type']);
        $waitingOut = DB::table('queue_entries')->leftJoin('pre_inventory as queue_pre', 'queue_pre.p_id', '=', 'queue_entries.pre_inventory_id')->leftJoin('container_size_type as queue_size', 'queue_size.s_id', '=', 'queue_pre.size_type')->leftJoin('queue_standby_status as queue_standby', 'queue_standby.id', '=', 'queue_entries.standby_id')->where('queue_entries.direction', 'OUT')->whereIn('queue_entries.status', $activeStatuses)->whereNull('queue_entries.completed_at')->orderBy('queue_entries.waiting_number')->orderBy('queue_entries.id')->get(['queue_entries.id', 'queue_entries.plate_no', 'queue_entries.direction', 'queue_entries.status', 'queue_entries.waiting_number', 'queue_entries.booking_time', 'queue_entries.manual_reason', 'queue_entries.calling_at', 'queue_entries.floating_at', 'queue_standby.code as standby_code', 'queue_entries.standby_at', 'queue_size.size as size_type_size', 'queue_size.type as size_type_type']);
        $manualCapture = DB::table('queue_entries')
            ->whereNotNull('manual_reason')
            ->where('manual_guard_user_id', $guardUserId ?: 0)
            ->whereIn('status', $activeStatuses)
            ->whereNull('completed_at')
            ->orderBy('id')
            ->first(['id', 'plate_no', 'direction', 'manual_reason', 'manual_guard_user_id']);
        $serving = DB::table('queue_entries')->leftJoin('pre_inventory as queue_pre', 'queue_pre.p_id', '=', 'queue_entries.pre_inventory_id')->leftJoin('container_size_type as queue_size', 'queue_size.s_id', '=', 'queue_pre.size_type')->where('queue_entries.status', 'serving')->whereNull('queue_entries.completed_at')->orderBy('queue_entries.direction')->orderBy('queue_entries.serving_number')->orderBy('queue_entries.id')->get(['queue_entries.id', 'queue_entries.plate_no', 'queue_entries.direction', 'queue_entries.serving_number', 'queue_entries.serving_at', 'queue_size.size as size_type_size', 'queue_size.type as size_type_type']);

        return response()->json(['success' => true, 'data' => [
            'waiting_in' => $waitingIn,
            'waiting_out' => $waitingOut,
            'serving' => $serving,
            'serving_capacity' => $servingCapacity,
            'manual_capture' => $manualCapture,
        ]]);
    }

    public function queueCapacity()
    {
        $capacity = (int) (DB::table('app_settings')->where('setting_id', 1)->value('serving_capacity') ?? 0);
        $current = (int) DB::table('queue_entries')->where('status', 'serving')->whereNull('completed_at')->count();

        return response()->json([
            'success' => true,
            'serving_capacity' => $capacity,
            'current_serving' => $current,
            // Zero means unlimited, while any positive value is enforced.
            'at_capacity' => $capacity > 0 && $current >= $capacity,
        ]);
    }

    public function queueEntryDetails(Request $request, int $entryId)
    {
        abort_unless($this->guardUserId($request), 401, 'Guard session is invalid.');

        $entry = DB::table('queue_entries')->where('id', $entryId)->first(['plate_no']);
        if (!$entry) return response()->json(['success' => false, 'message' => 'Queue entry not found.'], 404);

        $preInventoryId = Schema::hasColumn('queue_entries', 'pre_inventory_id')
            ? DB::table('queue_entries')->where('id', $entryId)->value('pre_inventory_id')
            : null;
        $tablePrefix = DB::getTablePrefix();
        $query = DB::table('pre_inventory as p')
            ->leftJoin('clients as c', 'c.c_id', '=', 'p.client_id')
            ->leftJoin('container_size_type as st', 'st.s_id', '=', 'p.size_type')
            ->where('p.status', 0)
            ->select([
                'p.plate_no',
                DB::raw("COALESCE({$tablePrefix}c.client_name, {$tablePrefix}c.client_code, '-') as client"),
                DB::raw("COALESCE(CONCAT({$tablePrefix}st.size, ' ', {$tablePrefix}st.type), '-') as size_type"),
                DB::raw("COALESCE({$tablePrefix}p.iso_code, '') as iso_code"),
                DB::raw("COALESCE(NULLIF({$tablePrefix}p.hauler, ''), '-') as hauler"),
            ]);

        $record = $preInventoryId
            ? $query->where('p.p_id', $preInventoryId)->first()
            : $query->whereRaw("REPLACE(REPLACE(UPPER({$tablePrefix}p.plate_no), '-', ''), ' ', '') = ?", [strtoupper(preg_replace('/[\\s-]+/', '', (string) $entry->plate_no) ?? '')])->first();

        if (!$record) return response()->json(['success' => false, 'message' => 'Pre-inventory record not found.'], 404);

        return response()->json(['success' => true, 'data' => $record]);
    }

    public function manualCapture(Request $request)
    {
        $validated = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'queue_entry_id' => ['required', 'integer'],
            'user_id' => ['nullable', 'integer'],
        ]);

        $entry = DB::table('queue_entries')
            ->where('id', $validated['queue_entry_id'])
            ->whereNotNull('manual_reason')
            ->whereIn('status', ['waiting', 'calling', 'floating'])
            ->whereNull('completed_at')
            ->first();
        if (!$entry) {
            return response()->json(['success' => false, 'message' => 'This manual capture request is no longer active.'], 409);
        }
        abort_unless((int) $entry->manual_guard_user_id === (int) $this->guardUserId($request), 403, 'This manual capture is assigned to another Guard account.');

        $capacity = (int) (DB::table('app_settings')->where('setting_id', 1)->value('serving_capacity') ?? 0);
        $current = (int) DB::table('queue_entries')->where('status', 'serving')->whereNull('completed_at')->count();
        if ($capacity > 0 && $current >= $capacity) {
            return response()->json(['success' => false, 'serving_capacity_full' => true, 'message' => 'Serving capacity is full.'], 409);
        }

        $temporaryDirectory = storage_path('app/guard-scan-tmp');
        if (!is_dir($temporaryDirectory)) mkdir($temporaryDirectory, 0755, true);
        $temporaryFilename = bin2hex(random_bytes(16)) . '.' . strtolower($request->file('image')->getClientOriginalExtension());
        $request->file('image')->move($temporaryDirectory, $temporaryFilename);
        $imagePath = $temporaryDirectory . DIRECTORY_SEPARATOR . $temporaryFilename;

        try {
            $servedEntry = DB::transaction(function () use ($entry) {
                $locked = DB::table('queue_entries')
                    ->where('id', $entry->id)
                    ->whereNotNull('manual_reason')
                    ->whereIn('status', ['waiting', 'calling', 'floating'])
                    ->whereNull('completed_at')
                    ->lockForUpdate()
                    ->first();
                abort_unless($locked, 409, 'This manual capture request is no longer active.');

                $servingAt = now();
                DB::table('queue_entries')->where('id', $locked->id)->update([
                    'status' => 'serving',
                    'waiting_number' => null,
                    'serving_number' => null,
                    'serving_at' => $servingAt,
                    'updated_at' => $servingAt,
                ]);

                $serving = DB::table('queue_entries')
                    ->where('direction', $locked->direction)
                    ->where('status', 'serving')
                    ->whereNull('completed_at')
                    ->where('id', '<>', $locked->id)
                    ->orderByRaw('CASE WHEN serving_at IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('serving_at')->orderBy('id')
                    ->lockForUpdate()->get(['id']);
                $servingIds = $serving->pluck('id')->map(fn ($id) => (int) $id)->all();
                $servingIds[] = (int) $locked->id;
                foreach ($servingIds as $index => $servingId) {
                    DB::table('queue_entries')->where('id', $servingId)->update(['serving_number' => $index + 1, 'updated_at' => now()]);
                }

                $waiting = DB::table('queue_entries')
                    ->where('direction', $locked->direction)
                    ->whereIn('status', ['waiting', 'calling', 'floating'])
                    ->orderBy('waiting_number')->orderBy('id')->lockForUpdate()->get(['id']);
                foreach ($waiting as $index => $waitingEntry) {
                    DB::table('queue_entries')->where('id', $waitingEntry->id)->update(['waiting_number' => $index + 1, 'updated_at' => now()]);
                }

                return DB::table('queue_entries')->where('id', $locked->id)->first();
            });

            $platePath = $this->saveSuccessfulScanImage($imagePath, $servedEntry->direction, $servedEntry->plate_no);
            DB::table('queue_entries')->where('id', $servedEntry->id)->update([
                'plate_path' => $platePath,
                'is_manual' => true,
                'updated_at' => now(),
            ]);
            DB::table('audit_logs')->insert([
                'action' => 'SCAN',
                'description' => sprintf('[MANUAL SCAN %s] Captured plate "%s" and moved to serving.', $servedEntry->direction, $servedEntry->plate_no),
                'user_id' => $request->user()?->user_id ?? ($validated['user_id'] ?? 0),
                'date_added' => now(),
                'ip_address' => $request->ip(),
            ]);
            app(\App\Services\SmsService::class)->sendQueueStatusForEntry((int) $servedEntry->id, 'serving');
            $normalizedPlate = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $servedEntry->plate_no));
            $remainingActiveSession = DB::table('queue_entries')
                ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$normalizedPlate])
                ->whereIn('status', ['calling', 'floating'])
                ->whereNull('completed_at')
                ->exists();
            if (!$remainingActiveSession) {
                $consumedAt = now();
                DB::table('queue_arrival_qr_tokens')
                    ->where('normalized_plate', $normalizedPlate)
                    ->whereNull('consumed_at')
                    ->update([
                        'consumed_at' => $consumedAt,
                        'consumed_by' => $validated['user_id'] ?? null,
                        'updated_at' => $consumedAt,
                    ]);
            }
            return response()->json(['success' => true, 'queue_updated' => true, 'plate_no' => $servedEntry->plate_no]);
        } catch (\Throwable $exception) {
            \Log::error('Guard manual plate capture failed', ['error' => $exception->getMessage(), 'queue_entry_id' => $entry->id]);
            return response()->json(['success' => false, 'message' => 'Manual plate capture could not be completed.'], 500);
        } finally {
            @unlink($imagePath);
        }
    }

    private function guardUserId(Request $request): ?int
    {
        $token = $request->bearerToken();
        if (!$token) return null;
        $decoded = base64_decode($token, true);
        $userId = is_string($decoded) ? (int) explode(':', $decoded, 2)[0] : 0;
        if ($userId <= 0) return null;
        return DB::table('users')->where('user_id', $userId)->where('is_guard', 1)->where('archived', 0)->exists() ? $userId : null;
    }

    public function updateQueueStatus(Request $request)
    {
        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'status' => ['required', 'in:calling,floating'],
            'user_id' => ['nullable', 'integer'],
        ]);
        $userId = $request->user()?->user_id ?? ($validated['user_id'] ?? 0);

        $transition = DB::transaction(function () use ($validated) {
            $entry = DB::table('queue_entries')->where('id', $validated['id'])->lockForUpdate()->first();
            abort_unless($entry, 404, 'Queue entry not found.');
            $fromStatus = $entry->status;

            if ($validated['status'] === 'calling') {
                abort_unless($entry->status === 'waiting', 409, 'Only waiting trucks can be called.');
                $firstEntry = DB::table('queue_entries')
                    ->where('direction', $entry->direction)
                    ->where('status', 'waiting')
                    ->whereNull('completed_at')
                    ->orderBy('waiting_number')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();
                abort_unless($firstEntry && (int) $firstEntry->id === (int) $entry->id, 409, 'Only the first waiting truck can be called.');
                $transitionAt = now();
                // Write only calling_at. Existing floating_at, standby_at,
                // serving_at, and other history fields must be preserved.
                DB::table('queue_entries')->where('id', $entry->id)->update([
                    'status' => 'calling', 'calling_at' => $transitionAt, 'updated_at' => $transitionAt,
                ]);
            } else {
                abort_unless($entry->status === 'calling', 409, 'Only calling trucks can be floated.');
                $transitionAt = now();
                // Write only floating_at; never clear the earlier status time.
                DB::table('queue_entries')->where('id', $entry->id)->update([
                    'status' => 'floating', 'floating_at' => $transitionAt, 'updated_at' => $transitionAt,
                ]);
            }

            return [
                'entry' => DB::table('queue_entries')->where('id', $entry->id)->first(),
                'from_status' => $fromStatus,
            ];
        });

        DB::table('audit_logs')->insert([
            'action' => 'EDIT',
            'description' => sprintf(
                '[QUEUE] Change plate number "%s" status from %s to %s.',
                $transition['entry']->plate_no,
                $transition['from_status'],
                $transition['entry']->status
            ),
            'user_id' => $userId,
            'date_added' => now(),
            'ip_address' => $request->ip(),
        ]);

        app(\App\Services\SmsService::class)->sendQueueStatusForEntry(
            (int) $transition['entry']->id,
            (string) $transition['entry']->status,
        );

        return response()->json(['success' => true, 'entry' => $transition['entry']]);
    }

    public function scanArrivalQr(Request $request)
    {
        $guardUserId = $this->guardUserId($request);
        abort_unless($guardUserId, 401, 'Guard session is invalid.');
        $validated = $request->validate(['token' => ['required', 'string', 'max:500']]);
        $rawToken = preg_replace('/^TBS-ARRIVE:/', '', trim((string) $validated['token']));
        abort_unless(is_string($rawToken) && $rawToken !== '', 422, 'Invalid arrival QR code.');

        $result = DB::transaction(function () use ($rawToken, $guardUserId, $request) {
            $qr = DB::table('queue_arrival_qr_tokens')
                ->where('token_hash', hash('sha256', $rawToken))
                ->lockForUpdate()
                ->first();
            abort_unless($qr, 422, 'Invalid arrival QR code.');
            abort_unless($qr->consumed_at === null, 409, 'This arrival QR code has already been used.');

            $entries = DB::table('queue_entries')
                ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$qr->normalized_plate])
                ->whereIn('status', ['calling', 'floating'])
                ->whereNull('completed_at')
                ->lockForUpdate()
                ->get(['id', 'plate_no', 'direction', 'status']);
            abort_unless($entries->isNotEmpty(), 409, 'This plate has no calling or floating queue entries.');

            $arrivedAt = now();
            DB::table('queue_entries')->whereIn('id', $entries->pluck('id')->all())->update([
                'status' => 'arrived', 'arrived_at' => $arrivedAt, 'updated_at' => $arrivedAt,
            ]);
            DB::table('queue_arrival_qr_tokens')->where('id', $qr->id)->update([
                'consumed_at' => $arrivedAt, 'consumed_by' => $guardUserId, 'updated_at' => $arrivedAt,
            ]);

            foreach ($entries as $entry) {
                DB::table('audit_logs')->insert([
                    'action' => 'SCAN',
                    'description' => sprintf('[QUEUE QR] Guard scanned arrival QR for plate "%s" (%s), changing status from %s to arrived.', $entry->plate_no, $entry->direction, $entry->status),
                    'user_id' => $guardUserId,
                    'date_added' => $arrivedAt,
                    'ip_address' => $request->ip(),
                ]);
            }

            return ['plate_no' => $entries->first()->plate_no, 'count' => $entries->count(), 'ids' => $entries->pluck('id')->values()->all()];
        });

        foreach ($result['ids'] as $entryId) {
            app(\App\Services\SmsService::class)->sendQueueStatusForEntry((int) $entryId, 'arrived');
        }

        return response()->json(['success' => true, 'plate_no' => $result['plate_no'], 'arrived_count' => $result['count']]);
    }

    public function scanTruckPlate(Request $request)
    {
        $validated = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'user_id' => ['nullable', 'integer'],
        ]);
        $capacity = (int) (DB::table('app_settings')->where('setting_id', 1)->value('serving_capacity') ?? 0);
        $current = (int) DB::table('queue_entries')->where('status', 'serving')->whereNull('completed_at')->count();
        if ($capacity > 0 && $current >= $capacity) {
            return response()->json([
                'success' => false,
                'serving_capacity_full' => true,
                'message' => 'Serving capacity is full.',
            ], 409);
        }
        $temporaryDirectory = storage_path('app/guard-scan-tmp');
        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0755, true);
        }
        $temporaryFilename = bin2hex(random_bytes(16)) . '.' . strtolower($request->file('image')->getClientOriginalExtension());
        $request->file('image')->move($temporaryDirectory, $temporaryFilename);
        $imagePath = $temporaryDirectory . DIRECTORY_SEPARATOR . $temporaryFilename;

        $command = (string) config('services.plate_ocr.command', 'python ocr/plate_ocr.py {image}');
        // FastALPR downloads model files into the user's cache directory. Keep
        // that cache under Laravel storage because the web worker may not be
        // allowed to write under /var/www.
        $ocrCacheDirectory = storage_path('app/ocr-cache');
        if (! is_dir($ocrCacheDirectory)) {
            mkdir($ocrCacheDirectory, 0775, true);
        }
        $process = Process::fromShellCommandline(
            str_replace('{image}', escapeshellarg($imagePath), $command),
            base_path(),
            [
                'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
                'TEMP' => getenv('TEMP') ?: sys_get_temp_dir(),
                'TMP' => getenv('TMP') ?: sys_get_temp_dir(),
                'USERPROFILE' => getenv('USERPROFILE') ?: 'C:\\Users\\USER',
                'HOMEDRIVE' => getenv('HOMEDRIVE') ?: 'C:',
                'HOMEPATH' => getenv('HOMEPATH') ?: '\\Users\\USER',
                // pathlib.Path.home() uses HOME on Linux; FastALPR currently
                // derives its model cache from that instead of XDG_CACHE_HOME.
                'HOME' => $ocrCacheDirectory,
                'XDG_CACHE_HOME' => $ocrCacheDirectory,
            ]
        );
        $process->setTimeout(60);
        $process->run();
        if (! $process->isSuccessful()) {
            \Log::error('Guard plate OCR command failed', [
                'command' => $command,
                'exit_code' => $process->getExitCode(),
                'error' => $process->getErrorOutput(),
                'output' => $process->getOutput(),
            ]);
            @unlink($imagePath);
            return response()->json(['success' => false, 'message' => 'Plate recognition service is unavailable.'], 503);
        }
        $result = json_decode(trim($process->getOutput()), true);
        $plateNo = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($result['plate_no'] ?? '')));
        if ($plateNo === '') {
            @unlink($imagePath);
            return response()->json(['success' => false, 'message' => 'Plate number could not be recognized.'], 422);
        }

        $queue = DB::transaction(function () use ($plateNo, $capacity) {
            $entries = DB::table('queue_entries')
                ->whereIn('status', ['waiting', 'standby', 'calling', 'floating', 'arrived'])
                ->whereNull('completed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $matched = $entries->filter(fn ($item) => strtoupper(preg_replace('/[^A-Z0-9]/', '', $item->plate_no)) === $plateNo)->values();
            $eligible = $matched->filter(fn ($item) => $item->status === 'arrived')->values();

            if ($eligible->isEmpty()) {
                return [
                    'entries' => [],
                    'matched_statuses' => $matched->pluck('status')->unique()->values()->all(),
                ];
            }

            $currentServing = (int) DB::table('queue_entries')->where('status', 'serving')->whereNull('completed_at')->count();
            if ($capacity > 0 && $currentServing + $eligible->count() > $capacity) {
                return ['entries' => [], 'serving_capacity_full' => true];
            }

            $servingAt = now();
            $ids = $eligible->pluck('id')->all();
            DB::table('queue_entries')->whereIn('id', $ids)->update([
                'status' => 'serving',
                'waiting_number' => null,
                'serving_number' => null,
                'serving_at' => $servingAt,
                'updated_at' => $servingAt,
            ]);

            foreach (['IN', 'OUT'] as $direction) {
                $serving = DB::table('queue_entries')
                    ->where('direction', $direction)->where('status', 'serving')->whereNull('completed_at')
                    ->orderByRaw('CASE WHEN serving_at IS NULL THEN 1 ELSE 0 END')->orderBy('serving_at')->orderBy('id')
                    ->lockForUpdate()->get(['id']);
                foreach ($serving as $index => $servingEntry) {
                    DB::table('queue_entries')->where('id', $servingEntry->id)->update(['serving_number' => $index + 1, 'updated_at' => now()]);
                }

                $waiting = DB::table('queue_entries')->where('direction', $direction)
                    ->whereIn('status', ['waiting', 'standby', 'calling', 'floating'])
                    ->orderBy('waiting_number')->orderBy('id')->lockForUpdate()->get(['id']);
                foreach ($waiting as $index => $waitingEntry) {
                    DB::table('queue_entries')->where('id', $waitingEntry->id)->update(['waiting_number' => $index + 1, 'updated_at' => now()]);
                }
            }

            return ['entries' => $eligible->all()];
        });

        if ($queue['serving_capacity_full'] ?? false) {
            @unlink($imagePath);
            return response()->json(['success' => false, 'serving_capacity_full' => true, 'message' => 'Serving capacity is full.'], 409);
        }

        if (empty($queue['entries'])) {
            @unlink($imagePath);
            $statuses = $queue['matched_statuses'] ?? [];
            if (array_intersect($statuses, ['waiting', 'standby'])) {
                $message = "Plate {$plateNo} is still WAITING/STANDBY. Please wait until the truck is called and arrives.";
            } elseif (array_intersect($statuses, ['calling', 'floating'])) {
                $message = "Plate {$plateNo} is still CALLING/FLOATING. Please scan the arrival QR first to scan the plate number.";
            } else {
                $message = 'This Truck is not in Queue';
            }
            return response()->json(['success' => false, 'not_next_line' => ! empty($statuses), 'message' => $message], 422);
        }

        $queueUpdated = count($queue['entries']);
        foreach ($queue['entries'] as $entry) {
            try {
                $platePath = $this->saveSuccessfulScanImage($imagePath, $entry->direction, $plateNo);
                DB::table('queue_entries')->where('id', $entry->id)->update([
                    'plate_path' => $platePath,
                    'is_manual' => false,
                    'updated_at' => now(),
                ]);
            } catch (\Throwable $exception) {
                \Log::error('Guard successful scan image could not be saved', [
                    'plate_no' => $plateNo,
                    'direction' => $entry->direction,
                    'error' => $exception->getMessage(),
                ]);
            }
            DB::table('audit_logs')->insert([
                'action' => 'SCAN',
                'description' => sprintf(
                    '[SCAN %s] Scanned Plate "%s" and moved to serving.',
                    $entry->direction,
                    $plateNo,
                ),
                'user_id' => $validated['user_id'] ?? 0,
                'date_added' => now(),
                'ip_address' => $request->ip(),
            ]);
            app(\App\Services\SmsService::class)->sendQueueStatusForEntry((int) $entry->id, 'serving');
        }

        $remainingActiveSession = DB::table('queue_entries')
            ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$plateNo])
            ->whereIn('status', ['calling', 'floating'])
            ->whereNull('completed_at')
            ->exists();
        if (!$remainingActiveSession) {
            $consumedAt = now();
            DB::table('queue_arrival_qr_tokens')
                ->where('normalized_plate', $plateNo)
                ->whereNull('consumed_at')
                ->update([
                    'consumed_at' => $consumedAt,
                    'consumed_by' => $validated['user_id'] ?? null,
                    'updated_at' => $consumedAt,
                ]);
        }

        @unlink($imagePath);

        return response()->json(['success' => true, 'plate_no' => $plateNo, 'queue_updated' => $queueUpdated > 0, 'served_count' => $queueUpdated]);
    }

    private function saveSuccessfulScanImage(string $sourcePath, string $direction, string $plateNo): string
    {
        $directory = public_path('truck_plates');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $filename = now()->format('Ymd_His') . '_' . strtolower($direction) . '_' . strtolower($plateNo) . '_' . bin2hex(random_bytes(4)) . '.jpg';
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
        $image = match ($extension) {
            'jpg', 'jpeg' => imagecreatefromjpeg($sourcePath),
            'png' => imagecreatefrompng($sourcePath),
            'webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($sourcePath) : false,
            default => false,
        };

        if ($image === false) {
            throw new \RuntimeException('Unable to convert the successful scan image to JPEG.');
        }

        imageinterlace($image, true);
        if (! imagejpeg($image, $destination, 90)) {
            imagedestroy($image);
            throw new \RuntimeException('Unable to save the successful scan image.');
        }
        imagedestroy($image);

        return 'truck_plates/' . $filename;
    }
}
