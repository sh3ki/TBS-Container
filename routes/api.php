<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\MobileGateinoutController;
use App\Http\Controllers\Api\MobileInventoryController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ClientsController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\GateinoutController;
use App\Http\Controllers\Api\SizeTypeController;
use App\Http\Controllers\Api\BanconController;
use App\Http\Controllers\Api\BanContainersController;
use App\Http\Controllers\Api\UsersController;
use App\Http\Controllers\Api\AuditLogsController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\GateController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ContainerImagesController;
use App\Http\Controllers\Api\EdiController;
use App\Http\Controllers\Api\SftpServerUserController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\GuardScanController;
use App\Http\Controllers\Api\QueueInternalController;
use App\Http\Controllers\Api\QueueDisplayController;
use App\Http\Controllers\Api\TruckPlateImagesController;
use App\Http\Controllers\Api\DatabaseController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public routes
Route::post('/login', [AuthController::class, 'login']);
Route::post('/webhooks/smsgate', function (Request $request) {
    $event = (string) $request->input('event', '');
    $payload = (array) $request->input('payload', []);
    $messageId = $payload['messageId'] ?? null;

    if (!$messageId) {
        return response()->json(['success' => true]);
    }

    $status = match ($event) {
        'sms:sent' => 'sent',
        'sms:delivered' => 'delivered',
        'sms:failed' => 'failed',
        'sms:cancelled' => 'cancelled',
        default => null,
    };

    if (!$status) {
        return response()->json(['success' => true]);
    }

    $updates = [
        'status' => $status,
        'webhook_payload' => json_encode($request->json()->all()),
        'updated_at' => now(),
    ];
    if (!empty($payload['recipient'])) $updates['recipient'] = $payload['recipient'];
    if ($status === 'delivered') $updates['delivered_at'] = now();
    if (in_array($status, ['failed', 'cancelled'], true)) {
        $updates['failed_at'] = now();
        $updates['error_message'] = $payload['reason'] ?? ($status === 'cancelled' ? 'Message cancelled.' : 'Message failed.');
    }

    DB::table('sms_delivery_logs')->where('provider_message_id', $messageId)->update($updates);

    return response()->json(['success' => true]);
});
Route::get('/queue/display', [GateinoutController::class, 'getQueueDisplay'])
    ->middleware(\App\Http\Middleware\QueueDisplayAccess::class);
Route::get('/queue/manage', [GateinoutController::class, 'getQueueDisplay'])
    ->middleware('auth');
Route::get('/queue/guard-accounts', [GateinoutController::class, 'getGuardAccounts'])
    ->middleware('auth');
Route::get('/queue/standby-statuses', [GateinoutController::class, 'getQueueStandbyStatuses'])
    ->middleware('auth');
Route::put('/queue/standby-rules', [GateinoutController::class, 'updateQueueStandbyRules'])
    ->middleware('auth');
Route::get('/queue/session', [QueueDisplayController::class, 'session']);
Route::get('/queue/notifications', [QueueDisplayController::class, 'notifications']);
Route::get('/queue/arrival-qr', [QueueDisplayController::class, 'arrivalQr']);
Route::post('/queue/login', [QueueDisplayController::class, 'login']);
Route::post('/queue/logout', [QueueDisplayController::class, 'logout']);
Route::get('/queue-internal/session', [QueueInternalController::class, 'session']);
Route::post('/queue-internal/login', [QueueInternalController::class, 'login']);
Route::get('/queue-internal/entry/{entryId}', [QueueInternalController::class, 'entryDetails']);
Route::post('/queue-internal/logout', [QueueInternalController::class, 'logout']);

// Mobile App API Routes (Plain text login - separate from main auth)
Route::prefix('mobile')->group(function () {
    Route::get('/app-update', function () {
        $appCode = strtoupper((string) request()->query('app', 'CHECKER'));
        if (! in_array($appCode, ['CHECKER', 'GUARD'], true)) {
            $appCode = 'CHECKER';
        }
        $settings = DB::table('mobile_settings')->where('app_code', $appCode)->first();

        return response()->json([
            'success' => true,
            'app_version' => $settings?->app_version ?? '',
            'apk_url' => $settings?->apk_url ?? '',
            'update_app_modal' => (bool) ($settings?->update_app_modal ?? false),
        ]);
    });
    Route::post('/login', [MobileAuthController::class, 'checkerLogin']);
    Route::post('/logout', [MobileAuthController::class, 'logout']);
    // Mobile Gate In/Out Routes
    Route::prefix('gateinout')->group(function () {
        Route::post('/list', [MobileGateinoutController::class, 'getPreInventoryList']);
        Route::get('/clients', [MobileGateinoutController::class, 'getClients']);
        Route::get('/status-options', [MobileGateinoutController::class, 'getStatusOptions']);
        Route::get('/sizetype-options', [MobileGateinoutController::class, 'getSizeTypeOptions']);
        Route::get('/load-options', [MobileGateinoutController::class, 'getLoadOptions']);
        Route::get('/container-details', [MobileGateinoutController::class, 'getContainerDetails']);
        Route::get('/available-containers', [MobileGateinoutController::class, 'searchAvailableContainers']);
        Route::post('/check-container-in', [MobileGateinoutController::class, 'checkContainerIn']);
        Route::post('/check-container-out', [MobileGateinoutController::class, 'checkContainerOut']);
        Route::post('/process-in', [MobileGateinoutController::class, 'processGateIn']);
        Route::post('/process-out', [MobileGateinoutController::class, 'processGateOut']);
        Route::post('/upload-pictures', [MobileGateinoutController::class, 'uploadContainerPictures']);
        Route::get('/container-pictures', [MobileGateinoutController::class, 'getContainerPictures']);
    });
    // Mobile Inventory Routes
    Route::prefix('inventory')->group(function () {
        Route::get('/search', [MobileInventoryController::class, 'search']);
    });
});

// Guard App API namespace. Keep Guard traffic separate from the Checker app
// while reusing the same server-side authorization and gate operations.
Route::prefix('guard')->group(function () {
    Route::post('/presence', [GuardScanController::class, 'heartbeat']);
    Route::post('/scan-truck-plate', [GuardScanController::class, 'scanTruckPlate']);
    Route::get('/queue/display', [GuardScanController::class, 'queueDisplay']);
    Route::get('/queue/entry/{entryId}', [GuardScanController::class, 'queueEntryDetails']);
    Route::get('/queue-capacity', [GuardScanController::class, 'queueCapacity']);
    Route::post('/queue/status', [GuardScanController::class, 'updateQueueStatus']);
    Route::post('/queue/scan-arrival-qr', [GuardScanController::class, 'scanArrivalQr']);
    Route::post('/manual-capture', [GuardScanController::class, 'manualCapture']);
    Route::get('/app-update', function () {
        $settings = DB::table('mobile_settings')->where('app_code', 'GUARD')->first();

        return response()->json([
            'success' => true,
            'app_version' => $settings?->app_version ?? '',
            'apk_url' => $settings?->apk_url ?? '',
            'update_app_modal' => (bool) ($settings?->update_app_modal ?? false),
        ]);
    });
    Route::post('/login', [MobileAuthController::class, 'guardLogin']);
    Route::post('/logout', [MobileAuthController::class, 'logout']);
    Route::prefix('gateinout')->group(function () {
        Route::post('/list', [MobileGateinoutController::class, 'getPreInventoryList']);
        Route::get('/clients', [MobileGateinoutController::class, 'getClients']);
        Route::get('/status-options', [MobileGateinoutController::class, 'getStatusOptions']);
        Route::get('/sizetype-options', [MobileGateinoutController::class, 'getSizeTypeOptions']);
        Route::get('/load-options', [MobileGateinoutController::class, 'getLoadOptions']);
        Route::get('/container-details', [MobileGateinoutController::class, 'getContainerDetails']);
        Route::get('/available-containers', [MobileGateinoutController::class, 'searchAvailableContainers']);
        Route::post('/check-container-in', [MobileGateinoutController::class, 'checkContainerIn']);
        Route::post('/check-container-out', [MobileGateinoutController::class, 'checkContainerOut']);
        Route::post('/process-in', [MobileGateinoutController::class, 'processGateIn']);
        Route::post('/process-out', [MobileGateinoutController::class, 'processGateOut']);
    });
});

// CSRF Token endpoint (accessible without authentication for token refresh)
Route::get('/csrf-token', function () {
    return response()->json([
        'csrf_token' => csrf_token()
    ]);
});

// Protected routes
Route::middleware(['auth:sanctum', 'throttle:300,1'])->group(function () {
    Route::prefix('sync')->middleware('throttle:120,1')->group(function () {
        Route::get('/bootstrap', [SyncController::class, 'bootstrap']);
        Route::get('/changes', [SyncController::class, 'changes']);
        Route::get('/snapshot', [SyncController::class, 'snapshot']);
        Route::post('/report', [SyncController::class, 'report']);
    });

    // Authentication
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-inactive', [AuthController::class, 'logoutInactive']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/refresh', [AuthController::class, 'refresh']);

    Route::prefix('database')->middleware('page.access:database')->group(function () {
        Route::get('/tables', [DatabaseController::class, 'tables']);
        Route::get('/rows', [DatabaseController::class, 'rows']);
        Route::post('/row', [DatabaseController::class, 'store']);
        Route::put('/row', [DatabaseController::class, 'update']);
        Route::delete('/rows', [DatabaseController::class, 'destroy']);
    });

    // Dashboard
    Route::middleware('page.access:dashboard,1')->prefix('dashboard')->group(function () {
        Route::get('/statistics', [DashboardController::class, 'statistics']);
        Route::get('/recent-activities', [DashboardController::class, 'recentActivities']);
        Route::get('/stats', [DashboardController::class, 'getStats']);
        Route::get('/email-automation-status', [DashboardController::class, 'emailAutomationStatus']);
    });

    // Clients - Full API with all 18 actions
    Route::prefix('clients')->group(function () {
        // Helper endpoints
        Route::get('/container-sizes', [ClientsController::class, 'getContainerSizes']);
        
        // Basic CRUD (5 routes)
        Route::get('/', [ClientsController::class, 'index']);
        Route::post('/', [ClientsController::class, 'store']);
        Route::get('/{id}', [ClientsController::class, 'show']);
        Route::put('/{id}', [ClientsController::class, 'update']);
        Route::delete('/{id}', [ClientsController::class, 'destroy']);
        Route::post('/{id}/toggle-status', [ClientsController::class, 'toggleStatus']);
        
        // Storage Rates (3 routes)
        Route::get('/{id}/storage-rates', [ClientsController::class, 'getStorageRates']);
        Route::post('/{id}/storage-rates', [ClientsController::class, 'addStorageRate']);
        Route::delete('/{clientId}/storage-rates/{rateId}', [ClientsController::class, 'deleteStorageRate']);
        
        // Handling Rates (3 routes)
        Route::get('/{id}/handling-rates', [ClientsController::class, 'getHandlingRates']);
        Route::post('/{id}/handling-rates', [ClientsController::class, 'addHandlingRate']);
        Route::delete('/{clientId}/handling-rates/{rateId}', [ClientsController::class, 'deleteHandlingRate']);
        
        // Regular Hours - Legacy endpoints (Incoming/Withdrawal)
        Route::post('/{id}/regular-hours/incoming', [ClientsController::class, 'addIncomingHours']);
        Route::get('/{id}/regular-hours/incoming', [ClientsController::class, 'getIncomingHours']);
        Route::delete('/{id}/regular-hours/incoming', [ClientsController::class, 'deleteIncomingHours']);
        Route::post('/{id}/regular-hours/withdrawal', [ClientsController::class, 'addWithdrawalHours']);
        Route::get('/{id}/regular-hours/withdrawal', [ClientsController::class, 'getWithdrawalHours']);
        Route::delete('/{id}/regular-hours/withdrawal', [ClientsController::class, 'deleteWithdrawalHours']);
        
        // Regular Hours - Generic (backward compatibility)
        Route::get('/{id}/regular-hours', [ClientsController::class, 'getRegularHours']);
        Route::post('/{id}/regular-hours', [ClientsController::class, 'updateRegularHours']);
        Route::delete('/{id}/regular-hours', [ClientsController::class, 'deleteRegularHours']);
    });

    // Old API routes (keeping for backward compatibility)
    Route::apiResource('clients-old', ClientController::class);
    Route::post('/clients/{id}/restore', [ClientController::class, 'restore']);
    Route::get('/clients-archived', [ClientController::class, 'archived']);
    Route::get('/clients-export', [ClientController::class, 'export']);

    // Inventory - Full API with all functionality
    Route::prefix('inventory')->group(function () {
        // List & Search
        Route::post('/list', [InventoryController::class, 'getList']);
        Route::post('/search', [InventoryController::class, 'search']);

        // Inventory image preview APIs (inventory page scoped permissions)
        Route::get('/images', [InventoryController::class, 'listContainerImages']);
        Route::get('/images/file', [InventoryController::class, 'viewContainerImageFile']);
        
        // Dropdown data
        Route::get('/clients', [InventoryController::class, 'getClients']);
        Route::get('/sizes', [InventoryController::class, 'getSizes']);
        Route::get('/types', [InventoryController::class, 'getTypes']);
        Route::get('/size-types', [InventoryController::class, 'getSizeTypes']);
        Route::get('/sizes-types', [InventoryController::class, 'getSizesAndTypes']);
        Route::get('/statuses', [InventoryController::class, 'getStatusesList']);
        Route::get('/load-types', [InventoryController::class, 'getLoadTypes']);
        
        // Export
        Route::post('/export', [InventoryController::class, 'export']);

        // Bulk hold
        Route::post('/bulk-hold', [InventoryController::class, 'bulkHoldContainers']);
        Route::post('/bulk-unhold', [InventoryController::class, 'bulkUnholdContainers']);
        Route::post('/bulk-repo', [InventoryController::class, 'bulkRepoContainers']);

        // Legacy print templates (carbon-copy format)
        Route::get('/print/{id}', [InventoryController::class, 'printLegacy']);
        Route::get('/print-inout', [InventoryController::class, 'printLegacyInOut']);
        
        // CRUD operations (hashed ID)
        Route::get('/{hashedId}', [InventoryController::class, 'getDetails']);
        Route::put('/{hashedId}', [InventoryController::class, 'update']);
        Route::delete('/{hashedId}', [InventoryController::class, 'delete']);
        Route::delete('/{id}', [InventoryController::class, 'deleteById'])->where('id', '[0-9]+');
        
        // Hold/Unhold
        Route::post('/{hashedId}/hold', [InventoryController::class, 'holdContainer']);
        Route::post('/{hashedId}/unhold', [InventoryController::class, 'unholdContainer']);
        Route::post('/{id}/hold', [InventoryController::class, 'holdContainer']);
        Route::post('/{id}/unhold', [InventoryController::class, 'unholdContainer']);
        
        // Approve container
        Route::post('/{id}/approve', [InventoryController::class, 'approveContainer']);
        
        // Toggle Repo/Available status
        Route::post('/{id}/toggle-repo', [InventoryController::class, 'toggleRepoStatus']);
    });

    // Billing - Full API with all 9 actions
    Route::prefix('billing')->group(function () {
        // Generate billing
        Route::post('/generate', [BillingController::class, 'generate']);
        
        // Get billing list
        Route::post('/list', [BillingController::class, 'getBillingList']);
        
        // Export to Excel
        Route::post('/export', [BillingController::class, 'exportToExcel']);
        
        // Get clients for dropdown
        Route::get('/clients', [BillingController::class, 'getClientList']);
        
        // Get rates
        Route::get('/storage-rate/{clientId}/{size}', [BillingController::class, 'getStorageRate']);
        Route::get('/handling-rate/{clientId}/{size}', [BillingController::class, 'getHandlingRate']);
        
        // Update handling count
        Route::put('/handling-count/{id}', [BillingController::class, 'updateHandlingCount']);
        
        // Delete billing record (admin)
        Route::delete('/{id}', [BillingController::class, 'destroy']);
    });

    // Gate In/Out - Complete API with two-step approval workflow
    Route::prefix('gateinout')->group(function () {
        // Pre-Inventory List (Combined Pre-IN and Pre-OUT)
        Route::post('/list', [GateinoutController::class, 'getPreInventoryList']);
        
        // Add Pre-IN (Guards)
        Route::post('/check-container-in', [GateinoutController::class, 'checkContainerIn']);
        
        // Add Pre-OUT (Guards)
        Route::post('/check-container-out', [GateinoutController::class, 'checkContainerOut']);
        
        // Get Pre-IN Details for Editing
        Route::post('/get-prein-details', [GateinoutController::class, 'getPreInDetails']);
        
        // Update Pre-IN
        Route::post('/update-prein', [GateinoutController::class, 'updatePreIn']);
        
        // Get Pre-OUT Details for Editing
        Route::post('/get-preout-details', [GateinoutController::class, 'getPreOutDetails']);
        
        // Update Pre-OUT
        Route::post('/update-preout', [GateinoutController::class, 'updatePreOut']);
        
        // Delete Pre-Inventory (IN or OUT)
        Route::post('/delete-pre', [GateinoutController::class, 'deletePre']);
        
        // Process Pre-IN → Gate-IN (Checkers)
        Route::post('/process-prein', [GateinoutController::class, 'processPreIn']);
        
        // Process Pre-OUT → Gate-OUT (Checkers)
        Route::post('/process-preout', [GateinoutController::class, 'processPreOut']);
        
        // Helper endpoints
        Route::get('/clients', [GateinoutController::class, 'getClients']);
        Route::get('/page-record-access', [GateinoutController::class, 'getPageRecordAccess']);
        Route::get('/current-user', [GateinoutController::class, 'getCurrentUser']);
        
        // Dropdown options for Process modals
        Route::get('/status-options', [GateinoutController::class, 'getStatusOptions']);
        Route::get('/sizetype-options', [GateinoutController::class, 'getSizeTypeOptions']);
        Route::get('/load-options', [GateinoutController::class, 'getLoadOptions']);
        Route::get('/docs-fee-preview', [GateinoutController::class, 'getDocsFeePreview']);
        
        // Available containers for Gate OUT (IN yard, not on hold)
        Route::get('/available-containers', [GateinoutController::class, 'getAvailableContainers']);
        Route::post('/validate-container', [GateinoutController::class, 'validateContainer']);
        
        // Booking autocomplete and shipper lookup for Gate OUT modal
        Route::post('/get-bookings-list', [GateinoutController::class, 'getBookingsList']);
        Route::post('/get-shipper', [GateinoutController::class, 'getShipper']);
        
        // Process Gate IN/OUT (final processing)
        Route::post('/process-in', [GateinoutController::class, 'processGateIn']);
        Route::post('/process-out', [GateinoutController::class, 'processGateOut']);
        Route::post('/queue/reorder', [GateinoutController::class, 'reorderQueue']);
        Route::post('/queue/serve', [GateinoutController::class, 'serveQueueEntry']);
        Route::post('/queue/manual', [GateinoutController::class, 'requestManualCapture']);
        Route::post('/queue/status', [GateinoutController::class, 'updateQueueStatus']);
        Route::post('/queue/standby-bulk', [GateinoutController::class, 'bulkStandbyQueueEntries']);
        
        // Get pre-inventory data for React modals (ProcessGateInModal)
        Route::get('/pre-inventory/{containerNo}', [GateinoutController::class, 'getPreInventoryData']);
        
        // Print Gate Pass (EXACT LEGACY FORMAT)
        Route::get('/print-gate-pass/{id}', [GateinoutController::class, 'printGatePass']);
    });

    // Size/Type - Complete API with all legacy actions
    Route::prefix('sizetype')->group(function () {
        // Get all combinations
        Route::get('/', [SizeTypeController::class, 'index']);
        
        // Size-specific operations
        Route::get('/sizes', [SizeTypeController::class, 'getSizes']);
        Route::get('/sizes/active', [SizeTypeController::class, 'getActiveSizes']);
        Route::post('/sizes/toggle-status', [SizeTypeController::class, 'toggleSizeStatus']);
        
        // Type-specific operations
        Route::get('/types', [SizeTypeController::class, 'getTypes']);
        Route::get('/types/active', [SizeTypeController::class, 'getActiveTypes']);
        Route::post('/types/toggle-status', [SizeTypeController::class, 'toggleTypeStatus']);
        
        // Active combinations for dropdown
        Route::get('/active', [SizeTypeController::class, 'getActiveSizeTypes']);
        
        // Statistics
        Route::get('/stats', [SizeTypeController::class, 'getUsageStats']);
        
        // CRUD operations
        Route::post('/', [SizeTypeController::class, 'store']);
        Route::get('/{id}', [SizeTypeController::class, 'show']);
        Route::put('/{id}', [SizeTypeController::class, 'update']);
        Route::delete('/{id}', [SizeTypeController::class, 'destroy']);
        Route::post('/{id}/toggle-status', [SizeTypeController::class, 'toggleStatus']);
    });

    // Ban Containers - Complete ban management
    Route::prefix('bancontainers')->group(function () {
        // List and search
        Route::get('/', [BanContainersController::class, 'index']);
        Route::get('/search', [BanContainersController::class, 'search']);
        Route::post('/check-status', [BanContainersController::class, 'checkBanStatus']);
        
        // Statistics
        Route::get('/stats', [BanContainersController::class, 'getStats']);
        
        // Bulk operations
        Route::post('/bulk-add', [BanContainersController::class, 'bulkAdd']);
        
        // CRUD operations
        Route::post('/', [BanContainersController::class, 'store']);
        Route::get('/{id}', [BanContainersController::class, 'show']);
        Route::put('/{id}', [BanContainersController::class, 'update']);
        Route::delete('/{id}', [BanContainersController::class, 'destroy']);
    });

    // Container Images - Explorer-style file and folder management
    Route::prefix('containerimages')->group(function () {
        Route::get('/page-record-access', [ContainerImagesController::class, 'getPageRecordAccess']);
        Route::get('/list', [ContainerImagesController::class, 'list']);
        Route::get('/file', [ContainerImagesController::class, 'viewFile']);
        Route::post('/upload', [ContainerImagesController::class, 'upload']);
        Route::post('/folders', [ContainerImagesController::class, 'createFolder']);
        Route::get('/download', [ContainerImagesController::class, 'download']);
        Route::post('/download-bulk', [ContainerImagesController::class, 'downloadBulk']);
        Route::post('/rename', [ContainerImagesController::class, 'rename']);
        Route::post('/delete-item', [ContainerImagesController::class, 'deleteItem']);
        Route::post('/delete-bulk', [ContainerImagesController::class, 'deleteBulk']);
    });

    // Truck Plate Images - same explorer functionality, rooted at public/truck_plates
    Route::prefix('truckplateimages')->group(function () {
        Route::get('/page-record-access', [TruckPlateImagesController::class, 'getPageRecordAccess']);
        Route::get('/list', [TruckPlateImagesController::class, 'list']);
        Route::get('/file', [TruckPlateImagesController::class, 'viewFile']);
        Route::post('/upload', [TruckPlateImagesController::class, 'upload']);
        Route::post('/folders', [TruckPlateImagesController::class, 'createFolder']);
        Route::get('/download', [TruckPlateImagesController::class, 'download']);
        Route::post('/download-bulk', [TruckPlateImagesController::class, 'downloadBulk']);
        Route::post('/rename', [TruckPlateImagesController::class, 'rename']);
        Route::post('/delete-item', [TruckPlateImagesController::class, 'deleteItem']);
        Route::post('/delete-bulk', [TruckPlateImagesController::class, 'deleteBulk']);
    });

    // Audit Logs
    Route::get('/audit', [AuditLogsController::class, 'index']);
    Route::get('/audit/users', [AuditLogsController::class, 'getUsers']);

    // Reports - Complete 9 report types
    Route::prefix('reports')->group(function () {
        // Helper endpoints
        Route::get('/clients', [ReportsController::class, 'getClients']);
        
        // New Report Types (Incoming, Outgoing, DMR, DCR)
        Route::get('/incoming', [ReportsController::class, 'incomingReport']);
        Route::post('/incoming/export', [ReportsController::class, 'exportIncomingReport']);
        Route::get('/outgoing', [ReportsController::class, 'outgoingReport']);
        Route::post('/outgoing/export', [ReportsController::class, 'exportOutgoingReport']);
        Route::get('/dmr', [ReportsController::class, 'dmrReport']);
        Route::post('/dmr/export', [ReportsController::class, 'exportDmrReport']);
        Route::get('/dcr', [ReportsController::class, 'dcrReport']);
        Route::post('/dcr/export', [ReportsController::class, 'exportDcrReport']);
        Route::post('/docs-fee/export', [ReportsController::class, 'exportDocsFeeReport']);
        Route::get('/docs-fee/download/{filename}', [ReportsController::class, 'downloadDocsFeeFile'])->where('filename', '[^/]+');
        
        // Main reports
        Route::get('/daily-gate', [ReportsController::class, 'dailyGateReport']);
        Route::get('/inventory-status', [ReportsController::class, 'inventoryStatusReport']);
        Route::get('/client-activity', [ReportsController::class, 'clientActivityReport']);
        Route::get('/billing-summary', [ReportsController::class, 'billingSummaryReport']);
        Route::get('/container-movement', [ReportsController::class, 'containerMovementReport']);
        Route::get('/booking-status', [ReportsController::class, 'bookingStatusReport']);
        Route::get('/hold-containers', [ReportsController::class, 'holdContainersReport']);
        Route::get('/damaged-containers', [ReportsController::class, 'damagedContainersReport']);
        Route::get('/storage-utilization', [ReportsController::class, 'storageUtilizationReport']);
        
        // Export
        Route::post('/export', [ReportsController::class, 'exportReport']);
    });

    // Bookings - Full API with all 12 legacy actions
    Route::prefix('bookings')->group(function () {
        // Main CRUD (5 routes)
        Route::get('/', [BookingController::class, 'index']); // Get active bookings list
        Route::post('/', [BookingController::class, 'store']); // Create booking
        Route::get('/{id}', [BookingController::class, 'show']); // Get single booking
        Route::get('/{id}/edit', [BookingController::class, 'edit']); // Get booking for editing (hashed ID)
        Route::put('/{id}', [BookingController::class, 'update']); // Update booking (hashed ID)
        Route::delete('/{id}', [BookingController::class, 'destroy']); // Delete booking
        
        // Additional Actions (6 routes)
        Route::get('/{id}/containers', [BookingController::class, 'getContainers']); // View containers modal
        Route::get('/search/bookings', [BookingController::class, 'search']); // Search by booking number
        Route::get('/helpers/clients', [BookingController::class, 'getClientList']); // Clients dropdown
        Route::get('/helpers/shipper', [BookingController::class, 'getShipperByBooking']); // Get shipper by booking
        Route::get('/helpers/shipper-autocomplete', [BookingController::class, 'getShipperAutocomplete']); // Shipper autocomplete
        Route::get('/helpers/booking-autocomplete', [BookingController::class, 'getBookingNumberAutocomplete']); // Booking number autocomplete (expired)
        Route::get('/helpers/available-containers', [BookingController::class, 'getAvailableContainers']); // Available containers for gate out
    });

    // Invoices
    Route::apiResource('invoices', InvoiceController::class);
    Route::get('/invoices/{id}/pdf', [InvoiceController::class, 'generatePdf']);

    // Gate Operations
    Route::apiResource('gate-logs', GateController::class)->only(['index', 'show', 'store']);
    Route::get('/gate/statistics', [GateController::class, 'statistics']);

    // Users - Complete API with all legacy features
    Route::prefix('users')->group(function () {
        // List and search
        Route::post('/list', [UsersController::class, 'getList']);
        
        // Dropdowns (MUST come before {hashedId} routes to avoid matching "privileges" or "pages" as hashed IDs)
        Route::get('/privileges', [UsersController::class, 'getPrivileges']); // Get all privileges
        Route::get('/privileges/{privId}/pages', [UsersController::class, 'getPrivilegePages']); // Get pages for specific privilege
        Route::get('/privilege-templates', [UsersController::class, 'getAllPrivilegeTemplates']); // Get all privilege templates
        Route::get('/pages', [UsersController::class, 'getPages']); // Get all pages/modules
        Route::get('/online', [UsersController::class, 'getOnlineUsers']); // Get currently online users
        
        // Validation (specific routes before dynamic routes)
        Route::post('/check-username', [UsersController::class, 'checkUsername']); // Check username availability
        Route::post('/check-email', [UsersController::class, 'checkEmail']); // Check email availability
        
        // Password management (user-level)
        Route::post('/change-password', [UsersController::class, 'changeOwnPassword']); // User changes own password
        
        // CRUD operations (dynamic routes last)
        Route::post('/', [UsersController::class, 'store']); // Create user
        Route::get('/{hashedId}', [UsersController::class, 'getDetails']); // Get user details
        Route::put('/{hashedId}', [UsersController::class, 'update']); // Update user
        Route::delete('/{hashedId}', [UsersController::class, 'delete']); // Delete user
        
        // Privilege Management
        Route::get('/{hashedId}/privileges', [UsersController::class, 'getUserPrivileges']); // Get user's privileges
        Route::put('/{hashedId}/privileges', [UsersController::class, 'updateUserPrivileges']); // Update user's privileges
        Route::put('/{hashedId}/privilege-template', [UsersController::class, 'assignUserPrivilegeTemplate']); // Assign privilege template
        
        // Schedule Management (NEW!)
        Route::get('/{hashedId}/schedule', [UsersController::class, 'getSchedule']); // Get user's work schedule
        Route::put('/{hashedId}/schedule', [UsersController::class, 'updateSchedule']); // Update work schedule
        
        // Login History & Activity (NEW!)
        Route::get('/{hashedId}/login-history', [UsersController::class, 'getLoginHistory']); // Get login history
        Route::get('/{hashedId}/activity-log', [UsersController::class, 'getActivityLog']); // Get activity log
        
        // Password Management (admin-level) (NEW!)
        Route::post('/{hashedId}/reset-password', [UsersController::class, 'resetPassword']); // Admin reset password
        
        // Admin Actions (NEW!)
        Route::post('/{hashedId}/toggle-status', [UsersController::class, 'toggleStatus']); // Activate/Deactivate
        Route::post('/{hashedId}/force-logout', [UsersController::class, 'forceLogout']); // Force logout user
    });

    // EDI configuration and manual dispatch (primary administrator only).
    Route::prefix('edi')->group(function () {
        Route::get('/profiles', [EdiController::class, 'index']);
        Route::get('/clients', [EdiController::class, 'clients']);
        Route::post('/profiles', [EdiController::class, 'store']);
        Route::put('/profiles/{profile}', [EdiController::class, 'update']);
        Route::delete('/profiles/{profile}', [EdiController::class, 'destroy']);
        Route::post('/profiles/{profile}/toggle', [EdiController::class, 'toggle']);
        Route::get('/profiles/{profile}/credentials', [EdiController::class, 'showCredentials']);
        Route::post('/profiles/{profile}/send', [EdiController::class, 'dispatch']);
        Route::post('/profiles/{profile}/generate', [EdiController::class, 'generate']);
        Route::get('/logs', [EdiController::class, 'logs']);
        Route::post('/logs/{log}/retry', [EdiController::class, 'retryLog']);
        Route::get('/logs/{log}/download', [EdiController::class, 'downloadLog']);
        Route::get('/sftp-users', [SftpServerUserController::class, 'index']);
        Route::put('/sftp-port', [SftpServerUserController::class, 'updatePort']);
        Route::post('/sftp-users', [SftpServerUserController::class, 'store']);
        Route::post('/sftp-users/{sftpServerUser}/reset-password', [SftpServerUserController::class, 'resetPassword']);
        Route::post('/sftp-users/{sftpServerUser}/toggle', [SftpServerUserController::class, 'toggle']);
        Route::delete('/sftp-users/{sftpServerUser}', [SftpServerUserController::class, 'destroy']);
    });

    // Audit Logs - Complete API with all legacy features
    Route::prefix('audit')->group(function () {
        // Main audit log list with filters
        Route::get('/', [AuditController::class, 'index']);
        
        // Get audit log details
        Route::get('/{hashedId}', [AuditController::class, 'show']);
        
        // Export to Excel
        Route::post('/export', [AuditController::class, 'export']);
        
        // Statistics
        Route::get('/statistics/dashboard', [AuditController::class, 'statistics']);
        
        // Helper endpoints
        Route::get('/filters/users', [AuditController::class, 'getUsers']);
        
        // User activity
        Route::get('/activity/user', [AuditController::class, 'getUserActivity']);
        
        // Module activity
        Route::get('/activity/module', [AuditController::class, 'getModuleActivity']);
    });
});
