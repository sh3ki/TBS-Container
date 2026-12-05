<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class InventoryController extends Controller
{
    public function getList(Request $request)
    {
        try {
            Log::info('InventoryController::getList called', ['request' => $request->all()]);

            $search = $request->search;
            $status = $request->status;
            $clientId = $request->client_id;
            $start = (int) ($request->start ?? 0);
            $length = (int) ($request->length ?? 50);

            $prefix = DB::getTablePrefix();
            $safeInDate = $this->sanitizeDateExpression('i.date_added');
            $safeOutDate = $this->sanitizeDateExpression('o.date_added');

            $query = "
                SELECT 
                    i.i_id,
                    i.container_no,
                    i.client_id,
                    c.client_code,
                    c.client_name,
                    st.size,
                    st.type,
                    st.description as type_desc,
                    i.class,
                    i.booking,
                    i.shipper,
                    i.vessel,
                    i.voyage,
                    i.location,
                    CASE WHEN {$safeInDate} IS NOT NULL THEN DATE({$safeInDate}) ELSE NULL END as date_in,
                    CASE WHEN {$safeInDate} IS NOT NULL THEN TIME({$safeInDate}) ELSE NULL END as time_in,
                    i.gate_status,
                    i.complete,
                    i.out_id,
                    i.remarks,
                    i.plate_no,
                    i.hauler,
                    CASE 
                        WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) THEN 1
                        ELSE 0 
                    END as is_hold,
                    CASE
                        WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no) THEN 1
                        ELSE 0
                    END as is_repo,
                    {$safeOutDate} as date_out_full,
                    CASE WHEN {$safeOutDate} IS NOT NULL THEN DATE({$safeOutDate}) ELSE NULL END as date_out,
                    CASE WHEN {$safeOutDate} IS NOT NULL THEN TIME({$safeOutDate}) ELSE NULL END as time_out,
                    in_inv.date_added as original_in_date
                FROM {$prefix}inventory i
                LEFT JOIN {$prefix}inventory o ON o.i_id = i.out_id
                LEFT JOIN {$prefix}inventory in_inv ON in_inv.out_id = i.i_id AND in_inv.gate_status = 'IN'
                LEFT JOIN {$prefix}clients c ON c.c_id = i.client_id
                LEFT JOIN {$prefix}container_size_type st ON st.s_id = i.size_type
                WHERE 1=1
            ";

            $params = [];

            if (!empty($search)) {
                $query .= " AND i.container_no LIKE :search";
                $params[':search'] = "%{$search}%";
            }

            if (!empty($status)) {
                $query .= " AND i.gate_status = :status";
                $params[':status'] = $status;
            }

            if (!empty($clientId)) {
                $query .= " AND i.client_id = :client_id";
                $params[':client_id'] = $clientId;
            }

            $countQuery = preg_replace('/SELECT\s+.*?\s+FROM/is', 'SELECT COUNT(DISTINCT i.i_id) as total FROM', $query);

            try {
                $total = DB::select($countQuery, $params)[0]->total ?? 0;
            } catch (\Exception $countException) {
                Log::error('Inventory count query failed', ['error' => $countException->getMessage()]);
                $total = 0;
            }

            $query .= " ORDER BY i.i_id DESC LIMIT {$start}, {$length}";

            $results = DB::select($query, $params);

            $data = [];
            foreach ($results as $item) {
                $daysInYard = 0;
                if ($item->gate_status === 'IN' && (int) $item->complete === 0 && !empty($item->date_in)) {
                    $dateIn = Carbon::parse($item->date_in, 'Asia/Manila')->startOfDay();
                    $today = Carbon::today('Asia/Manila');
                    $daysInYard = max(1, $dateIn->diffInDays($today) + 1);
                } elseif ($item->date_out_full && !empty($item->date_in) && !empty($item->date_out)) {
                    $dateIn = Carbon::parse($item->date_in, 'Asia/Manila')->startOfDay();
                    $dateOut = Carbon::parse($item->date_out, 'Asia/Manila')->startOfDay();
                    $daysInYard = max(1, $dateIn->diffInDays($dateOut) + 1);
                }

                $data[] = [
                    'i_id' => $item->i_id,
                    'hashed_id' => md5($item->i_id),
                    'container_no' => $item->container_no,
                    'client_code' => $item->client_code,
                    'client_name' => $item->client_name,
                    'size' => $item->size,
                    'type' => $item->type,
                    'type_desc' => $item->type_desc,
                    'container_size' => $item->size . $item->type,
                    'condition' => $item->class,
                    'booking' => $item->booking,
                    'shipper' => $item->shipper,
                    'vessel' => $item->vessel,
                    'voyage' => $item->voyage,
                    'location' => $item->location,
                    'date_in' => $item->date_in,
                    'time_in' => $item->time_in,
                    'date_out' => $item->date_out,
                    'time_out' => $item->time_out,
                    'gate_status' => $item->gate_status,
                    'status_badge' => $this->getStatusBadge($item),
                    'is_hold' => (bool) $item->is_hold,
                    'is_repo' => (bool) $item->is_repo,
                    'days_in_yard' => $daysInYard,
                    'remarks' => $item->remarks,
                    'plate_no' => $item->plate_no,
                    'hauler' => $item->hauler,
                ];
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'total' => $total,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get inventory list: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function getStatusBadge($item)
    {
        if ($item->complete == 1) {
            return ['text' => 'COMPLETE', 'color' => 'green'];
        }
        if ($item->gate_status === 'IN') {
            return ['text' => 'IN', 'color' => 'blue'];
        }
        if ($item->gate_status === 'OUT') {
            return ['text' => 'OUT', 'color' => 'orange'];
        }
        return ['text' => 'UNKNOWN', 'color' => 'gray'];
    }

    /**
     * Advanced search with multiple criteria
     * POST /api/inventory/search
     */
    public function advancedSearch(Request $request)
    {
        try {
            $prefix = DB::getTablePrefix();
            $safeInDate = $this->sanitizeDateExpression('i.date_added');
            $safeOutDate = $this->sanitizeDateExpression('o.date_added');
            
            $query = "
                SELECT 
                    i.i_id,
                    i.container_no,
                    i.client_id,
                    c.client_code,
                    c.client_name,
                    st.size,
                    st.type,
                    st.description as type_desc,
                    i.class,
                    i.booking,
                    i.shipper,
                    i.vessel,
                    i.voyage,
                    i.origin,
                    i.ex_consignee,
                    i.location,
                    i.plate_no,
                    i.hauler,
                    i.seal_no,
                    i.iso_code,
                    CASE WHEN {$safeInDate} IS NOT NULL THEN DATE({$safeInDate}) ELSE NULL END as date_in,
                    CASE WHEN {$safeInDate} IS NOT NULL THEN TIME({$safeInDate}) ELSE NULL END as time_in,
                    i.complete,
                    i.out_id,
                    i.gate_status,
                    i.remarks,
                    i.approval_notes as app_notes,
                    CASE 
                        WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) 
                        THEN 1 ELSE 0 
                    END as is_hold,
                    CASE
                        WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no)
                        THEN 1 ELSE 0
                    END as is_repo,
                    {$safeOutDate} as date_out_full,
                    CASE WHEN {$safeOutDate} IS NOT NULL THEN DATE({$safeOutDate}) ELSE NULL END as date_out,
                    CASE WHEN {$safeOutDate} IS NOT NULL THEN TIME({$safeOutDate}) ELSE NULL END as time_out,
                    in_inv.date_added as original_in_date
                FROM {$prefix}inventory i
                LEFT JOIN {$prefix}inventory o ON o.i_id = i.out_id
                LEFT JOIN {$prefix}inventory in_inv ON in_inv.out_id = i.i_id AND in_inv.gate_status = 'IN'
                LEFT JOIN {$prefix}clients c ON c.c_id = i.client_id
                LEFT JOIN {$prefix}container_size_type st ON st.s_id = i.size_type
                WHERE 1=1
            ";

            $params = [];

            // Handle gate status filter (default to Real Time Inventory)
            $gateStatusFilter = $request->input('gate_status', 'CURRENTLY');
            
            if ($gateStatusFilter === 'CURRENTLY') {
                // Real Time Inventory - only IN, not complete, and no out_id (matches legacy system)
                $query .= " AND i.gate_status = 'IN' AND i.complete = 0 AND (i.out_id IS NULL OR i.out_id = 0)";
            } elseif ($gateStatusFilter === 'IN') {
                // All IN containers
                $query .= " AND i.gate_status = 'IN'";
            } elseif ($gateStatusFilter === 'OUT') {
                // All OUT containers
                $query .= " AND i.gate_status = 'OUT'";
            } elseif ($gateStatusFilter === 'BOTH') {
                // Both IN and OUT - no additional filter needed
            }

            // Apply all search filters
            if ($request->container_no) {
                $query .= " AND i.container_no LIKE :container_no";
                $params[':container_no'] = "%{$request->container_no}%";
            }

            if ($request->client_id) {
                $query .= " AND i.client_id = :client_id";
                $params[':client_id'] = $request->client_id;
            }

            if ($request->size) {
                $query .= " AND st.size = :size";
                $params[':size'] = $request->size;
            }

            if ($request->type) {
                $query .= " AND st.type = :type";
                $params[':type'] = $request->type;
            }

            if ($request->condition) {
                $query .= " AND i.class = :condition";
                $params[':condition'] = $request->condition;
            }

            if ($request->booking) {
                $query .= " AND i.booking LIKE :booking";
                $params[':booking'] = "%{$request->booking}%";
            }

            if ($request->shipper) {
                $query .= " AND i.shipper LIKE :shipper";
                $params[':shipper'] = "%{$request->shipper}%";
            }

            if ($request->vessel) {
                $query .= " AND i.vessel LIKE :vessel";
                $params[':vessel'] = "%{$request->vessel}%";
            }

            if ($request->origin) {
                $query .= " AND i.origin LIKE :origin";
                $params[':origin'] = "%{$request->origin}%";
            }

            if ($request->hauler) {
                $query .= " AND i.hauler LIKE :hauler";
                $params[':hauler'] = "%{$request->hauler}%";
            }

            if ($request->plate_no) {
                $query .= " AND i.plate_no LIKE :plate_no";
                $params[':plate_no'] = "%{$request->plate_no}%";
            }

            if ($request->iso_code) {
                $query .= " AND i.iso_code LIKE :iso_code";
                $params[':iso_code'] = "%{$request->iso_code}%";
            }

            // Date range - Gate IN
            if ($request->date_in_from && $request->date_in_to) {
                $query .= " AND {$safeInDate} BETWEEN :date_in_from AND :date_in_to";
                $params[':date_in_from'] = $request->date_in_from;
                $params[':date_in_to'] = $request->date_in_to;
            }

            // Date range - Gate OUT
            if ($request->date_out_from && $request->date_out_to) {
                $query .= " AND {$safeOutDate} BETWEEN :date_out_from AND :date_out_to";
                $params[':date_out_from'] = $request->date_out_from;
                $params[':date_out_to'] = $request->date_out_to;
            }

            // Hold status filter
            if ($request->is_hold === 'yes') {
                $query .= " AND EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no)";
            } elseif ($request->is_hold === 'no') {
                $query .= " AND NOT EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no)";
            }

            $query .= " ORDER BY i.i_id DESC";

            $results = DB::select($query, $params);

            $data = [];
            $summaryByClient = [];
            $sizeTypeList = [];
            $appSettings = DB::table('app_settings')->where('setting_id', 1)->first();
            $docsFeeClientIds = collect(json_decode((string) ($appSettings?->docs_fee_client_ids ?? '[]'), true) ?: [])
                ->map(fn ($id): int => (int) $id)->filter()->values();
            $docsFeeClientRates = collect(json_decode((string) ($appSettings?->docs_fee_client_rates ?? '[]'), true) ?: [])
                ->keyBy(fn (array $rate): string => (string) ($rate['client_id'] ?? ''));
            $docsFeeClientIds = $docsFeeClientIds
                ->merge($docsFeeClientRates->keys()->map(fn ($id): int => (int) $id))
                ->filter()
                ->unique()
                ->values();
            
            foreach ($results as $item) {
                $daysInYard = 0;
                if ($item->date_out_full && !empty($item->date_in) && !empty($item->date_out)) {
                    $dateIn = Carbon::parse($item->date_in);
                    $dateOut = Carbon::parse($item->date_out);
                    $daysInYard = $dateIn->diffInDays($dateOut) + 1;
                } elseif ($item->gate_status === 'IN' && !empty($item->date_in)) {
                    $dateIn = Carbon::parse($item->date_in);
                    $daysInYard = $dateIn->diffInDays(Carbon::now()) + 1;
                }

                $docsFeeTotal = null;
                $feeDirection = $item->gate_status === 'IN' && (int) $item->complete === 1
                    ? 'incoming'
                    : 'outgoing';
                $feeDateIn = $item->gate_status === 'OUT' ? $item->original_in_date : $item->date_in;
                if ($docsFeeClientIds->contains((int) $item->client_id) && !empty($feeDateIn)) {
                    $sizeKey = in_array((int) $item->size, [20, 22], true) ? '20' : '40';
                    $fees = data_get(
                        $docsFeeClientRates->get((string) $item->client_id, []),
                        "{$feeDirection}.{$sizeKey}",
                        []
                    );
                    $storageDays = $feeDirection === 'incoming'
                        ? 1
                        : max(
                            1,
                            Carbon::parse($feeDateIn, 'Asia/Manila')
                                ->startOfDay()
                                ->diffInDays(
                                    $item->gate === 'OUT'
                                        ? Carbon::parse($item->date, 'Asia/Manila')->startOfDay()
                                        : Carbon::today('Asia/Manila'),
                                    false
                                ) + 1
                        );
                    $docsFeeTotal = (float) ($fees['handling_fee'] ?? 0)
                        + (float) ($fees['docs_fee'] ?? 0)
                        + ((float) ($fees['storage_fee'] ?? 0) * $storageDays);
                }

                $data[] = [
                    'i_id' => $item->i_id,
                    'hashed_id' => md5($item->i_id),
                    'container_no' => $item->container_no,
                    'client_code' => $item->client_code,
                    'client_name' => $item->client_name,
                    'size' => $item->size,
                    'type' => $item->type,
                    'type_desc' => $item->type_desc,
                    'container_size' => $item->size . $item->type,
                    'condition' => $item->class,
                    'booking' => $item->booking,
                    'shipper' => $item->shipper,
                    'vessel' => $item->vessel,
                    'voyage' => $item->voyage,
                    'origin' => $item->origin,
                    'ex_consignee' => $item->ex_consignee,
                    'location' => $item->location,
                    'plate_no' => $item->plate_no,
                    'hauler' => $item->hauler,
                    'seal_no' => $item->seal_no,
                    'iso_code' => $item->iso_code,
                    'date_in' => $item->date_in,
                    'time_in' => $item->time_in,
                    'date_out' => $item->date_out,
                    'time_out' => $item->time_out,
                    'gate_status' => $item->gate_status,
                    'status_badge' => $this->getStatusBadge($item),
                    'is_hold' => (bool) $item->is_hold,
                    'is_repo' => (bool) $item->is_repo,
                    'days_in_yard' => $daysInYard,
                    'docs_fee_total' => $docsFeeTotal,
                    'remarks' => $item->remarks,
                    'app_notes' => $item->app_notes ?? '',
                ];
                
                // Build summary report data
                $clientDisplay = $item->client_code ?: $item->client_name;
                $sizeType = $item->size . $item->type;
                
                if (!empty($sizeType) && !empty($clientDisplay)) {
                    // Track unique size types
                    if (!in_array($sizeType, $sizeTypeList)) {
                        $sizeTypeList[] = $sizeType;
                    }
                    
                    // Initialize client entry if not exists
                    if (!isset($summaryByClient[$clientDisplay])) {
                        $summaryByClient[$clientDisplay] = [];
                    }
                    
                    // Initialize size type count if not exists
                    if (!isset($summaryByClient[$clientDisplay][$sizeType])) {
                        $summaryByClient[$clientDisplay][$sizeType] = 0;
                    }
                    
                    // Increment count
                    $summaryByClient[$clientDisplay][$sizeType]++;
                }
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'total' => count($data),
                'summary' => [
                    'by_client' => $summaryByClient,
                    'size_types' => $sizeTypeList,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to search inventory: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get container details
     * GET /api/inventory/{hashedId}
     */
    public function getDetails($hashedId)
    {
        try {
            $prefix = DB::getTablePrefix();
            
            // Check if it's a numeric ID or hashed ID
            $isNumeric = is_numeric($hashedId);
            
            $inventory = DB::selectOne("
                SELECT 
                    i.*,
                    c.client_code,
                    c.client_name,
                    st.size,
                    st.type,
                    st.description as type_desc,
                    CASE
                        WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) THEN 'HLD'
                        WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no) THEN 'REPO'
                        ELSE cs.status
                    END as container_status_name,
                    lt.type as load_type_name,
                    o.date_added as date_out_full,
                    CASE 
                        WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) 
                        THEN 1 ELSE 0 
                    END as is_hold
                    ,CASE
                        WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no)
                        THEN 1 ELSE 0
                    END as is_repo
                FROM {$prefix}inventory i
                LEFT JOIN {$prefix}inventory o ON o.i_id = i.out_id
                LEFT JOIN {$prefix}clients c ON c.c_id = i.client_id
                LEFT JOIN {$prefix}container_size_type st ON st.s_id = i.size_type
                LEFT JOIN {$prefix}container_status cs ON cs.s_id = i.container_status
                LEFT JOIN {$prefix}load_type lt ON lt.l_id = i.load_type
                WHERE " . ($isNumeric ? "i.i_id = ?" : "MD5(i.i_id) = ?") . "
            ", [$hashedId]);

            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            // Calculate days in yard
            $daysInYard = 0;
            if ($inventory->gate_status === 'IN' && (int) $inventory->complete === 0) {
                $dateIn = Carbon::parse($inventory->date_added, 'Asia/Manila')->startOfDay();
                $today = Carbon::today('Asia/Manila');
                $daysInYard = max(1, $dateIn->diffInDays($today) + 1);
            } elseif ($inventory->date_out_full) {
                $dateIn = Carbon::parse($inventory->date_added, 'Asia/Manila')->startOfDay();
                $dateOut = Carbon::parse($inventory->date_out_full, 'Asia/Manila')->startOfDay();
                $daysInYard = max(1, $dateIn->diffInDays($dateOut) + 1);
            }

            // Get hold details if on hold
            $holdDetails = null;
            if ($inventory->is_hold) {
                $holdDetails = DB::selectOne("
                    SELECT notes, date_added 
                    FROM {$prefix}hold_containers 
                    WHERE container_no = ?
                    ORDER BY h_id DESC LIMIT 1
                ", [$inventory->container_no]);
            }

            $repoDetails = DB::selectOne("
                SELECT notes, date_added
                FROM {$prefix}repo_containers
                WHERE container_no = ?
                ORDER BY r_id DESC LIMIT 1
            ", [$inventory->container_no]);

            // Image discovery is intentionally deferred to /api/inventory/images.
            // The details request must be able to open the modal without scanning
            // the filesystem first.
            $images = [];

            return response()->json([
                'success' => true,
                'data' => [
                    'i_id' => $inventory->i_id,
                    'hashed_id' => md5($inventory->i_id),
                    'container_no' => $inventory->container_no,
                    'client_id' => $inventory->client_id,
                    'client_code' => $inventory->client_code,
                    'client_name' => $inventory->client_name,
                    'size' => $inventory->size,
                    'type' => $inventory->type,
                    'type_desc' => $inventory->type_desc,
                    'container_size' => $inventory->size . $inventory->type,
                    'size_type_id' => $inventory->size_type,
                    'container_status' => $inventory->container_status_name,
                    'container_status_id' => (bool) $inventory->is_hold ? 4 : ((bool) $inventory->is_repo ? 8 : $inventory->container_status),
                    'condition' => $inventory->class,
                    'load_type' => $inventory->load_type_name,
                    'load_type_id' => $inventory->load_type,
                    'iso_code' => $inventory->iso_code,
                    'vessel' => $inventory->vessel,
                    'voyage' => $inventory->voyage,
                    'origin' => $inventory->origin,
                    'ex_consignee' => $inventory->ex_consignee,
                    'plate_no' => $inventory->plate_no,
                    'hauler' => $inventory->hauler,
                    'hauler_driver' => $inventory->hauler_driver,
                    'license_no' => $inventory->license_no,
                    'location' => $inventory->location,
                    'chasis' => $inventory->chasis,
                    'booking' => $inventory->booking,
                    'shipper' => $inventory->shipper,
                    'seal_no' => $inventory->seal_no,
                    'date_manufactured' => $inventory->date_manufactured,
                    'date_added' => $inventory->date_added,
                    'date_in' => Carbon::parse($inventory->date_added)->format('Y-m-d'),
                    'time_in' => Carbon::parse($inventory->date_added)->format('H:i:s'),
                    'date_out' => $inventory->date_out_full ? Carbon::parse($inventory->date_out_full)->format('Y-m-d') : null,
                    'time_out' => $inventory->date_out_full ? Carbon::parse($inventory->date_out_full)->format('H:i:s') : null,
                    'gate_status' => $inventory->gate_status,
                    'complete' => $inventory->complete,
                    'is_hold' => (bool) $inventory->is_hold,
                    'is_repo' => (bool) $inventory->is_repo,
                    'hold_details' => $holdDetails,
                    'repo_details' => $repoDetails,
                    'days_in_yard' => $daysInYard,
                    'remarks' => $inventory->remarks,
                    'approval_notes' => $inventory->approval_notes,
                    'approval_date' => $inventory->approval_date,
                    'contact_no' => $inventory->contact_no,
                    'bill_of_lading' => $inventory->bill_of_lading,
                    // Images: look for files under public/container_pics/{MM-DD-YYYY}/{in|out}/{container_no}/
                    'images' => $images,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get container details: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * List images for one inventory record.
     *
     * Image folders are keyed by the record date, gate direction, and
     * container number: container_pics/{MM-DD-YYYY}/{in|out}/{container_no}/
     */
    public function listContainerImages(Request $request)
    {
        $containerNo = strtoupper(trim((string) $request->query('container_no', '')));
        $gateStatus = strtolower(trim((string) $request->query('gate_status', '')));
        $date = trim((string) $request->query('date', ''));

        if ($containerNo === '' || ! in_array($gateStatus, ['in', 'out'], true) || $date === '') {
            return response()->json([
                'success' => false,
                'message' => 'Date, gate status, and container number are required.',
            ], 422);
        }

        try {
            $dateFolder = $this->normalizeContainerImageDate($date);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid image date.',
            ], 422);
        }

        $directory = $this->containerImageDirectory($dateFolder, $gateStatus, $containerNo);
        if (! File::isDirectory($directory)) {
            return response()->json(['success' => true, 'data' => []]);
        }

        // Read only the exact container directory; never scan all image folders.
        $images = collect(File::files($directory))
            ->filter(fn ($file) => $this->isContainerImageFile($file->getFilename()))
            ->sortBy(fn ($file) => $file->getFilename(), SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->map(function ($file) use ($dateFolder, $gateStatus, $containerNo) {
                $relativePath = 'container_pics/' . $dateFolder . '/' . $gateStatus . '/' . $containerNo . '/' . $file->getFilename();

                return [
                    'name' => $file->getFilename(),
                    'relative_path' => $relativePath,
                    'url' => url('/api/inventory/images/file?path=' . rawurlencode($relativePath)),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $images,
        ]);
    }

    /**
     * Serve one image from the public container image tree.
     */
    public function viewContainerImageFile(Request $request)
    {
        $relativePath = trim((string) $request->query('path', ''), '/');
        if ($relativePath === '' || str_contains($relativePath, '..') || str_contains($relativePath, "\0")) {
            return response()->json(['success' => false, 'message' => 'Invalid file path.'], 422);
        }

        if (! str_starts_with($relativePath, 'container_pics/')) {
            return response()->json(['success' => false, 'message' => 'Invalid file path.'], 422);
        }

        $baseDirectory = realpath(public_path('container_pics'));
        $fullPath = realpath(public_path($relativePath));
        if (! $baseDirectory || ! $fullPath || ! str_starts_with($fullPath, $baseDirectory . DIRECTORY_SEPARATOR)
            || ! File::isFile($fullPath) || ! $this->isContainerImageFile(basename($fullPath))) {
            return response()->json(['success' => false, 'message' => 'File not found.'], 404);
        }

        return response()->file($fullPath);
    }

    /**
     * Update inventory record
     * PUT /api/inventory/{id}
     */
    public function update(Request $request, $id)
    {
        try {
            $request->validate([
                'approval_notes' => ['nullable', 'string', 'max:300'],
                'shipper' => ['sometimes', 'nullable', 'string', 'max:75'],
            ]);

            $prefix = DB::getTablePrefix();
            
            // Prefer the indexed numeric primary key. Keep the hash fallback for
            // older callers, but do not apply MD5() when a numeric ID is supplied.
            $isNumeric = is_numeric($id);
            $oldInventory = DB::selectOne(
                "SELECT * FROM {$prefix}inventory WHERE " . ($isNumeric ? "i_id = ?" : "MD5(i_id) = ?"),
                [$id]
            );
            
            if (!$oldInventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            // Build update dynamically and track changes
            $updateFields = [];
            $params = [];
            $changes = [];

            $allowedFields = [
                'container_no', 'client_id', 'size_type', 'container_status', 'class',
                'booking', 'shipper', 'vessel', 'voyage', 'location', 'remarks',
                'plate_no', 'hauler', 'gate_status', 'origin', 'ex_consignee',
                'iso_code', 'hauler_driver', 'license_no', 'chasis', 'seal_no',
                'date_manufactured', 'approval_notes', 'contact_no', 'bill_of_lading'
            ];

            foreach ($allowedFields as $field) {
                if ($request->has($field)) {
                    $newValue = $request->input($field);
                    $oldValue = $oldInventory->$field ?? null;
                    
                    if ($oldValue != $newValue) {
                        $updateFields[] = "{$field} = :{$field}";
                        $params[":{$field}"] = $newValue;
                        $changes[] = str_replace('_', ' ', $field) . ' from "' . ($oldValue ?? 'empty') . '" to "' . ($newValue ?? 'empty') . '"';
                    }
                }
            }

            // Editing an unapproved container with approval notes is equivalent
            // to approving it. Record the approval timestamp automatically.
            $oldApprovalNotes = trim((string) ($oldInventory->approval_notes ?? ''));
            $newApprovalNotes = trim((string) ($request->input('approval_notes') ?? ''));
            $approvalDate = $oldInventory->approval_date;
            if ($oldApprovalNotes === '' && $newApprovalNotes !== '') {
                $approvalDate = now();
                $updateFields[] = 'approval_date = :approval_date';
                $params[':approval_date'] = $approvalDate;
                $changes[] = 'approval date set to "' . $approvalDate . '"';
            }

            if (count($updateFields) === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No fields to update',
                ], 422);
            }

            $params[':i_id'] = $oldInventory->i_id;

            $sql = "UPDATE {$prefix}inventory SET " . implode(', ', $updateFields) . " WHERE i_id = :i_id";
            
            DB::update($sql, $params);

            // Log audit - EDIT action with detailed changes
            if (count($changes) > 0) {
                $description = '[INVENTORY] Updated container "' . $oldInventory->container_no . '": ' . implode(', ', $changes);
                
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => $description,
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => $request->ip(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Container updated successfully',
                'data' => [
                    'approval_date' => $approvalDate,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update container: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete inventory record
     * DELETE /api/inventory/{hashedId}
     */
    public function delete($hashedId)
    {
        try {
            $prefix = DB::getTablePrefix();
            
            // Check if it's a numeric ID or hashed ID
            $isNumeric = is_numeric($hashedId);
            
            $inventory = DB::selectOne(
                "SELECT * FROM {$prefix}inventory WHERE " . ($isNumeric ? "i_id = ?" : "MD5(i_id) = ?"),
                [$hashedId]
            );
            
            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            DB::delete("DELETE FROM {$prefix}inventory WHERE i_id = ?", [$inventory->i_id]);

            // Log audit - DELETE action
            DB::table('audit_logs')->insert([
                'action' => 'DELETE',
                'description' => '[INVENTORY] Deleted container "' . $inventory->container_no . '" (ID: ' . $inventory->i_id . ')',
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Container deleted successfully',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete container: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete inventory record by ID
     * DELETE /api/inventory/{id}
     */
    public function deleteById($id)
    {
        try {
            $prefix = DB::getTablePrefix();
            
            $inventory = DB::selectOne("SELECT * FROM {$prefix}inventory WHERE i_id = ?", [$id]);
            
            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            DB::delete("DELETE FROM {$prefix}inventory WHERE i_id = ?", [$id]);

            // Log audit - DELETE action
            DB::table('audit_logs')->insert([
                'action' => 'DELETE',
                'description' => '[INVENTORY] Deleted container "' . $inventory->container_no . '" (ID: ' . $id . ')',
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Container deleted successfully',
            ]);

        } catch (\Exception $e) {
            Log::error('Delete inventory failed', [
                'error' => $e->getMessage(),
                'id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete container: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Hold container
     * POST /api/inventory/{id}/hold
     */
    public function bulkHoldContainers(Request $request)
    {
        $request->validate([
            'container_numbers' => ['required', 'array', 'min:1', 'max:500'],
            'container_numbers.*' => ['required', 'string'],
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        $containerNumbers = collect($request->input('container_numbers'))
            ->map(fn ($number) => strtoupper(trim((string) $number)))
            ->filter()
            ->unique()
            ->values();

        $invalid = $containerNumbers
            ->filter(fn ($number) => ! preg_match('/^[A-Z0-9]{11}$/', $number))
            ->values()
            ->all();

        if (count($invalid) > 0 || $containerNumbers->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Each container number must contain exactly 11 letters or numbers.',
                'invalid' => $invalid,
            ], 422);
        }

        try {
            $held = [];
            $alreadyHeld = [];

            // Bulk hold is limited to real-time inventory: containers must be
            // currently in the yard and not completed/gated out.
            $realTimeInventory = DB::table('inventory')
                ->whereIn('container_no', $containerNumbers->all())
                ->where('gate_status', 'IN')
                ->where('complete', 0)
                ->get(['i_id', 'container_no']);
            $realTimeNumbers = $realTimeInventory->pluck('container_no');
            $notInYard = $containerNumbers->diff($realTimeNumbers)->values()->all();

            if (count($notInYard) > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Some containers are not in Real Time Inventory.',
                    'not_in_yard' => $notInYard,
                ], 422);
            }

            DB::transaction(function () use ($containerNumbers, $request, &$held, &$alreadyHeld) {
                $inventory = DB::table('inventory')
                    ->whereIn('container_no', $containerNumbers->all())
                    ->lockForUpdate()
                    ->get(['i_id', 'container_no']);

                $inventoryByContainer = $inventory->keyBy('container_no');

                foreach ($containerNumbers as $containerNumber) {
                    $record = $inventoryByContainer->get($containerNumber);
                    if (! $record) {
                        throw new \RuntimeException('Container not found: ' . $containerNumber);
                    }

                    $existingHold = DB::table('hold_containers')
                        ->where('container_no', $record->container_no)
                        ->exists();

                    if ($existingHold) {
                        $alreadyHeld[] = $containerNumber;
                        continue;
                    }

                    DB::table('hold_containers')->insert([
                        'container_no' => $record->container_no,
                        'notes' => trim($request->input('notes')),
                        'date_added' => now(),
                    ]);

                    DB::table('inventory')
                        ->where('i_id', $record->i_id)
                        ->update(['container_status' => 4]);

                    $held[] = $containerNumber;
                }
            });

            if ($held) {
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => '[INVENTORY] Bulk hold containers: ' . implode(', ', $held),
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => $request->ip(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => count($held) . ' container(s) placed on hold.',
                'held' => $held,
                'already_held' => $alreadyHeld,
            ]);
        } catch (\Throwable $e) {
            Log::error('Bulk hold containers failed', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to hold containers: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk release containers from hold.
     * POST /api/inventory/bulk-unhold
     */
    public function bulkUnholdContainers(Request $request)
    {
        $request->validate([
            'container_numbers' => ['required', 'array', 'min:1', 'max:500'],
            'container_numbers.*' => ['required', 'string'],
        ]);

        $containerNumbers = collect($request->input('container_numbers'))
            ->map(fn ($number) => strtoupper(trim((string) $number)))
            ->filter()
            ->unique()
            ->values();

        $invalid = $containerNumbers
            ->filter(fn ($number) => ! preg_match('/^[A-Z0-9]{11}$/', $number))
            ->values()
            ->all();

        if (count($invalid) > 0 || $containerNumbers->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Each container number must contain exactly 11 letters or numbers.',
                'invalid' => $invalid,
            ], 422);
        }

        try {
            $heldNumbers = DB::table('hold_containers')->whereIn('container_no', $containerNumbers->all())->pluck('container_no');
            $notOnHold = $containerNumbers->diff($heldNumbers)->values()->all();

            if ($notOnHold) {
                return response()->json([
                    'success' => false,
                    'message' => 'Some containers are not in hold containers.',
                    'not_on_hold' => $notOnHold,
                ], 422);
            }

            $unheld = [];
            $alreadyUnheld = [];

            DB::transaction(function () use ($containerNumbers, $request, &$unheld, &$alreadyUnheld) {
                $inventory = DB::table('inventory')
                    ->whereIn('container_no', $containerNumbers->all())
                    ->where('gate_status', 'IN')
                    ->where('complete', 0)
                    ->lockForUpdate()
                    ->get(['i_id', 'container_no']);
                $inventoryByContainer = $inventory->keyBy('container_no');

                foreach ($containerNumbers as $containerNumber) {
                    $record = $inventoryByContainer->get($containerNumber);
                    if (! $record) {
                        throw new \RuntimeException('Container is no longer in Real Time Inventory: ' . $containerNumber);
                    }

                    $deleted = DB::table('hold_containers')
                        ->where('container_no', $record->container_no)
                        ->delete();

                    $isRepo = DB::table('repo_containers')->where('container_no', $record->container_no)->exists();
                    DB::table('inventory')->where('i_id', $record->i_id)->update(['container_status' => $isRepo ? 8 : 1]);

                    if ($deleted === 0) {
                        $alreadyUnheld[] = $containerNumber;
                        continue;
                    }

                    $unheld[] = $containerNumber;
                }
            });

            if ($unheld) {
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => '[INVENTORY] Bulk unhold containers: ' . implode(', ', $unheld),
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => $request->ip(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => count($unheld) . ' container(s) released from hold.',
                'unheld' => $unheld,
                'already_unheld' => $alreadyUnheld,
            ]);
        } catch (\Throwable $e) {
            Log::error('Bulk unhold containers failed', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to release containers from hold: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk add/remove repo membership.
     * POST /api/inventory/bulk-repo
     */
    public function bulkRepoContainers(Request $request)
    {
        $request->validate([
            'container_numbers' => ['required', 'array', 'min:1', 'max:500'],
            'container_numbers.*' => ['required', 'string'],
            'action' => ['required', 'in:add,remove'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $numbers = collect($request->input('container_numbers'))
            ->map(fn ($number) => strtoupper(trim((string) $number)))->filter()->unique()->values();
        $invalid = $numbers->filter(fn ($number) => ! preg_match('/^[A-Z0-9]{11}$/', $number))->values()->all();
        if ($invalid || $numbers->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Each container number must contain exactly 11 letters or numbers.', 'invalid' => $invalid], 422);
        }
        if ($request->input('action') === 'add' && !trim((string) $request->input('notes', ''))) {
            return response()->json(['success' => false, 'message' => 'Repo notes are required.'], 422);
        }

        $realTimeNumbers = DB::table('inventory')
            ->whereIn('container_no', $numbers->all())
            ->where('gate_status', 'IN')
            ->where('complete', 0)
            ->pluck('container_no');
        $notInYard = $numbers->diff($realTimeNumbers)->values()->all();
        if ($notInYard) {
            return response()->json([
                'success' => false,
                'message' => 'Some containers are not in Real Time Inventory.',
                'not_in_yard' => $notInYard,
            ], 422);
        }

        try {
            $repo = $request->input('action') === 'add';
            $completed = [];
            $alreadyRepo = [];
            $alreadyNotRepo = [];
            DB::transaction(function () use ($numbers, $request, $repo, &$completed, &$alreadyRepo, &$alreadyNotRepo) {
                $inventory = DB::table('inventory')->whereIn('container_no', $numbers->all())
                    ->where('gate_status', 'IN')->where('complete', 0)->lockForUpdate()->get(['i_id', 'container_no']);
                $byNumber = $inventory->keyBy('container_no');
                foreach ($numbers as $number) {
                    $record = $byNumber->get($number);
                    if (!$record) {
                        if ($repo) {
                            $alreadyRepo[] = $number;
                        } else {
                            $alreadyNotRepo[] = $number;
                        }
                        continue;
                    }
                    $exists = DB::table('repo_containers')->where('container_no', $number)->exists();
                    if ($repo && $exists) { $alreadyRepo[] = $number; continue; }
                    if (!$repo && !$exists) { $alreadyNotRepo[] = $number; continue; }
                    $isHold = DB::table('hold_containers')->where('container_no', $number)->exists();
                    if ($repo) {
                        DB::table('repo_containers')->insert(['container_no' => $number, 'date_added' => now(), 'notes' => trim($request->input('notes'))]);
                        $status = $isHold ? 4 : 8;
                        $description = '[INVENTORY] Updated container "' . $number . '" to repo (status -> ' . ($isHold ? 'HLD' : 'REPO') . ')';
                    } else {
                        DB::table('repo_containers')->where('container_no', $number)->delete();
                        $status = $isHold ? 4 : 1;
                        $description = '[INVENTORY] Removed container "' . $number . '" from repo (status -> ' . ($isHold ? 'HLD' : 'AVL') . ')';
                    }
                    DB::table('inventory')->where('i_id', $record->i_id)->update(['container_status' => $status]);
                    $completed[] = $number;
                }
            });
            if ($completed) {
                DB::table('audit_logs')->insert([
                    'action' => 'EDIT',
                    'description' => '[INVENTORY] Bulk ' . ($repo ? 'update to repo containers: ' : 'remove from repo containers: ') . implode(', ', $completed),
                    'user_id' => auth()->user()->user_id ?? null,
                    'date_added' => now(),
                    'ip_address' => $request->ip(),
                ]);
            }
            return response()->json([
                'success' => true,
                'message' => count($completed) . ' container(s) processed.',
                'completed' => $completed,
                'already_repo' => $alreadyRepo,
                'already_not_repo' => $alreadyNotRepo,
            ]);
        } catch (\Throwable $e) {
            Log::error('Bulk repo containers failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Failed to process repo containers: ' . $e->getMessage()], 500);
        }
    }

    public function holdContainer(Request $request, $id)
    {
        try {
            $request->validate([
                'notes' => 'required|string',
            ]);

            $prefix = DB::getTablePrefix();
            
            $inventory = DB::selectOne(
                "SELECT i_id, container_no FROM {$prefix}inventory WHERE i_id = ? AND complete = 0",
                [$id]
            );
            
            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            $existingHold = DB::selectOne(
                "SELECT * FROM {$prefix}hold_containers WHERE container_no = ?",
                [$inventory->container_no]
            );
            
            if ($existingHold) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container is already on hold',
                ], 422);
            }

            DB::insert(
                "INSERT INTO {$prefix}hold_containers (container_no, notes, date_added) 
                VALUES (?, ?, NOW())",
                [$inventory->container_no, $request->notes]
            );

            // Update container status to HLD (4)
            DB::update(
                "UPDATE {$prefix}inventory SET container_status = ? WHERE i_id = ?",
                [4, $inventory->i_id]
            );

            // Log audit - EDIT action for placing on hold
            DB::table('audit_logs')->insert([
                'action' => 'EDIT',
                'description' => '[INVENTORY] Placed container "' . $inventory->container_no . '" on hold (status -> HLD) with notes: ' . $request->notes,
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => $request->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Container placed on hold',
            ]);

        } catch (\Exception $e) {
            Log::error('Hold container failed', [
                'error' => $e->getMessage(),
                'id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to hold container: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Release container from hold
     * POST /api/inventory/{id}/unhold
     */
    public function unholdContainer($id)
    {
        try {
            $prefix = DB::getTablePrefix();
            
            $inventory = DB::selectOne(
                "SELECT i_id, container_no FROM {$prefix}inventory WHERE i_id = ? AND complete = 0",
                [$id]
            );
            
            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            DB::delete(
                "DELETE FROM {$prefix}hold_containers WHERE container_no = ?",
                [$inventory->container_no]
            );

            $isRepo = DB::selectOne(
                "SELECT r_id FROM {$prefix}repo_containers WHERE container_no = ? LIMIT 1",
                [$inventory->container_no]
            ) !== null;
            $newStatus = $isRepo ? 8 : 1;

            // Restore REPO when repo membership remains; otherwise restore AVL.
            DB::update(
                "UPDATE {$prefix}inventory SET container_status = ? WHERE i_id = ?",
                [$newStatus, $inventory->i_id]
            );

            // Log audit - EDIT action for removing from hold
            DB::table('audit_logs')->insert([
                'action' => 'EDIT',
                'description' => '[INVENTORY] Removed container "' . $inventory->container_no . '" from hold (status -> ' . ($isRepo ? 'REPO' : 'AVL') . ')',
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Container released from hold',
                'container_status_id' => $newStatus,
                'is_repo' => $isRepo,
            ]);

        } catch (\Exception $e) {
            Log::error('Unhold container failed', [
                'error' => $e->getMessage(),
                'id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to release container: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Toggle repo membership and synchronize the inventory status.
     * POST /api/inventory/{id}/toggle-repo
     */
    public function toggleRepoStatus(Request $request, $id)
    {
        try {
            $prefix = DB::getTablePrefix();
            
            $inventory = DB::selectOne(
                "SELECT i_id, container_no, container_status FROM {$prefix}inventory WHERE i_id = ? AND complete = 0",
                [$id]
            );
            
            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            $repo = DB::selectOne(
                "SELECT r_id FROM {$prefix}repo_containers WHERE container_no = ? LIMIT 1",
                [$inventory->container_no]
            );
            $isRepo = $repo !== null;
            $isHold = DB::selectOne(
                "SELECT h_id FROM {$prefix}hold_containers WHERE container_no = ? LIMIT 1",
                [$inventory->container_no]
            ) !== null;
            $repoNotes = trim((string) $request->input('notes', ''));

            if (!$isRepo && $repoNotes === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Repo notes are required',
                ], 422);
            }

            if ($isRepo) {
                DB::delete("DELETE FROM {$prefix}repo_containers WHERE container_no = ?", [$inventory->container_no]);
                if (!$isHold) {
                    DB::update("UPDATE {$prefix}inventory SET container_status = ? WHERE i_id = ?", [1, $id]);
                }
                $newStatusText = 'Available';
                $description = '[INVENTORY] Removed container "' . $inventory->container_no . '" from repo'
                    . ($isHold ? ' (HLD status preserved)' : ' (status -> AVL)');
            } else {
                DB::insert(
                    "INSERT INTO {$prefix}repo_containers (container_no, date_added, notes) VALUES (?, NOW(), ?)",
                    [$inventory->container_no, $repoNotes]
                );
                if (!$isHold) {
                    DB::update("UPDATE {$prefix}inventory SET container_status = ? WHERE i_id = ?", [8, $id]);
                }
                $newStatusText = 'Repo';
                $description = '[INVENTORY] Updated container "' . $inventory->container_no . '" to repo'
                    . ($isHold ? ' (HLD status preserved)' : ' (status -> REPO)');
            }

            // Log audit - EDIT action for status change
            DB::table('audit_logs')->insert([
                'action' => 'EDIT',
                'description' => $description,
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => request()->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => "Container updated to {$newStatusText}",
                'is_repo' => !$isRepo,
                'container_status_id' => $isHold ? 4 : ($isRepo ? 1 : 8),
            ]);

        } catch (\Exception $e) {
            Log::error('Toggle repo status failed', [
                'error' => $e->getMessage(),
                'id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to update container status: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Export inventory to CSV
     * POST /api/inventory/export
     */
    public function exportToExcel(Request $request)
    {
        try {
            $prefix = DB::getTablePrefix();
            $safeInDate = $this->sanitizeDateExpression('i.date_added');
            $safeOutDate = $this->sanitizeDateExpression('o.date_added');
            
            $query = "
                SELECT 
                    i.container_no,
                    c.client_code,
                    c.client_name,
                    CONCAT(st.size, st.type) as container_size,
                    i.class as condition,
                    i.booking,
                    i.shipper,
                    i.vessel,
                    i.voyage,
                    CASE WHEN {$safeInDate} IS NOT NULL THEN DATE({$safeInDate}) ELSE NULL END as date_in,
                    CASE WHEN {$safeInDate} IS NOT NULL THEN TIME({$safeInDate}) ELSE NULL END as time_in,
                    CASE WHEN {$safeOutDate} IS NOT NULL THEN DATE({$safeOutDate}) ELSE NULL END as date_out,
                    CASE WHEN {$safeOutDate} IS NOT NULL THEN TIME({$safeOutDate}) ELSE NULL END as time_out,
                    i.location,
                    i.gate_status,
                    CASE 
                        WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) 
                        THEN 'HOLD' ELSE '' 
                    END as hold_status,
                    i.remarks
                FROM {$prefix}inventory i
                LEFT JOIN {$prefix}inventory o ON o.i_id = i.out_id
                LEFT JOIN {$prefix}clients c ON c.c_id = i.client_id
                LEFT JOIN {$prefix}container_size_type st ON st.s_id = i.size_type
                WHERE 1=1
            ";

            $params = [];

            if ($request->search) {
                $query .= " AND i.container_no LIKE :search";
                $params[':search'] = "%{$request->search}%";
            }

            if ($request->status) {
                $query .= " AND i.gate_status = :status";
                $params[':status'] = $request->status;
            }

            if ($request->client_id) {
                $query .= " AND i.client_id = :client_id";
                $params[':client_id'] = $request->client_id;
            }

            $query .= " ORDER BY i.i_id DESC LIMIT 5000";

            $results = DB::select($query, $params);

            $csv = "Container No,Client Code,Client Name,Size,Condition,Booking,Shipper,Vessel,Voyage,Date In,Time In,Date Out,Time Out,Location,Status,Hold,Remarks\n";
            
            foreach ($results as $row) {
                $csv .= implode(',', [
                    '"' . $row->container_no . '"',
                    '"' . ($row->client_code ?? '') . '"',
                    '"' . ($row->client_name ?? '') . '"',
                    '"' . ($row->container_size ?? '') . '"',
                    '"' . ($row->condition ?? '') . '"',
                    '"' . ($row->booking ?? '') . '"',
                    '"' . ($row->shipper ?? '') . '"',
                    '"' . ($row->vessel ?? '') . '"',
                    '"' . ($row->voyage ?? '') . '"',
                    '"' . $row->date_in . '"',
                    '"' . $row->time_in . '"',
                    '"' . ($row->date_out ?? '---') . '"',
                    '"' . ($row->time_out ?? '---') . '"',
                    '"' . ($row->location ?? '') . '"',
                    '"' . $row->gate_status . '"',
                    '"' . $row->hold_status . '"',
                    '"' . str_replace('"', '""', $row->remarks ?? '') . '"',
                ]) . "\n";
            }

            return response($csv, 200)
                ->header('Content-Type', 'text/csv')
                ->header('Content-Disposition', 'attachment; filename="inventory_export_' . date('Y-m-d_His') . '.csv"');

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to export: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get clients for dropdown
     * GET /api/inventory/clients
     */
    public function getClients()
    {
        try {
            $clients = Cache::remember('inventory.lookup.clients.v1', 3600, fn () => DB::select("
                SELECT c_id, client_code, client_name 
                FROM " . DB::getTablePrefix() . "clients 
                WHERE archived = 0 
                ORDER BY client_name ASC
            "));

            return response()->json(['success' => true, 'data' => $clients]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get sizes for dropdown
     * GET /api/inventory/sizes
     */
    public function getSizes()
    {
        try {
            $sizes = DB::select("
                SELECT DISTINCT size 
                FROM " . DB::getTablePrefix() . "container_size_type 
                WHERE archived IS NULL OR archived = 0
                ORDER BY size ASC
            ");

            return response()->json(['success' => true, 'data' => $sizes]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get types for dropdown
     * GET /api/inventory/types
     */
    public function getTypes()
    {
        try {
            $types = DB::select("
                SELECT DISTINCT type, description 
                FROM " . DB::getTablePrefix() . "container_size_type 
                WHERE archived IS NULL OR archived = 0
                ORDER BY type ASC
            ");

            return response()->json(['success' => true, 'data' => $types]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get size/type combinations
     * GET /api/inventory/size-types
     */
    public function getSizeTypes()
    {
        try {
            $sizeTypes = Cache::remember('inventory.lookup.size_types.v1', 3600, fn () => DB::select("
                SELECT s_id, size, type, description 
                FROM " . DB::getTablePrefix() . "container_size_type 
                WHERE archived IS NULL OR archived = 0
                ORDER BY size ASC, type ASC
            "));

            return response()->json(['success' => true, 'data' => $sizeTypes]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get container statuses
     * GET /api/inventory/statuses
     */
    public function getStatuses()
    {
        try {
            $statuses = DB::select("
                SELECT s_id, status
                FROM " . DB::getTablePrefix() . "container_status 
                ORDER BY status ASC
            ");

            return response()->json(['success' => true, 'data' => $statuses]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get load types
     * GET /api/inventory/load-types
     */
    public function getLoadTypes()
    {
        try {
            $loadTypes = DB::select("
                SELECT l_id, type 
                FROM " . DB::getTablePrefix() . "load_type 
                ORDER BY type ASC
            ");

            return response()->json(['success' => true, 'data' => $loadTypes]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get sizes and types for dropdown
     * GET /api/inventory/sizes-types
     */
    public function getSizesAndTypes()
    {
        try {
            $sizes = DB::select("
                SELECT DISTINCT size 
                FROM " . DB::getTablePrefix() . "container_size_type 
                WHERE size IS NOT NULL AND size != ''
                ORDER BY size ASC
            ");

            $types = DB::select("
                SELECT DISTINCT CONCAT(type, ' - ', description) as label, CONCAT(type, ' - ', description) as value
                FROM " . DB::getTablePrefix() . "container_size_type 
                WHERE type IS NOT NULL AND type != ''
                ORDER BY type ASC
            ");

            return response()->json([
                'success' => true,
                'sizes' => array_map(fn($s) => $s->size, $sizes),
                'types' => $types
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get container statuses list
     * GET /api/inventory/statuses
     */
    public function getStatusesList()
    {
        try {
            $statuses = Cache::remember('inventory.lookup.statuses.v2', 3600, fn () => DB::select("
                SELECT s_id, status
                FROM " . DB::getTablePrefix() . "container_status 
                WHERE status IS NOT NULL AND status != ''
                ORDER BY status ASC, s_id ASC
            "));

            return response()->json([
                'success' => true,
                'data' => $statuses,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Search inventory with all filters
     * POST /api/inventory/search
     */
    public function search(Request $request)
    {
        try {
            $filters = $request->all();
            $prefix = DB::getTablePrefix();

            $safeInDate = $this->sanitizeDateExpression('i.date_added');
            $safeOutDate = $this->sanitizeDateExpression('o.date_added');
            $safeLinkedInDate = $this->sanitizeDateExpression('in_ref.date_added');
            $safeManufacturedDate = $this->sanitizeDateExpression('i.date_manufactured', '%Y-%m-%d');
            
            $query = "SELECT 
                        CONCAT(i.i_id, CASE WHEN i.gate_status='IN' THEN 'I' ELSE 'O' END) as eir_no,
                        i.container_no,
                        i.client_id,
                        c.client_name as client,
                        c.client_code as client_code,
                        CONCAT(st.size, st.type) as size,
                        st.size as size_value,
                        i.gate_status as gate,
                        i.complete,
                        CASE 
                            WHEN {$safeInDate} IS NOT NULL THEN DATE({$safeInDate})
                            ELSE NULL 
                        END as date,
                        CASE 
                            WHEN {$safeInDate} IS NOT NULL THEN TIME({$safeInDate})
                            ELSE NULL 
                        END as time,
                        CASE
                            WHEN {$safeInDate} IS NULL THEN 0
                            WHEN i.gate_status = 'IN' AND i.complete = 0 THEN
                                GREATEST(1, DATEDIFF(CURDATE(), DATE({$safeInDate})) + 1)
                            WHEN i.gate_status = 'IN' AND i.complete = 1 AND {$safeOutDate} IS NOT NULL THEN
                                GREATEST(1, DATEDIFF(DATE({$safeOutDate}), DATE({$safeInDate})) + 1)
                            WHEN i.gate_status = 'OUT' AND {$safeLinkedInDate} IS NOT NULL THEN
                                GREATEST(1, DATEDIFF(DATE({$safeInDate}), DATE({$safeLinkedInDate})) + 1)
                            ELSE 0
                        END as days,
                        CASE
                            WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) THEN 'HLD'
                            WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no) THEN 'REPO'
                            ELSE cs.status
                        END as status,
                        i.class,
                        CASE 
                            WHEN {$safeManufacturedDate} IS NOT NULL THEN DATE({$safeManufacturedDate})
                            ELSE 'N/A' 
                        END as dmf,
                        i.location,
                        COALESCE(i.remarks, '') as eir_notes,
                        COALESCE(i.approval_notes, '') as app_notes,
                        i.i_id,
                        CASE
                            WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) THEN 4
                            WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no) THEN 8
                            ELSE i.container_status
                        END as container_status_id,
                        CASE 
                            WHEN EXISTS (SELECT 1 FROM {$prefix}hold_containers h WHERE h.container_no = i.container_no) 
                            THEN 1 ELSE 0 
                        END as is_hold
                        ,CASE
                            WHEN EXISTS (SELECT 1 FROM {$prefix}repo_containers r WHERE r.container_no = i.container_no)
                            THEN 1 ELSE 0
                        END as is_repo
                        ,in_ref.date_added as original_in_date
                    FROM {$prefix}inventory i
                    LEFT JOIN {$prefix}inventory o ON o.i_id = i.out_id
                    LEFT JOIN {$prefix}inventory in_ref ON in_ref.out_id = i.i_id AND in_ref.gate_status = 'IN'
                    LEFT JOIN {$prefix}clients c ON c.c_id = i.client_id
                    LEFT JOIN {$prefix}container_size_type st ON st.s_id = i.size_type
                    LEFT JOIN {$prefix}container_status cs ON cs.s_id = i.container_status
                    WHERE c.archived = 0";
            
            $params = [];

            // Search is intentionally explicit: the UI submits this only when the
            // user presses Search. Include partial matches in the container number,
            // EIR number, EIR notes, and approval notes.
            if (!empty($filters['search'])) {
                $query .= " AND (
                    LOWER(i.container_no) LIKE :container_search
                    OR LOWER(CONCAT(i.i_id, CASE WHEN i.gate_status = 'IN' THEN 'I' ELSE 'O' END)) LIKE :eir_search
                    OR LOWER(COALESCE(i.remarks, '')) LIKE :eir_notes_search
                    OR LOWER(COALESCE(i.approval_notes, '')) LIKE :approval_notes_search
                )";
                $searchValue = '%' . strtolower(trim((string) $filters['search'])) . '%';
                $params[':container_search'] = $searchValue;
                $params[':eir_search'] = $searchValue;
                $params[':eir_notes_search'] = $searchValue;
                $params[':approval_notes_search'] = $searchValue;
            }

            // Handle gate status filter (default to CURRENTLY for Real Time Inventory)
            $gateStatus = $filters['gate_status'] ?? 'CURRENTLY';
            if ($gateStatus === 'CURRENTLY') {
                // Real Time Inventory - only IN, not complete, and no out_id (matches legacy system)
                $query .= " AND i.gate_status = 'IN' AND i.complete = 0 AND (i.out_id IS NULL OR i.out_id = 0)";
            } elseif ($gateStatus === 'IN') {
                $query .= " AND i.gate_status = 'IN'";
            } elseif ($gateStatus === 'OUT') {
                $query .= " AND i.gate_status = 'OUT'";
            }
            // For 'BOTH', no additional gate status filter
            
            // Client filter
            if (!empty($filters['client']) && $filters['client'] !== 'all') {
                $query .= " AND i.client_id = :client_id";
                $params[':client_id'] = $filters['client'];
            }
            
            // Container number filter
            if (!empty($filters['container_no'])) {
                $query .= " AND LOWER(i.container_no) LIKE :container_no";
                $params[':container_no'] = '%' . strtolower($filters['container_no']) . '%';
            }
            
            // ISO Code filter
            if (!empty($filters['iso_code'])) {
                $query .= " AND LOWER(i.iso_code) LIKE :iso_code";
                $params[':iso_code'] = '%' . strtolower($filters['iso_code']) . '%';
            }
            
            // Gate IN dates apply only to IN records. Gate OUT dates apply only
            // to OUT records. When BOTH is selected, either matching direction
            // is allowed instead of AND-ing the two mutually exclusive statuses.
            $hasInDateRange = !empty($filters['date_in_from']) && !empty($filters['date_in_to']);
            $hasOutDateRange = !empty($filters['date_out_from']) && !empty($filters['date_out_to']);

            if ($hasInDateRange) {
                $params[':date_in_from'] = Carbon::parse($filters['date_in_from'], 'Asia/Manila')->startOfDay()->format('Y-m-d H:i:s');
                $params[':date_in_to'] = Carbon::parse($filters['date_in_to'], 'Asia/Manila')->endOfDay()->format('Y-m-d H:i:s');
            }
            if ($hasOutDateRange) {
                $params[':date_out_from'] = Carbon::parse($filters['date_out_from'], 'Asia/Manila')->startOfDay()->format('Y-m-d H:i:s');
                $params[':date_out_to'] = Carbon::parse($filters['date_out_to'], 'Asia/Manila')->endOfDay()->format('Y-m-d H:i:s');
            }

            if ($gateStatus === 'BOTH') {
                if ($hasInDateRange && $hasOutDateRange) {
                    $query .= " AND ((i.gate_status = 'IN' AND {$safeInDate} BETWEEN :date_in_from AND :date_in_to)
                        OR (i.gate_status = 'OUT' AND {$safeInDate} BETWEEN :date_out_from AND :date_out_to))";
                } elseif ($hasInDateRange) {
                    // No OUT dates were supplied, so all OUT records remain included.
                    $query .= " AND ((i.gate_status = 'IN' AND {$safeInDate} BETWEEN :date_in_from AND :date_in_to)
                        OR i.gate_status = 'OUT')";
                } elseif ($hasOutDateRange) {
                    // No IN dates were supplied, so all IN records remain included.
                    $query .= " AND (i.gate_status = 'IN'
                        OR (i.gate_status = 'OUT' AND {$safeInDate} BETWEEN :date_out_from AND :date_out_to))";
                }
            } elseif (($gateStatus === 'IN' || $gateStatus === 'CURRENTLY') && $hasInDateRange) {
                $query .= " AND {$safeInDate} BETWEEN :date_in_from AND :date_in_to";
            } elseif ($gateStatus === 'OUT' && $hasOutDateRange) {
                $query .= " AND {$safeInDate} BETWEEN :date_out_from AND :date_out_to";
            }
            
            // Text filters
            if (!empty($filters['checker'])) {
                $query .= " AND LOWER(i.origin) LIKE :checker";
                $params[':checker'] = '%' . strtolower($filters['checker']) . '%';
            }
            
            if (!empty($filters['consignee'])) {
                $query .= " AND LOWER(i.ex_consignee) LIKE :consignee";
                $params[':consignee'] = '%' . strtolower($filters['consignee']) . '%';
            }
            
            if (!empty($filters['hauler_in'])) {
                $query .= " AND LOWER(i.hauler) LIKE :hauler_in";
                $params[':hauler_in'] = '%' . strtolower($filters['hauler_in']) . '%';
            }
            
            if (!empty($filters['vessel_in'])) {
                $query .= " AND LOWER(i.vessel) LIKE :vessel_in";
                $params[':vessel_in'] = '%' . strtolower($filters['vessel_in']) . '%';
            }
            
            if (!empty($filters['plate_no_in'])) {
                $query .= " AND LOWER(i.plate_no) LIKE :plate_no_in";
                $params[':plate_no_in'] = '%' . strtolower($filters['plate_no_in']) . '%';
            }
            
            if (!empty($filters['shipper'])) {
                $query .= " AND LOWER(i.shipper) LIKE :shipper";
                $params[':shipper'] = '%' . strtolower($filters['shipper']) . '%';
            }
            
            if (!empty($filters['destination'])) {
                $query .= " AND LOWER(i.location) LIKE :destination";
                $params[':destination'] = '%' . strtolower($filters['destination']) . '%';
            }
            
            if (!empty($filters['booking_number'])) {
                $query .= " AND LOWER(i.booking) LIKE :booking_number";
                $params[':booking_number'] = '%' . strtolower($filters['booking_number']) . '%';
            }
            
            if (!empty($filters['seal_no'])) {
                $query .= " AND LOWER(i.seal_no) LIKE :seal_no";
                $params[':seal_no'] = '%' . strtolower($filters['seal_no']) . '%';
            }
            
            if (!empty($filters['contact_no'])) {
                $query .= " AND LOWER(i.contact_no) LIKE :contact_no";
                $params[':contact_no'] = '%' . strtolower($filters['contact_no']) . '%';
            }
            
            if (!empty($filters['bill_of_lading'])) {
                $query .= " AND LOWER(i.bill_of_lading) LIKE :bill_of_lading";
                $params[':bill_of_lading'] = '%' . strtolower($filters['bill_of_lading']) . '%';
            }
            
            // Status filters
            if (!empty($filters['status_in']) && $filters['status_in'] !== 'all') {
                $query .= " AND i.container_status = :status_in";
                $params[':status_in'] = $filters['status_in'];
            }
            
            // Size/Type filter (inventory.size_type foreign key)
            if (!empty($filters['size_type']) && $filters['size_type'] !== 'all') {
                $query .= " AND i.size_type = :size_type";
                $params[':size_type'] = $filters['size_type'];
            }

            // Keep only the FROM/JOIN/WHERE portion for count and aggregation.
            // This avoids executing the full display projection (date parsing,
            // hold checks, and formatted fields) just to count rows.
            $fromPosition = strpos($query, "FROM {$prefix}inventory i");
            if ($fromPosition === false) {
                throw new \RuntimeException('Unable to build inventory filter query');
            }
            $filterSql = substr($query, $fromPosition);

            // Summary is aggregated by the database across the complete filtered
            // set, never from the limited/windowed rows returned to the table.
            $summaryByClient = [];
            $sizeTypeList = [];
            if (filter_var($filters['include_summary'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $summaryQuery = "SELECT COALESCE(c.client_code, c.client_name) AS client_display, CONCAT(st.size, st.type) AS size_type, COUNT(*) AS total {$filterSql}";
                $summaryRows = DB::select($summaryQuery . " GROUP BY client_display, size_type ORDER BY client_display, size_type", $params);
                foreach ($summaryRows as $summaryRow) {
                    if (!$summaryRow->client_display || !$summaryRow->size_type) {
                        continue;
                    }
                    $sizeTypeList[] = $summaryRow->size_type;
                    $summaryByClient[$summaryRow->client_display][$summaryRow->size_type] = (int) $summaryRow->total;
                }
                $sizeTypeList = array_values(array_unique($sizeTypeList));
            }

            $capacityTeus = (float) (DB::table('app_settings')->where('setting_id', 1)->value('utilization_capacity_teus') ?? 0);
            $totalTeus = 0.0;
            foreach ($summaryByClient as $sizeCounts) {
                foreach ($sizeCounts as $sizeType => $count) {
                    $size = substr((string) $sizeType, 0, 2);
                    $teusPerContainer = in_array($size, ['40', '45'], true) ? 2.0 : ($size === '20' ? 1.0 : 0.0);
                    $totalTeus += (int) $count * $teusPerContainer;
                }
            }

            // Only allow known sortable columns to reach ORDER BY. The default
            // defaults to the oldest inventory records first.
            $sortExpressions = [
                '' => 'i.i_id',
                'eir_no' => 'i.i_id',
                'container_no' => 'i.container_no',
                'client' => 'c.client_name',
                'date_time' => 'i.date_added',
                'dmf' => 'i.date_manufactured',
                'location' => 'i.location',
            ];
            $sortBy = (string) ($filters['sort_by'] ?? '');
            $sortExpression = $sortExpressions[$sortBy] ?? $sortExpressions[''];
            $sortDirection = strtoupper((string) ($filters['sort_direction'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $query .= " ORDER BY {$sortExpression} {$sortDirection}, i.i_id DESC";

            // CURRENTLY is intentionally returned in full (normally ~1,000 rows).
            // BOTH can represent the historical 570k+ rows, so it uses a bounded
            // server-side window consumed by the virtualized client table.
            $gateStatus = $filters['gate_status'] ?? 'CURRENTLY';
            $totalQuery = "SELECT COUNT(*) AS total {$filterSql}";
            $total = (int) (DB::selectOne($totalQuery, $params)->total ?? 0);

            $isHistoricalWindow = $gateStatus === 'BOTH' || filter_var($filters['virtualized'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isHistoricalWindow) {
                $limit = min(max((int) ($filters['limit'] ?? 100), 1), 500);
                $offset = max((int) ($filters['offset'] ?? 0), 0);
                $query .= " LIMIT {$limit} OFFSET {$offset}";
            }

            $results = DB::select($query, $params);

            $appSettings = DB::table('app_settings')->where('setting_id', 1)->first();
            $docsFeeClientIds = collect(json_decode((string) ($appSettings?->docs_fee_client_ids ?? '[]'), true) ?: [])
                ->map(fn ($id): int => (int) $id)->filter()->values();
            $docsFeeClientRates = collect(json_decode((string) ($appSettings?->docs_fee_client_rates ?? '[]'), true) ?: [])
                ->keyBy(fn (array $rate): string => (string) ($rate['client_id'] ?? ''));
            $docsFeeClientIds = $docsFeeClientIds
                ->merge($docsFeeClientRates->keys()->map(fn ($id): int => (int) $id))
                ->filter()->unique()->values();

            foreach ($results as $item) {
                $item->docs_fee_total = null;
                $feeDirection = $item->gate === 'IN' && (int) $item->complete === 1 ? 'incoming' : 'outgoing';
                $feeDateIn = $item->gate === 'OUT' ? $item->original_in_date : $item->date;
                if (!$docsFeeClientIds->contains((int) $item->client_id) || empty($feeDateIn)) {
                    continue;
                }

                $sizeKey = in_array((int) $item->size_value, [20, 22], true) ? '20' : '40';
                $fees = data_get($docsFeeClientRates->get((string) $item->client_id, []), "{$feeDirection}.{$sizeKey}", []);
                $storageDays = $feeDirection === 'incoming'
                    ? 1
                    : max(
                        1,
                        Carbon::parse($feeDateIn, 'Asia/Manila')->startOfDay()->diffInDays(
                            $item->gate === 'OUT'
                                ? Carbon::parse($item->date, 'Asia/Manila')->startOfDay()
                                : Carbon::today('Asia/Manila'),
                            false
                        ) + 1
                    );
                $item->docs_fee_total = (float) ($fees['handling_fee'] ?? 0)
                    + (float) ($fees['docs_fee'] ?? 0)
                    + ((float) ($fees['storage_fee'] ?? 0) * $storageDays);
            }
            
            // Keep the legacy response shape for callers that do not request a
            // summary. Summary callers already received the complete SQL aggregate.
            if (!filter_var($filters['include_summary'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $summaryByClient = [];
                $sizeTypeList = [];
            }

            foreach ($results as $item) {
                if (filter_var($filters['include_summary'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    continue;
                }
                $clientDisplay = $item->client_code ?: $item->client;
                $sizeType = $item->size;
                
                if (!empty($sizeType) && !empty($clientDisplay)) {
                    // Track unique size types
                    if (!in_array($sizeType, $sizeTypeList)) {
                        $sizeTypeList[] = $sizeType;
                    }
                    
                    // Initialize client entry if not exists
                    if (!isset($summaryByClient[$clientDisplay])) {
                        $summaryByClient[$clientDisplay] = [];
                    }
                    
                    // Initialize size type count if not exists
                    if (!isset($summaryByClient[$clientDisplay][$sizeType])) {
                        $summaryByClient[$clientDisplay][$sizeType] = 0;
                    }
                    
                    // Increment count
                    $summaryByClient[$clientDisplay][$sizeType]++;
                }
            }
            
            return response()->json([
                'success' => true,
                'data' => $results,
                'total' => $total,
                'offset' => (int) ($filters['offset'] ?? 0),
                'limit' => $isHistoricalWindow ? (int) ($filters['limit'] ?? 100) : count($results),
                'summary' => [
                    'by_client' => $summaryByClient,
                    'size_types' => $sizeTypeList,
                    'total_teus' => $totalTeus,
                    'capacity_teus' => $capacityTeus,
                    'utilization_percentage' => $capacityTeus > 0 ? round(($totalTeus / $capacityTeus) * 100, 2) : 0,
                ],
            ]);
            
        } catch (\Exception $e) {
            Log::error('Inventory search error:', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Export inventory search results
     * POST /api/inventory/export
     */
    public function export(Request $request)
    {
        try {
            // Reuse the search logic
            $searchResponse = $this->search($request);
            $data = json_decode($searchResponse->getContent(), true);
            
            if (!$data['success']) {
                return response()->json(['success' => false, 'message' => 'Failed to export'], 500);
            }
            
            $filename = 'inventory_export_' . now()->format('Y-m-d_H-i-s') . '.xlsx';
            $filePath = storage_path('app/public/exports/' . $filename);
            
            if (!file_exists(dirname($filePath))) {
                mkdir(dirname($filePath), 0755, true);
            }
            
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $headers = ['EIR No.', 'Container No.', 'Client', 'Size', 'Gate', 'Date', 'Time', 'Days', 'Status', 'Class', 'DMF', 'Location', 'EIR Notes', 'App Notes'];
            $sheet->fromArray($headers, null, 'A1');

            foreach ($data['data'] as $index => $row) {
                $row = (array) $row;
                $sheet->fromArray([
                    $row['eir_no'] ?? '',
                    $row['container_no'] ?? '',
                    $row['client'] ?? '',
                    $row['size'] ?? '',
                    $row['gate'] ?? '',
                    $row['date'] ?? '',
                    $row['time'] ?? '',
                    $row['days'] ?? '',
                    $row['status'] ?? '',
                    $row['class'] ?? '',
                    $row['dmf'] ?? '',
                    $row['location'] ?? '',
                    // Keep notes in one logical line; Excel wraps at the cell boundary.
                    preg_replace('/\s+/u', ' ', trim((string) ($row['eir_notes'] ?? ''))),
                    $row['app_notes'] ?? '',
                ], null, 'A' . ($index + 2));
            }

            $lastRow = max(1, count($data['data']) + 1);
            $sheet->getStyle('A1:N1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E78']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle('A1:N' . $lastRow)->getAlignment()
                ->setWrapText(true)
                ->setVertical(Alignment::VERTICAL_TOP);
            $sheet->getStyle('A1:N' . $lastRow)->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('D9E2F3');

            foreach (['A' => 12, 'B' => 18, 'C' => 24, 'D' => 10, 'E' => 8, 'F' => 12, 'G' => 10, 'H' => 8, 'I' => 18, 'J' => 10, 'K' => 12, 'L' => 12, 'M' => 60, 'N' => 40] as $column => $width) {
                $sheet->getColumnDimension($column)->setWidth($width);
            }
            $sheet->getRowDimension(1)->setRowHeight(22);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter('A1:N' . $lastRow);

            (new Xlsx($spreadsheet))->save($filePath);
            
            // Log audit - REPORTS action for exporting report
            DB::table('audit_logs')->insert([
                'action' => 'REPORTS',
                'description' => '[INVENTORY] Exported ' . count($data['data']) . ' inventory record(s) to CSV file: ' . $filename,
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => $request->ip(),
            ]);
            
            return response()->download($filePath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
            
        } catch (\Exception $e) {
            Log::error('Inventory export error:', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Legacy-compatible single EIR print template.
     * Mirrors old: inventory/getPrintData?id={md5(i_id)}
     */
    public function printLegacy($id, Request $request)
    {
        try {
            // Get status from query parameter (IN or OUT), default to IN
            $status = strtoupper($request->query('status', 'IN'));
            
            $prefix = DB::getTablePrefix();
            $isNumeric = is_numeric($id);

            $where = $isNumeric ? 'i.i_id = ?' : 'MD5(i.i_id) = ?';

            $record = DB::selectOne("SELECT
                        i.i_id,
                        CASE
                            WHEN i.gate_status='IN' THEN CONCAT(i.i_id,'I')
                            ELSE CONCAT(i.i_id,'O')
                        END as eirno,
                        i.container_no,
                        c.client_name,
                        c.client_code,
                        CONCAT(st.size,st.type) as size_type,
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
                    FROM {$prefix}inventory i
                    LEFT JOIN {$prefix}container_status cs ON i.container_status=cs.s_id
                    LEFT JOIN {$prefix}container_size_type st ON i.size_type=st.s_id
                    LEFT JOIN {$prefix}clients c ON c.c_id=i.client_id
                    LEFT JOIN {$prefix}hold_containers hc ON hc.container_no=i.container_no
                    LEFT JOIN {$prefix}load_type lt ON lt.l_id=i.load_type
                    LEFT JOIN {$prefix}users u ON u.user_id=i.user_id
                    WHERE {$where} AND c.archived=0", [$id]);

            if (!$record) {
                abort(404, 'Print record not found');
            }

            $data = (array) $record;
            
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
            
            // Use unified template instead of old template
            return view('pdfs.gate-pass-unified', compact('data'));
        } catch (\Exception $e) {
            Log::error('Inventory legacy print error', ['id' => $id, 'error' => $e->getMessage()]);
            abort(500, 'Failed to generate print document');
        }
    }

    /**
     * Legacy-compatible IN/OUT combined print template.
     * Mirrors old: inventory/getPrintDataInOut?id={md5(i_id)}&s={IN|OUT}
     */
    public function printLegacyInOut(Request $request)
    {
        try {
            $prefix = DB::getTablePrefix();
            $id = (string) $request->query('id', '');
            $status = strtoupper((string) $request->query('s', 'IN'));

            if ($id === '') {
                abort(422, 'Missing print identifier');
            }

            $isNumeric = is_numeric($id);
            if ($status === 'IN') {
                $where = $isNumeric ? 'i.i_id = ?' : 'MD5(i.i_id)=?';
            } else {
                $where = $isNumeric ? 'i.out_id = ?' : 'MD5(i.out_id)=?';
            }

            $record = DB::selectOne("SELECT
                        CONCAT(i.i_id,'I') as ieirno,
                        i.container_no as icno,
                        CONCAT(st.size,st.type) as isize_type,
                        DATE_FORMAT(DATE(i.date_added),'%m/%d/%Y') as idate,
                        DATE_FORMAT(i.date_added, '%H:%i') as itime,
                        DATE_FORMAT(DATE(pi.date_added),'%m/%d/%Y') as ipredate,
                        DATE_FORMAT(pi.date_added, '%H:%i') as ipretime,
                        cs.status as icontainer_status,
                        i.class as iclass,
                        DATE_FORMAT(i.date_manufactured,'%Y-%m') as idate_manufactured,
                        i.remarks as iremarks,
                        CASE WHEN c.client_code IS NOT NULL AND c.client_code <> '' THEN c.client_code ELSE c.client_name END as client,
                        i.ex_consignee as iconsignee,
                        i.vessel as ivessel,
                        i.voyage as ivoyage,
                        lt.type as itype,
                        i.hauler as ihau,
                        i.hauler_driver as ihaud,
                        i.plate_no as ipno,
                        i.chasis as ichasis,
                        i.iso_code as iiso,
                        i.origin as iorigin,
                        u.full_name as ifn,

                        CONCAT(o.i_id,'O') as oeirno,
                        CONCAT(ost.size,ost.type) as osize_type,
                        DATE_FORMAT(DATE(o.date_added),'%m/%d/%Y') as odate,
                        DATE_FORMAT(o.date_added, '%H:%i') as otime,
                        DATE_FORMAT(DATE(po.date_added),'%m/%d/%Y') as opredate,
                        DATE_FORMAT(po.date_added, '%H:%i') as opretime,
                        o.vessel as ovessel,
                        o.voyage as ovoyage,
                        o.hauler as ohau,
                        o.plate_no as opno,
                        o.chasis as ochasis,
                        ocs.status as ocontainer_status,
                        o.location as olocation,
                        olt.type as otype,
                        o.booking as obooking,
                        o.seal_no as oseal_no,
                        o.shipper as oshipper,
                        o.remarks as oremarks,
                        o.origin as oorigin
                    FROM {$prefix}inventory i
                    LEFT JOIN {$prefix}pre_inventory pi ON pi.inv_id=i.i_id
                    LEFT JOIN {$prefix}container_status cs ON i.container_status=cs.s_id
                    LEFT JOIN {$prefix}container_size_type st ON i.size_type=st.s_id
                    LEFT JOIN {$prefix}clients c ON c.c_id=i.client_id
                    LEFT JOIN {$prefix}load_type lt ON lt.l_id=i.load_type
                    LEFT JOIN {$prefix}users u ON u.user_id=i.user_id

                    LEFT JOIN {$prefix}inventory o ON i.out_id=o.i_id
                    LEFT JOIN {$prefix}pre_inventory po ON po.inv_id=o.i_id
                    LEFT JOIN {$prefix}container_status ocs ON o.container_status=ocs.s_id
                    LEFT JOIN {$prefix}container_size_type ost ON o.size_type=ost.s_id
                    LEFT JOIN {$prefix}load_type olt ON olt.l_id=o.load_type
                    LEFT JOIN {$prefix}users ou ON ou.user_id=o.user_id
                    WHERE {$where}", [$id]);

            if (!$record) {
                abort(404, 'Print record not found');
            }

            $data = (array) $record;
            return view('pdfs.inventory-print-inout', compact('data'));
        } catch (\Exception $e) {
            Log::error('Inventory legacy IN/OUT print error', [
                'id' => $request->query('id'),
                'status' => $request->query('s'),
                'error' => $e->getMessage(),
            ]);
            abort(500, 'Failed to generate IN/OUT print document');
        }
    }

    /**
     * Approve container with notes
     * POST /api/inventory/{id}/approve
     */
    public function approveContainer(Request $request, $id)
    {
        try {
            $request->validate([
                'approval_notes' => 'required|string|max:300',
            ]);

            $prefix = DB::getTablePrefix();
            
            // Find the inventory record
            $inventory = DB::selectOne(
                "SELECT i_id, container_no, gate_status, complete FROM {$prefix}inventory WHERE i_id = ?",
                [$id]
            );
            
            if (!$inventory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container not found',
                ], 404);
            }

            // Check if container is IN and not complete
            if ($inventory->gate_status !== 'IN' || $inventory->complete == 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Container cannot be approved',
                ], 422);
            }

            // Update approval notes and date, set container_status to 1 (Available)
            $dateApprove = date('Y-m-d H:i:s');
            DB::update(
                "UPDATE {$prefix}inventory 
                SET approval_notes = ?, approval_date = ?, container_status = 1
                WHERE i_id = ? AND complete = 0",
                [$request->approval_notes, $dateApprove, $id]
            );

            // Log audit - APPROVE action
            DB::table('audit_logs')->insert([
                'action' => 'APPROVE',
                'description' => '[INVENTORY] Approved container "' . $inventory->container_no . '" with notes: ' . $request->approval_notes,
                'user_id' => auth()->user()->user_id ?? null,
                'date_added' => now(),
                'ip_address' => $request->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Container approved successfully',
            ]);

        } catch (\Exception $e) {
            Log::error('Container approval failed', [
                'error' => $e->getMessage(),
                'id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve container: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Build a reusable SQL expression that normalizes legacy zero-date placeholders.
     */
    private function sanitizeDateExpression(string $column, string $format = '%Y-%m-%d %H:%i:%s'): string
    {
        $trimmed = "NULLIF(TRIM({$column}), '')";
        $withoutFraction = "SUBSTRING_INDEX({$trimmed}, '.', 1)";
        $noZero = "NULLIF(NULLIF({$withoutFraction}, '0000-00-00'), '0000-00-00 00:00:00')";

        return "STR_TO_DATE({$noZero}, '{$format}')";
    }

    private function normalizeContainerImageDate(string $date): string
    {
        foreach (['m-d-Y', 'Y-m-d', 'm/d/Y', 'Y/m/d'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $date);
                if ($parsed && $parsed->format($format) === $date) {
                    return $parsed->format('m-d-Y');
                }
            } catch (\Throwable $e) {
                // Try the next supported date representation.
            }
        }

        return Carbon::parse($date)->format('m-d-Y');
    }

    private function containerImageDirectory(string $date, string $gateStatus, string $containerNo): string
    {
        $safeContainerNo = preg_replace('/[^A-Z0-9._-]/', '', $containerNo) ?? '';

        return public_path('container_pics/' . $date . '/' . $gateStatus . '/' . $safeContainerNo);
    }

    private function isContainerImageFile(string $fileName): bool
    {
        return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    }
}




