<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PreInventory;
use App\Exceptions\BookingLookupException;
use App\Services\BookingSystemService;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Gate In & Out Controller - LEGACY SYSTEM REBUILD
 * This controller replicates the EXACT functionality of the legacy PHP system
 * with modern Laravel structure but identical business logic
 */
class GateinoutController extends Controller
{
    private $prefix;

    private static function flattenBookingContainers(?string $value): array
    {
        if (!$value) return [];
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            $containers = [];
            foreach ($decoded as $mapping) {
                if (is_array($mapping['containers'] ?? null)) $containers = array_merge($containers, $mapping['containers']);
            }
            return array_values(array_unique(array_filter($containers)));
        }
        return array_values(array_filter(array_map(
            static fn ($container) => strtoupper(preg_replace('/\s+/', '', trim((string) $container))),
            preg_split('/[\s,]+/', $value)
        )));
    }

    private static function removeBookingContainer(?string $value, string $selected): string
    {
        $decoded = json_decode((string) $value, true);
        if (is_array($decoded)) {
            $mappings = [];
            foreach ($decoded as $mapping) {
                if (!is_array($mapping)) continue;
                $containers = array_values(array_filter(
                    is_array($mapping['containers'] ?? null) ? $mapping['containers'] : [],
                    static fn ($container) => strtoupper((string) $container) !== $selected
                ));
                if ($containers) {
                    $mappings[] = [
                        'size_type' => (string) ($mapping['size_type'] ?? ''),
                        'containers' => $containers,
                    ];
                }
            }
            return json_encode($mappings, JSON_UNESCAPED_SLASHES);
        }

        return implode(', ', array_values(array_filter(
            self::flattenBookingContainers($value),
            static fn ($container) => $container !== $selected
        )));
    }

    public function __construct()
    {
        $this->prefix = env('DB_PREFIX', 'fjp_');
    }

    /**
     * Preview the configured Docs Fee exception charges for a gate modal.
     */
    public function getDocsFeePreview(Request $request)
    {
        $validated = $request->validate([
            'client_id' => ['required', 'integer'],
            'size_type' => ['nullable', 'integer'],
            'gate_status' => ['required', 'in:IN,OUT'],
            'container_no' => ['nullable', 'string', 'size:11'],
        ]);

        $settings = DB::table('app_settings')->where('setting_id', 1)->first();
        $exceptionClientIds = collect(json_decode((string) ($settings?->docs_fee_client_ids ?? '[]'), true) ?: [])
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values();

        if (!$exceptionClientIds->contains((int) $validated['client_id'])) {
            return response()->json(['success' => true, 'data' => ['is_exception' => false]]);
        }

        if (empty($validated['size_type'])) {
            return response()->json(['success' => true, 'data' => ['is_exception' => true, 'needs_size' => true]]);
        }

        $size = DB::table('container_size_type')
            ->where('s_id', $validated['size_type'])
            ->value('size');
        $sizeKey = in_array((int) $size, [20, 22], true) ? '20' : '40';
        $rateConfigs = collect(json_decode((string) ($settings?->docs_fee_client_rates ?? '[]'), true) ?: [])
            ->keyBy(fn (array $rate): string => (string) ($rate['client_id'] ?? ''));
        $direction = $validated['gate_status'] === 'IN' ? 'incoming' : 'outgoing';
        $fees = data_get($rateConfigs->get((string) $validated['client_id'], []), "{$direction}.{$sizeKey}", []);
        $storageDays = 1;
        $dateIn = null;

        if ($validated['gate_status'] === 'OUT' && !empty($validated['container_no'])) {
            $inRecord = DB::table('inventory')
                ->where('container_no', $validated['container_no'])
                ->where('client_id', $validated['client_id'])
                ->where('gate_status', 'IN')
                ->where('complete', 0)
                ->latest('i_id')
                ->first(['date_added']);
            $dateIn = $inRecord?->date_added;
            $storageDays = $dateIn
                ? max(0, Carbon::parse($dateIn)->startOfDay()->diffInDays(Carbon::today(), false))
                : 0;
        }

        $handlingFee = (float) ($fees['handling_fee'] ?? 0);
        $docsFee = (float) ($fees['docs_fee'] ?? 0);
        $storageFee = (float) ($fees['storage_fee'] ?? 0) * $storageDays;

        return response()->json([
            'success' => true,
            'data' => [
                'is_exception' => true,
                'size' => $sizeKey,
                'storage_days' => $storageDays,
                'date_in' => $dateIn,
                'storage_rate' => (float) ($fees['storage_fee'] ?? 0),
                'handling_fee' => $handlingFee,
                'docs_fee' => $docsFee,
                'storage_fee' => $storageFee,
                'total' => $handlingFee + $docsFee + $storageFee,
            ],
        ]);
    }

    private function hasGateinoutAccess($user, string $permission): bool
    {
        if (!$user || !in_array($permission, ['acs_edit', 'acs_delete'], true)) {
            return false;
        }

        return DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->where('pages.page', 'gateinout')
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.' . $permission, 1)
            ->exists();
    }

    public function getQueueDisplay()
    {
        try {
            $activeStatuses = ['waiting', 'standby', 'calling', 'arrived', 'floating'];
            $servingCapacity = (int) (DB::table('app_settings')->where('setting_id', 1)->value('serving_capacity') ?? 0);
            $waitingIn = DB::table('queue_entries')
                ->leftJoin('pre_inventory as queue_pre', 'queue_pre.p_id', '=', 'queue_entries.pre_inventory_id')
                ->leftJoin('container_size_type as queue_size', 'queue_size.s_id', '=', 'queue_pre.size_type')
                ->leftJoin('queue_standby_status as queue_standby', 'queue_standby.id', '=', 'queue_entries.standby_id')
                ->where('queue_entries.direction', 'IN')->whereIn('queue_entries.status', $activeStatuses)->whereNull('queue_entries.completed_at')
                ->orderBy('queue_entries.waiting_number')->get(['queue_entries.id', 'queue_entries.plate_no', 'queue_entries.status', 'queue_entries.waiting_number', 'queue_entries.booking_time', 'queue_entries.is_exception', 'queue_entries.manual_reason', 'queue_entries.manual_guard_user_id', 'queue_entries.calling_at', 'queue_entries.arrived_at', 'queue_entries.floating_at', DB::raw('COALESCE(' . $this->prefix . 'queue_entries.standby_at, ' . $this->prefix . 'queue_entries.updated_at) as standby_at'), 'queue_standby.code as standby_code', 'queue_size.size as size_type_size', 'queue_size.type as size_type_type']);
            $waitingOut = DB::table('queue_entries')
                ->leftJoin('pre_inventory as queue_pre', 'queue_pre.p_id', '=', 'queue_entries.pre_inventory_id')
                ->leftJoin('container_size_type as queue_size', 'queue_size.s_id', '=', 'queue_pre.size_type')
                ->leftJoin('queue_standby_status as queue_standby', 'queue_standby.id', '=', 'queue_entries.standby_id')
                ->where('queue_entries.direction', 'OUT')->whereIn('queue_entries.status', $activeStatuses)->whereNull('queue_entries.completed_at')
                ->orderBy('queue_entries.waiting_number')->get(['queue_entries.id', 'queue_entries.plate_no', 'queue_entries.status', 'queue_entries.waiting_number', 'queue_entries.booking_time', 'queue_entries.is_exception', 'queue_entries.manual_reason', 'queue_entries.manual_guard_user_id', 'queue_entries.calling_at', 'queue_entries.arrived_at', 'queue_entries.floating_at', DB::raw('COALESCE(' . $this->prefix . 'queue_entries.standby_at, ' . $this->prefix . 'queue_entries.updated_at) as standby_at'), 'queue_standby.code as standby_code', 'queue_size.size as size_type_size', 'queue_size.type as size_type_type']);
            $serving = DB::table('queue_entries')
                ->leftJoin('pre_inventory as queue_pre', 'queue_pre.p_id', '=', 'queue_entries.pre_inventory_id')
                ->leftJoin('container_size_type as queue_size', 'queue_size.s_id', '=', 'queue_pre.size_type')
                ->where('queue_entries.status', 'serving')->whereNull('queue_entries.completed_at')->orderBy('queue_entries.direction')->orderBy('queue_entries.serving_number')->orderBy('queue_entries.id')
                ->get(['queue_entries.id', 'queue_entries.plate_no', 'queue_entries.direction', 'queue_entries.serving_number', 'queue_entries.serving_at', 'queue_size.size as size_type_size', 'queue_size.type as size_type_type']);

            return response()->json(['success' => true, 'data' => [
                'waiting_in' => $waitingIn,
                'waiting_out' => $waitingOut,
                'serving' => $serving,
                'serving_capacity' => $servingCapacity,
            ]]);
        } catch (\Throwable $e) {
            Log::error('Queue display error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Unable to load queue.'], 500);
        }
    }

    public function getQueueStandbyStatuses()
    {
        $rules = DB::table('queue_standby_rules')
            ->where('is_active', true)
            ->get(['standby_status_id', 'direction'])
            ->map(fn ($rule) => [
                'standby_status_id' => (int) $rule->standby_status_id,
                'direction' => $rule->direction,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => DB::table('queue_standby_status')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'message']),
            'active_rules' => $rules,
        ]);
    }

    public function updateQueueStandbyRules(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->whereIn('pages.page', ['queue-admin', 'queue-planner'])
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);

        $validated = $request->validate([
            'rules' => ['required', 'array'],
            'rules.*.standby_id' => ['required', 'integer', 'exists:queue_standby_status,id'],
            'rules.*.direction' => ['required', 'in:IN,OUT'],
            'rules.*.is_active' => ['required', 'boolean'],
        ]);
        $userId = $user->user_id ?? auth()->id();

        DB::transaction(function () use ($validated, $request, $userId): void {
            foreach ($validated['rules'] as $rule) {
                $existing = DB::table('queue_standby_rules')
                    ->where('standby_status_id', $rule['standby_id'])
                    ->where('direction', $rule['direction'])
                    ->lockForUpdate()
                    ->first();
                $newValue = (bool) $rule['is_active'];
                $oldValue = (bool) ($existing?->is_active ?? false);
                DB::table('queue_standby_rules')->updateOrInsert(
                    ['standby_status_id' => $rule['standby_id'], 'direction' => $rule['direction']],
                    ['is_active' => $newValue, 'updated_at' => now(), 'created_at' => $existing?->created_at ?? now()]
                );
                if ($oldValue !== $newValue) {
                    $status = DB::table('queue_standby_status')->where('id', $rule['standby_id'])->first(['code', 'name']);
                    DB::table('audit_logs')->insert([
                        'action' => 'EDIT',
                        'description' => sprintf('[QUEUE] Standby rule %s (%s) Direction: %s changed from %s to %s.', $status->code, $status->name, $rule['direction'], $oldValue ? 'ON' : 'OFF', $newValue ? 'ON' : 'OFF'),
                        'user_id' => $userId,
                        'date_added' => now(),
                        'ip_address' => $request->ip(),
                    ]);
                }
            }
        });

        return $this->getQueueStandbyStatuses();
    }

    public function reorderQueue(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->whereIn('pages.page', ['queue-admin', 'queue-planner'])
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'status' => ['required', 'in:waiting,serving'],
            'direction' => ['required', 'in:IN,OUT'],
            'planner' => ['sometimes', 'boolean'],
        ]);
        abort_unless(!($validated['planner'] ?? false), 422, 'Queue Planner entries cannot be reordered.');
        $userId = $request->user()?->user_id ?? auth()->id();

        DB::transaction(function () use ($validated, $userId): void {
            $plannerWaiting = ($validated['planner'] ?? false) && $validated['status'] === 'waiting';
            $queueStatuses = $plannerWaiting
                ? ['calling']
                : ($validated['status'] === 'waiting'
                    ? ['waiting', 'standby', 'calling', 'arrived', 'floating']
                    : ['serving']);
            $query = DB::table('queue_entries')
                ->whereIn('status', $queueStatuses)
                ->when(in_array($validated['status'], ['waiting', 'serving'], true), fn ($q) => $q->where('direction', $validated['direction']))
                ->orderBy($validated['status'] === 'waiting' ? 'waiting_number' : 'serving_number')
                ->orderBy('id')
                ->lockForUpdate();

            $existingEntries = $query->get(['id', 'plate_no', 'waiting_number']);
            $existingIds = $existingEntries->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $submittedIds = collect($validated['ids'])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            abort_unless($existingIds === $submittedIds, 422, 'Queue entries changed. Refresh and try again.');

            $entryById = $existingEntries->keyBy(fn ($entry) => (int) $entry->id);

            $plannerPositions = $existingEntries->pluck('waiting_number')->values()->all();
            $numberColumn = $validated['status'] === 'waiting' ? 'waiting_number' : 'serving_number';
            $numberLabel = $validated['status'] === 'waiting' ? 'waiting number' : 'serving number';
            $changes = [];
            foreach ($validated['ids'] as $index => $id) {
                $newNumber = $plannerWaiting ? $plannerPositions[$index] : $index + 1;
                $oldNumber = (int) ($entryById[(int) $id]->{$numberColumn} ?? 0);
                if ($oldNumber !== (int) $newNumber) {
                    $changes[] = sprintf(
                        '"%s" %s from %d -> %d',
                        $entryById[(int) $id]->plate_no,
                        $numberLabel,
                        $oldNumber,
                        $newNumber,
                    );
                }
                DB::table('queue_entries')->where('id', $id)->update([
                    $numberColumn => $newNumber,
                    'updated_at' => now(),
                ]);
            }

            if ($changes !== []) {
                $queueName = $plannerWaiting
                    ? 'CALLING ' . $validated['direction']
                    : ($validated['status'] === 'waiting'
                        ? 'WAITING ' . $validated['direction']
                        : 'SERVING ' . $validated['direction']);
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => sprintf(
                        '[QUEUE] Rearranged %s queue:%s%s.',
                        $queueName,
                        PHP_EOL,
                        implode(';' . PHP_EOL, $changes),
                    ),
                    'user_id' => $userId,
                    'date_added' => now(),
                    'ip_address' => request()->ip(),
                ]);
            }
        });

        return response()->json(['success' => true]);
    }

    public function serveQueueEntry(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->whereIn('pages.page', ['queue-admin', 'queue-planner'])
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);
        $validated = $request->validate(['id' => ['required', 'integer']]);
        $userId = $request->user()?->user_id ?? auth()->id();

        $entry = DB::transaction(function () use ($validated) {
            $entry = DB::table('queue_entries')->where('id', $validated['id'])->whereIn('status', ['waiting', 'calling', 'arrived', 'floating'])->lockForUpdate()->first();
            abort_unless($entry, 404, 'Queue entry not found.');
            $capacity = (int) (DB::table('app_settings')->where('setting_id', 1)->value('serving_capacity') ?? 0);
            $currentServing = (int) DB::table('queue_entries')->where('status', 'serving')->whereNull('completed_at')->count();
            abort_unless($capacity === 0 || $currentServing < $capacity, 409, 'Serving capacity is full.');
            $servingAt = now();
            DB::table('queue_entries')->where('id', $entry->id)->update(['status' => 'serving', 'waiting_number' => null, 'serving_number' => null, 'serving_at' => $servingAt, 'updated_at' => $servingAt]);
            $serving = DB::table('queue_entries')->where('direction', $entry->direction)->where('status', 'serving')->whereNull('completed_at')->where('id', '<>', $entry->id)->orderByRaw('CASE WHEN serving_at IS NULL THEN 1 ELSE 0 END')->orderBy('serving_at')->orderBy('id')->lockForUpdate()->get(['id', 'serving_at']);
            $servingIds = $serving->pluck('id')->map(fn ($id) => (int) $id)->all();
            $insertAt = count($servingIds);
            $newTimestamp = strtotime((string) $servingAt) ?: PHP_INT_MAX;
            foreach ($serving as $index => $servingEntry) {
                if ((strtotime((string) $servingEntry->serving_at) ?: PHP_INT_MAX) > $newTimestamp) {
                    $insertAt = $index;
                    break;
                }
            }
            array_splice($servingIds, $insertAt, 0, [(int) $entry->id]);
            foreach ($servingIds as $index => $servingId) DB::table('queue_entries')->where('id', $servingId)->update(['serving_number' => $index + 1, 'updated_at' => now()]);
            $waiting = DB::table('queue_entries')->where('direction', $entry->direction)->whereIn('status', ['waiting', 'standby', 'calling', 'arrived', 'floating'])->orderBy('waiting_number')->orderBy('id')->lockForUpdate()->get(['id']);
            foreach ($waiting as $index => $waitingEntry) DB::table('queue_entries')->where('id', $waitingEntry->id)->update(['waiting_number' => $index + 1, 'updated_at' => now()]);
            $servingNumber = (int) DB::table('queue_entries')->where('id', $entry->id)->value('serving_number');
            return ['id' => (int) $entry->id, 'plate_no' => $entry->plate_no, 'direction' => $entry->direction, 'serving_number' => $servingNumber];
        });
        DB::table('audit_logs')->insert([
            'action' => 'EDIT',
            'description' => sprintf('[QUEUE] Serve plate number "%s"', $entry['plate_no']),
            'user_id' => $userId,
            'date_added' => now(),
            'ip_address' => $request->ip(),
        ]);
        app(SmsService::class)->sendQueueStatusForEntry((int) $entry['id'], 'serving');
        return response()->json(['success' => true, 'entry' => $entry]);
    }

    public function requestManualCapture(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->whereIn('pages.page', ['queue-planner'])
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);

        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
            'guard_user_id' => ['required', 'integer', 'exists:users,user_id'],
        ]);
        abort_unless(DB::table('users')->where('user_id', $validated['guard_user_id'])->where('is_guard', 1)->where('archived', 0)->exists(), 422, 'Selected account is not an active Guard account.');

        $entry = DB::transaction(function () use ($validated) {
            $entry = DB::table('queue_entries')
                ->where('id', $validated['id'])
                ->where('status', 'arrived')
                ->whereNull('completed_at')
                ->lockForUpdate()
                ->first();
            abort_unless($entry, 404, 'Queue entry not found.');
            abort_unless(is_null($entry->manual_reason), 409, 'Manual capture already requested for this queue entry.');

            DB::table('queue_entries')->where('id', $entry->id)->update([
                'manual_reason' => trim($validated['reason']),
                'manual_guard_user_id' => $validated['guard_user_id'],
                'updated_at' => now(),
            ]);

            return DB::table('queue_entries')->where('id', $entry->id)->first();
        });

        DB::table('audit_logs')->insert([
            'action' => 'EDIT',
            'description' => sprintf('[QUEUE] Manual plate capture requested for "%s". Reason: %s', $entry->plate_no, $entry->manual_reason),
            'user_id' => $user->user_id ?? auth()->id(),
            'date_added' => now(),
            'ip_address' => $request->ip(),
        ]);

        return response()->json(['success' => true, 'entry' => $entry]);
    }

    public function getGuardAccounts(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->where('pages.page', 'queue-planner')
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);

        return response()->json(['success' => true, 'guards' => DB::table('users')
            ->join('guard_presence', 'guard_presence.user_id', '=', 'users.user_id')
            ->where('users.is_guard', 1)->where('users.archived', 0)
            ->where('guard_presence.last_seen_at', '>=', now()->subSeconds(60))
            ->orderBy('users.username')->get(['users.user_id', 'users.username', 'users.full_name'])]);
    }

    public function updateQueueStatus(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->whereIn('pages.page', ['queue-admin', 'queue-planner'])
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);

        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'status' => ['required', 'in:calling,arrived,floating,forfeited,standby'],
            'standby_id' => ['nullable', 'integer', 'exists:queue_standby_status,id'],
            'context' => ['nullable', 'in:planner,admin'],
        ]);
        abort_unless($validated['status'] !== 'standby' || !empty($validated['standby_id']), 422, 'A standby reason is required.');

        $transition = DB::transaction(function () use ($validated, $user) {
            $entry = DB::table('queue_entries')->where('id', $validated['id'])->lockForUpdate()->first();
            abort_unless($entry, 404, 'Queue entry not found.');
            $fromStatus = $entry->status;
            $context = $validated['context'] ?? 'admin';

            if ($validated['status'] === 'standby') {
                $standbyCode = (string) DB::table('queue_standby_status')
                    ->where('id', $validated['standby_id'])
                    ->value('code');
                $requiredSize = match ($standbyCode) {
                    'S1' => '40',
                    'S2' => '20',
                    default => null,
                };
                if ($requiredSize !== null) {
                    $entrySize = DB::table('pre_inventory')
                        ->leftJoin('container_size_type', 'container_size_type.s_id', '=', 'pre_inventory.size_type')
                        ->where('pre_inventory.p_id', $entry->pre_inventory_id)
                        ->value('container_size_type.size');
                    abort_unless((string) $entrySize === $requiredSize, 409, sprintf('Standby code %s only accepts size %s containers.', $standbyCode, $requiredSize));
                }
            }

            $allowedPreviousStatus = match ($validated['status']) {
                'calling' => ['waiting', 'standby'],
                'arrived' => ['calling', 'floating'],
                'floating' => ['calling'],
                'forfeited' => ['floating'],
                'standby' => ['waiting'],
            };
            abort_unless(in_array($entry->status, $allowedPreviousStatus, true), 409, 'This queue status transition is not allowed.');

            if ($context === 'planner' && $validated['status'] === 'calling') {
                $firstEligible = $entry->status === 'standby'
                    ? DB::table('queue_entries')
                        ->where('direction', $entry->direction)
                        ->where('status', 'standby')
                        ->where('standby_id', $entry->standby_id)
                        ->whereNull('completed_at')
                        ->orderBy('waiting_number')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first()
                    : DB::table('queue_entries')
                        ->where('direction', $entry->direction)
                        ->where('status', 'waiting')
                        ->whereNull('completed_at')
                        ->when((bool) $entry->is_exception, fn ($query) => $query->where('is_exception', true), fn ($query) => $query->where('is_exception', false))
                        ->orderBy('waiting_number')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();
                $firstStandbyNormal = $entry->status === 'standby'
                    ? DB::table('queue_entries')
                        ->where('direction', $entry->direction)
                        ->where('status', 'standby')
                        ->where('standby_id', $entry->standby_id)
                        ->where('is_exception', false)
                        ->whereNull('completed_at')
                        ->orderBy('waiting_number')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first()
                    : null;
                $firstStandbyException = $entry->status === 'standby'
                    ? DB::table('queue_entries')
                        ->where('direction', $entry->direction)
                        ->where('status', 'standby')
                        ->where('standby_id', $entry->standby_id)
                        ->where('is_exception', true)
                        ->whereNull('completed_at')
                        ->orderBy('waiting_number')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first()
                    : null;
                if ((bool) $entry->is_exception) {
                    if ($entry->status === 'standby') {
                        $isFirstStandby = $firstStandbyNormal && (int) $firstStandbyNormal->id === (int) $entry->id;
                        $isFirstStandbyException = $firstStandbyException && (int) $firstStandbyException->id === (int) $entry->id;
                        abort_unless($isFirstStandby || $isFirstStandbyException, 409, 'Only the first eligible truck can be called from Queue Planner.');
                    } else {
                    $firstNormalWaiting = DB::table('queue_entries')
                        ->where('direction', $entry->direction)
                        ->where('status', 'waiting')
                        ->whereNull('completed_at')
                        ->where('is_exception', false)
                        ->orderBy('waiting_number')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();
                    $isFirstException = $firstEligible && (int) $firstEligible->id === (int) $entry->id;
                    $isFirstNormal = $firstNormalWaiting && (int) $firstNormalWaiting->id === (int) $entry->id;
                    abort_unless($isFirstException || $isFirstNormal, 409, 'Only the first eligible truck can be called from Queue Planner.');
                    }
                } else {
                    abort_unless($firstEligible && (int) $firstEligible->id === (int) $entry->id, 409, 'Only the first eligible truck can be called from Queue Planner.');
                }
            }

            if ($context === 'planner' && $validated['status'] === 'standby') {
                $firstWaiting = DB::table('queue_entries')
                    ->where('direction', $entry->direction)
                    ->where('status', 'waiting')
                    ->whereNull('completed_at')
                    ->orderBy('waiting_number')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();
                abort_unless($firstWaiting && (int) $firstWaiting->id === (int) $entry->id, 409, 'Only the first waiting truck can be placed on standby from Queue Planner.');
            }

            $transitionAt = now();
            $timestampColumn = $validated['status'] . '_at';

            // Keep the complete queue history. Only the timestamp belonging
            // to the new status is written; all previous *_at values remain
            // untouched.
            $statusUpdate = [
                'status' => $validated['status'],
                'standby_id' => $validated['status'] === 'standby' ? ($validated['standby_id'] ?? null) : null,
                $timestampColumn => $transitionAt,
                'updated_at' => $transitionAt,
            ];
            DB::table('queue_entries')->where('id', $entry->id)->update($statusUpdate);

            if ($validated['status'] === 'calling') {
                $normalizedPlate = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $entry->plate_no));
                $otherActiveSession = DB::table('queue_entries')
                    ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$normalizedPlate])
                    ->where('id', '<>', $entry->id)
                    ->whereIn('status', ['calling', 'floating'])
                    ->whereNull('completed_at')
                    ->exists();
                $activeQr = $otherActiveSession
                    ? DB::table('queue_arrival_qr_tokens')
                        ->where('normalized_plate', $normalizedPlate)
                        ->whereNull('consumed_at')
                        ->lockForUpdate()
                        ->first()
                    : null;
                if (!$activeQr) {
                    if (!$otherActiveSession) {
                        DB::table('queue_arrival_qr_tokens')
                            ->where('normalized_plate', $normalizedPlate)
                            ->whereNull('consumed_at')
                            ->update([
                                'consumed_at' => $transitionAt,
                                'consumed_by' => $user->user_id ?? auth()->id(),
                                'updated_at' => $transitionAt,
                            ]);
                    }
                    $rawToken = Str::random(64);
                    DB::table('queue_arrival_qr_tokens')->insert([
                        'normalized_plate' => $normalizedPlate,
                        'token_hash' => hash('sha256', $rawToken),
                        'token_encrypted' => Crypt::encryptString($rawToken),
                        'created_by' => $user->user_id ?? auth()->id(),
                        'created_at' => $transitionAt,
                        'updated_at' => $transitionAt,
                    ]);
                }
            }
            if ($validated['status'] === 'arrived') {
                $normalizedPlate = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $entry->plate_no));
                $remainingCalling = DB::table('queue_entries')
                    ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$normalizedPlate])
                    ->whereIn('status', ['calling', 'floating'])
                    ->whereNull('completed_at')
                    ->exists();
                if (!$remainingCalling) {
                    DB::table('queue_arrival_qr_tokens')
                        ->where('normalized_plate', $normalizedPlate)
                        ->whereNull('consumed_at')
                        ->update(['consumed_at' => $transitionAt, 'consumed_by' => $user->user_id ?? auth()->id(), 'updated_at' => $transitionAt]);
                }
            }

            return [
                'entry' => DB::table('queue_entries')->where('id', $entry->id)->first(),
                'from_status' => $fromStatus,
            ];
        });

        $description = sprintf(
            '[QUEUE] Change plate number "%s" status from %s to %s.',
            $transition['entry']->plate_no,
            $transition['from_status'],
            $transition['entry']->status,
        );
        if ($transition['entry']->status === 'standby') {
            $standbyCode = DB::table('queue_standby_status')
                ->where('id', $transition['entry']->standby_id)
                ->value('code');
            $description = sprintf(
                '%s Standby code: "%s". Direction: %s.',
                $description,
                $standbyCode,
                $transition['entry']->direction,
            );
        }

        DB::table('audit_logs')->insert([
            'action' => 'EDIT',
            'description' => $description,
            'user_id' => $user->user_id ?? auth()->id(),
            'date_added' => now(),
            'ip_address' => $request->ip(),
        ]);

        app(SmsService::class)->sendQueueStatusForEntry(
            (int) $transition['entry']->id,
            (string) $transition['entry']->status,
        );
        app(\App\Services\QueueNotificationService::class)->createForEntry(
            (int) $transition['entry']->id,
            (string) $transition['entry']->status,
        );

        return response()->json(['success' => true, 'entry' => $transition['entry']]);
    }

    public function bulkStandbyQueueEntries(Request $request)
    {
        $user = $request->user();
        $canEdit = $user && DB::table('pages_access')
            ->join('pages', 'pages_access.page_id', '=', 'pages.p_id')
            ->whereIn('pages.page', ['queue-admin', 'queue-planner'])
            ->where('pages_access.privilege', $user->priv_id)
            ->where('pages_access.acs_edit', 1)
            ->exists();
        abort_unless($canEdit, 403);

        $validated = $request->validate([
            'direction' => ['required', 'in:IN,OUT'],
            'quantity' => ['required', 'integer', 'min:0'],
            'standby_id' => ['required', 'integer', 'exists:queue_standby_status,id'],
            'context' => ['nullable', 'in:planner,admin'],
        ]);

        $result = DB::transaction(function () use ($validated, $request, $user) {
            $standbyCode = (string) DB::table('queue_standby_status')
                ->where('id', $validated['standby_id'])
                ->value('code');
            $requiredSize = match ($standbyCode) {
                'S1' => '40',
                'S2' => '20',
                default => null,
            };

            $entriesQuery = DB::table('queue_entries')
                ->leftJoin('pre_inventory', 'pre_inventory.p_id', '=', 'queue_entries.pre_inventory_id')
                ->leftJoin('container_size_type', 'container_size_type.s_id', '=', 'pre_inventory.size_type')
                ->where('queue_entries.direction', $validated['direction'])
                ->where('queue_entries.status', 'waiting')
                ->whereNull('queue_entries.completed_at')
                ->when($requiredSize !== null, fn ($query) => $query->where('container_size_type.size', $requiredSize))
                ->orderBy('queue_entries.waiting_number')
                ->orderBy('queue_entries.id')
                ->lockForUpdate()
                ->get(['queue_entries.id', 'queue_entries.plate_no']);
            $entries = $entriesQuery;

            $selected = (int) $validated['quantity'] === 0
                ? $entries
                : $entries->take((int) $validated['quantity']);
            abort_unless($selected->isNotEmpty() || (int) $validated['quantity'] === 0, 409, 'No waiting queue entries found in the selected direction.');

            $timestamp = now();
            $isAll = (int) $validated['quantity'] === 0;
            if ($isAll) {
                $rule = DB::table('queue_standby_rules')
                    ->where('standby_status_id', $validated['standby_id'])
                    ->where('direction', $validated['direction'])
                    ->lockForUpdate()
                    ->first();
                DB::table('queue_standby_rules')->updateOrInsert(
                    ['standby_status_id' => $validated['standby_id'], 'direction' => $validated['direction']],
                    ['is_active' => true, 'updated_at' => $timestamp, 'created_at' => $rule?->created_at ?? $timestamp]
                );
                if (!($rule?->is_active ?? false)) {
                    DB::table('audit_logs')->insert([
                        'action' => 'EDIT',
                        'description' => sprintf('[QUEUE] Standby rule %s Direction: %s changed from OFF to ON.', $standbyCode, $validated['direction']),
                        'user_id' => $user->user_id ?? auth()->id(),
                        'date_added' => $timestamp,
                        'ip_address' => $request->ip(),
                    ]);
                }
            }
            foreach ($selected as $entry) {
                DB::table('queue_entries')->where('id', $entry->id)->update([
                    'status' => 'standby',
                    'standby_id' => $validated['standby_id'],
                    'standby_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }

            $plates = $selected->pluck('plate_no')->implode(', ');
            DB::table('audit_logs')->insert([
                'action' => 'EDIT',
                'description' => sprintf(
                    '[QUEUE] Bulk standby applied. Standby code: "%s". Direction: %s. Plates: %s.',
                    $standbyCode,
                    $validated['direction'],
                    $plates,
                ),
                'user_id' => $user->user_id ?? auth()->id(),
                'date_added' => $timestamp,
                'ip_address' => $request->ip(),
            ]);

            return [
                'ids' => $selected->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'plates' => $selected->pluck('plate_no')->values()->all(),
                'code' => $standbyCode,
            ];
        });

        foreach ($result['ids'] as $entryId) {
            try {
                app(\App\Services\QueueNotificationService::class)->createForEntry($entryId, 'standby');
                app(SmsService::class)->sendQueueStatusForEntry($entryId, 'standby');
            } catch (\Throwable $exception) {
                Log::warning('Bulk standby SMS failed', [
                    'queue_entry_id' => $entryId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function applyActiveStandbyToNewEntry(int $queueEntryId, int $userId): ?array
    {
        $transition = DB::transaction(function () use ($queueEntryId, $userId): ?array {
            $entry = DB::table('queue_entries')->where('id', $queueEntryId)->lockForUpdate()->first();
            if (!$entry || $entry->status !== 'waiting') return null;

            $rule = DB::table('queue_standby_rules as rules')
                ->join('queue_standby_status as statuses', 'statuses.id', '=', 'rules.standby_status_id')
                ->where('rules.direction', $entry->direction)
                ->where('rules.is_active', true)
                ->orderBy('statuses.code')
                ->get(['rules.standby_status_id', 'statuses.code'])
                ->first(function ($candidate) use ($entry): bool {
                    if (!in_array($candidate->code, ['S1', 'S2'], true)) return true;
                    $size = DB::table('pre_inventory')
                        ->leftJoin('container_size_type', 'container_size_type.s_id', '=', 'pre_inventory.size_type')
                        ->where('pre_inventory.p_id', $entry->pre_inventory_id)
                        ->value('container_size_type.size');
                    return (string) $size === ($candidate->code === 'S1' ? '40' : '20');
                });
            if (!$rule) return null;

            $timestamp = now();
            DB::table('queue_entries')->where('id', $entry->id)->update([
                'status' => 'standby',
                'standby_id' => $rule->standby_status_id,
                'standby_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            DB::table('audit_logs')->insert([
                'action' => 'EDIT',
                'description' => sprintf('[QUEUE] Change plate number "%s" status from waiting to standby. Standby code: "%s". Direction: %s.', $entry->plate_no, $rule->code, $entry->direction),
                'user_id' => $userId,
                'date_added' => $timestamp,
                'ip_address' => request()->ip(),
            ]);
            return ['id' => (int) $entry->id, 'code' => $rule->code];
        });

        if ($transition) {
            app(\App\Services\QueueNotificationService::class)->createForEntry($transition['id'], 'standby');
            app(SmsService::class)->sendQueueStatusForEntry($transition['id'], 'standby');
        }
        return $transition;
    }

    private function addQueueEntry(string $plateNo, string $direction, ?array $booking = null, ?int $preInventoryId = null, bool $isException = false): int
    {
        $table = 'queue_entries';
        $newId = DB::table($table)->insertGetId([
            'plate_no' => $plateNo,
            'pre_inventory_id' => $preInventoryId,
            'is_exception' => $isException,
            'ref_no' => $booking['ref_no'] ?? null,
            'direction' => $direction,
            'status' => 'waiting',
            // Assigned by the booking-time renumbering pass below.
            'waiting_number' => 0,
            'queue_date' => today(),
            'booking_time' => $booking['booking_time'] ?? now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $queueEntries = DB::table($table)
            ->where('direction', $direction)
            ->where('id', '<>', $newId)
            ->whereIn('status', ['waiting', 'standby', 'calling', 'arrived', 'floating'])
            ->orderBy('waiting_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'status', 'booking_time']);

        // Calling, arrived, and floating entries already have priority. Keep them and
        // anything before them in place, then insert the new waiting entry
        // below the latest active entry. Booking time controls the order only
        // within the waiting entries below that protected active block.
        $latestActiveIndex = -1;
        foreach ($queueEntries as $index => $queuedEntry) {
            if (in_array($queuedEntry->status, ['calling', 'arrived', 'floating'], true)) {
                $latestActiveIndex = $index;
            }
        }

        $prefix = $latestActiveIndex >= 0
            ? $queueEntries->slice(0, $latestActiveIndex + 1)->values()
            : collect();
        $waiting = $latestActiveIndex >= 0
            ? $queueEntries->slice($latestActiveIndex + 1)->values()
            : $queueEntries;

        // Waiting and standby entries share the booking-time order. Calling,
        // arrived, and floating entries remain protected at the front.
        $waiting = $waiting->sortBy(function ($queuedEntry) {
            return strtotime((string) $queuedEntry->booking_time) ?: PHP_INT_MAX;
        })->values();

        $newBookingTime = $booking['booking_time'] ?? now();
        $newBookingKey = (string) $newBookingTime;
        $insertAt = count($waiting);
        foreach ($waiting as $index => $queuedEntry) {
            if (strtotime((string) $queuedEntry->booking_time) > (strtotime($newBookingKey) ?: PHP_INT_MAX)) {
                $insertAt = $index;
                break;
            }
        }

        $orderedIds = $prefix->pluck('id')->map(fn ($id) => (int) $id)->all();
        $waitingIds = $waiting->pluck('id')->map(fn ($id) => (int) $id)->all();
        array_splice($waitingIds, $insertAt, 0, [(int) $newId]);
        $orderedIds = array_merge($orderedIds, $waitingIds);

        foreach ($orderedIds as $index => $id) {
            DB::table($table)->where('id', $id)->update([
                'waiting_number' => $index + 1,
                'updated_at' => now(),
            ]);
        }

        return (int) $newId;
    }

    private function bookingScrapingEnabled(): bool
    {
        $value = DB::table('app_settings')->where('setting_id', 1)->value('booking_scraping_enabled');

        // Keep scraping enabled for installations created before this setting
        // existed, while allowing the App Settings toggle to disable it.
        return $value === null ? true : (bool) $value;
    }

    private function preBookingDependent(string $direction): bool
    {
        $column = $direction === 'IN' ? 'prein_booking_dependent' : 'preout_booking_dependent';
        $value = DB::table('app_settings')->where('setting_id', 1)->value($column);
        return $value === null ? true : (bool) $value;
    }

    private function bookingTimeSlotRuleEnabled(string $direction): bool
    {
        $column = $direction === 'IN'
            ? 'prein_booking_time_slot_rule_enabled'
            : 'preout_booking_time_slot_rule_enabled';
        $value = DB::table('app_settings')->where('setting_id', 1)->value($column);
        return $value === null ? true : (bool) $value;
    }

    private function bookingReferenceValues(array $booking, ?int $manualClientId = null): array
    {
        $shippingLine = trim((string) ($booking['shipping_line'] ?? ''));
        $sizeType = trim((string) ($booking['size_type'] ?? ''));
        $shippingMatch = $shippingLine === '' ? null : DB::table('booking_scraping_shipping_line_matches')
            ->whereRaw('LOWER(shipping_line) = ?', [mb_strtolower($shippingLine)])->first();
        $sizeMatch = $sizeType === '' ? null : DB::table('booking_scraping_size_type_matches')
            ->whereRaw('LOWER(size_type) = ?', [mb_strtolower($sizeType)])->first();

        if (!$shippingMatch && !$manualClientId) {
            return [
                'error' => 'shipping_line',
                'shipping_line' => $shippingLine,
                'size_type' => $sizeType,
            ];
        }

        return [
            'client_id' => $manualClientId ?: (int) $shippingMatch->client_id,
            'size_type' => $sizeMatch ? (int) $sizeMatch->size_type_id : null,
            'hauler' => strtoupper(trim((string) ($booking['client'] ?? ''))),
        ];
    }

    private function sizeTypeIsoCode(int $sizeTypeId): string
    {
        if ($sizeTypeId <= 0) return '';

        return (string) (DB::table('container_size_type')
            ->where('s_id', $sizeTypeId)
            ->value('iso_code') ?? '');
    }

    private function formatPreInventoryAuditFields(array $fields): string
    {
        $parts = [];

        foreach ($fields as $label => $value) {
            if ($value === null || trim((string) $value) === '') continue;
            $parts[] = $label . ': "' . $value . '"';
        }

        return $parts ? ', ' . implode(', ', $parts) : '';
    }

    private function preInHaulerIsExcepted(string $hauler): bool
    {
        $configured = (string) DB::table('app_settings')->where('setting_id', 1)->value('prein_hauler_exceptions');
        $needle = strtoupper(trim($hauler));
        if ($needle === '') return false;
        return collect(explode(',', $configured))->contains(
            static fn (string $item): bool => strtoupper(trim($item)) === $needle
        );
    }

    private function preInClientIsExcepted(int $clientId): bool
    {
        $configured = json_decode(
            (string) DB::table('app_settings')->where('setting_id', 1)->value('prein_scraping_client_ids'),
            true
        );

        return is_array($configured) && in_array($clientId, array_map('intval', $configured), true);
    }

    private function completeQueueEntryForPreInventory(int $preInventoryId, string $direction, $completedAt): ?int
    {
        $entry = DB::table('queue_entries')
            ->where('pre_inventory_id', $preInventoryId)
            ->where('direction', $direction)
            ->whereIn('status', ['waiting', 'calling', 'arrived', 'floating', 'serving'])
            ->lockForUpdate()
            ->first();

        if (!$entry) {
            return null;
        }

        $wasServing = $entry->status === 'serving';
        DB::table('queue_entries')->where('id', $entry->id)->update([
            'status' => 'completed',
            'waiting_number' => null,
            'serving_number' => null,
            'completed_at' => $completedAt,
            'updated_at' => $completedAt,
        ]);

        $normalizedPlate = strtoupper(preg_replace('/[\s-]+/', '', (string) $entry->plate_no) ?? '');
        DB::table('queue_display_sessions')
            ->where('full_access', false)
            ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$normalizedPlate])
            ->update([
                'expires_at' => Carbon::parse($completedAt)->addMinutes(30),
                'updated_at' => now(),
            ]);

        if ($wasServing) {
            $remaining = DB::table('queue_entries')
                ->where('status', 'serving')
                ->where('direction', $direction)
                ->orderBy('serving_number')
                ->orderBy('serving_at')
                ->orderBy('id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
            foreach ($remaining as $index => $item) {
                DB::table('queue_entries')->where('id', $item->id)->update([
                    'serving_number' => $index + 1,
                    'updated_at' => $completedAt,
                ]);
            }
        } else {
            $remaining = DB::table('queue_entries')
                ->where('direction', $direction)
                ->where('status', 'waiting')
                ->orderBy('waiting_number')
                ->orderBy('id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
            foreach ($remaining as $index => $item) {
                DB::table('queue_entries')->where('id', $item->id)->update([
                    'waiting_number' => $index + 1,
                    'updated_at' => $completedAt,
                ]);
            }
        }

        return (int) $entry->id;
    }

    /**
     * Get Pre-Inventory List (Combined for both IN and OUT)
     * OPTIMIZED: Uses efficient JOINs, returns all pending records for client-side filtering
     * Returns list with runtime tracking, color coding, and permissions
     */
    public function getPreInventoryList(Request $request)
    {
        try {
            // Get only pending records (status = 0) - optimized for speed
            $prefix = env('DB_PREFIX', 'fjp_');

            $startTime = microtime(true);

            $results = DB::select("
                SELECT
                    p.p_id,
                    COALESCE(c.client_name, '-') AS client_name,
                    COALESCE(c.client_code, '-') AS client_code,
                    COALESCE(NULLIF(p.hauler, ''), '-') AS hauler,
                    COALESCE(NULLIF(p.container_no, ''), '-') AS container_no,
                    COALESCE(NULLIF(p.plate_no, ''), '-') AS plate_no,
                    p.phone_number,
                    p.gate_status,
                    CASE WHEN p.status = 0 THEN 'pending' ELSE 'processed' END AS status,
                    CAST(COALESCE(p.cnt_status, 0) AS UNSIGNED) AS container_status_id,
                    COALESCE(cs.status, '-') AS container_status,
                    CAST(COALESCE(p.size_type, 0) AS UNSIGNED) AS size_type_id,
                    COALESCE(CONCAT(st.size, st.type), '-') AS size_type_display,
                    COALESCE(p.iso_code, '') AS iso_code,
                    p.date_added,
                    p.date_completed,
                    TIMESTAMPDIFF(
                        MINUTE,
                        CASE WHEN p.date_completed IS NOT NULL THEN p.date_completed ELSE p.date_added END,
                        CONVERT_TZ(NOW(), @@session.time_zone, '+08:00')
                    ) AS runtime,
                    p.client_id,
                    p.user_id
                FROM {$prefix}pre_inventory p
                LEFT JOIN {$prefix}clients c ON c.c_id = p.client_id
                LEFT JOIN {$prefix}container_status cs ON cs.s_id = p.cnt_status
                LEFT JOIN {$prefix}container_size_type st ON st.s_id = p.size_type
                WHERE p.status = 0
                ORDER BY p.date_added DESC
                LIMIT 1000
            ");

            $queryTime = round((microtime(true) - $startTime) * 1000, 2);
            
            // Add hashed_id and runtime_color - minimal processing
            foreach ($results as $result) {
                $result->hashed_id = md5($result->p_id);
                $runtime = (int)$result->runtime;
                $result->runtime_color = $runtime <= 30 ? 'green' : ($runtime <= 60 ? 'orange' : 'red');
            }
            
            $totalTime = round((microtime(true) - $startTime) * 1000, 2);
            
            return response()->json([
                'success' => true,
                'prelist' => $results,
                'performance' => [
                    'query_time_ms' => $queryTime,
                    'total_time_ms' => $totalTime,
                    'records_count' => count($results)
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Check if container can be gated IN
     * LEGACY: checkContainerInAction()
     * Validates: length (11 chars), duplicates, banned list
     */
    public function checkContainerIn(Request $request)
    {
        try {
            $containerNo = strtoupper(trim((string) $request->input('cno')));
            $clientId = $request->input('client');
            $plateNo = strtoupper(trim((string) $request->input('pno')));
            $phoneNumber = preg_replace('/[\s-]+/', '', trim((string) $request->input('phone_number')));
            if ($phoneNumber === '+63') $phoneNumber = '';
            $requestedSizeType = $request->input('size_type');
            $notInBooking = $request->boolean('not_in_booking');
            $hauler = strtoupper(trim((string) $request->input('hauler')));
            $exceptionMode = $request->input('exception_mode', 'client');
            $bookingDependent = $this->preBookingDependent('IN');
            
            // Validate container number length
            if (strlen($containerNo) !== 11) {
                return response()->json([
                    'message' => ['danger', '<strong>Alert!</strong> Container number should be 11 characters length!']
                ]);
            }

            if ($plateNo === '') {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Plate number is required.']
                ]);
            }

            if ($phoneNumber === '') {
                return response()->json(['message' => ['danger', '<strong>Error!</strong> Phone number is required.']]);
            }

            if (!preg_match('/^\+639[0-9]{9}$/', $phoneNumber)) {
                return response()->json(['message' => ['danger', '<strong>Error!</strong> Phone number must start with +639 and contain 10 digits after +63.']]);
            }

            $selectedSizeType = null;
            if ($notInBooking) {
                if (!is_numeric($requestedSizeType) || (int) $requestedSizeType < 1) {
                    return response()->json(['message' => ['danger', '<strong>Error!</strong> Please select a size/type for Not in Booking.']]);
                }
                $selectedSizeType = DB::table('container_size_type')
                    ->where('s_id', (int) $requestedSizeType)
                    ->where('archived', 0)
                    ->first(['s_id', 'size', 'type', 'iso_code']);
                if (!$selectedSizeType) {
                    return response()->json(['message' => ['danger', '<strong>Error!</strong> The selected size/type is invalid.']]);
                }
            }

            if (!in_array($exceptionMode, ['client', 'hauler'], true)) $exceptionMode = 'client';
            if ($notInBooking && $exceptionMode === 'hauler' && !$this->preInHaulerIsExcepted($hauler)) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Please select a valid Pre-In hauler exception.']
                ]);
            }
            
            // Check if client exists
            $client = $clientId ? DB::selectOne(
                "SELECT c_id FROM {$this->prefix}clients WHERE MD5(c_id) = :cid",
                ['cid' => $clientId]
            ) : null;
            
            $clientRequiredLocally = (!$notInBooking && !$bookingDependent) || $notInBooking;
            if (!$client && $clientRequiredLocally) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> There\'s an error with your connection!']
                ]);
            }

            // Serialize requests for the same container/client so rapid or
            // concurrent submissions cannot both pass the duplicate check.
            $lock = Cache::lock('gateinout:pre-in:' . md5($containerNo . '|' . ($client?->c_id ?? 'hauler')), 10);
            if (!$lock->get()) {
                return response()->json([
                    'message' => ['danger', '<strong>Alert!</strong> This Pre-In is already being added.']
                ]);
            }

            try {
                DB::beginTransaction();
            
                // Validate container can gate in while holding the lock.
                $validation = PreInventory::checkContainerCanGateIn($containerNo, $client?->c_id ?? 0);
            
                if (!$validation['valid']) {
                    DB::rollBack();
                    return response()->json([
                        'message' => ['danger', $validation['message']]
                    ]);
                }

                // Booking System verification is deliberately performed last,
                // after every local Pre-In validation has passed.
                $booking = $this->bookingScrapingEnabled() && !$notInBooking && ($bookingDependent || ($client && !$this->preInClientIsExcepted((int) $client->c_id)))
                    ? app(BookingSystemService::class)->findVerifiedBooking($containerNo, $bookingDependent && $this->bookingTimeSlotRuleEnabled('IN'))
                    : null;
                $matched = $booking && $bookingDependent ? $this->bookingReferenceValues($booking, $request->filled('booking_match_client_id') ? (int) $request->input('booking_match_client_id') : null) : null;
                if (isset($matched['error'])) {
                    DB::rollBack();
                    return response()->json(['booking_match_required' => true, 'match_type' => 'shipping_line', 'shipping_line' => $matched['shipping_line'], 'message' => 'Shipping line requires manual selection.'], 422);
                }
                $resolvedClientId = $matched['client_id'] ?? ($client?->c_id ?? null);
                if (!$resolvedClientId && (!$notInBooking || $exceptionMode === 'client')) {
                    DB::rollBack();
                    return response()->json(['message' => ['danger', '<strong>Error!</strong> Please select a client or hauler.']]);
                }
            
                // Insert Pre-IN record
                $preInventoryId = DB::table('pre_inventory')->insertGetId([
                    'container_no' => $containerNo,
                    'client_id' => $resolvedClientId,
                    'plate_no' => $plateNo,
                    'phone_number' => $phoneNumber !== '' ? $phoneNumber : null,
                    'hauler' => $matched['hauler'] ?? ($notInBooking && $exceptionMode === 'hauler' ? $hauler : null),
                    'gate_status' => 'IN',
                    'user_id' => Auth::check() ? Auth::user()->user_id : 0,
                    'status' => 0,
                    'inv_id' => 0,
                    'date_added' => date('Y-m-d H:i:s'),
                    'remarks' => '',
                    'size_type' => $notInBooking ? (int) $selectedSizeType->s_id : ($matched['size_type'] ?? 0),
                    'cnt_class' => '',
                    'cnt_status' => '',
                    'iso_code' => $notInBooking ? (string) ($selectedSizeType->iso_code ?? '') : $this->sizeTypeIsoCode((int) ($matched['size_type'] ?? 0)),
                    'date_mnfg' => '0000-00-00',
                    'checker_id' => 0,
                ]);

                $queueEntryId = $this->addQueueEntry(
                    $plateNo,
                    'IN',
                    $booking,
                    (int) $preInventoryId,
                    $notInBooking
                );
            
                $clientName = $resolvedClientId
                    ? (DB::selectOne("SELECT client_name FROM {$this->prefix}clients WHERE c_id = :cid", ['cid' => $resolvedClientId])->client_name ?? null)
                    : null;
                $sizeType = $notInBooking
                    ? (string) (($selectedSizeType->size ?? '') . ($selectedSizeType->type ?? ''))
                    : (string) DB::table('container_size_type')
                        ->where('s_id', (int) ($matched['size_type'] ?? 0))
                        ->selectRaw('CONCAT(size, type) as size_type_display')
                        ->value('size_type_display');
                $auditDescription = '[GATE IN/OUT] Added Pre-In record for container "' . $containerNo . '"'
                    . $this->formatPreInventoryAuditFields([
                        'Client' => $clientName,
                        'Plate No.' => $plateNo,
                        'Phone' => $phoneNumber,
                        'Hauler' => $matched['hauler'] ?? ($notInBooking && $exceptionMode === 'hauler' ? $hauler : null),
                        'Size/Type' => $sizeType,
                        'ISO Code' => $notInBooking ? ($selectedSizeType->iso_code ?? '') : $this->sizeTypeIsoCode((int) ($matched['size_type'] ?? 0)),
                    ]);
            
                DB::table('audit_logs')->insert([
                'action' => 'ADD',
                'description' => $auditDescription,
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
                ]);

                DB::commit();
                app(\App\Services\QueueNotificationService::class)->createForEntry((int) $queueEntryId, 'waiting');
                app(SmsService::class)->sendQueueStatusForEntry((int) $queueEntryId, 'waiting');
                $this->applyActiveStandbyToNewEntry((int) $queueEntryId, (int) (auth()->user()->user_id ?? auth()->id() ?? 0));
            
                return response()->json([
                    'message' => ['success', '<strong>Success!</strong> Pre-In has been added!']
                ]);
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            } finally {
                $lock->release();
            }
            
        } catch (\Exception $e) {
            return response()->json([
                'message' => ['danger', '<strong>Error!</strong> ' . $e->getMessage()]
            ]);
        }
    }

    /**
     * Check if container can be gated OUT
     * LEGACY: checkContainerOutAction()
     * Creates Pre-OUT with plate number and hauler
     */
    public function checkContainerOut(Request $request)
    {
        try {
            $plateNo = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim((string) $request->input('pno'))));
            $phoneNumber = preg_replace('/[\s-]+/', '', trim((string) $request->input('phone_number')));
            if ($phoneNumber === '+63') $phoneNumber = '';
            $requestedSizeType = $request->input('size_type');
            $hauler = strtoupper(trim((string) $request->input('hauler')));
            $notInBooking = $request->boolean('not_in_booking');
            $exceptionMode = $request->input('exception_mode', 'client');
            $clientId = null;
            $bookingDependent = $this->preBookingDependent('OUT');

            if (!in_array($exceptionMode, ['client', 'hauler'], true)) {
                $exceptionMode = 'client';
            }

            if ($notInBooking && $exceptionMode === 'client') {
                $client = DB::selectOne(
                    "SELECT c_id FROM {$this->prefix}clients WHERE MD5(c_id) = :cid",
                    ['cid' => (string) $request->input('client')]
                );
                if (!$client) {
                    return response()->json([
                        'message' => ['danger', '<strong>Error!</strong> Please select a valid client exception.']
                    ]);
                }
                $clientId = (int) $client->c_id;
            }

            if ($notInBooking && $exceptionMode === 'hauler') {
                $configured = (string) DB::table('app_settings')->where('setting_id', 1)->value('preout_hauler_exceptions');
                $isException = collect(explode(',', $configured))->contains(
                    static fn (string $item): bool => strtoupper(trim($item)) === $hauler
                );
                if (!$isException) {
                    return response()->json([
                        'message' => ['danger', '<strong>Error!</strong> Please select a valid Pre-Out hauler exception.']
                    ]);
                }
            }
            
            if (empty($plateNo) || ($notInBooking && $exceptionMode === 'hauler' && empty($hauler)) || (!$notInBooking && !$bookingDependent && empty($hauler))) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Invalid plate number input!']
                ]);
            }

            if ($phoneNumber === '') {
                return response()->json(['message' => ['danger', '<strong>Error!</strong> Phone number is required.']]);
            }

            if (!preg_match('/^\+639[0-9]{9}$/', $phoneNumber)) {
                return response()->json(['message' => ['danger', '<strong>Error!</strong> Phone number must start with +639 and contain 10 digits after +63.']]);
            }

            $selectedSizeType = null;
            if ($notInBooking) {
                if (!is_numeric($requestedSizeType) || (int) $requestedSizeType < 1) {
                    return response()->json(['message' => ['danger', '<strong>Error!</strong> Please select a size/type for Not in Booking.']]);
                }
                $selectedSizeType = DB::table('container_size_type')
                    ->where('s_id', (int) $requestedSizeType)
                    ->where('archived', 0)
                    ->first(['s_id', 'size', 'type', 'iso_code']);
                if (!$selectedSizeType) {
                    return response()->json(['message' => ['danger', '<strong>Error!</strong> The selected size/type is invalid.']]);
                }
            }

            // Serialize identical Pre-Out submissions while the insert is
            // performed. Multiple pending Pre-Out records may use the same
            // plate number and hauler.
            $lock = Cache::lock('gateinout:pre-out:' . md5(strtoupper($plateNo) . '|' . strtoupper($hauler)), 10);
            if (!$lock->get()) {
                return response()->json([
                    'message' => ['danger', '<strong>Alert!</strong> This Pre-Out is already being added.']
                ]);
            }

            try {
                $booking = null;
                $matched = null;
                if ($this->bookingScrapingEnabled() && !$notInBooking) {
                    $usedRefNos = DB::table('queue_entries')
                        ->whereNotNull('ref_no')
                        ->pluck('ref_no')
                        ->map(static fn ($refNo) => (string) $refNo)
                        ->all();
                    $booking = app(BookingSystemService::class)->findEarliestVerifiedBookingByPlate($plateNo, $usedRefNos, $bookingDependent && $this->bookingTimeSlotRuleEnabled('OUT'));
                }

                $matched = $booking && $bookingDependent ? $this->bookingReferenceValues($booking, $request->filled('booking_match_client_id') ? (int) $request->input('booking_match_client_id') : null) : null;
                if (isset($matched['error'])) {
                    return response()->json(['booking_match_required' => true, 'match_type' => 'shipping_line', 'shipping_line' => $matched['shipping_line'], 'message' => 'Shipping line requires manual selection.'], 422);
                }
                $clientId = $matched['client_id'] ?? $clientId;
                $hauler = $matched['hauler'] ?? $hauler;

                DB::beginTransaction();
            
                // Insert Pre-OUT record
                $preInventoryId = DB::table('pre_inventory')->insertGetId([
                    'container_no' => '',
                    'client_id' => $clientId,
                    'plate_no' => $plateNo,
                    'phone_number' => $phoneNumber !== '' ? $phoneNumber : null,
                    'hauler' => $hauler,
                    'gate_status' => 'OUT',
                    'user_id' => Auth::check() ? Auth::user()->user_id : 0,
                    'status' => 0,
                    'inv_id' => 0,
                    'date_added' => date('Y-m-d H:i:s'),
                    'remarks' => '',
                    'size_type' => $notInBooking ? (int) $selectedSizeType->s_id : ($matched['size_type'] ?? 0),
                    'cnt_class' => '',
                    'cnt_status' => '',
                    'iso_code' => $notInBooking ? (string) ($selectedSizeType->iso_code ?? '') : $this->sizeTypeIsoCode((int) ($matched['size_type'] ?? 0)),
                    'date_mnfg' => '0000-00-00',
                    'checker_id' => 0,
                ]);

                $queueEntryId = $this->addQueueEntry(
                    strtoupper($plateNo),
                    'OUT',
                    $booking,
                    (int) $preInventoryId,
                    $notInBooking
                );
            
                $clientName = $clientId
                    ? (DB::selectOne("SELECT client_name FROM {$this->prefix}clients WHERE c_id = :cid", ['cid' => $clientId])->client_name ?? null)
                    : null;
                $sizeType = $notInBooking
                    ? (string) (($selectedSizeType->size ?? '') . ($selectedSizeType->type ?? ''))
                    : (string) DB::table('container_size_type')
                        ->where('s_id', (int) ($matched['size_type'] ?? 0))
                        ->selectRaw('CONCAT(size, type) as size_type_display')
                        ->value('size_type_display');
                $auditDescription = '[GATE IN/OUT] Added Pre-Out record'
                    . $this->formatPreInventoryAuditFields([
                        'Plate No.' => $plateNo,
                        'Phone' => $phoneNumber,
                        'Size/Type' => $sizeType,
                        'ISO Code' => $notInBooking ? ($selectedSizeType->iso_code ?? '') : $this->sizeTypeIsoCode((int) ($matched['size_type'] ?? 0)),
                        'Client' => $clientName,
                        'Hauler' => $hauler,
                    ]);
                DB::table('audit_logs')->insert([
                'action' => 'ADD',
                'description' => $auditDescription,
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
                ]);

                DB::commit();
                app(\App\Services\QueueNotificationService::class)->createForEntry((int) $queueEntryId, 'waiting');
                app(SmsService::class)->sendQueueStatusForEntry((int) $queueEntryId, 'waiting');
                $this->applyActiveStandbyToNewEntry((int) $queueEntryId, (int) (auth()->user()->user_id ?? auth()->id() ?? 0));
            
                return response()->json([
                    'message' => ['success', '<strong>Success!</strong> Pre-Out has been added!']
                ]);
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            } finally {
                $lock->release();
            }
            
        } catch (BookingLookupException $e) {
            return response()->json([
                'message' => ['danger', '<strong>Error!</strong> ' . $e->getMessage()]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => ['danger', '<strong>Error!</strong> ' . $e->getMessage()]
            ]);
        }
    }

    /**
     * Get Pre-IN details for editing
     * Returns record data for edit modal
     */
    public function getPreInDetails(Request $request)
    {
        try {
            $hashedId = $request->input('id');
            
            // Find the real ID
            $all = DB::select("SELECT p_id, container_no, client_id FROM {$this->prefix}pre_inventory WHERE gate_status = 'IN' AND status = 0");
            $realId = null;
            
            foreach ($all as $p) {
                if (md5($p->p_id) === $hashedId) {
                    $realId = $p->p_id;
                    break;
                }
            }
            
            if (!$realId) {
                return response()->json(['success' => false, 'message' => 'Record not found'], 404);
            }
            
            $record = DB::selectOne("SELECT * FROM {$this->prefix}pre_inventory WHERE p_id = :id", ['id' => $realId]);
            
            return response()->json([
                'success' => true,
                'data' => [
                    'container_no' => $record->container_no,
                    'client_id' => md5($record->client_id),
                    'remarks' => $record->remarks
                ]
            ]);
            
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Update Pre-IN record
     * LEGACY: updatePreInAction()
     */
    public function updatePreIn(Request $request)
    {
        try {
            if (!$this->hasGateinoutAccess(Auth::user(), 'acs_edit')) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> You do not have edit permission for Gate In/Out records.']
                ], 403);
            }

            $hashedId = $request->input('id');
            $containerNo = strtoupper(trim($request->input('cno')));
            $clientId = $request->input('cid');
            $plateNo = strtoupper(trim((string) $request->input('pno')));
            
            // Validate
            if (empty($containerNo) || empty($clientId) || $plateNo === '') {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Please fill out required fields, including plate number.']
                ]);
            }
            
            if (strlen($containerNo) !== 11) {
                return response()->json([
                    'message' => ['danger', '<strong>Alert!</strong> Container number should be 11 characters length!']
                ]);
            }
            
            // Get real client ID
            $client = DB::selectOne("SELECT c_id FROM {$this->prefix}clients WHERE MD5(c_id) = :cid", ['cid' => $clientId]);
            if (!$client) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Invalid client!']
                ]);
            }
            
            // Find real record ID
            $all = DB::select("SELECT p_id FROM {$this->prefix}pre_inventory WHERE gate_status = 'IN' AND status = 0");
            $realId = null;
            foreach ($all as $p) {
                if (md5($p->p_id) === $hashedId) {
                    $realId = $p->p_id;
                    break;
                }
            }
            
            if (!$realId) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Record not found!']
                ]);
            }
            
            // Get old values for audit log
            $oldRecord = DB::selectOne("SELECT * FROM {$this->prefix}pre_inventory WHERE p_id = :id", ['id' => $realId]);
            $oldClientName = DB::selectOne("SELECT client_name FROM {$this->prefix}clients WHERE c_id = :cid", ['cid' => $oldRecord->client_id])->client_name ?? 'Unknown';
            $newClientName = DB::selectOne("SELECT client_name FROM {$this->prefix}clients WHERE c_id = :cid", ['cid' => $client->c_id])->client_name ?? 'Unknown';
            
            // Track changes
            $changes = [];
            if ($oldRecord->container_no !== $containerNo) {
                $changes[] = 'Container No: "' . $oldRecord->container_no . '" -> "' . $containerNo . '"';
            }
            if ($oldRecord->client_id != $client->c_id) {
                $changes[] = 'Client: "' . $oldClientName . '" -> "' . $newClientName . '"';
            }
            if ($oldRecord->plate_no !== $plateNo) {
                $changes[] = 'Plate No: "' . $oldRecord->plate_no . '" -> "' . $plateNo . '"';
            }
            
            // Update
            DB::update(
                "UPDATE {$this->prefix}pre_inventory 
                 SET container_no = :cno, client_id = :cid, plate_no = :pno
                 WHERE p_id = :id",
                ['cno' => $containerNo, 'cid' => $client->c_id, 'pno' => $plateNo, 'id' => $realId]
            );

            // Keep every queue entry linked to this pre-inventory record in
            // sync with the edited plate number.
            DB::table('queue_entries')
                ->where('pre_inventory_id', $realId)
                ->update(['plate_no' => $plateNo, 'updated_at' => now()]);
            
            // Log audit - EDIT action with changes
            if (count($changes) > 0) {
                $description = '[GATE IN/OUT] Edited Pre-In record for "' . $containerNo . '": ' . implode(', ', $changes);
                
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => $description,
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => request()->ip(),
                ]);
            }
            
            return response()->json([
                'message' => ['success', '<strong>Success!</strong> Pre-In has been updated!']
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'message' => ['danger', '<strong>Error!</strong> ' . $e->getMessage()]
            ]);
        }
    }

    /**
     * Get Pre-OUT details for editing
     */
    public function getPreOutDetails(Request $request)
    {
        try {
            $hashedId = $request->input('id');
            
            // Find the real ID
            $all = DB::select("SELECT p_id FROM {$this->prefix}pre_inventory WHERE gate_status = 'OUT' AND status = 0");
            $realId = null;
            
            foreach ($all as $p) {
                if (md5($p->p_id) === $hashedId) {
                    $realId = $p->p_id;
                    break;
                }
            }
            
            if (!$realId) {
                return response()->json(['success' => false, 'message' => 'Record not found'], 404);
            }
            
            $record = DB::selectOne("SELECT * FROM {$this->prefix}pre_inventory WHERE p_id = :id", ['id' => $realId]);
            
            return response()->json([
                'success' => true,
                'data' => [
                    'plate_no' => $record->plate_no,
                    'hauler' => $record->hauler,
                    'remarks' => $record->remarks
                ]
            ]);
            
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Update Pre-OUT record
     * LEGACY: updatePreOutAction()
     */
    public function updatePreOut(Request $request)
    {
        try {
            if (!$this->hasGateinoutAccess(Auth::user(), 'acs_edit')) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> You do not have edit permission for Gate In/Out records.']
                ], 403);
            }

            $hashedId = $request->input('id');
            $plateNo = trim($request->input('pno'));
            $hauler = trim($request->input('hauler'));
            
            if (empty($plateNo) || empty($hauler)) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Please fill out required fields.']
                ]);
            }
            
            // Find real record ID
            $all = DB::select("SELECT p_id FROM {$this->prefix}pre_inventory WHERE gate_status = 'OUT' AND status = 0");
            $realId = null;
            foreach ($all as $p) {
                if (md5($p->p_id) === $hashedId) {
                    $realId = $p->p_id;
                    break;
                }
            }
            
            if (!$realId) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Record not found!']
                ]);
            }
            
            // Get old values for audit log
            $oldRecord = DB::selectOne("SELECT * FROM {$this->prefix}pre_inventory WHERE p_id = :id", ['id' => $realId]);
            
            // Track changes
            $changes = [];
            if ($oldRecord->plate_no !== $plateNo) {
                $changes[] = 'Plate No: "' . $oldRecord->plate_no . '" -> "' . $plateNo . '"';
            }
            if ($oldRecord->hauler !== $hauler) {
                $changes[] = 'Hauler: "' . $oldRecord->hauler . '" -> "' . $hauler . '"';
            }
            
            // Update
            DB::update(
                "UPDATE {$this->prefix}pre_inventory 
                 SET plate_no = :pno, hauler = :hau 
                 WHERE p_id = :id",
                ['pno' => $plateNo, 'hau' => $hauler, 'id' => $realId]
            );

            // Keep every queue entry linked to this pre-inventory record in
            // sync with the edited plate number.
            DB::table('queue_entries')
                ->where('pre_inventory_id', $realId)
                ->update(['plate_no' => $plateNo, 'updated_at' => now()]);
            
            // Log audit - EDIT action with changes
            if (count($changes) > 0) {
                $description = '[GATE IN/OUT] Edited Pre-Out record for Plate No "' . $plateNo . '": ' . implode(', ', $changes);
                
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => $description,
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => request()->ip(),
                ]);
            }
            
            return response()->json([
                'message' => ['success', '<strong>Success!</strong> Pre-Out has been updated!']
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'message' => ['danger', '<strong>Error!</strong> ' . $e->getMessage()]
            ]);
        }
    }

    /**
     * Delete Pre-Gate record (IN or OUT)
     * LEGACY: deletePreAction()
     * Can only delete Pending status records
     */
    public function deletePre(Request $request)
    {
        try {
            if (!$this->hasGateinoutAccess(Auth::user(), 'acs_delete')) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> You do not have delete permission for Gate In/Out records.']
                ], 403);
            }

            $hashedId = $request->input('id');
            
            // Find the real ID from both IN and OUT records
            $all = DB::select("SELECT p_id, container_no, plate_no, gate_status FROM {$this->prefix}pre_inventory WHERE status = 0");
            $realId = null;
            $identifier = '';
            $gateStatus = '';
            $plateNo = '';
            
            foreach ($all as $p) {
                if (md5($p->p_id) === $hashedId) {
                    $realId = $p->p_id;
                    $identifier = $p->container_no ?: "Plate: {$p->plate_no}";
                    $gateStatus = $p->gate_status;
                    $plateNo = (string) $p->plate_no;
                    break;
                }
            }
            
            if (!$realId) {
                return response()->json([
                    'message' => ['danger', '<strong>Error!</strong> Record not found!']
                ]);
            }
            
            // Delete the record (only pending can be deleted)
            DB::table('queue_entries')
                ->where(function ($query) use ($realId, $plateNo, $gateStatus): void {
                    $query->where('pre_inventory_id', $realId)
                        ->orWhere(function ($fallback) use ($plateNo, $gateStatus): void {
                            $fallback->whereNull('pre_inventory_id')
                                ->where('plate_no', $plateNo)
                                ->where('direction', $gateStatus);
                        });
                })
                ->delete();

            $normalizedPlate = strtoupper(preg_replace('/[^A-Z0-9]/', '', $plateNo));
            $remainingActiveSession = DB::table('queue_entries')
                ->whereRaw("REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?", [$normalizedPlate])
                ->whereIn('status', ['calling', 'floating'])
                ->whereNull('completed_at')
                ->exists();
            if (!$remainingActiveSession) {
                DB::table('queue_arrival_qr_tokens')
                    ->where('normalized_plate', $normalizedPlate)
                    ->whereNull('consumed_at')
                    ->delete();
            }
            DB::delete("DELETE FROM {$this->prefix}pre_inventory WHERE p_id = :id AND status = 0", ['id' => $realId]);
            
            // Log audit - DELETE action
            DB::table('audit_logs')->insert([
                'action' => 'DELETE',
                'description' => '[GATE IN/OUT] Deleted Pre-' . $gateStatus . ' record: "' . $identifier . '"',
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
            ]);
            
            return response()->json([
                'message' => ['success', '<strong>Success!</strong> Record has been deleted!']
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'message' => ['danger', '<strong>Error!</strong> ' . $e->getMessage()]
            ]);
        }
    }

    /**
     * Get clients list (for dropdown)
     */
    public function getClients()
    {
        try {
            $clients = DB::select(
                "SELECT c_id, client_name, client_code 
                 FROM {$this->prefix}clients 
                 WHERE archived = 0 
                 ORDER BY client_name ASC"
            );
            
            // Add hashed ID for security
            foreach ($clients as $client) {
                $client->hashed_c_id = md5($client->c_id);
            }
            
            return response()->json(['success' => true, 'data' => $clients]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get containers currently in yard (for Pre-OUT selection)
     */
    public function getContainersInYard()
    {
        try {
            $containers = DB::select(
                "SELECT i.container_no, c.client_name, c.client_code, st.size, st.type 
                 FROM {$this->prefix}inventory i 
                 LEFT JOIN {$this->prefix}clients c ON c.c_id = i.client_id 
                 LEFT JOIN {$this->prefix}container_size_type st ON st.s_id = i.size_type 
                 WHERE i.complete = 0 AND i.gate_status = 'IN'
                 ORDER BY i.container_no ASC"
            );
            
            return response()->json(['success' => true, 'data' => $containers]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get size types (for dropdown)
     */
    public function getSizeTypes()
    {
        try {
            $sizeTypes = DB::select(
                "SELECT s_id, size, type, description, iso_code 
                 FROM {$this->prefix}container_size_type 
                 WHERE archived = 0 
                 ORDER BY size ASC, type ASC"
            );
            
            return response()->json(['success' => true, 'data' => $sizeTypes]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get user's page record access permissions
     * Returns: [edit_permission, delete_permission]
     * LEGACY: getPageRecordAccess()
     */
    public function getPageRecordAccess()
    {
        try {
            $user = Auth::user();
            $privId = $user->priv_id ?? 0;
            
            // Get page ID for gateinout
            $page = DB::selectOne(
                "SELECT p_id FROM {$this->prefix}pages WHERE page = 'gateinout' LIMIT 1"
            );
            
            if (!$page) {
                return response()->json([
                    'success' => true,
                    'acs_edit' => 0,
                    'acs_delete' => 0
                ]);
            }
            
            // Get page access permissions
            $access = DB::selectOne(
                "SELECT acs_edit, acs_delete 
                 FROM {$this->prefix}pages_access 
                 WHERE privilege = :priv AND page_id = :page",
                ['priv' => $privId, 'page' => $page->p_id]
            );
            
            if (!$access) {
                return response()->json([
                    'success' => true,
                    'acs_edit' => 0,
                    'acs_delete' => 0
                ]);
            }
            
            return response()->json([
                'success' => true,
                'acs_edit' => (int)($access->acs_edit ?? 0),
                'acs_delete' => (int)($access->acs_delete ?? 0)
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'acs_edit' => 0,
                'acs_delete' => 0,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Log audit trail
     * LEGACY: Audit logging for all gate operations
     */
    private function logAudit($action, $description, $userId)
    {
        try {
            DB::insert(
                "INSERT INTO {$this->prefix}audit_logs 
                 (action, description, user_id, date_added, ip_address) 
                 VALUES (:act, :desc, :user, :date, :ip)",
                [
                    'act' => $action,
                    'desc' => $description,
                    'user' => $userId,
                    'date' => now(),
                    'ip' => request()->ip()
                ]
            );
        } catch (\Exception $e) {
            // Silent fail on audit log
            Log::error("Audit log failed: " . $e->getMessage());
        }
    }

    /**
     * Get current authenticated user info
     */
    public function getCurrentUser()
    {
        try {
            $user = Auth::user();
            
            return response()->json([
                'success' => true,
                'user_id' => $user ? $user->user_id : null,
                'username' => $user ? $user->username : null,
                'full_name' => $user ? $user->full_name : null
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get container status options for dropdowns
     */
    public function getStatusOptions()
    {
        try {
            $statuses = Cache::remember('gateinout.lookup.statuses.v1', 3600, fn () => DB::select("SELECT s_id, status FROM {$this->prefix}container_status ORDER BY status ASC"));
            
            return response()->json([
                'success' => true,
                'data' => $statuses
            ]);
        } catch (\Exception $e) {
            Log::error('Get Status Options Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load status options'
            ], 500);
        }
    }

    /**
     * Get size/type options for dropdowns
     */
    public function getSizeTypeOptions()
    {
        try {
            $sizeTypes = Cache::remember('gateinout.lookup.size_types.v2', 3600, fn () => DB::select("SELECT s_id, size, type, iso_code FROM {$this->prefix}container_size_type WHERE archived = 0 ORDER BY size ASC, type ASC"));
            
            return response()->json([
                'success' => true,
                'data' => $sizeTypes
            ]);
        } catch (\Exception $e) {
            Log::error('Get Size/Type Options Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load size/type options'
            ], 500);
        }
    }

    /**
     * Get load type options for dropdowns
     */
    public function getLoadOptions()
    {
        try {
            $loads = Cache::remember('gateinout.lookup.loads.v1', 3600, fn () => DB::select("SELECT l_id, type FROM {$this->prefix}load_type ORDER BY type ASC"));
            
            return response()->json([
                'success' => true,
                'data' => $loads
            ]);
        } catch (\Exception $e) {
            Log::error('Get Load Options Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load load options'
            ], 500);
        }
    }

    /**
     * Process Gate IN - Move from pre_inventory to inventory
     */
    public function processGateIn(Request $request)
    {
        try {
            $validated = $request->validate([
                'p_id' => 'required|integer',
                'container_no' => 'required|string|size:11',
                'date_mnfg' => 'required|string|regex:/^\d{4}-\d{2}-\d{2}$/',
                'cnt_status' => 'required|integer',
                'size_type' => 'required|integer',
                'iso_code' => 'required|string|max:20',
                'cnt_class' => 'required|string|in:A,B,C',
                'vessel' => 'required|string|max:100',
                'voyage' => 'required|string|max:100',
                'checker' => 'required|string|max:100',
                'ex_consignee' => 'required|string|max:255',
                'load_type' => 'required|integer',
                'plate_no' => 'required|string|max:50',
                'hauler' => 'required|string|max:100',
                'hauler_driver' => 'required|string|max:100',
                'license_no' => 'required|string|max:50',
                'location' => 'required|string|max:100',
                'chasis' => 'required|string|max:50',
                'contact_no' => 'required|string|max:30',
                'bol' => 'required|string|max:255',
                'remarks' => 'required|string|max:60000'
                ,'queue_confirmed' => 'sometimes|boolean'
            ]);

            $manufacturedDate = $validated['date_mnfg'];
            $currentYear = (int) date('Y');
            $manufacturedYear = (int) substr($manufacturedDate, 0, 4);
            $manufacturedMonth = (int) substr($manufacturedDate, 5, 2);
            $manufacturedDay = substr($manufacturedDate, 8, 2);
            if ($manufacturedYear < 1900 || $manufacturedYear > $currentYear || $manufacturedMonth < 1 || $manufacturedMonth > 12 || $manufacturedDay !== '01') {
                return response()->json(['success' => false, 'message' => 'Date Manufactured must be a valid month/year from 1900 to the current year.'], 422);
            }

            // Validate container number is exactly 11 characters
            if (strlen($validated['container_no']) !== 11) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container number must be exactly 11 characters'
                ], 422);
            }

            // Check if container is banned
            $bannedCheck = DB::select(
                "SELECT COUNT(*) as count FROM {$this->prefix}ban_containers WHERE container_no = ?",
                [$validated['container_no']]
            );
            
            if ($bannedCheck[0]->count > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'This container is BANNED and cannot be gated in'
                ], 422);
            }

            // Check if container is on hold
            $holdCheck = DB::select(
                "SELECT COUNT(*) as count FROM {$this->prefix}hold_containers WHERE container_no = ?",
                [$validated['container_no']]
            );
            
            if ($holdCheck[0]->count > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'This container is ON HOLD and cannot be gated in'
                ], 422);
            }

            DB::beginTransaction();

            try {
                // Lock the pre-in record so two concurrent Save & Print requests
                // cannot both create an inventory record for the same gate-in.
                $preRecord = DB::selectOne(
                    "SELECT p_id, container_no, status, inv_id, date_completed
                     FROM {$this->prefix}pre_inventory
                     WHERE p_id = ? AND container_no = ? AND gate_status = 'IN'
                     LIMIT 1 FOR UPDATE",
                    [$validated['p_id'], $validated['container_no']]
                );

                // New pre-gate rows use inv_id = 0, so only a positive linked
                // inventory ID means this record has already been processed.
                if (!$preRecord || (int) $preRecord->status !== 0 || (int) $preRecord->inv_id > 0) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'This Gate IN has already been processed.'
                    ], 409);
                }

                $queueEntry = DB::table('queue_entries')
                    ->where('pre_inventory_id', $validated['p_id'])
                    ->where('direction', 'IN')
                    ->whereIn('status', ['waiting', 'serving'])
                    ->lockForUpdate()
                    ->first();
                if ($queueEntry && $queueEntry->status === 'waiting' && !($validated['queue_confirmed'] ?? false)) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'queue_confirmation_required' => true,
                        'message' => 'This record is currently waiting in the queue and is not serving. Continue to complete the queue?'
                    ], 409);
                }

                // Insert into inventory table
                DB::insert(
                    "INSERT INTO {$this->prefix}inventory 
                    (container_no, client_id, date_manufactured, container_status, size_type, iso_code, class, 
                     vessel, voyage, origin, ex_consignee, load_type, plate_no, hauler, hauler_driver, 
                     license_no, location, chasis, contact_no, bill_of_lading, remarks, date_added, complete, gate_status, user_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $validated['container_no'],
                        $request->input('client_id'),
                        $validated['date_mnfg'],
                        $validated['cnt_status'],
                        $validated['size_type'],
                        $validated['iso_code'],
                        $validated['cnt_class'],
                        $validated['vessel'],
                        $validated['voyage'],
                        $validated['checker'],
                        $validated['ex_consignee'],
                        $validated['load_type'],
                        $validated['plate_no'],
                        $validated['hauler'],
                        $validated['hauler_driver'],
                        $validated['license_no'],
                        $validated['location'],
                        $validated['chasis'],
                        $validated['contact_no'],
                        $validated['bol'],
                        $validated['remarks'],
                        now(),
                        0, // complete - Not yet gated out
                        'IN', // gate_status
                        Auth::check() ? Auth::user()->user_id : 0 // user_id
                    ]
                );

                // Get the last inserted inventory ID
                $inventoryId = DB::getPdo()->lastInsertId();

                $completionTime = now();

                // Update pre_inventory status to finished
                DB::update(
                    "UPDATE {$this->prefix}pre_inventory SET status = 1, inv_id = ?, date_completed = ? WHERE p_id = ?",
                    [$inventoryId, $completionTime, $validated['p_id']]
                );
                $completedQueueEntryId = $this->completeQueueEntryForPreInventory($validated['p_id'], 'IN', $completionTime);

                $this->moveContainerPicturesToCompletionDate(
                    oldDateCompleted: $preRecord->date_completed,
                    completionTime: $completionTime,
                    gateStatus: 'in',
                    oldContainerNo: $preRecord->container_no,
                    containerNo: $validated['container_no'],
                );

                // Log audit - APPROVE action with ALL fields
                $clientName = DB::selectOne("SELECT client_name FROM {$this->prefix}clients WHERE c_id = :cid", ['cid' => $request->input('client_id')])->client_name ?? 'Unknown';
                $sizeType = DB::selectOne("SELECT CONCAT(size, '/', type) as size_type FROM {$this->prefix}container_size_type WHERE s_id = :sid", ['sid' => $validated['size_type']])->size_type ?? 'Unknown';
                $status = DB::selectOne("SELECT status FROM {$this->prefix}container_status WHERE s_id = :sid", ['sid' => $validated['cnt_status']])->status ?? 'Unknown';
                $loadType = DB::selectOne("SELECT type FROM {$this->prefix}load_type WHERE l_id = :lid", ['lid' => $validated['load_type']])->type ?? 'Unknown';
                
                $description = '[GATE IN/OUT] Processed Gate IN: Container "' . $validated['container_no'] . '", ' .
                    'Client: "' . $clientName . '", ' .
                    'Size/Type: "' . $sizeType . '", ' .
                    'Status: "' . $status . '", ' .
                    'ISO Code: "' . $validated['iso_code'] . '", ' .
                    'Class: "' . $validated['cnt_class'] . '", ' .
                    'Date Manufactured: "' . $validated['date_mnfg'] . '", ' .
                    'Vessel: "' . $validated['vessel'] . '", ' .
                    'Voyage: "' . $validated['voyage'] . '", ' .
                    'Checker: "' . $validated['checker'] . '", ' .
                    'Ex-Consignee: "' . $validated['ex_consignee'] . '", ' .
                    'Load: "' . $loadType . '", ' .
                    'Plate No: "' . $validated['plate_no'] . '", ' .
                    'Hauler: "' . $validated['hauler'] . '", ' .
                    'Driver: "' . $validated['hauler_driver'] . '", ' .
                    'License: "' . $validated['license_no'] . '", ' .
                    'Location: "' . $validated['location'] . '", ' .
                    'Chasis: "' . $validated['chasis'] . '", ' .
                    'Contact: "' . $validated['contact_no'] . '", ' .
                    'BOL: "' . $validated['bol'] . '"';
                
                DB::table('audit_logs')->insert([
                    'action' => 'APPROVE',
                    'description' => $description,
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => request()->ip(),
                ]);

                DB::commit();
                if ($completedQueueEntryId) {
                    app(SmsService::class)->sendQueueStatusForEntry($completedQueueEntryId, 'completed');
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Container successfully gated IN',
                    'inventory_id' => $inventoryId
                ]);

            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (\Exception $e) {
            Log::error('Process Gate IN Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to process Gate IN: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Process Gate OUT - preserve the IN event and create a linked OUT event.
     */
    public function processGateOut(Request $request)
    {
        try {
            $validated = $request->validate([
                'p_id' => 'required|integer',
                'container_no' => 'required|string|size:11',
                'client_id' => 'required|integer',
                'container_status' => 'required|integer',
                'size_type' => 'required|integer',
                'iso_code' => 'required|string|max:20',
                'vessel' => 'required|string|max:100',
                'voyage' => 'required|string|max:100',
                'plate_no' => 'required|string|max:50',
                'hauler' => 'required|string|max:100',
                'hauler_driver' => 'required|string|max:100',
                'license_no' => 'required|string|max:50',
                'checker' => 'required|string|max:100',
                'location' => 'required|string|max:100',
                'load_type' => 'required|integer',
                'chasis' => 'required|string|max:50',
                'contact_no' => 'required|string|max:30',
                'shipper' => 'required|string|max:75',
                'booking_no' => 'required|string|max:100',
                'seal_no' => 'required|string|max:100',
                'remarks' => 'required|string|max:60000',
                'save_and_book' => 'required|string|in:YES_COUNT,YES_LIST,NO'
                ,'queue_confirmed' => 'sometimes|boolean'
            ]);

            // Validate container number is exactly 11 characters
            if (strlen($validated['container_no']) !== 11) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container number must be exactly 11 characters'
                ], 422);
            }

            DB::beginTransaction();

            try {
                // The IN row is the source event. Lock it before checking so
                // concurrent Save & Print requests cannot create two OUT rows.
                $inRecord = DB::selectOne(
                    "SELECT * FROM {$this->prefix}inventory
                     WHERE container_no = ? AND client_id = ? AND gate_status = 'IN' AND complete = 0
                     ORDER BY i_id DESC LIMIT 1 FOR UPDATE",
                    [$validated['container_no'], $validated['client_id']]
                );

                if (!$inRecord) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Container not found in yard or already gated out'
                    ], 409);
                }

                $manufacturedDate = (string) ($inRecord->date_manufactured ?? '');
                $currentYear = (int) date('Y');
                $manufacturedDateIsValid = preg_match('/^(\d{4})-(\d{2})-01$/', $manufacturedDate, $dateParts)
                    && (int) $dateParts[1] >= 1900
                    && (int) $dateParts[1] <= $currentYear
                    && (int) $dateParts[2] >= 1
                    && (int) $dateParts[2] <= 12;
                if (!$manufacturedDateIsValid) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'The Gate IN record has an invalid Date Manufactured. Correct it before processing Gate OUT.'], 422);
                }

                $inventoryId = $inRecord->i_id;

                $preRecord = DB::selectOne(
                    "SELECT p_id, container_no, date_completed
                     FROM {$this->prefix}pre_inventory
                     WHERE p_id = ? AND gate_status = 'OUT'
                     LIMIT 1 FOR UPDATE",
                    [$validated['p_id']]
                );

                if (!$preRecord) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Gate OUT pre-inventory record not found.'
                    ], 409);
                }

                $queueEntry = DB::table('queue_entries')
                    ->where('pre_inventory_id', $validated['p_id'])
                    ->where('direction', 'OUT')
                    ->whereIn('status', ['waiting', 'serving'])
                    ->lockForUpdate()
                    ->first();
                if ($queueEntry && $queueEntry->status === 'waiting' && !($validated['queue_confirmed'] ?? false)) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'queue_confirmation_required' => true,
                        'message' => 'This record is currently waiting in the queue and is not serving. Continue to complete the queue?'
                    ], 409);
                }

                // Create a separate OUT event using the IN event's immutable
                // container metadata and the values captured at Gate OUT.
                $outInventoryId = DB::table('inventory')->insertGetId([
                    'container_no' => $validated['container_no'],
                    'client_id' => $validated['client_id'],
                    'date_manufactured' => $inRecord->date_manufactured,
                    'container_status' => $validated['container_status'],
                    'size_type' => $validated['size_type'],
                    'iso_code' => $validated['iso_code'],
                    'class' => $inRecord->class,
                    'vessel' => $validated['vessel'],
                    'voyage' => $validated['voyage'],
                    'origin' => $validated['checker'],
                    'ex_consignee' => $inRecord->ex_consignee,
                    'load_type' => $validated['load_type'],
                    'plate_no' => $validated['plate_no'],
                    'hauler' => $validated['hauler'],
                    'hauler_driver' => $validated['hauler_driver'],
                    'license_no' => $validated['license_no'],
                    'location' => $validated['location'],
                    'chasis' => $validated['chasis'],
                    'contact_no' => $validated['contact_no'],
                    'bill_of_lading' => $inRecord->bill_of_lading,
                    'remarks' => $validated['remarks'],
                    'booking' => $validated['booking_no'],
                    'shipper' => $validated['shipper'],
                    'seal_no' => $validated['seal_no'],
                    'date_added' => now(),
                    'complete' => 1,
                    'gate_status' => 'OUT',
                    'user_id' => Auth::check() ? Auth::user()->user_id : 0,
                ]);

                // Close the IN event and link it to its corresponding OUT event.
                DB::update(
                    "UPDATE {$this->prefix}inventory
                     SET complete = 1, out_id = ?
                     WHERE i_id = ? AND gate_status = 'IN' AND complete = 0",
                    [$outInventoryId, $inventoryId]
                );

                $completionTime = now();

                // Finish the pre-OUT record and link it to the OUT inventory event.
                DB::update(
                    "UPDATE {$this->prefix}pre_inventory SET status = 1, inv_id = ?, date_completed = ? WHERE p_id = ?",
                    [$outInventoryId, $completionTime, $validated['p_id']]
                );
                $completedQueueEntryId = $this->completeQueueEntryForPreInventory($validated['p_id'], 'OUT', $completionTime);

                $this->moveContainerPicturesToCompletionDate(
                    oldDateCompleted: $preRecord->date_completed,
                    completionTime: $completionTime,
                    gateStatus: 'out',
                    oldContainerNo: $preRecord->container_no,
                    containerNo: $validated['container_no'],
                );

                // BOOKING SLOT DEDUCTION - Decrement booking slots based on container size
                // Get container size type
                $sizeInfo = DB::selectOne(
                    "SELECT st.size FROM {$this->prefix}container_size_type st
                     WHERE st.s_id = ?",
                    [$validated['size_type']]
                );

                if ($sizeInfo) {
                    $containerSize = $sizeInfo->size;
                    
                    // Verify booking belongs to same client
                    $bookingInfo = DB::selectOne(
                        "SELECT b.b_id, b.client_id, b.cont_list_rem FROM {$this->prefix}bookings b
                         WHERE b.book_no = ? AND b.client_id = ? FOR UPDATE",
                        [$validated['booking_no'], $validated['client_id']]
                    );

                    $selectedContainer = strtoupper(preg_replace('/\s+/', '', $validated['container_no']));
                    $containerIsListed = $bookingInfo && in_array(
                        $selectedContainer,
                        self::flattenBookingContainers($bookingInfo->cont_list_rem),
                        true
                    );

                    if ($bookingInfo && $validated['save_and_book'] === 'YES_COUNT' && !$containerIsListed) {
                        // Decrement only the matching numeric remainder for YES - container count.
                        if ($containerSize == 20 || $containerSize == 22) {
                            DB::update(
                                "UPDATE {$this->prefix}bookings SET twenty_rem = (twenty_rem - 1) WHERE b_id = ? AND twenty_rem > 0",
                                [$bookingInfo->b_id]
                            );
                        } elseif ($containerSize == 40 || $containerSize == 42) {
                            DB::update(
                                "UPDATE {$this->prefix}bookings SET fourty_rem = (fourty_rem - 1) WHERE b_id = ? AND fourty_rem > 0",
                                [$bookingInfo->b_id]
                            );
                        } elseif ($containerSize == 45) {
                            DB::update(
                                "UPDATE {$this->prefix}bookings SET fourty_five_rem = (fourty_five_rem - 1) WHERE b_id = ? AND fourty_five_rem > 0",
                                [$bookingInfo->b_id]
                            );
                        }
                    } elseif ($bookingInfo && ($validated['save_and_book'] === 'YES_LIST' || $containerIsListed)) {
                        // Remove only the selected container from the remaining list for YES - container list.
                        $setParts = ['cont_list_rem = ?'];
                        $updateParams = [self::removeBookingContainer($bookingInfo->cont_list_rem, $selectedContainer)];
                        $sizeColumn = match ((int) $containerSize) {
                            20, 22 => 'twenty_rem',
                            40, 42 => 'fourty_rem',
                            45 => 'fourty_five_rem',
                            default => null,
                        };
                        if ($sizeColumn) {
                            $setParts[] = "{$sizeColumn} = GREATEST({$sizeColumn} - 1, 0)";
                        }
                        $updateParams[] = $bookingInfo->b_id;
                        DB::update(
                            "UPDATE {$this->prefix}bookings SET " . implode(', ', $setParts) . " WHERE b_id = ?",
                            $updateParams
                        );
                    }
                }

                // Log audit - APPROVE action with ALL fields
                $clientName = DB::selectOne("SELECT client_name FROM {$this->prefix}clients WHERE c_id = :cid", ['cid' => $validated['client_id']])->client_name ?? 'Unknown';
                $sizeType = DB::selectOne("SELECT CONCAT(size, '/', type) as size_type FROM {$this->prefix}container_size_type WHERE s_id = :sid", ['sid' => $validated['size_type']])->size_type ?? 'Unknown';
                $status = DB::selectOne("SELECT status FROM {$this->prefix}container_status WHERE s_id = :sid", ['sid' => $validated['container_status']])->status ?? 'Unknown';
                $loadType = DB::selectOne("SELECT type FROM {$this->prefix}load_type WHERE l_id = :lid", ['lid' => $validated['load_type']])->type ?? 'Unknown';
                
                $description = '[GATE IN/OUT] Processed Gate OUT: Container "' . $validated['container_no'] . '", ' .
                    'Client: "' . $clientName . '", ' .
                    'Size/Type: "' . $sizeType . '", ' .
                    'Status: "' . $status . '", ' .
                    'ISO Code: "' . $validated['iso_code'] . '", ' .
                    'Vessel: "' . $validated['vessel'] . '", ' .
                    'Voyage: "' . $validated['voyage'] . '", ' .
                    'Shipper: "' . $validated['shipper'] . '", ' .
                    'Booking No: "' . $validated['booking_no'] . '", ' .
                    'Seal No: "' . $validated['seal_no'] . '", ' .
                    'Load: "' . $loadType . '", ' .
                    'Plate No: "' . $validated['plate_no'] . '", ' .
                    'Hauler: "' . $validated['hauler'] . '", ' .
                    'Driver: "' . $validated['hauler_driver'] . '", ' .
                    'License: "' . $validated['license_no'] . '", ' .
                    'Checker: "' . $validated['checker'] . '", ' .
                    'Location: "' . $validated['location'] . '", ' .
                    'Chasis: "' . $validated['chasis'] . '", ' .
                    'Contact: "' . $validated['contact_no'] . '"';
                
                DB::table('audit_logs')->insert([
                    'action' => 'APPROVE',
                    'description' => $description,
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => request()->ip(),
                ]);

                DB::commit();
                if ($completedQueueEntryId) {
                    app(SmsService::class)->sendQueueStatusForEntry($completedQueueEntryId, 'completed');
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Container successfully gated OUT',
                    'inventory_id' => $outInventoryId
                ]);

            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (\Exception $e) {
            Log::error('Process Gate OUT Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to process Gate OUT: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Align container pictures with the latest pre_inventory completion date.
     * Existing destination files are preserved and renamed when necessary.
     */
    private function moveContainerPicturesToCompletionDate(
        $oldDateCompleted,
        $completionTime,
        string $gateStatus,
        ?string $oldContainerNo,
        string $containerNo
    ): void {
        if (!$oldDateCompleted || trim($oldContainerNo ?? '') === '') {
            return;
        }

        try {
            $oldDate = \Carbon\Carbon::parse($oldDateCompleted)->format('m-d-Y');
            $newDate = $completionTime->format('m-d-Y');
        } catch (\Throwable $e) {
            Log::warning('Unable to determine image date migration paths', [
                'old_date_completed' => $oldDateCompleted,
                'error' => $e->getMessage(),
            ]);
            return;
        }

        if ($oldDate === $newDate) {
            return;
        }

        $baseDirectory = '/var/www/tbscontainermnl/public/container_pics';
        $statusFolder = strtolower($gateStatus) === 'out' ? 'out' : 'in';
        $oldContainer = strtoupper(trim($oldContainerNo));
        $newContainer = strtoupper(trim($containerNo));
        $sourceDirectory = $baseDirectory . '/' . $oldDate . '/' . $statusFolder . '/' . $oldContainer;
        $targetDirectory = $baseDirectory . '/' . $newDate . '/' . $statusFolder . '/' . $newContainer;

        if (!File::isDirectory($sourceDirectory)) {
            return;
        }

        if (!File::isDirectory($targetDirectory)) {
            File::makeDirectory($targetDirectory, 0755, true);
        }

        foreach (File::files($sourceDirectory) as $file) {
            $extension = strtolower($file->getExtension());
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                continue;
            }

            $fileName = $file->getFilename();
            if (str_starts_with(strtoupper($fileName), $oldContainer)) {
                $fileName = $newContainer . substr($fileName, strlen($oldContainer));
            }

            $targetPath = $targetDirectory . '/' . $fileName;
            if (File::exists($targetPath)) {
                $nextIndex = 1;
                do {
                    $fileName = $newContainer . '(' . $nextIndex++ . ').' . $extension;
                    $targetPath = $targetDirectory . '/' . $fileName;
                } while (File::exists($targetPath));
            }

            File::move($file->getPathname(), $targetPath);
        }

        if (File::isDirectory($sourceDirectory)) {
            File::deleteDirectory($sourceDirectory);
        }
    }

    /**
     * Print Gate Pass (EXACT LEGACY FORMAT)
     * Generates HTML print document matching legacy system exactly
     */
    public function printGatePass($id, Request $request)
    {
        try {
            // Get status from query parameter (IN or OUT)
            $status = strtoupper($request->query('status', 'IN'));
            
            // Get inventory record with all related data
            $record = DB::selectOne("
                SELECT 
                    i.i_id,
                    CASE 
                        WHEN i.gate_status='IN' THEN CONCAT(i.i_id,'I')
                        ELSE CONCAT(i.i_id,'O')
                    END as eirno,
                    i.container_no,
                    c.client_name,
                    c.client_code,
                    CONCAT(st.size, st.type) as size_type,
                    DATE_FORMAT(DATE(i.date_added),'%m/%d/%Y') as date,
                    DATE_FORMAT(i.date_added, '%H:%i') as time,
                    cs.status as container_status,
                    i.class,
                    DATE_FORMAT(i.date_manufactured,'%Y-%m') as date_manufactured,
                    i.location,
                    i.remarks,
                    i.gate_status,
                    i.seal_no,
                    i.booking,
                    i.ex_consignee,
                    i.vessel,
                    i.voyage,
                    lt.type as load_type,
                    i.hauler,
                    i.plate_no,
                    i.iso_code,
                    i.hauler_driver,
                    i.license_no,
                    u.full_name as user_full_name,
                    i.origin as checker,
                    i.chasis,
                    i.shipper,
                    COALESCE(i.gate_status, 'IN') as gate_status_final
                FROM {$this->prefix}inventory i
                LEFT JOIN {$this->prefix}container_status cs ON i.container_status=cs.s_id
                LEFT JOIN {$this->prefix}container_size_type st ON i.size_type=st.s_id
                LEFT JOIN {$this->prefix}clients c ON c.c_id=i.client_id
                LEFT JOIN {$this->prefix}load_type lt ON lt.l_id=i.load_type
                LEFT JOIN {$this->prefix}users u ON u.user_id=i.user_id
                WHERE i.i_id = ? AND c.archived=0
            ", [$id]);

            if (!$record) {
                abort(404, 'Record not found');
            }

            // Convert stdClass to array for view
            $data = (array) $record;

            // Ensure EIR number reflects the requested print status (IN/O) rather than
            // the original inventory gate_status stored in the DB. The SQL computed
            // `eirno` used the stored gate_status which is 'IN' for records created
            // at gate-in. For printing Gate OUT we must suffix with 'O'. Override
            // the value here based on the request query param.
            $data['eirno'] = $record->i_id . ($status === 'OUT' ? 'O' : 'I');

            // Override gate_status_final with the parameter from the request
            $data['gate_status_final'] = $status;
            
            // Print the user recorded on this inventory event. If its user_id
            // has no matching user, fall back to the current user's full name.
            $currentUser = auth()->user();
            $data['logged_in_user_fullname'] = strtoupper(trim((string) (
                $record->user_full_name
                ?? $currentUser?->full_name
                ?? $currentUser?->name
                ?? 'UNKNOWN'
            )));

            // Override printed date/time to be the CURRENT Manila date/time (not the original record date).
            // This ensures printed Gate IN/OUT passes show the actual print timestamp in Philippine time.
            try {
                $dt = new \DateTime('now', new \DateTimeZone('Asia/Manila'));
                $data['date'] = $dt->format('m/d/Y');
                $data['time'] = $dt->format('H:i');
            } catch (\Exception $e) {
                // If timezone creation fails for any reason, fall back to record's date/time already set by SQL
            }

            // Return HTML view for printing (auto-print via JavaScript) - using unified template
            return view('pdfs.gate-pass-unified', compact('data'));

        } catch (\Exception $e) {
            Log::error('Print Gate Pass Error: ' . $e->getMessage());
            abort(500, 'Failed to generate print document');
        }
    }

    /**
     * Get Available Containers for Gate OUT
     * Returns containers that are IN yard (gate_status='IN', iscomplete=0)
     * and NOT on hold (not in hold_containers table)
     */
    public function getAvailableContainers(Request $request)
    {
        try {
            $search = $request->query('search', '');
            
            $query = "
                SELECT 
                    i.i_id,
                    i.container_no,
                    COALESCE(c.client_name, c.client_code, '-') AS client_name,
                    c.c_id AS client_id,
                    CONCAT(st.size, st.type) AS size_type,
                    st.s_id AS sizetype_id,
                    i.iso_code,
                    i.location,
                    i.plate_no,
                    i.hauler,
                    COALESCE(i.shipper, '-') AS shipper,
                    DATEDIFF(NOW(), i.date_added) AS days_in_yard
                FROM {$this->prefix}inventory i
                LEFT JOIN {$this->prefix}clients c ON c.c_id = i.client_id
                LEFT JOIN {$this->prefix}container_size_type st ON i.size_type = st.s_id
                WHERE i.gate_status = 'IN' 
                  AND i.complete = 0
                  AND c.archived = 0
                  AND NOT EXISTS (
                      SELECT 1 FROM {$this->prefix}hold_containers hc 
                      WHERE hc.container_no = i.container_no
                  )
            ";

            if (!empty($search)) {
                $query .= " AND i.container_no LIKE ?";
                $containers = DB::select($query, ['%' . $search . '%']);
            } else {
                $containers = DB::select($query);
            }

            return response()->json([
                'success' => true,
                'data' => $containers
            ]);

        } catch (\Exception $e) {
            Log::error('Get Available Containers Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch available containers'
            ], 500);
        }
    }

    /**
     * Validate Container for Gate OUT
     * Checks if container is IN yard, not on hold, and returns full details
     */
    public function validateContainer(Request $request)
    {
        try {
            $containerNo = $request->input('container_no');

            if (empty($containerNo)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container number is required'
                ], 422);
            }

            // Check if container is IN yard
            $container = DB::select("
                SELECT 
                    i.i_id,
                    i.container_no,
                    i.client_id,
                    COALESCE(c.client_name, c.client_code, '-') AS client_name,
                    i.size_type,
                    CONCAT(st.size, st.type) AS size_type_display,
                    i.iso_code,
                    i.container_status AS cnt_status,
                    cs.status AS status_name,
                    i.vessel,
                    i.voyage,
                    i.plate_no,
                    i.hauler,
                    i.hauler_driver,
                    i.license_no,
                    i.location,
                    i.load_type,
                    lt.type AS load_type_name,
                    i.chasis,
                    i.contact_no,
                    COALESCE(i.shipper, '-') AS shipper,
                    i.remarks,
                    i.origin,
                    DATEDIFF(NOW(), i.date_added) AS days_in_yard
                FROM {$this->prefix}inventory i
                LEFT JOIN {$this->prefix}clients c ON c.c_id = i.client_id
                LEFT JOIN {$this->prefix}container_size_type st ON i.size_type = st.s_id
                LEFT JOIN {$this->prefix}container_status cs ON i.container_status = cs.s_id
                LEFT JOIN {$this->prefix}load_type lt ON i.load_type = lt.l_id
                WHERE i.container_no = ? 
                  AND i.gate_status = 'IN' 
                  AND i.complete = 0
                  AND c.archived = 0
            ", [$containerNo]);

            if (empty($container)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container is not in yard or already gated out'
                ], 404);
            }

            // Check if container is on hold
            $holdCheck = DB::select(
                "SELECT notes FROM {$this->prefix}hold_containers WHERE container_no = ?",
                [$containerNo]
            );

            if (!empty($holdCheck)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container is currently on HOLD',
                    'hold_notes' => $holdCheck[0]->notes
                ], 422);
            }

            return response()->json([
                'success' => true,
                'data' => $container[0]
            ]);

        } catch (\Exception $e) {
            Log::error('Validate Container Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to validate container'
            ], 500);
        }
    }

    /**
     * Get Bookings List for autocomplete in Process Gate Out modal
     * Searches active bookings by booking number for a specific client
     * Only returns bookings that match the client AND have available slots for container size
     * Returns list of matching bookings with available slot info
     */
    public function getBookingsList(Request $request)
    {
        try {
            $key = $request->input('key', '');
            $clientId = $request->input('client_id');
            $containerSize = (string) $request->input('container_size', '');
            $containerNo = strtoupper(preg_replace('/\s+/', '', (string) $request->input('container_no', '')));

            if (empty($clientId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Client ID is required'
                ], 422);
            }

            $remainingColumn = match ($containerSize) {
                '20' => 'b.twenty_rem',
                '40' => 'b.fourty_rem',
                '45' => 'b.fourty_five_rem',
                default => null,
            };

            if (!$remainingColumn) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container size is required to find eligible bookings.'
                ], 422);
            }

            // Search bookings by book_no, filter by client_id ONLY.
            // A container-list allocation takes precedence over numeric REM:
            // when this container is listed in any active booking for the client,
            // only the booking(s) containing that container may be returned.
            // This ensures cross-client booking pollution is prevented
            // Only show bookings that are valid through today (Manila time) and
            // still have numeric or container-list capacity remaining.
            $today = now(config('app.timezone', 'Asia/Manila'))->toDateString();
            $query = "
                SELECT 
                    b.b_id,
                    b.book_no,
                    b.shipper,
                    b.client_id,
                    COALESCE(b.twenty, 0) - COALESCE(b.twenty_rem, 0) AS booked_20,
                    COALESCE(b.twenty_rem, 0) AS available_20,
                    COALESCE(b.fourty, 0) - COALESCE(b.fourty_rem, 0) AS booked_40,
                    COALESCE(b.fourty_rem, 0) AS available_40,
                    COALESCE(b.fourty_five, 0) - COALESCE(b.fourty_five_rem, 0) AS booked_45,
                    COALESCE(b.fourty_five_rem, 0) AS available_45,
                    b.expiration_date
                FROM {$this->prefix}bookings b
                WHERE b.client_id = ?
                  AND b.expiration_date >= ?
                  AND (
                      (FIND_IN_SET(?, REPLACE(UPPER(COALESCE(b.cont_list_rem, '')), ' ', '')) > 0
                       OR UPPER(COALESCE(b.cont_list_rem, '')) LIKE CONCAT('%\"', UPPER(?), '\"%'))
                      OR (
                          COALESCE({$remainingColumn}, 0) > 0
                          AND NOT EXISTS (
                              SELECT 1
                              FROM {$this->prefix}bookings listed_booking
                              WHERE listed_booking.client_id = b.client_id
                                AND listed_booking.expiration_date >= ?
                                AND (FIND_IN_SET(?, REPLACE(UPPER(COALESCE(listed_booking.cont_list_rem, '')), ' ', '')) > 0
                                     OR UPPER(COALESCE(listed_booking.cont_list_rem, '')) LIKE CONCAT('%\"', UPPER(?), '\"%'))
                          )
                      )
                  )
            ";

            $params = [$clientId, $today, $containerNo, $containerNo, $today, $containerNo, $containerNo];

            if (!empty($key)) {
                $query .= " AND b.book_no LIKE ?";
                $params[] = '%' . $key . '%';
            }

            $query .= " ORDER BY b.book_no DESC LIMIT 50";

            $bookings = DB::select($query, $params);

            return response()->json([
                'success' => true,
                'bookings' => $bookings
            ]);

        } catch (\Exception $e) {
            Log::error('Get Bookings List Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch bookings list'
            ], 500);
        }
    }

    /**
     * Get Shipper for selected booking in Process Gate Out modal
     * Validates: 1) Booking belongs to correct client, 2) Booking is active/not expired, 3) Container is in yard
     * Critical: Prevents using booking from different client
     * Returns shipper information to populate the field
     */
    public function getShipper(Request $request)
    {
        try {
            $bookingNo = $request->input('booking_no');
            $containerNo = $request->input('container_no');
            $clientId = $request->input('client_id');
            $containerSize = (string) $request->input('container_size', '');

            if (empty($bookingNo) || empty($containerNo) || empty($clientId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking No, Container No, and Client ID are required'
                ], 422);
            }

            $remainingColumn = match ($containerSize) {
                '20' => 'available_20',
                '40' => 'available_40',
                '45' => 'available_45',
                default => null,
            };

            if (!$remainingColumn) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container size is required to validate the booking.'
                ], 422);
            }

            // Get booking and verify it belongs to the client (CRITICAL SECURITY CHECK)
            // OLD SYSTEM LOGIC: Only check if booking exists and expiration_date >= today
            $booking = DB::selectOne("
                SELECT 
                    b.book_no,
                    b.shipper,
                    b.client_id,
                    c.client_name,
                    b.expiration_date,
                    COALESCE(b.twenty_rem, 0) AS available_20,
                    COALESCE(b.fourty_rem, 0) AS available_40,
                    COALESCE(b.fourty_five_rem, 0) AS available_45
                    , b.cont_list_rem
                FROM {$this->prefix}bookings b
                LEFT JOIN {$this->prefix}clients c ON c.c_id = b.client_id
                WHERE b.book_no = ? AND b.client_id = ?
            ", [$bookingNo, $clientId]);

            if (!$booking) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking not found or CLIENT MISMATCH - you can only use bookings for the selected client'
                ], 404);
            }

            $normalizedContainerNo = strtoupper(preg_replace('/\s+/', '', $containerNo));
            $remainingList = self::flattenBookingContainers($booking->cont_list_rem);
            $bookingContainsContainer = in_array($normalizedContainerNo, $remainingList, true);

            // Do not allow a numeric-REM booking to bypass a container-list
            // allocation that already identifies the booking for this container.
            $listedBookingExists = DB::selectOne("
                SELECT 1
                FROM {$this->prefix}bookings listed_booking
                WHERE listed_booking.client_id = ?
                  AND listed_booking.expiration_date >= ?
                  AND (FIND_IN_SET(?, REPLACE(UPPER(COALESCE(listed_booking.cont_list_rem, '')), ' ', '')) > 0
                       OR UPPER(COALESCE(listed_booking.cont_list_rem, '')) LIKE CONCAT('%\"', UPPER(?), '\"%'))
                LIMIT 1
            ", [$clientId, now(config('app.timezone', 'Asia/Manila'))->toDateString(), $normalizedContainerNo, $normalizedContainerNo]);

            if ($listedBookingExists && !$bookingContainsContainer) {
                return response()->json([
                    'success' => false,
                    'message' => 'This container is assigned to a container-list booking. Please use that booking.'
                ], 422);
            }

            if ((int) $booking->{$remainingColumn} <= 0) {
                if (!in_array($normalizedContainerNo, $remainingList, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Booking has no remaining allocation for this container size or container list.'
                    ], 422);
                }
            }

            // Check if booking is expired
            $today = now(config('app.timezone', 'Asia/Manila'))->toDateString();
            if ($booking->expiration_date && strtotime($booking->expiration_date) < strtotime($today)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking has expired on ' . $booking->expiration_date
                ], 422);
            }

            // Verify container exists in yard and belongs to same client
            $containerCheck = DB::selectOne("
                SELECT i.i_id, i.client_id
                FROM {$this->prefix}inventory i
                WHERE i.container_no = ? AND i.client_id = ? AND i.gate_status = 'IN' AND i.complete = 0
                LIMIT 1
            ", [$containerNo, $clientId]);

            if (!$containerCheck) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found in yard or CLIENT MISMATCH'
                ], 404);
            }

            // Double-check booking and container have same client (final validation)
            if ($booking->client_id != $clientId || $containerCheck->client_id != $clientId) {
                return response()->json([
                    'success' => false,
                    'message' => 'CLIENT MISMATCH - Booking and Container must belong to the same client'
                ], 422);
            }

            return response()->json([
                'success' => true,
                'shipper' => $booking->shipper,
                'client_name' => $booking->client_name,
                'available_slots' => [
                    '20' => $booking->available_20,
                    '40' => $booking->available_40,
                    '45' => $booking->available_45
                ],
                'remaining_container_list' => $booking->cont_list_rem,
            ]);

        } catch (\Exception $e) {
            Log::error('Get Shipper Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get shipper information'
            ], 500);
        }
    }

    /**
     * Get Pre-Inventory Data by Container Number
     * Used by React components (ProcessGateInModal) to load saved data
     */
    public function getPreInventoryData($containerNo)
    {
        try {
            $prefix = $this->prefix;
            
            $result = DB::selectOne("
                SELECT
                    p.p_id,
                    p.container_no,
                    p.client_id,
                    c.client_name,
                    CAST(COALESCE(p.size_type, 0) AS UNSIGNED) as sizetype_id,
                    p.iso_code,
                    p.cnt_class as cnt_class,
                    CAST(COALESCE(p.cnt_status, 0) AS UNSIGNED) as cnt_status,
                    p.date_mnfg,
                    p.phone_number,
                    p.remarks,
                    i.remarks as inventory_remarks,
                    p.checker_id,
                    u.full_name as checker_name
                FROM {$prefix}pre_inventory p
                LEFT JOIN {$prefix}clients c ON c.c_id = p.client_id
                LEFT JOIN {$prefix}inventory i
                    ON i.container_no = p.container_no
                   AND i.gate_status = 'IN'
                   AND i.complete = 0
                LEFT JOIN {$prefix}users u ON u.user_id = CAST(p.checker_id AS UNSIGNED)
                WHERE p.container_no = ? AND p.status = 0
                LIMIT 1
            ", [$containerNo]);

            if (!$result) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found in pre-inventory or already processed.'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $result
            ]);
        } catch (\Exception $e) {
            Log::error('Get Pre-Inventory Data Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error fetching pre-inventory data: ' . $e->getMessage()
            ], 500);
        }
    }
}
