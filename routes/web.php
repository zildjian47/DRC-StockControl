<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProcessController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\BoxTypeController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\ItemCardController;
use App\Http\Controllers\ItemPoImportController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\BomController;
use App\Http\Controllers\InventoryStockController;
use App\Http\Controllers\LotTracerController;
use App\Http\Controllers\InboundController;
use App\Http\Controllers\MaterialOutController;
use App\Http\Controllers\MaterialReturnController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\ProductionNgController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\ReturnToSupplierController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\ProblemDelayController;
use App\Http\Controllers\ScannerPortalController;
use App\Http\Controllers\UserManagementController;

Route::get('/', [AuthenticatedSessionController::class, 'redirectHome'])->name('home');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'active', 'role:PPIC'])
    ->name('dashboard');

Route::get('/dashboard/activity-recap', [DashboardController::class, 'activityRecap'])
    ->middleware(['auth', 'active', 'role:PPIC', 'throttle:120,1,lookup'])
    ->name('dashboard.activity_recap');

Route::middleware(['auth', 'active'])->group(function () {
    // Portal Scanner (Halaman Utama STAFF_MATERIAL, STAFF_FG, & STAFF_QC; juga dapat diakses PPIC)
    Route::get('/scanner-portal', [ScannerPortalController::class, 'index'])->name('scanner.portal');

    // Kartu Info Item Mobile (Read-Only untuk semua role aktif + Scanner Cek Info Stok)
    Route::get('/item-card/scan', [ItemCardController::class, 'scanner'])->name('item_cards.scanner');
    Route::get('/item-card/lookup', [ItemCardController::class, 'lookup'])
        ->middleware('throttle:120,1,lookup')
        ->name('item_cards.lookup');
    Route::get('/item-card/{item}', [ItemCardController::class, 'show'])
        ->whereNumber('item')
        ->name('item_cards.show');

    // Profile (Semua role aktif — hapus akun mandiri dinonaktifkan di controller)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // =========================================================================
    // GRUP 1: KHUSUS PPIC (Master Data, Kontrol Stok, Koreksi, Opname, User, Export, Import PO & WD)
    // =========================================================================
    Route::middleware('role:PPIC')->group(function () {
        // 1. Manufacture Process
        Route::resource('processes', ProcessController::class)->only(['index']);
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::resource('processes', ProcessController::class)->only(['store', 'update', 'destroy']);
        });

        // 2. Master Companies
        Route::resource('companies', CompanyController::class)->only(['index']);
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::resource('companies', CompanyController::class)->only(['store', 'update', 'destroy']);
        });

        // 3. Master Items & Archive (Soft Deletes) + AJAX Info Modal + Cetak Label QR + Import PO & WD
        Route::get('/items/trashed', [ItemController::class, 'trashed'])->name('items.trashed');
        Route::get('/items/qr-print', [ItemController::class, 'qrPrint'])->name('items.qr_print');

        Route::get('/items/po-import', [ItemPoImportController::class, 'index'])->name('items.po_import.index');
        Route::get('/items/po-import/template', [ItemPoImportController::class, 'template'])
            ->middleware('throttle:30,1,po-import')
            ->name('items.po_import.template');
        Route::post('/items/po-import/preview', [ItemPoImportController::class, 'preview'])
            ->middleware('throttle:30,1,po-import')
            ->name('items.po_import.preview');
        Route::post('/items/po-import/preview-wd', [ItemPoImportController::class, 'previewWd'])
            ->middleware('throttle:30,1,po-import')
            ->name('items.po_import.preview_wd');
        Route::post('/items/po-import/commit', [ItemPoImportController::class, 'commit'])
            ->middleware('throttle:30,1,po-import')
            ->name('items.po_import.commit');
        Route::post('/items/po-import/cancel', [ItemPoImportController::class, 'cancel'])
            ->middleware('throttle:30,1,po-import')
            ->name('items.po_import.cancel');

        Route::get('/items/{item}/info', [ItemController::class, 'info'])
            ->whereNumber('item')
            ->middleware('throttle:120,1,item-info')
            ->name('items.info');
        Route::resource('items', ItemController::class)->only(['index']);
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::post('/items/{id}/restore', [ItemController::class, 'restore'])
                ->whereNumber('id')
                ->name('items.restore');
            Route::resource('items', ItemController::class)->only(['store', 'update', 'destroy']);
        });

        // 3B. Master Tipe Box (Opsional pada Master Item, dikelola PPIC)
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::post('/box-types', [BoxTypeController::class, 'store'])->name('box_types.store');
            Route::put('/box-types/{boxType}', [BoxTypeController::class, 'update'])
                ->whereNumber('boxType')
                ->name('box_types.update');
            Route::delete('/box-types/{boxType}', [BoxTypeController::class, 'destroy'])
                ->whereNumber('boxType')
                ->name('box_types.destroy');
        });

        // 4. Bill of Materials (BOM) & Arsip BOM Nonaktif (Soft Deletes)
        Route::get('/boms/trashed', [BomController::class, 'trashed'])->name('boms.trashed');
        Route::resource('boms', BomController::class)->only(['index']);
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::post('/boms/{id}/restore', [BomController::class, 'restore'])
                ->whereNumber('id')
                ->name('boms.restore');
            Route::resource('boms', BomController::class)->only(['store', 'destroy']);
        });

        // 5. Inventory Stocks
        Route::get('/inventory-stocks', [InventoryStockController::class, 'index'])->name('inventory_stocks.index');

        // 6. Lot Tracers (Meja Kontrol WIP)
        Route::get('/lot-tracers', [LotTracerController::class, 'index'])->name('lot_tracers.index');
        Route::patch('/lot-tracers/{lotTracer}/set-finish', [LotTracerController::class, 'finish'])
            ->whereNumber('lotTracer')
            ->middleware('throttle:60,1,tx-store')
            ->name('lot_tracers.set_finish');
        Route::post('/lot-tracers/bulk-finish', [LotTracerController::class, 'bulkFinish'])
            ->middleware('throttle:30,1,lot-bulk')
            ->name('lot_tracers.bulk_finish');

        // 7. Seluruh Aksi Koreksi PPIC (verify-batch)
        Route::middleware('throttle:60,1,tx-verify')->group(function () {
            Route::post('/inbounds/verify-batch', [InboundController::class, 'verifyBatch'])->name('inbounds.verify_batch');
            Route::post('/material-outs/verify-batch', [MaterialOutController::class, 'verifyBatch'])->name('material_outs.verify_batch');
            Route::post('/material-returns/verify-batch', [MaterialReturnController::class, 'verifyBatch'])->name('material_returns.verify_batch');
            Route::post('/productions/verify-batch', [ProductionController::class, 'verifyBatch'])->name('productions.verify_batch');
            Route::post('/deliveries/verify-batch', [DeliveryController::class, 'verifyBatch'])->name('deliveries.verify_batch');
            Route::post('/return-to-suppliers/verify-batch', [ReturnToSupplierController::class, 'verifyBatch'])->name('return_to_suppliers.verify_batch');
            Route::post('/production-ngs/verify-batch', [ProductionNgController::class, 'verifyBatch'])->name('production_ngs.verify_batch');
        });

        // 8. Stock Adjustments (Desktop & Mobile Scanner khusus PPIC)
        Route::get('/stock-adjustments/lookup', [StockAdjustmentController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('stock_adjustments.lookup');
        Route::get('/stock-adjustments', [StockAdjustmentController::class, 'index'])->name('stock_adjustments.index');
        Route::post('/stock-adjustments', [StockAdjustmentController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('stock_adjustments.store');

        // 9. Problem Delays / Delay Delivery (Desktop khusus PPIC)
        Route::resource('problem-delays', ProblemDelayController::class)
            ->only(['index'])
            ->names(['index' => 'problem_delays.index']);
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::resource('problem-delays', ProblemDelayController::class)
                ->only(['store', 'update', 'destroy'])
                ->names([
                    'store'   => 'problem_delays.store',
                    'update'  => 'problem_delays.update',
                    'destroy' => 'problem_delays.destroy',
                ]);
        });

        // 10. Manajemen User (ACC Pendaftar, Edit Role, Nonaktifkan, Kirim Link Reset)
        Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
        Route::middleware('throttle:60,1,tx-store')->group(function () {
            Route::patch('/users/{user}/approve', [UserManagementController::class, 'approve'])
                ->whereNumber('user')
                ->name('users.approve');
            Route::put('/users/{user}', [UserManagementController::class, 'update'])
                ->whereNumber('user')
                ->name('users.update');
            Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])
                ->whereNumber('user')
                ->name('users.destroy');
        });
        Route::post('/users/{user}/send-reset-link', [UserManagementController::class, 'sendResetLink'])
            ->whereNumber('user')
            ->middleware('throttle:10,1,reset-link')
            ->name('users.send_reset_link');

        // 11. Export Laporan Excel (.xlsx) & PDF (Terfilter Penuh, Khusus PPIC)
        Route::prefix('exports')->name('exports.')->middleware('throttle:30,1,exports')->group(function () {
            Route::get('/stock', [ExportController::class, 'stock'])->name('stock');
            Route::get('/material-distribution', [ExportController::class, 'materialDistribution'])->name('material_distribution');
            Route::get('/activity-recap', [ExportController::class, 'activityRecap'])->name('activity_recap');
            Route::get('/lot-tracers', [ExportController::class, 'lotTracers'])->name('lot_tracers');
            Route::get('/inbounds', [ExportController::class, 'inbounds'])->name('inbounds');
            Route::get('/material-outs', [ExportController::class, 'materialOuts'])->name('material_outs');
            Route::get('/material-returns', [ExportController::class, 'materialReturns'])->name('material_returns');
            Route::get('/productions', [ExportController::class, 'productions'])->name('productions');
            Route::get('/deliveries', [ExportController::class, 'deliveries'])->name('deliveries');
            Route::get('/return-to-suppliers', [ExportController::class, 'returnToSuppliers'])->name('return_to_suppliers');
            Route::get('/stock-adjustments', [ExportController::class, 'stockAdjustments'])->name('stock_adjustments');
            Route::get('/production-ngs', [ExportController::class, 'productionNgs'])->name('production_ngs');
            Route::get('/problem-delays', [ExportController::class, 'problemDelays'])->name('problem_delays');
            Route::get('/items', [ExportController::class, 'items'])->name('items');
            Route::get('/boms', [ExportController::class, 'boms'])->name('boms');
            Route::get('/items/{item}/history', [ExportController::class, 'itemHistory'])
                ->whereNumber('item')
                ->name('item_history');
        });
    });

    // =========================================================================
    // GRUP 2: PPIC & STAFF_MATERIAL (Inbound, Material Out, Material Return, RTS)
    // =========================================================================
    Route::middleware('role:PPIC,STAFF_MATERIAL')->group(function () {
        // Inbounds
        Route::get('/inbounds/lookup', [InboundController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('inbounds.lookup');
        Route::get('/inbounds', [InboundController::class, 'index'])->middleware('scanner.staff')->name('inbounds.index');
        Route::post('/inbounds', [InboundController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('inbounds.store');

        // Material Outs
        Route::get('/material-outs/lookup', [MaterialOutController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('material_outs.lookup');
        Route::get('/material-outs', [MaterialOutController::class, 'index'])->middleware('scanner.staff')->name('material_outs.index');
        Route::post('/material-outs', [MaterialOutController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('material_outs.store');

        // Material Returns
        Route::get('/material-returns/lookup', [MaterialReturnController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('material_returns.lookup');
        Route::get('/material-returns', [MaterialReturnController::class, 'index'])->middleware('scanner.staff')->name('material_returns.index');
        Route::post('/material-returns', [MaterialReturnController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('material_returns.store');

        // Return to Suppliers
        Route::get('/return-to-suppliers/lookup', [ReturnToSupplierController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('return_to_suppliers.lookup');
        Route::get('/return-to-suppliers', [ReturnToSupplierController::class, 'index'])->middleware('scanner.staff')->name('return_to_suppliers.index');
        Route::post('/return-to-suppliers', [ReturnToSupplierController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('return_to_suppliers.store');
    });

    // =========================================================================
    // GRUP 3: PPIC & STAFF_FG (Production, Delivery)
    // =========================================================================
    Route::middleware('role:PPIC,STAFF_FG')->group(function () {
        // Productions
        Route::get('/productions/lookup', [ProductionController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('productions.lookup');
        Route::get('/productions', [ProductionController::class, 'index'])->middleware('scanner.staff')->name('productions.index');
        Route::post('/productions', [ProductionController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('productions.store');

        // Deliveries
        Route::get('/deliveries/lookup', [DeliveryController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('deliveries.lookup');
        Route::get('/deliveries', [DeliveryController::class, 'index'])->middleware('scanner.staff')->name('deliveries.index');
        Route::post('/deliveries', [DeliveryController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('deliveries.store');
    });

    // =========================================================================
    // GRUP 4: PPIC & STAFF_QC (Form Production NG)
    // =========================================================================
    Route::middleware('role:PPIC,STAFF_QC')->group(function () {
        // Form Production NG
        Route::get('/production-ngs/lookup', [ProductionNgController::class, 'lookup'])
            ->middleware('throttle:120,1,lookup')
            ->name('production_ngs.lookup');
        Route::get('/production-ngs', [ProductionNgController::class, 'index'])->middleware('scanner.staff')->name('production_ngs.index');
        Route::post('/production-ngs', [ProductionNgController::class, 'store'])
            ->middleware('throttle:60,1,tx-store')
            ->name('production_ngs.store');
    });
});

require __DIR__.'/auth.php';