<?php

namespace Tests\Feature;

use App\Models\Bom;
use App\Models\Company;
use App\Models\Inbound;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\MaterialOut;
use App\Models\MaterialReturn;
use App\Models\Process;
use App\Models\Production;
use App\Models\ProductionNg;
use App\Models\User;
use App\Services\ExcelExportService;
use App\Services\StockSnapshotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class StabilizationRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function createPpic(): User
    {
        return User::create([
            'name'              => 'Admin PPIC',
            'username'          => 'ppic.reg',
            'email'             => 'ppic.reg@drc.co.id',
            'password'          => Hash::make('password123'),
            'role'              => User::ROLE_PPIC,
            'status'            => User::STATUS_ACTIVE,
            'email_verified_at' => now(),
        ]);
    }

    public function test_bom_store_rejects_supplier_komponen_as_target_output(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP1', 'company_name' => 'PT Supplier 1', 'type_company' => 'SUPPLIER']);
        $internal = Company::create(['company_code' => 'DRC', 'company_name' => 'PT Internal', 'type_company' => 'INTERNAL']);
        $process  = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

        $rm = Item::create([
            'part_no'    => 'RM-01',
            'part_name'  => 'COIL STEEL',
            'type'       => 'RM',
            'uom'        => 'KG',
            'company_id' => $supplier->id,
        ]);

        $kompSupplier = Item::create([
            'part_no'    => 'KM-SUP-01',
            'part_name'  => 'BOLT SUPPLIER',
            'type'       => 'KOMPONEN',
            'uom'        => 'PCS',
            'company_id' => $supplier->id,
        ]);

        $kompInternal = Item::create([
            'part_no'    => 'KM-INT-01',
            'part_name'  => 'BRACKET INTERNAL',
            'type'       => 'KOMPONEN',
            'uom'        => 'PCS',
            'company_id' => $internal->id,
        ]);

        // Ditolak: KOMPONEN ber-perusahaan SUPPLIER tidak boleh jadi Target Output BOM
        $respReject = $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $process->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $rm->id]],
            'outputs'       => [['item_id' => $kompSupplier->id, 'usages' => [0 => '1']]],
        ]);
        $respReject->assertSessionHas('error');
        $this->assertDatabaseCount('boms', 0);

        // Diterima: KOMPONEN ber-perusahaan INTERNAL sah menjadi Target Output BOM
        $respOk = $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $process->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $rm->id]],
            'outputs'       => [['item_id' => $kompInternal->id, 'usages' => [0 => '1']]],
        ]);
        $respOk->assertSessionHas('success');
        $this->assertDatabaseCount('boms', 1);
    }

    public function test_material_out_blocks_bom_with_archived_companion_item(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP2', 'company_name' => 'PT Supplier 2', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUST2', 'company_name' => 'PT Customer 2', 'type_company' => 'CUSTOMER']);
        $process  = Process::create(['process_name' => 'ASSY', 'process_code' => 'A']);

        $rm = Item::create([
            'part_no' => 'RM-TRG', 'part_name' => 'PLATE TRIGGER', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id,
        ]);
        $comp = Item::create([
            'part_no' => 'KM-PEND', 'part_name' => 'NUT PENDAMPING', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id,
        ]);
        $fg = Item::create([
            'part_no' => 'FG-ASSY', 'part_name' => 'ASSY PART', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
        ]);

        InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $comp->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        Bom::create([
            'bom_group' => 'MI-1-TEST1', 'process_id' => $process->id, 'output_item_id' => $fg->id,
            'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);
        Bom::create([
            'bom_group' => 'MI-1-TEST1', 'process_id' => $process->id, 'output_item_id' => $fg->id,
            'input_item_id' => $comp->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false,
        ]);

        // Arsipkan komponen pendamping
        $comp->delete();

        $lookup = $this->actingAs($ppic)->getJson(route('material_outs.lookup', [
            'step'             => 2,
            'code'             => 'ITEM:' . $fg->id,
            'material_item_id' => $rm->id,
        ]));
        $lookup->assertOk()->assertJson(['ok' => false]);

        $currentLot = now()->format('y') . chr(64 + now()->month) . 'A0901';
        $store      = $this->actingAs($ppic)->post(route('material_outs.store'), [
            'material_item_id' => $rm->id,
            'target_item_id'   => $fg->id,
            'lot_number'       => $currentLot,
            'qty'              => '10',
            'bom_group'        => 'MI-1-TEST1',
        ]);
        $store->assertSessionHas('error');
        $this->assertStringContainsString('dinonaktifkan', (string) session('error'));
        $this->assertDatabaseCount('material_outs', 0);
        $this->assertEquals(50.0, (float) InventoryStock::where('item_id', $rm->id)->value('current_stock'));
    }

    public function test_material_out_enforces_current_year_month_and_process_code_prefix(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 9, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP12', 'company_name' => 'PT Supplier 12', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS12', 'company_name' => 'PT Customer 12', 'type_company' => 'CUSTOMER']);
            $process  = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create([
                'part_no' => 'RM-LOT12', 'part_name' => 'SHEET LOT 12', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id,
            ]);
            $fg = Item::create([
                'part_no' => 'FG-LOT12', 'part_name' => 'PART LOT 12', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
            ]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

            Bom::create([
                'bom_group' => 'SG-12-LOT01', 'process_id' => $process->id, 'output_item_id' => $fg->id,
                'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
            ]);

            // Lookup langkah 2 wajib mengembalikan metadata periode server (26L · Desember 2026)
            $lookup = $this->actingAs($ppic)->getJson(route('material_outs.lookup', [
                'step'             => 2,
                'code'             => 'ITEM:' . $fg->id,
                'material_item_id' => $rm->id,
            ]));
            $lookup->assertOk()->assertJsonPath('ok', true)
                ->assertJsonPath('lot_period_meta.year', '26')
                ->assertJsonPath('lot_period_meta.month_code', 'L')
                ->assertJsonPath('lot_period_meta.period', '26L')
                ->assertJsonPath('lot_period_meta.month_name', 'Desember');

            // 1. Ditolak: tahun salah (25)
            $this->actingAs($ppic)->post(route('material_outs.store'), [
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '25LS0001',
                'qty'              => '10',
                'bom_group'        => 'SG-12-LOT01',
            ])->assertSessionHas('error');
            $this->assertDatabaseCount('material_outs', 0);

            // 2. Ditolak: bulan salah (K = November, padahal berjalan L = Desember)
            $this->actingAs($ppic)->post(route('material_outs.store'), [
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26KS0001',
                'qty'              => '10',
                'bom_group'        => 'SG-12-LOT01',
            ])->assertSessionHas('error');
            $this->assertDatabaseCount('material_outs', 0);

            // 3. Ditolak: kode proses salah (W, wajib S)
            $this->actingAs($ppic)->post(route('material_outs.store'), [
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LW0001',
                'qty'              => '10',
                'bom_group'        => 'SG-12-LOT01',
            ])->assertSessionHas('error');
            $this->assertDatabaseCount('material_outs', 0);

            // 4. Diterima: prefix 26LS sesuai tahun, bulan, dan kode proses
            $this->actingAs($ppic)->post(route('material_outs.store'), [
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LS0001',
                'qty'              => '10',
                'bom_group'        => 'SG-12-LOT01',
            ])->assertSessionHas('success');
            $this->assertDatabaseHas('lot_tracers', ['lot_number' => '26LS0001']);
            $this->assertEquals(40.0, (float) InventoryStock::where('item_id', $rm->id)->value('current_stock'));

            // 5. Koreksi verifyBatch pada Lot bulan sebelumnya (26KS0099) wajib tetap diizinkan
            $oldOut = MaterialOut::create([
                'date_time'        => now()->copy()->subMonth(),
                'user_id'          => $ppic->id,
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26KS0099',
                'bom_group'        => 'SG-12-LOT01',
                'qty'              => 10,
                'qty_check'        => 'TERCATAT',
            ]);
            $oldLot = LotTracer::create([
                'lot_number'          => '26KS0099',
                'bom_group'           => 'SG-12-LOT01',
                'process_id'          => $process->id,
                'material_item_id'    => $rm->id,
                'target_item_id'      => $fg->id,
                'qty_material_out'    => 10,
                'qty_material_return' => 0,
                'target_qty_estimasi' => 10,
                'actual_qty_prod'     => 0,
                'qty_ng'              => 0,
                'qty_wip'             => 10,
                'status_lot'          => 'ON PROGRESS',
            ]);

            $this->actingAs($ppic)->post(route('material_outs.verify_batch'), [
                'items' => [
                    $oldOut->id => [
                        'qty_check'        => 'DIKOREKSI',
                        'actual_qty'       => '12',
                        'correction_notes' => 'Koreksi lot bulan lalu',
                    ],
                ],
            ])->assertSessionHas('success');

            $this->assertEquals(12.0, (float) $oldOut->fresh()->qty);
            $this->assertEquals(12.0, (float) $oldLot->fresh()->qty_material_out);
            $this->assertEquals(38.0, (float) InventoryStock::where('item_id', $rm->id)->value('current_stock'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_production_ng_lookup_and_store_enforce_positive_stock_and_active_item(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP3', 'company_name' => 'PT Supplier 3', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUST3', 'company_name' => 'PT Customer 3', 'type_company' => 'CUSTOMER']);
        $process  = Process::create(['process_name' => 'PRESS', 'process_code' => 'P']);

        $rm = Item::create([
            'part_no' => 'RM-03', 'part_name' => 'SHEET 03', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id,
        ]);
        $fg = Item::create([
            'part_no' => 'FG-03', 'part_name' => 'PART 03', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
        ]);

        // Stok gudang 0 padahal Act FG di Lot masih 20 (mis. barang sudah habis terkirim)
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        $lot = LotTracer::create([
            'lot_number'          => '26JP0902',
            'process_id'          => $process->id,
            'material_item_id'    => $rm->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 20,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 20,
            'actual_qty_prod'     => 20,
            'qty_ng'              => 0,
            'qty_wip'             => 0,
            'status_lot'          => 'ON PROGRESS',
        ]);

        $lookupZero = $this->actingAs($ppic)->getJson(route('production_ngs.lookup', ['code' => 'ITEM:' . $fg->id]));
        $lookupZero->assertOk()->assertJson(['ok' => false]);

        // Jika stok ada tetapi item sudah diarsipkan, store() wajib menolak
        InventoryStock::where('item_id', $fg->id)->update(['current_stock' => 20]);
        $fg->delete();

        $storeArchived = $this->actingAs($ppic)->post(route('production_ngs.store'), [
            'lot_tracer_id'  => $lot->id,
            'qty_ng'         => '2',
            'problem_reason' => 'MATERIAL',
        ]);
        $storeArchived->assertSessionHas('error');
        $this->assertDatabaseCount('production_ngs', 0);
    }

    public function test_stock_snapshot_pot_max_avoids_float_precision_loss_and_rm_info_wip_matches(): void
    {
        $supplier = Company::create(['company_code' => 'SUP4', 'company_name' => 'PT Supplier 4', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUST4', 'company_name' => 'PT Customer 4', 'type_company' => 'CUSTOMER']);
        $process  = Process::create(['process_name' => 'SHEARING', 'process_code' => 'H']);

        $rm = Item::create([
            'part_no' => 'RM-FLT', 'part_name' => 'COIL FLOAT', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id,
        ]);
        $fg = Item::create([
            'part_no' => 'FG-FLT', 'part_name' => 'PART FLOAT', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
        ]);

        // Kasus klasik IEEE-754: 0.3 / 0.1 = 2.9999999999999996 -> harus menghasilkan Potensi Max = 3
        InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 0.30, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        Bom::create([
            'bom_group'         => 'SG-1-FLT01',
            'process_id'        => $process->id,
            'output_item_id'    => $fg->id,
            'input_item_id'     => $rm->id,
            'qty_usage'         => 0.1,
            'qty_usage_display' => '0.1',
            'is_trigger'        => true,
        ]);

        LotTracer::create([
            'lot_number'          => '26JH0903',
            'bom_group'           => 'SG-1-FLT01',
            'process_id'          => $process->id,
            'material_item_id'    => $rm->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 10,
            'qty_material_return' => 2,
            'target_qty_estimasi' => 80,
            'actual_qty_prod'     => 30, // terpakai 3.0 KG, sisa di mesin = 5.0 KG
            'qty_ng'              => 0,
            'qty_wip'             => 50,
            'status_lot'          => 'ON PROGRESS',
        ]);

        $built = app(StockSnapshotService::class)->buildAll();
        $fgRow = $built['items']->firstWhere('id', $fg->id);
        $rmRow = $built['items']->firstWhere('id', $rm->id);

        $this->assertEquals(3.0, (float) $fgRow['pot_max']);
        $this->assertEquals(5.0, (float) $rmRow['wip_active']);

        // Modal Informasi Item & Kartu Mobile untuk RM harus melaporkan wip_qty identik (5.0)
        $rm->refresh()->load(['company', 'inventoryStock', 'bomsAsInput', 'bomsAsOutput']);
        $this->assertEquals(5.0, (float) $rm->material_info_payload['wip_qty']);
    }

    public function test_lot_tracer_preload_prioritizes_active_bom_over_trashed_bom_for_legacy_lot(): void
    {
        $supplier = Company::create(['company_code' => 'SUP5', 'company_name' => 'PT Supplier 5', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUST5', 'company_name' => 'PT Customer 5', 'type_company' => 'CUSTOMER']);
        $process  = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

        $rm = Item::create(['part_no' => 'RM-LG', 'part_name' => 'RM LEGACY', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $fg = Item::create(['part_no' => 'FG-LG', 'part_name' => 'FG LEGACY', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        $oldBom = Bom::create([
            'bom_group' => null, 'process_id' => $process->id, 'output_item_id' => $fg->id,
            'input_item_id' => $rm->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => true,
        ]);
        $oldBom->delete();

        $activeBom = Bom::create([
            'bom_group' => 'SG-1-NEW01', 'process_id' => $process->id, 'output_item_id' => $fg->id,
            'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);

        $lot = LotTracer::create([
            'lot_number'          => '26JS0904',
            'bom_group'           => null,
            'process_id'          => $process->id,
            'material_item_id'    => $rm->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 10,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 10,
            'actual_qty_prod'     => 4,
            'qty_ng'              => 0,
            'qty_wip'             => 6,
            'status_lot'          => 'ON PROGRESS',
        ]);

        $lots = LotTracer::where('id', $lot->id)->get();
        LotTracer::preloadForCollection($lots);

        $resolved = $lots->first()->resolveTriggerBom();
        $this->assertNotNull($resolved);
        $this->assertEquals($activeBom->id, $resolved->id);
    }

    public function test_po_import_preview_wd_preserves_excel_row_wd_for_zero_po_item(): void
    {
        $ppic     = $this->createPpic();
        $customer = Company::create(['company_code' => 'CUST6', 'company_name' => 'PT Customer 6', 'type_company' => 'CUSTOMER']);

        $itemZeroPo = Item::create([
            'part_no' => 'FG-ZPO', 'part_name' => 'ITEM ZERO PO', 'type' => 'FG', 'uom' => 'PCS',
            'company_id' => $customer->id, 'qty_po' => 0, 'working_days' => 20, 'qty_kanban' => 10,
        ]);
        $itemWithPo = Item::create([
            'part_no' => 'FG-WPO', 'part_name' => 'ITEM WITH PO', 'type' => 'FG', 'uom' => 'PCS',
            'company_id' => $customer->id, 'qty_po' => 100, 'working_days' => 20, 'qty_kanban' => 10,
        ]);

        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['ID', 'Part No', 'Qty PO Baru', 'WD Baru'],
            [$itemZeroPo->id, $itemZeroPo->part_no, null, 18],
            [$itemWithPo->id, $itemWithPo->part_no, 200, null],
        ]);

        $tmpPath = tempnam(sys_get_temp_dir(), 'po_wd_') . '.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        try {
            $upload = new UploadedFile(
                $tmpPath,
                'po_wd.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $this->actingAs($ppic)->post(route('items.po_import.preview'), ['file' => $upload])
                ->assertRedirect(route('items.po_import.index'));

            // Terapkan WD massal 22 hanya untuk item ber-PO > 0 (include_zero_po = 0)
            $this->actingAs($ppic)->post(route('items.po_import.preview_wd'), [
                'bulk_wd'          => 22,
                'apply_to_preview' => 1,
                'include_zero_po'  => 0,
            ])->assertRedirect(route('items.po_import.index'));

            $preview = session('po_import_preview');
            $changes = collect($preview['changes'] ?? []);

            $zeroRow = $changes->firstWhere('item_id', $itemZeroPo->id);
            $withRow = $changes->firstWhere('item_id', $itemWithPo->id);

            $this->assertNotNull($zeroRow, 'Baris WD Baru dari Excel untuk item Qty PO = 0 wajib dipertahankan.');
            $this->assertEquals(18, (int) $zeroRow['new_working_days']);
            $this->assertEquals(22, (int) $withRow['new_working_days']);
            $this->assertEquals(200.0, (float) $withRow['new_qty_po']);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_password_reset_purges_existing_database_sessions(): void
    {
        $user = $this->createPpic();
        config(['session.driver' => 'database']);

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->insert([
                'id'            => 'stale-session-id-001',
                'user_id'       => $user->id,
                'ip_address'    => '127.0.0.1',
                'user_agent'    => 'PHPUnit',
                'payload'       => base64_encode('test'),
                'last_activity' => time(),
            ]);
        }

        $token = Password::broker()->createToken($user);

        $resp = $this->post(route('password.store'), [
            'token'                 => $token,
            'email'                 => $user->email,
            'password'              => 'NewStrongPass123!',
            'password_confirmation' => 'NewStrongPass123!',
        ]);

        $resp->assertRedirect(route('login'));
        if (Schema::hasTable('sessions')) {
            $this->assertDatabaseMissing('sessions', ['id' => 'stale-session-id-001']);
        }
    }

    public function test_blade_templates_follow_alpine_root_and_central_calc_guardrails(): void
    {
        $viewsDir = resource_path('views');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir));

        $badElFiles   = [];
        $badFuncFiles = [];

        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $content = file_get_contents($file->getPathname()) ?: '';
            $relPath = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());

            if (preg_match('/this\.\$el\.querySelectorAll\(\s*[\'"]tbody/i', $content)) {
                $badElFiles[] = $relPath;
            }
            if (preg_match('/Function\(\s*[\'"]return\s*\(/i', $content)) {
                $badFuncFiles[] = $relPath;
            }
        }

        $this->assertSame([], $badElFiles, 'Ditemukan this.$el.querySelectorAll(tbody...) yang rawan bug Alpine scope: ' . implode(', ', $badElFiles));
        $this->assertSame([], $badFuncFiles, 'Ditemukan kalkulator Function(return...) sloppy mode (wajib gunakan window.DRCCalc): ' . implode(', ', $badFuncFiles));
    }

    public function test_bom_calculator_parser_supports_unary_plus_matching_frontend_drccalc(): void
    {
        $this->assertEquals(15.0, Bom::parseCalculatorValue('+10+5'));
        $this->assertEquals(6.0, Bom::parseCalculatorValue('(+2)*3'));
        $this->assertEquals(10.0, Bom::parseCalculatorValue('010'));
        $this->assertNull(Bom::parseCalculatorValue('10++5'));
        $this->assertNull(Bom::parseCalculatorValue('10*-5'));
    }

    public function test_material_return_lookup_step1_rejects_when_all_lot_targets_are_archived(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP7', 'company_name' => 'PT Supplier 7', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUST7', 'company_name' => 'PT Customer 7', 'type_company' => 'CUSTOMER']);
        $process  = Process::create(['process_name' => 'BENDING', 'process_code' => 'B']);

        $rm = Item::create(['part_no' => 'RM-MR1', 'part_name' => 'RM RETURN ARCH', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
        $fg = Item::create(['part_no' => 'FG-MR1', 'part_name' => 'FG RETURN ARCH', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        LotTracer::create([
            'lot_number'          => '26JB0907',
            'process_id'          => $process->id,
            'material_item_id'    => $rm->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 10,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 10,
            'actual_qty_prod'     => 0,
            'qty_ng'              => 0,
            'qty_wip'             => 10,
            'status_lot'          => 'ON PROGRESS',
        ]);

        // Arsipkan satu-satunya target output pada Lot aktif
        $fg->delete();

        $res = $this->actingAs($ppic)->getJson(route('material_returns.lookup', [
            'step' => 1,
            'code' => 'ITEM:' . $rm->id,
        ]));

        $res->assertOk()->assertJson(['ok' => false]);
    }

    public function test_production_ng_desktop_index_excludes_lots_with_zero_warehouse_stock(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP8', 'company_name' => 'PT Supplier 8', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUST8', 'company_name' => 'PT Customer 8', 'type_company' => 'CUSTOMER']);
        $process  = Process::create(['process_name' => 'WELDING', 'process_code' => 'W']);

        $rm  = Item::create(['part_no' => 'RM-NG8', 'part_name' => 'RM NG8', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $fg0 = Item::create(['part_no' => 'FG-NG0', 'part_name' => 'FG STOK NOL', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);
        $fg1 = Item::create(['part_no' => 'FG-NG1', 'part_name' => 'FG STOK ADA', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        InventoryStock::create(['item_id' => $fg0->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);
        InventoryStock::create(['item_id' => $fg1->id, 'current_stock' => 15, 'status_stock' => 'NORMAL STOCK']);

        LotTracer::create([
            'lot_number' => '26JW0908', 'process_id' => $process->id, 'material_item_id' => $rm->id, 'target_item_id' => $fg0->id,
            'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 20,
            'actual_qty_prod' => 20, 'qty_ng' => 0, 'qty_wip' => 0, 'status_lot' => 'ON PROGRESS',
        ]);
        LotTracer::create([
            'lot_number' => '26JW0909', 'process_id' => $process->id, 'material_item_id' => $rm->id, 'target_item_id' => $fg1->id,
            'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 20,
            'actual_qty_prod' => 15, 'qty_ng' => 0, 'qty_wip' => 5, 'status_lot' => 'ON PROGRESS',
        ]);

        $resp = $this->actingAs($ppic)->get(route('production_ngs.index'));
        $resp->assertOk();

        $activeLots = $resp->viewData('activeLots');
        $this->assertFalse($activeLots->contains('lot_number', '26JW0908'));
        $this->assertTrue($activeLots->contains('lot_number', '26JW0909'));
    }

    public function test_lot_tracer_finished_at_finished_by_bulk_finish_guardrails_and_export_filters(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 11, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP9', 'company_name' => 'PT Supplier 9', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUST9', 'company_name' => 'PT Customer 9', 'type_company' => 'CUSTOMER']);
            $process  = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => null, 'part_name' => 'COIL SPHC 2.0', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-LT9', 'part_name' => 'PART LOT AGE', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            Bom::create([
                'bom_group' => 'SG-1-LT9', 'process_id' => $process->id, 'output_item_id' => $fg->id,
                'input_item_id' => $rm->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
            ]);

            $makeLot = function (string $lotNo, float $actProd, float $wip, Carbon $createdAt) use ($process, $rm, $fg): LotTracer {
                $lot = LotTracer::create([
                    'lot_number'          => $lotNo,
                    'bom_group'           => 'SG-1-LT9',
                    'process_id'          => $process->id,
                    'material_item_id'    => $rm->id,
                    'target_item_id'      => $fg->id,
                    'qty_material_out'    => 10,
                    'qty_material_return' => 0,
                    'target_qty_estimasi' => 20,
                    'actual_qty_prod'     => $actProd,
                    'qty_ng'              => 0,
                    'qty_wip'             => $wip,
                    'status_lot'          => 'ON PROGRESS',
                ]);
                DB::table('lot_tracers')->where('id', $lot->id)->update([
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
                return $lot->fresh();
            };

            $lotOverdueReady = $makeLot('26JS0001', 20, 0,  now()->copy()->subDays(35)); // Overdue + WIP 0
            $lotNormalReady  = $makeLot('26LS0002', 20, 0,  now()->copy()->subDays(5));  // Normal + WIP 0
            $lotOverdueWip   = $makeLot('26JS0003', 15, 5,  now()->copy()->subDays(40)); // Overdue + WIP > 0 (>0%)
            $lotOverdueZero  = $makeLot('26JS0004', 0,  20, now()->copy()->subDays(42)); // Overdue + 0% (Wajib diblokir massal)
            $lotNormalWip    = $makeLot('26LS0005', 10, 10, now()->copy()->subDays(3));  // Normal + WIP > 0

            // 1. Export filter kombinasi independen: Overdue + WIP > 0 Sedang Berjalan -> hanya 26JS0003
            $expResp = $this->actingAs($ppic)->get(route('exports.lot_tracers', [
                'age_group' => 'overdue',
                'wip_state' => 'wip_progress',
            ]))->assertOk();

            $tmp = tempnam(sys_get_temp_dir(), 'lt_exp_');
            file_put_contents($tmp, $expResp->streamedContent());
            try {
                $sheet = IOFactory::load($tmp)->getActiveSheet();
                $this->assertSame('Tgl Dibuat', (string) $sheet->getCell('D5')->getValue());
                $this->assertSame('Tgl Close', (string) $sheet->getCell('E5')->getValue());
                $this->assertSame('Durasi (Hr)', (string) $sheet->getCell('F5')->getValue());
                $this->assertSame('Ditutup Oleh', (string) $sheet->getCell('G5')->getValue());
                $this->assertSame('26JS0003', (string) $sheet->getCell('B6')->getValue());
                $this->assertEquals(40, (int) $sheet->getCell('F6')->getValue());
                $this->assertSame('-', (string) $sheet->getCell('G6')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B7')->getValue());
            } finally {
                @unlink($tmp);
            }

            // 2. Bulk Finish Tab 1 (mode=ready, scope=overdue_ready) -> hanya menutup 26JS0001 + catat finished_by
            $this->actingAs($ppic)->post(route('lot_tracers.bulk_finish'), [
                'mode'  => 'ready',
                'scope' => 'overdue_ready',
            ])->assertRedirect(route('lot_tracers.index'))
              ->assertSessionHas('success');

            $lotOverdueReady->refresh();
            $this->assertSame('FINISH', $lotOverdueReady->status_lot);
            $this->assertNotNull($lotOverdueReady->finished_at);
            $this->assertEquals($ppic->id, (int) $lotOverdueReady->finished_by);
            $this->assertSame('ON PROGRESS', $lotNormalReady->fresh()->status_lot);

            // Verifikasi Export Lot FINISH menampilkan nama petugas penutup pada kolom Ditutup Oleh
            $expFin = $this->actingAs($ppic)->get(route('exports.lot_tracers', [
                'status' => 'FINISH',
            ]))->assertOk();

            $tmpFin = tempnam(sys_get_temp_dir(), 'lt_fin_');
            file_put_contents($tmpFin, $expFin->streamedContent());
            try {
                $sheetFin = IOFactory::load($tmpFin)->getActiveSheet();
                $this->assertSame('26JS0001', (string) $sheetFin->getCell('B6')->getValue());
                $this->assertSame('Admin PPIC', (string) $sheetFin->getCell('G6')->getValue());
            } finally {
                @unlink($tmpFin);
            }

            // 3. Bulk Finish Tab 1 (mode=ready, scope=all_ready) -> menutup 26LS0002, tidak menyentuh WIP > 0
            $this->actingAs($ppic)->post(route('lot_tracers.bulk_finish'), [
                'mode'  => 'ready',
                'scope' => 'all_ready',
            ])->assertRedirect(route('lot_tracers.index'))
              ->assertSessionHas('success');

            $lotNormalReady->refresh();
            $this->assertSame('FINISH', $lotNormalReady->status_lot);
            $this->assertNotNull($lotNormalReady->finished_at);
            $this->assertEquals($ppic->id, (int) $lotNormalReady->finished_by);
            $this->assertSame('ON PROGRESS', $lotOverdueWip->fresh()->status_lot);
            $this->assertSame('ON PROGRESS', $lotOverdueZero->fresh()->status_lot);
            $this->assertSame('ON PROGRESS', $lotNormalWip->fresh()->status_lot);

            // 4. Bulk Finish Tab 2 (mode=overdue_wip) mengirim 3 lot: hanya 26JS0003 lolos; 0% & non-overdue diblokir
            $this->actingAs($ppic)->post(route('lot_tracers.bulk_finish'), [
                'mode'        => 'overdue_wip',
                'lot_numbers' => ['26JS0003', '26JS0004', '26LS0005'],
            ])->assertRedirect(route('lot_tracers.index'))
              ->assertSessionHas('success');

            $lotOverdueWip->refresh();
            $this->assertSame('FINISH', $lotOverdueWip->status_lot);
            $this->assertEquals(0.0, (float) $lotOverdueWip->qty_wip);
            $this->assertNotNull($lotOverdueWip->finished_at);
            $this->assertEquals($ppic->id, (int) $lotOverdueWip->finished_by);
            $this->assertEquals(2.5, (float) $lotOverdueWip->top_end_coil); // 10 - (15 * 0.5) = 2.5 KG

            $this->assertSame('ON PROGRESS', $lotOverdueZero->fresh()->status_lot);
            $this->assertEquals(20.0, (float) $lotOverdueZero->fresh()->qty_wip);
            $this->assertSame('ON PROGRESS', $lotNormalWip->fresh()->status_lot);

            // 5. Kirim khusus Lot 0% (26JS0004) ke bulkFinish wajib ditolak
            $this->actingAs($ppic)->post(route('lot_tracers.bulk_finish'), [
                'mode'        => 'overdue_wip',
                'lot_numbers' => ['26JS0004'],
            ])->assertSessionHas('error');
            $this->assertSame('ON PROGRESS', $lotOverdueZero->fresh()->status_lot);

            // 6. Tutup satuan manual (set_finish) pada 26JS0004 tetap sah & mengisi finished_at + finished_by
            $this->actingAs($ppic)->patch(route('lot_tracers.set_finish', $lotOverdueZero->id))
                ->assertRedirect(route('lot_tracers.index'))
                ->assertSessionHas('success');
            $lotOverdueZero->refresh();
            $this->assertSame('FINISH', $lotOverdueZero->status_lot);
            $this->assertNotNull($lotOverdueZero->finished_at);
            $this->assertEquals($ppic->id, (int) $lotOverdueZero->finished_by);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_stock_snapshot_multi_input_material_bars_shared_rm_and_rm_komp_filter(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP10', 'company_name' => 'PT Supplier 10', 'type_company' => 'SUPPLIER']);
        $internal = Company::create(['company_code' => 'INT10', 'company_name' => 'PT Internal 10', 'type_company' => 'INTERNAL']);
        $customer = Company::create(['company_code' => 'CUS10', 'company_name' => 'PT Customer 10', 'type_company' => 'CUSTOMER']);
        $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);
        $pSpot    = Process::create(['process_name' => 'SPOT WELDING', 'process_code' => 'W']);

        $makeItem = function (array $attrs, float $stock): Item {
            $calc = Item::calculatePoKanbanStd((float) ($attrs['qty_po'] ?? 0), (int) ($attrs['working_days'] ?? 20), (float) ($attrs['qty_kanban'] ?? 0));
            $itm  = Item::create(array_merge($attrs, [
                'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                'std_day_1'       => $calc['std_day_1'],
            ]));
            InventoryStock::create(['item_id' => $itm->id, 'current_stock' => $stock, 'status_stock' => 'NORMAL STOCK']);
            return $itm;
        };

        $coil  = $makeItem(['part_no' => null, 'part_name' => 'COIL SHARED', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id], 60);
        $nut   = $makeItem(['part_no' => 'KMP-NUT', 'part_name' => 'WELD NUT', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id], 340);
        $brk   = $makeItem(['part_no' => 'KMP-BRK', 'part_name' => 'BRACKET', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $internal->id], 130);
        $stay  = $makeItem(['part_no' => 'FG-STAY', 'part_name' => 'STAY ASSY', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id, 'qty_po' => 2000, 'working_days' => 20, 'qty_kanban' => 50], 60);
        $plate = $makeItem(['part_no' => 'FG-PLT', 'part_name' => 'PLATE LOWER', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id, 'qty_po' => 1000, 'working_days' => 20, 'qty_kanban' => 50], 40);

        // Shared RM COIL dipakai oleh 2 output berbeda (BRACKET & PLATE) — saldo tetap berdiri sendiri (tidak dibagi dua)
        Bom::create(['bom_group' => 'SG-1-COIL1', 'process_id' => $pStamp->id, 'output_item_id' => $brk->id, 'input_item_id' => $coil->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'SG-1-COIL2', 'process_id' => $pStamp->id, 'output_item_id' => $plate->id, 'input_item_id' => $coil->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true]);

        // Multi-Input BOM untuk STAY ASSY: BRACKET (Trigger, 130/1=130) + NUT (Pendamping, 340/2=170)
        Bom::create(['bom_group' => 'MI-2-STAY', 'process_id' => $pSpot->id, 'output_item_id' => $stay->id, 'input_item_id' => $brk->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'MI-2-STAY', 'process_id' => $pSpot->id, 'output_item_id' => $stay->id, 'input_item_id' => $nut->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false]);

        $svc      = app(StockSnapshotService::class);
        $built    = $svc->buildAll();
        $items    = $built['items'];
        $stayRow  = $items->firstWhere('id', $stay->id);
        $brkRow   = $items->firstWhere('id', $brk->id);
        $plateRow = $items->firstWhere('id', $plate->id);
        $coilRow  = $items->firstWhere('id', $coil->id);

        // Multi-Input menyajikan seluruh material secara terpisah (Trigger di urutan 0) & pot_max bottleneck = 130
        $this->assertEquals(130.0, (float) $stayRow['pot_max']);
        $this->assertCount(2, $stayRow['materials_detail']);
        $this->assertTrue((bool) $stayRow['materials_detail'][0]['is_trigger']);
        $this->assertSame('BRACKET', $stayRow['materials_detail'][0]['part_name']);
        $this->assertEquals(130, (int) $stayRow['materials_detail'][0]['make_max']);
        $this->assertFalse((bool) $stayRow['materials_detail'][1]['is_trigger']);
        $this->assertSame('WELD NUT', $stayRow['materials_detail'][1]['part_name']);
        $this->assertEquals(170, (int) $stayRow['materials_detail'][1]['make_max']);

        // Shared RM berdiri sendiri (60 KG ÷ 0.5 = 120 PCS utuh untuk kedua part, bukan dibagi 2 jadi 60)
        $this->assertTrue((bool) $coilRow['is_shared_material']);
        $this->assertEquals(2, (int) $coilRow['used_output_count']);
        $this->assertTrue((bool) $brkRow['has_shared_input']);
        $this->assertTrue((bool) $plateRow['has_shared_input']);
        $this->assertEquals(120.0, (float) $brkRow['pot_max']);
        $this->assertEquals(120.0, (float) $plateRow['pot_max']);

        // Filter RM_KOMP hanya mengembalikan RM & KOMPONEN dan endpoint export berfungsi normal
        $rmKomp = $svc->applyFilters($items, ['group' => 'RM_KOMP']);
        $this->assertCount(3, $rmKomp);
        $this->assertTrue($rmKomp->every(fn ($r) => in_array($r['type'], ['RM', 'KOMPONEN'], true)));

        $this->actingAs($ppic)->get(route('exports.stock', [
            'format'        => 'xlsx',
            'group'         => 'RM_KOMP',
            'source'        => 'dashboard_detail_stock',
            'snapshot_mode' => 'now',
        ]))->assertOk();
    }

    public function test_dashboard_tidak_memakai_simbol_karakter_dekoratif(): void
    {
        $targets = [
            'views/dashboard.blade.php'                       => resource_path('views/dashboard.blade.php'),
            'views/dashboard/partials/activity-recap.blade.php' => resource_path('views/dashboard/partials/activity-recap.blade.php'),
        ];

        foreach ($targets as $label => $path) {
            $blade = file_get_contents($path) ?: '';
            foreach (['→', '←', '›', '»', '•', '·', '✓', '✗', '▲', '▼'] as $glyph) {
                $this->assertStringNotContainsString(
                    $glyph,
                    $blade,
                    "{$label} memakai simbol karakter '{$glyph}'. Pakai ikon SVG, garis pemisah, atau jarak."
                );
            }
        }
    }

    public function test_detail_stock_memakai_badge_persegi(): void
    {
        $blade = file_get_contents(resource_path('views/dashboard.blade.php')) ?: '';
        $start = strpos($blade, 'dashboardStockVerticalChart(');
        $end   = strpos($blade, '{{-- TAB 3: DELAY DELIVERY');

        $this->assertNotFalse($start, 'Penanda awal panel Detail Stock tidak ditemukan.');
        $this->assertNotFalse($end, 'Penanda akhir panel Detail Stock tidak ditemukan.');

        $panel = substr($blade, $start, $end - $start);

        $this->assertStringNotContainsString('class="pill', $panel, 'Panel Detail Stock harus memakai .bdg, bukan .pill.');
        $this->assertStringContainsString('bdg', $panel);
        $this->assertStringNotContainsString('x-show="dsVal(', $panel, 'Segmen batang bertumpuk tidak boleh memakai x-show + :style string.');
    }

    public function test_stock_snapshot_downstream_distribution_tracks_multi_level_bom_and_exports(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP11', 'company_name' => 'PT Supplier 11', 'type_company' => 'SUPPLIER']);
        $internal = Company::create(['company_code' => 'INT11', 'company_name' => 'PT Internal 11', 'type_company' => 'INTERNAL']);
        $customer = Company::create(['company_code' => 'CUS11', 'company_name' => 'PT Customer 11', 'type_company' => 'CUSTOMER']);
        $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);
        $pSpot    = Process::create(['process_name' => 'WELD SPOT', 'process_code' => 'W']);
        $pAssy    = Process::create(['process_name' => 'WELD ASSY', 'process_code' => 'A']);

        $coil  = Item::create(['part_no' => null, 'part_name' => 'COIL SPCC 0.2', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
        $partB = Item::create(['part_no' => 'KM-B', 'part_name' => 'PART B', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $internal->id]);
        $nutM5 = Item::create(['part_no' => 'KM-M5', 'part_name' => 'WELD NUT M5', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $partC = Item::create(['part_no' => 'KM-C', 'part_name' => 'PART C SPOT', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $internal->id]);
        $partD = Item::create(['part_no' => 'FG-D', 'part_name' => 'PART D ASSY', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        InventoryStock::create(['item_id' => $coil->id, 'current_stock' => 10, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $partB->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $nutM5->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $partC->id, 'current_stock' => 60, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $partD->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);

        // Level 0: COIL (0.2 KG — tidak boleh berubah jadi 1/5) -> PART B (STAMPING)
        Bom::create(['bom_group' => 'SG-11-STAMP', 'process_id' => $pStamp->id, 'output_item_id' => $partB->id, 'input_item_id' => $coil->id, 'qty_usage' => 0.2, 'qty_usage_display' => '0.2', 'is_trigger' => true]);

        // Level 1: PART B (Trigger) + NUT M5 (Pendamping, 1x) -> PART C (WELD SPOT)
        Bom::create(['bom_group' => 'MI-11-SPOT', 'process_id' => $pSpot->id, 'output_item_id' => $partC->id, 'input_item_id' => $partB->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'MI-11-SPOT', 'process_id' => $pSpot->id, 'output_item_id' => $partC->id, 'input_item_id' => $nutM5->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => false]);

        // Level 2: PART C (Trigger, 1x) -> PART D FG (WELD ASSY)
        Bom::create(['bom_group' => 'SG-11-ASSY', 'process_id' => $pAssy->id, 'output_item_id' => $partD->id, 'input_item_id' => $partC->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);

        // Lot aktif di Weld Spot: 50 Part B + 50 Nut M5 (pendamping) sedang di mesin, belum produksi
        LotTracer::create([
            'lot_number' => '26LW0011', 'bom_group' => 'MI-11-SPOT', 'process_id' => $pSpot->id,
            'material_item_id' => $partB->id, 'target_item_id' => $partC->id,
            'qty_material_out' => 50, 'qty_material_return' => 0, 'target_qty_estimasi' => 50,
            'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 50, 'status_lot' => 'ON PROGRESS',
        ]);

        // Lot aktif di Weld Assy: 20 Part C sedang di mesin, belum produksi
        LotTracer::create([
            'lot_number' => '26LA0012', 'bom_group' => 'SG-11-ASSY', 'process_id' => $pAssy->id,
            'material_item_id' => $partC->id, 'target_item_id' => $partD->id,
            'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 20,
            'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 20, 'status_lot' => 'ON PROGRESS',
        ]);

        $built   = app(StockSnapshotService::class)->buildAll();
        $nutRow  = $built['items']->firstWhere('id', $nutM5->id);
        $partCR  = $built['items']->firstWhere('id', $partC->id);
        $coilRow = $built['items']->firstWhere('id', $coil->id);
        $ds      = $nutRow['downstream'];

        // 50 Gudang Komponen + (50 WIP di Weld Spot + 20 WIP di Weld Assy) + 60 Gudang Weld Spot + 100 Gudang Weld Assy = 280
        $this->assertSame('Gudang Komponen', $ds['warehouse_label']);
        $this->assertEquals(50.0, (float) $ds['warehouse_live']);
        $this->assertEquals(70.0, (float) $ds['machine_live']);
        $this->assertEquals(60.0, (float) $ds['komponen_live']);
        $this->assertEquals(100.0, (float) $ds['fg_live']);
        $this->assertEquals(280.0, (float) $ds['total_live']);

        $labels = array_column($ds['trace'], 'stage_label');
        $this->assertSame([
            'Gudang Komponen',
            'WIP di Weld Spot',
            'Gudang Weld Spot',
            'WIP di Weld Assy',
            'Gudang Weld Assy',
        ], $labels);

        // Baris WIP di Weld Spot memiliki rincian Lot expandable
        $this->assertTrue((bool) $ds['trace'][1]['is_wip_group']);
        $this->assertSame(1, (int) $ds['trace'][1]['lot_count']);
        $this->assertSame('26LW0011', $ds['trace'][1]['lots'][0]['lot_number']);
        $this->assertSame('1 PCS', $ds['trace'][1]['ratio_text']);

        // KOMPONEN internal ber-BOM otomatis memakai nama proses pembuatnya (Gudang Weld Spot)
        $this->assertSame('Gudang Weld Spot', $partCR['downstream']['warehouse_label']);

        // RM memakai Gudang RM & rasio desimal 0.2 KG dipertahankan apa adanya di seluruh rantai
        $this->assertSame('Gudang RM', $coilRow['downstream']['warehouse_label']);
        $this->assertSame('0.2 KG', $coilRow['downstream']['trace'][1]['ratio_text']);

        // Verifikasi Export Excel 2-sheet (Rekap Sebaran + Rantai BOM) & PDF bergrafik
        $xlsxResp = $this->actingAs($ppic)->get(route('exports.material_distribution', [
            'format'  => 'xlsx',
            'item_id' => $nutM5->id,
        ]))->assertOk();

        $tmp = tempnam(sys_get_temp_dir(), 'dist_exp_');
        file_put_contents($tmp, $xlsxResp->streamedContent());
        try {
            $wb = IOFactory::load($tmp);
            $this->assertSame(2, $wb->getSheetCount());
            $this->assertSame('Rantai BOM', $wb->getSheet(1)->getTitle());
            $rekap = $wb->getSheet(0);
            $this->assertEquals(280.0, (float) $rekap->getCell('L6')->getValue());
        } finally {
            @unlink($tmp);
        }

        $pdfResp = $this->actingAs($ppic)->get(route('exports.material_distribution', [
            'format'  => 'pdf',
            'item_id' => $nutM5->id,
        ]))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResp->headers->get('Content-Type'));
    }

    public function test_detail_stock_and_material_distribution_short_only_filter_and_pdf_exports(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP13', 'company_name' => 'PT Supplier 13', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS13', 'company_name' => 'PT Customer 13', 'type_company' => 'CUSTOMER']);
        $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

        $makeItem = function (array $attrs, float $stock): Item {
            $calc = Item::calculatePoKanbanStd((float) ($attrs['qty_po'] ?? 0), (int) ($attrs['working_days'] ?? 20), (float) ($attrs['qty_kanban'] ?? 0));
            $itm  = Item::create(array_merge($attrs, [
                'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                'std_day_1'       => $calc['std_day_1'],
            ]));
            InventoryStock::create(['item_id' => $itm->id, 'current_stock' => $stock, 'status_stock' => 'NORMAL STOCK']);
            return $itm;
        };

        // RM 1 (cukup): std_day_2 = 100, stok = 150 -> CUKUP
        $rmOk    = $makeItem(['part_no' => 'RM-OK13', 'part_name' => 'SHEET AMAN', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id], 150);
        // RM 2 (kurang): std_day_2 = 100, stok = 40 -> KURANG
        $rmShort = $makeItem(['part_no' => 'RM-SH13', 'part_name' => 'SHEET KURANG', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id], 40);

        // FG 1 (aman + material aman): std_day_1 = 50, std_day_2 = 100, stok = 150
        $fgOk    = $makeItem(['part_no' => 'FG-OK13', 'part_name' => 'PART AMAN', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id, 'qty_po' => 1000, 'working_days' => 20, 'qty_kanban' => 50], 150);
        // FG 2 (stok FG cukup 120, tetapi RM pembentuknya kurang) -> wajib terjaring short_only pada Detail Stock
        $fgMatSh = $makeItem(['part_no' => 'FG-MS13', 'part_name' => 'PART MAT KURANG', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id, 'qty_po' => 1000, 'working_days' => 20, 'qty_kanban' => 50], 120);

        Bom::create(['bom_group' => 'SG-13-OK', 'process_id' => $pStamp->id, 'output_item_id' => $fgOk->id, 'input_item_id' => $rmOk->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'SG-13-SH', 'process_id' => $pStamp->id, 'output_item_id' => $fgMatSh->id, 'input_item_id' => $rmShort->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);

        $svc   = app(StockSnapshotService::class);
        $built = $svc->buildAll();

        $shortDetail = $svc->applyFilters($built['items'], [
            'group'      => 'FG_FGK',
            'short_only' => true,
        ]);
        $this->assertSame([$fgMatSh->id], $shortDetail->pluck('id')->all());

        $shortDist = $svc->applyMaterialDistributionFilters($built['items'], [
            'short_only' => true,
        ]);
        $this->assertSame([$rmShort->id], $shortDist->pluck('id')->all());

        // Verifikasi Export PDF bergrafik Detail Stock (mode Per Item/Qty & mode Potensi/Hari/Kurang)
        $pdfGrouped = $this->actingAs($ppic)->get(route('exports.stock', [
            'format'        => 'pdf',
            'source'        => 'dashboard_detail_stock',
            'group'         => 'FG_FGK',
            'chart_view'    => 'grouped',
            'scale_mode'    => 'qty',
            'snapshot_mode' => 'now',
        ]))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfGrouped->headers->get('Content-Type'));

        $pdfStackedDays = $this->actingAs($ppic)->get(route('exports.stock', [
            'format'        => 'pdf',
            'source'        => 'dashboard_detail_stock',
            'group'         => 'FG_FGK',
            'chart_view'    => 'stacked',
            'scale_mode'    => 'days',
            'short_only'    => '1',
            'snapshot_mode' => 'now',
        ]))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfStackedDays->headers->get('Content-Type'));

        // Verifikasi Export PDF Total Sebaran Material mode Hari + Kurang
        $pdfDistDays = $this->actingAs($ppic)->get(route('exports.material_distribution', [
            'format'        => 'pdf',
            'scale_mode'    => 'days',
            'short_only'    => '1',
            'snapshot_mode' => 'now',
        ]))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfDistDays->headers->get('Content-Type'));
    }

    public function test_dashboard_wa_summary_copy_controls_and_icon_are_available(): void
    {
        $this->withoutVite();

        $ppic     = $this->createPpic();
        $customer = Company::create(['company_code' => 'CUS-WA', 'company_name' => 'PT Customer WA', 'type_company' => 'CUSTOMER']);
        $calc     = Item::calculatePoKanbanStd(2000, 20, 50);

        $fg = Item::create([
            'part_no'         => 'FG-WA-01',
            'part_name'       => 'PART PRIORITAS WA',
            'type'            => 'FG',
            'uom'             => 'PCS',
            'company_id'      => $customer->id,
            'qty_po'          => 2000,
            'working_days'    => 20,
            'qty_kanban'      => 50,
            'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
            'std_day_1'       => $calc['std_day_1'],
        ]);
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        $iconBlade = file_get_contents(resource_path('views/components/icon.blade.php')) ?: '';
        $this->assertStringContainsString("'copy'", $iconBlade, 'Ikon SVG copy wajib tersedia di components/icon.blade.php.');

        $resp = $this->actingAs($ppic)->get(route('dashboard'))->assertOk();
        $resp->assertSee('Salin WA 07:00', false);
        $resp->assertSee('Salin WA', false);
        $resp->assertSee('copyWaSummary()', false);
        $resp->assertSee('buildWaSummaryText()', false);
        $resp->assertSee('*RINGKASAN STOCK 07:00 WIB*', false);
    }

    public function test_snapshot_07_mode_avoids_double_count_for_post_07_lot_and_restores_finished_lot(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP14', 'company_name' => 'PT Supplier 14', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS14', 'company_name' => 'PT Customer 14', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            // Skenario A: Lot baru dibuka pukul 08:30 (setelah 07:00) -> tidak boleh double-count di mode 07:00
            $rmA = Item::create(['part_no' => 'RM-A14', 'part_name' => 'COIL BARU 0830', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
            $fgA = Item::create(['part_no' => 'FG-A14', 'part_name' => 'PART BARU 0830', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            // Posisi 07:00 = 100 KG; pukul 08:30 keluar 40 KG -> live gudang 60 KG, live mesin 40 KG
            InventoryStock::create(['item_id' => $rmA->id, 'current_stock' => 60, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fgA->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);
            Bom::create(['bom_group' => 'SG-14-A', 'process_id' => $pStamp->id, 'output_item_id' => $fgA->id, 'input_item_id' => $rmA->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);

            MaterialOut::create([
                'date_time'        => Carbon::create(2026, 12, 21, 8, 30, 0, config('app.timezone')),
                'user_id'          => $ppic->id,
                'material_item_id' => $rmA->id,
                'target_item_id'   => $fgA->id,
                'lot_number'       => '26LS0101',
                'bom_group'        => 'SG-14-A',
                'qty'              => 40,
                'qty_check'        => 'TERCATAT',
            ]);
            $lotA = LotTracer::create([
                'lot_number'          => '26LS0101',
                'bom_group'           => 'SG-14-A',
                'process_id'          => $pStamp->id,
                'material_item_id'    => $rmA->id,
                'target_item_id'      => $fgA->id,
                'qty_material_out'    => 40,
                'qty_material_return' => 0,
                'target_qty_estimasi' => 40,
                'actual_qty_prod'     => 0,
                'qty_ng'              => 0,
                'qty_wip'             => 40,
                'status_lot'          => 'ON PROGRESS',
            ]);
            DB::table('lot_tracers')->where('id', $lotA->id)->update([
                'created_at' => Carbon::create(2026, 12, 21, 8, 30, 0, config('app.timezone')),
                'updated_at' => Carbon::create(2026, 12, 21, 8, 30, 0, config('app.timezone')),
            ]);

            // Skenario B: Lot kemarin (masih di mesin pukul 07:00), selesai produksi & FINISH pukul 09:15 hari ini
            $rmB = Item::create(['part_no' => 'RM-B14', 'part_name' => 'SHEET LAMA', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fgB = Item::create(['part_no' => 'FG-B14', 'part_name' => 'PART LAMA', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rmB->id, 'current_stock' => 10, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fgB->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
            Bom::create(['bom_group' => 'SG-14-B', 'process_id' => $pStamp->id, 'output_item_id' => $fgB->id, 'input_item_id' => $rmB->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);

            $lotB = LotTracer::create([
                'lot_number'          => '26LS0090',
                'bom_group'           => 'SG-14-B',
                'process_id'          => $pStamp->id,
                'material_item_id'    => $rmB->id,
                'target_item_id'      => $fgB->id,
                'qty_material_out'    => 50,
                'qty_material_return' => 0,
                'target_qty_estimasi' => 50,
                'actual_qty_prod'     => 50,
                'qty_ng'              => 0,
                'qty_wip'             => 0,
                'status_lot'          => 'FINISH',
                'finished_at'         => Carbon::create(2026, 12, 21, 9, 15, 0, config('app.timezone')),
                'finished_by'         => $ppic->id,
            ]);
            DB::table('lot_tracers')->where('id', $lotB->id)->update([
                'created_at' => Carbon::create(2026, 12, 20, 15, 0, 0, config('app.timezone')),
                'updated_at' => Carbon::create(2026, 12, 21, 9, 15, 0, config('app.timezone')),
            ]);

            Production::create([
                'date_time'  => Carbon::create(2026, 12, 21, 9, 0, 0, config('app.timezone')),
                'item_id'    => $fgB->id,
                'user_id'    => $ppic->id,
                'lot_number' => '26LS0090',
                'qty'        => 50,
                'qty_check'  => 'TERCATAT',
            ]);

            $built  = app(StockSnapshotService::class)->buildAll();
            $items  = $built['items'];
            $rmARow = $items->firstWhere('id', $rmA->id);
            $fgARow = $items->firstWhere('id', $fgA->id);
            $rmBRow = $items->firstWhere('id', $rmB->id);
            $fgBRow = $items->firstWhere('id', $fgB->id);

            // Verifikasi Skenario A (bebas double-count)
            $this->assertEquals(60.0, (float) $rmARow['downstream']['warehouse_live']);
            $this->assertEquals(40.0, (float) $rmARow['downstream']['machine_live']);
            $this->assertEquals(100.0, (float) $rmARow['downstream']['total_live']);
            $this->assertEquals(100.0, (float) $rmARow['downstream']['warehouse_07']);
            $this->assertEquals(0.0, (float) $rmARow['downstream']['machine_07']);
            $this->assertEquals(100.0, (float) $rmARow['downstream']['total_07']);
            $this->assertEquals(40.0, (float) $fgARow['wip_active']);
            $this->assertEquals(0.0, (float) $fgARow['wip_07']);

            // Verifikasi Skenario B (Lot FINISH hari ini tetap terpulihkan ke WIP 07:00)
            $this->assertEquals(10.0, (float) $rmBRow['downstream']['warehouse_live']);
            $this->assertEquals(0.0, (float) $rmBRow['downstream']['machine_live']);
            $this->assertEquals(50.0, (float) $rmBRow['downstream']['fg_live']);
            $this->assertEquals(60.0, (float) $rmBRow['downstream']['total_live']);
            $this->assertEquals(10.0, (float) $rmBRow['downstream']['warehouse_07']);
            $this->assertEquals(50.0, (float) $rmBRow['downstream']['machine_07']);
            $this->assertEquals(0.0, (float) $rmBRow['downstream']['fg_07']);
            $this->assertEquals(60.0, (float) $rmBRow['downstream']['total_07']);
            $this->assertEquals(0.0, (float) $fgBRow['wip_active']);
            $this->assertEquals(50.0, (float) $fgBRow['wip_07']);

            // Verifikasi metadata running_lots_count hanya menghitung Lot ON PROGRESS (Lot A)
            $this->assertSame(1, (int) $built['running_lots_count']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_inventory_stock_bulk_refresh_and_item_companion_history_remain_accurate(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP15', 'company_name' => 'PT Supplier 15', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS15', 'company_name' => 'PT Customer 15', 'type_company' => 'CUSTOMER']);
        $pAssy    = Process::create(['process_name' => 'ASSY', 'process_code' => 'A']);

        $calc = Item::calculatePoKanbanStd(2000, 20, 50); // std_day_1 = 100, std_day_2 = 200, std_day_3 = 300

        $rmTrig = Item::create(['part_no' => 'RM-TR15', 'part_name' => 'PLATE 15', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $comp   = Item::create(['part_no' => 'KM-CP15', 'part_name' => 'BOLT 15', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $fgLow  = Item::create([
            'part_no' => 'FG-LW15', 'part_name' => 'ASSY LOW 15', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
            'qty_po' => 2000, 'working_days' => 20, 'qty_kanban' => 50,
            'std_day_1_po_wd' => $calc['std_day_1_po_wd'], 'std_day_1' => $calc['std_day_1'],
        ]);
        $fgOver = Item::create([
            'part_no' => 'FG-OV15', 'part_name' => 'ASSY OVER 15', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
            'qty_po' => 2000, 'working_days' => 20, 'qty_kanban' => 50,
            'std_day_1_po_wd' => $calc['std_day_1_po_wd'], 'std_day_1' => $calc['std_day_1'],
        ]);

        // Sengaja pasang status awal keliru untuk memastikan bulk refresh memperbarui keduanya
        InventoryStock::create(['item_id' => $rmTrig->id, 'current_stock' => 50, 'status_stock' => 'OVERSTOCK']);
        InventoryStock::create(['item_id' => $comp->id, 'current_stock' => 84, 'status_stock' => 'EMPTY STOCK']);
        InventoryStock::create(['item_id' => $fgLow->id, 'current_stock' => 150, 'status_stock' => 'OVERSTOCK']);
        InventoryStock::create(['item_id' => $fgOver->id, 'current_stock' => 500, 'status_stock' => 'EMPTY STOCK']);

        Bom::create(['bom_group' => 'MI-15-01', 'process_id' => $pAssy->id, 'output_item_id' => $fgLow->id, 'input_item_id' => $rmTrig->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'MI-15-01', 'process_id' => $pAssy->id, 'output_item_id' => $fgLow->id, 'input_item_id' => $comp->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false]);

        InventoryStock::refreshAllActiveStatuses();

        $this->assertSame('VERY LOW', InventoryStock::where('item_id', $rmTrig->id)->value('status_stock'));
        $this->assertSame('VERY LOW', InventoryStock::where('item_id', $comp->id)->value('status_stock'));
        $this->assertSame('LOW STOCK', InventoryStock::where('item_id', $fgLow->id)->value('status_stock'));
        $this->assertSame('OVERSTOCK', InventoryStock::where('item_id', $fgOver->id)->value('status_stock'));

        // Uji histori komponen pendamping (batch query whereIn): keluar 10 trigger (-20 comp), retur 2 trigger (+4 comp)
        MaterialOut::create([
            'date_time'        => now()->subMinutes(10),
            'user_id'          => $ppic->id,
            'material_item_id' => $rmTrig->id,
            'target_item_id'   => $fgLow->id,
            'lot_number'       => '26LA0015',
            'bom_group'        => 'MI-15-01',
            'qty'              => 10,
            'qty_check'        => 'TERCATAT',
        ]);
        MaterialReturn::create([
            'date_time'        => now()->subMinutes(5),
            'user_id'          => $ppic->id,
            'material_item_id' => $rmTrig->id,
            'target_item_id'   => $fgLow->id,
            'lot_number'       => '26LA0015',
            'return_batch'     => 'MR-15-01',
            'bom_group'        => 'MI-15-01',
            'qty'              => 2,
            'qty_check'        => 'TERCATAT',
        ]);

        $history = $comp->fresh()->getStockMutationHistory();
        $this->assertCount(2, $history);
        $this->assertSame('Material Return (Pendamping)', $history[0]['type_label']);
        $this->assertEquals(4.0, (float) $history[0]['qty_change']);
        $this->assertEquals(84.0, (float) $history[0]['running_balance']);
        $this->assertSame('Material Out (Pendamping)', $history[1]['type_label']);
        $this->assertEquals(-20.0, (float) $history[1]['qty_change']);
        $this->assertEquals(80.0, (float) $history[1]['running_balance']);

        // Uji pencarian scan case-insensitive ramah indeks & tolak item arsip
        $this->assertSame($comp->id, Item::findActiveByScanCode('km-cp15')?->id);
        $this->assertSame($comp->id, Item::findActiveByScanCode('bolt 15')?->id);
        $comp->delete();
        $this->assertNull(Item::findActiveByScanCode('km-cp15'));
    }

    public function test_dashboard_wa_summary_uses_07_status_counts(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP16', 'company_name' => 'PT Supplier 16', 'type_company' => 'SUPPLIER']);
            $calc     = Item::calculatePoKanbanStd(2000, 20, 50); // std_day_1 = 100

            $transit = Item::create([
                'part_no'         => 'TR-WA16',
                'part_name'       => 'PART TRANSIT WA16',
                'type'            => 'TRANSIT',
                'uom'             => 'PCS',
                'company_id'      => $supplier->id,
                'qty_po'          => 2000,
                'working_days'    => 20,
                'qty_kanban'      => 50,
                'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                'std_day_1'       => $calc['std_day_1'],
            ]);

            // Pukul 07:00 stok = 0 (EMPTY STOCK), lalu pukul 09:00 Inbound +250 -> Live menjadi NORMAL STOCK
            InventoryStock::create(['item_id' => $transit->id, 'current_stock' => 250, 'status_stock' => 'NORMAL STOCK']);
            Inbound::create([
                'date_time' => Carbon::create(2026, 12, 21, 9, 0, 0, config('app.timezone')),
                'item_id'   => $transit->id,
                'user_id'   => $ppic->id,
                'qty'       => 250,
                'qty_check' => 'TERCATAT',
            ]);

            $resp = $this->actingAs($ppic)->get(route('dashboard'))->assertOk();
            $this->assertSame(0, (int) $resp->viewData('veryLowItems'));
            $this->assertSame(1, (int) $resp->viewData('veryLowItems07'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_material_out_lookup_step2_only_returns_current_period_existing_lots(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP17', 'company_name' => 'PT Supplier 17', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS17', 'company_name' => 'PT Customer 17', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-17', 'part_name' => 'SHEET 17', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-17', 'part_name' => 'PART 17', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

            Bom::create([
                'bom_group' => 'SG-17-01', 'process_id' => $pStamp->id, 'output_item_id' => $fg->id,
                'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
            ]);

            // Lot bulan lalu (26K) dan Lot bulan berjalan (26L)
            LotTracer::create([
                'lot_number' => '26KS0001', 'bom_group' => 'SG-17-01', 'process_id' => $pStamp->id,
                'material_item_id' => $rm->id, 'target_item_id' => $fg->id,
                'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 10,
                'actual_qty_prod' => 10, 'qty_ng' => 0, 'qty_wip' => 0, 'status_lot' => 'FINISH',
            ]);
            LotTracer::create([
                'lot_number' => '26LS0001', 'bom_group' => 'SG-17-01', 'process_id' => $pStamp->id,
                'material_item_id' => $rm->id, 'target_item_id' => $fg->id,
                'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 10,
                'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 10, 'status_lot' => 'ON PROGRESS',
            ]);

            $res = $this->actingAs($ppic)->getJson(route('material_outs.lookup', [
                'step'             => 2,
                'code'             => 'ITEM:' . $fg->id,
                'material_item_id' => $rm->id,
            ]))->assertOk()->assertJsonPath('ok', true);

            $existingLots = $res->json('existing_lots');
            $this->assertContains('26LS0001', $existingLots);
            $this->assertNotContains('26KS0001', $existingLots);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_production_and_production_ng_preserve_legacy_lot_target_estimasi_after_bom_change(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP18', 'company_name' => 'PT Supplier 18', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS18', 'company_name' => 'PT Customer 18', 'type_company' => 'CUSTOMER']);
        $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

        $rm = Item::create(['part_no' => 'RM-18', 'part_name' => 'SHEET 18', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $fg = Item::create(['part_no' => 'FG-18', 'part_name' => 'PART 18', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 20, 'status_stock' => 'NORMAL STOCK']);
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        // Lot lama dibuka saat rasio BOM 1:1 (target estimasi = 10 PCS)
        $lot = LotTracer::create([
            'lot_number' => '26LS0018', 'bom_group' => null, 'process_id' => $pStamp->id,
            'material_item_id' => $rm->id, 'target_item_id' => $fg->id,
            'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 10,
            'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 10, 'status_lot' => 'ON PROGRESS',
        ]);

        // BOM baru berubah rasio jadi 0.5 (jika recalculateLotMetrics dipanggil, estimasi akan keliru berubah jadi 20)
        Bom::create([
            'bom_group' => 'SG-18-NEW', 'process_id' => $pStamp->id, 'output_item_id' => $fg->id,
            'input_item_id' => $rm->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
        ]);

        // 1. Production store +6 PCS -> estimasi tetap 10, WIP jadi 4, stok FG jadi 6
        $this->actingAs($ppic)->post(route('productions.store'), [
            'item_id'    => $fg->id,
            'lot_number' => '26LS0018',
            'qty'        => '6',
        ])->assertSessionHas('success');

        $lot->refresh();
        $this->assertEquals(10.0, (float) $lot->target_qty_estimasi);
        $this->assertEquals(6.0, (float) $lot->actual_qty_prod);
        $this->assertEquals(4.0, (float) $lot->qty_wip);
        $this->assertEquals(6.0, (float) InventoryStock::where('item_id', $fg->id)->value('current_stock'));

        // 2. Production NG store 2 PCS -> estimasi tetap 10, WIP tetap 4, qty_ng jadi 2, stok FG jadi 4
        $this->actingAs($ppic)->post(route('production_ngs.store'), [
            'lot_tracer_id'  => $lot->id,
            'qty_ng'         => '2',
            'problem_reason' => 'MATERIAL',
        ])->assertSessionHas('success');

        $lot->refresh();
        $this->assertEquals(10.0, (float) $lot->target_qty_estimasi);
        $this->assertEquals(4.0, (float) $lot->qty_wip);
        $this->assertEquals(2.0, (float) $lot->qty_ng);
        $this->assertEquals(4.0, (float) InventoryStock::where('item_id', $fg->id)->value('current_stock'));

        // 3. Koreksi Production 6 -> 8 PCS -> estimasi tetap 10, WIP jadi 2, stok FG jadi 6
        $prod = Production::where('lot_number', '26LS0018')->firstOrFail();
        $this->actingAs($ppic)->post(route('productions.verify_batch'), [
            'items' => [
                $prod->id => ['actual_qty' => '8', 'correction_notes' => 'Koreksi hasil'],
            ],
        ])->assertSessionHas('success');

        $lot->refresh();
        $this->assertEquals(10.0, (float) $lot->target_qty_estimasi);
        $this->assertEquals(8.0, (float) $lot->actual_qty_prod);
        $this->assertEquals(2.0, (float) $lot->qty_wip);
        $this->assertEquals(6.0, (float) InventoryStock::where('item_id', $fg->id)->value('current_stock'));

        // 4. Koreksi Production NG 2 -> 1 PCS -> estimasi tetap 10, WIP tetap 2, qty_ng jadi 1, stok FG jadi 7
        $ng = ProductionNg::where('lot_number', '26LS0018')->firstOrFail();
        $this->actingAs($ppic)->post(route('production_ngs.verify_batch'), [
            'items' => [
                $ng->id => ['actual_qty' => '1', 'problem_reason' => 'PROSES', 'correction_notes' => 'Koreksi NG'],
            ],
        ])->assertSessionHas('success');

        $lot->refresh();
        $this->assertEquals(10.0, (float) $lot->target_qty_estimasi);
        $this->assertEquals(2.0, (float) $lot->qty_wip);
        $this->assertEquals(1.0, (float) $lot->qty_ng);
        $this->assertEquals(7.0, (float) InventoryStock::where('item_id', $fg->id)->value('current_stock'));
    }

    public function test_paket_c_optimizations_item_used_ids_bom_sql_agg_inventory_bulk_and_excel_range_style(): void
    {
        $this->withoutVite();

        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP19', 'company_name' => 'PT Supplier 19', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS19', 'company_name' => 'PT Customer 19', 'type_company' => 'CUSTOMER']);
        $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

        $calc = Item::calculatePoKanbanStd(2000, 20, 50); // std_day_1 = 100

        $rmUsed   = Item::create(['part_no' => 'RM-U19', 'part_name' => 'RM USED 19', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
        $rmUnused = Item::create(['part_no' => 'RM-N19', 'part_name' => 'RM UNUSED 19', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
        $fgActive = Item::create([
            'part_no' => 'FG-A19', 'part_name' => 'FG ACTIVE 19', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id,
            'qty_po' => 2000, 'working_days' => 20, 'qty_kanban' => 50,
            'std_day_1_po_wd' => $calc['std_day_1_po_wd'], 'std_day_1' => $calc['std_day_1'],
        ]);
        $fgTrashedBom = Item::create(['part_no' => 'FG-T19', 'part_name' => 'FG TRASHED BOM 19', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        // BOM aktif dengan 2 Lot (1 ON PROGRESS, 1 FINISH) untuk uji agregasi SQL BomController
        Bom::create([
            'bom_group' => 'SG-19-ACT', 'process_id' => $pStamp->id, 'output_item_id' => $fgActive->id,
            'input_item_id' => $rmUsed->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);
        // BOM arsip untuk uji deteksi hasTransactionHistory via loadUsedItemIds()
        $trashedBom = Bom::create([
            'bom_group' => 'SG-19-OLD', 'process_id' => $pStamp->id, 'output_item_id' => $fgTrashedBom->id,
            'input_item_id' => $rmUsed->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);
        $trashedBom->delete();

        LotTracer::create([
            'lot_number' => '26LS0191', 'bom_group' => 'SG-19-ACT', 'process_id' => $pStamp->id,
            'material_item_id' => $rmUsed->id, 'target_item_id' => $fgActive->id,
            'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 10,
            'actual_qty_prod' => 5, 'qty_ng' => 0, 'qty_wip' => 5, 'status_lot' => 'ON PROGRESS',
        ]);
        LotTracer::create([
            'lot_number' => '26LS0192', 'bom_group' => 'SG-19-ACT', 'process_id' => $pStamp->id,
            'material_item_id' => $rmUsed->id, 'target_item_id' => $fgActive->id,
            'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 10,
            'actual_qty_prod' => 10, 'qty_ng' => 0, 'qty_wip' => 0, 'status_lot' => 'FINISH',
        ]);

        // 1. ItemController::index -> loadUsedItemIds() akurat termasuk item yang hanya terikat BOM arsip
        $itemResp  = $this->actingAs($ppic)->get(route('items.index'))->assertOk();
        $viewItems = $itemResp->viewData('items')->keyBy('id');
        $this->assertTrue($viewItems->get($rmUsed->id)->hasTransactionHistory());
        $this->assertTrue($viewItems->get($fgTrashedBom->id)->hasTransactionHistory());
        $this->assertFalse($viewItems->get($rmUnused->id)->hasTransactionHistory());

        // 2. BomController::index -> agregasi SQL menghitung tepat 2 total Lot & 1 Lot ON PROGRESS
        $bomResp    = $this->actingAs($ppic)->get(route('boms.index'))->assertOk();
        $bomGroup19 = $bomResp->viewData('groupedBoms')->firstWhere('group_key', 'SG-19-ACT');
        $this->assertNotNull($bomGroup19);
        $this->assertSame(2, (int) $bomGroup19['lot_count']);
        $this->assertSame(1, (int) $bomGroup19['active_lot_count']);
        $this->assertTrue((bool) $bomGroup19['has_history']);

        // 3. InventoryStockController::index -> melengkapi baris stok yang belum ada & bulk update status keliru
        InventoryStock::create(['item_id' => $fgActive->id, 'current_stock' => 150, 'status_stock' => 'OVERSTOCK']);
        $this->actingAs($ppic)->get(route('inventory_stocks.index'))->assertOk();
        $this->assertDatabaseHas('inventory_stocks', ['item_id' => $rmUnused->id, 'current_stock' => 0]);
        $this->assertSame('LOW STOCK', InventoryStock::where('item_id', $fgActive->id)->value('status_stock'));

        // 4. ExcelExportService -> styling per rentang kolom tetap memformat angka bulat vs desimal secara akurat
        $this->actingAs($ppic);
        $excelResp = app(ExcelExportService::class)->downloadSingleSheet(
            'test-range-style.xlsx',
            'Data',
            'Uji Styling Rentang',
            'Semua Data',
            [
                ['label' => 'Kode', 'type' => 'text'],
                ['label' => 'Qty Campuran', 'type' => 'number'],
                ['label' => 'Jumlah Bulat', 'type' => 'int'],
            ],
            [
                ['A1', 100, 1],
                ['A2', 12.5, 2],
                ['A3', 250, 3],
            ],
            ['TOTAL', 362.5, 6]
        );

        ob_start();
        $excelResp->sendContent();
        $xlsxBinary = ob_get_clean();

        $tmp = tempnam(sys_get_temp_dir(), 'xls_rng_');
        file_put_contents($tmp, (string) $xlsxBinary);
        try {
            $sheet = IOFactory::load($tmp)->getActiveSheet();
            $this->assertSame('#,##0', $sheet->getStyle('B6')->getNumberFormat()->getFormatCode());
            $this->assertSame('#,##0.00', $sheet->getStyle('B7')->getNumberFormat()->getFormatCode());
            $this->assertSame('#,##0', $sheet->getStyle('B8')->getNumberFormat()->getFormatCode());
            $this->assertSame('#,##0', $sheet->getStyle('C6')->getNumberFormat()->getFormatCode());
            $this->assertEquals(362.5, (float) $sheet->getCell('B9')->getValue());
        } finally {
            @unlink($tmp);
        }
    }

    public function test_desktop_history_period_defaults_to_30_days_and_supports_90d_all_and_custom_range(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 9, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP20', 'company_name' => 'PT Supplier 20', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS20', 'company_name' => 'PT Customer 20', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-P20', 'part_name' => 'SHEET PERIOD 20', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-P20', 'part_name' => 'PART PERIOD 20', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);

            // 3 transaksi Inbound: 5 hari lalu (30d), 45 hari lalu (90d), 120 hari lalu (all/custom)
            $inb5d = Inbound::create([
                'date_time' => now()->copy()->subDays(5),
                'item_id'   => $rm->id,
                'user_id'   => $ppic->id,
                'qty'       => 10,
                'qty_check' => 'TERCATAT',
            ]);
            $inb45d = Inbound::create([
                'date_time' => now()->copy()->subDays(45),
                'item_id'   => $rm->id,
                'user_id'   => $ppic->id,
                'qty'       => 20,
                'qty_check' => 'TERCATAT',
            ]);
            $inb120d = Inbound::create([
                'date_time' => now()->copy()->subDays(120),
                'item_id'   => $rm->id,
                'user_id'   => $ppic->id,
                'qty'       => 30,
                'qty_check' => 'TERCATAT',
            ]);

            // 1. Default (tanpa query) -> 30 hari terakhir (hanya $inb5d)
            $res30 = $this->actingAs($ppic)->get(route('inbounds.index'))->assertOk();
            $this->assertSame('30d', $res30->viewData('historyPeriod')['period']);
            $this->assertSame([$inb5d->id], $res30->viewData('inbounds')->pluck('id')->all());

            // 2. Parameter period ilegal fallback aman ke 30d
            $resInvalid = $this->actingAs($ppic)->get(route('inbounds.index', ['period' => 'invalid']))->assertOk();
            $this->assertSame('30d', $resInvalid->viewData('historyPeriod')['period']);
            $this->assertSame([$inb5d->id], $resInvalid->viewData('inbounds')->pluck('id')->all());

            // 3. Mode 90d -> $inb5d + $inb45d
            $res90 = $this->actingAs($ppic)->get(route('inbounds.index', ['period' => '90d']))->assertOk();
            $this->assertSame('90d', $res90->viewData('historyPeriod')['period']);
            $this->assertSame([$inb5d->id, $inb45d->id], $res90->viewData('inbounds')->pluck('id')->all());

            // 4. Mode all -> seluruh 3 data
            $resAll = $this->actingAs($ppic)->get(route('inbounds.index', ['period' => 'all']))->assertOk();
            $this->assertSame('all', $resAll->viewData('historyPeriod')['period']);
            $this->assertSame([$inb5d->id, $inb45d->id, $inb120d->id], $resAll->viewData('inbounds')->pluck('id')->all());

            // 5. Rentang kustom di luar 90d -> otomatis menarik $inb120d (2026-08-24)
            $resCustom = $this->actingAs($ppic)->get(route('inbounds.index', [
                'start_date' => '2026-08-01',
                'end_date'   => '2026-08-31',
            ]))->assertOk();
            $this->assertSame('custom', $resCustom->viewData('historyPeriod')['period']);
            $this->assertSame([$inb120d->id], $resCustom->viewData('inbounds')->pluck('id')->all());

            // 6. Modal Production NG ($activeLots) & Stock Adjustment ($items) tetap penuh meski riwayat 30d kosong
            $oldLot = LotTracer::create([
                'lot_number' => '26HS0201', 'bom_group' => null, 'process_id' => $pStamp->id,
                'material_item_id' => $rm->id, 'target_item_id' => $fg->id,
                'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 20,
                'actual_qty_prod' => 15, 'qty_ng' => 0, 'qty_wip' => 5, 'status_lot' => 'ON PROGRESS',
            ]);
            DB::table('lot_tracers')->where('id', $oldLot->id)->update([
                'created_at' => now()->copy()->subDays(120),
                'updated_at' => now()->copy()->subDays(120),
            ]);
            ProductionNg::create([
                'date_time'      => now()->copy()->subDays(60),
                'lot_number'     => '26HS0201',
                'item_id'        => $fg->id,
                'user_id'        => $ppic->id,
                'qty_ng'         => 1,
                'problem_reason' => 'MATERIAL',
                'qty_check'      => 'TERCATAT',
            ]);
            \App\Models\StockAdjustment::create([
                'date_time'       => now()->copy()->subDays(60),
                'item_id'         => $rm->id,
                'user_id'         => $ppic->id,
                'qty_system'      => 100,
                'qty_actual'      => 100,
                'qty_diff'        => 0,
                'adjustment_type' => 'STOCK OPNAME',
                'notes'           => 'STO lama',
            ]);

            $ngResp = $this->actingAs($ppic)->get(route('production_ngs.index'))->assertOk();
            $this->assertCount(0, $ngResp->viewData('ngs'));
            $this->assertTrue($ngResp->viewData('activeLots')->contains('lot_number', '26HS0201'));

            $adjResp = $this->actingAs($ppic)->get(route('stock_adjustments.index'))->assertOk();
            $this->assertCount(0, $adjResp->viewData('adjustments'));
            $this->assertCount(2, $adjResp->viewData('items'));

            // 7. Pastikan seluruh rute desktop transaksi lain merender normal dengan default historyPeriod = 30d
            foreach ([
                'deliveries.index',
                'return_to_suppliers.index',
                'productions.index',
                'material_outs.index',
                'material_returns.index',
            ] as $routeName) {
                $r = $this->actingAs($ppic)->get(route($routeName))->assertOk();
                $this->assertSame('30d', $r->viewData('historyPeriod')['period'], "Route {$routeName} wajib default 30d.");
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_lot_tracer_history_period_always_loads_all_on_progress_lots_and_filters_finish_lots(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 9, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP21', 'company_name' => 'PT Supplier 21', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS21', 'company_name' => 'PT Customer 21', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-L21', 'part_name' => 'SHEET LOT 21', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-L21', 'part_name' => 'PART LOT 21', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            $makeLot = function (string $lotNo, string $status, float $actProd, float $wip, Carbon $createdAt, ?Carbon $finishedAt = null) use ($pStamp, $rm, $fg, $ppic): LotTracer {
                $lot = LotTracer::create([
                    'lot_number'          => $lotNo,
                    'bom_group'           => null,
                    'process_id'          => $pStamp->id,
                    'material_item_id'    => $rm->id,
                    'target_item_id'      => $fg->id,
                    'qty_material_out'    => 20,
                    'qty_material_return' => 0,
                    'target_qty_estimasi' => 20,
                    'actual_qty_prod'     => $actProd,
                    'qty_ng'              => 0,
                    'qty_wip'             => $wip,
                    'status_lot'          => $status,
                    'finished_at'         => $finishedAt,
                    'finished_by'         => $finishedAt ? $ppic->id : null,
                ]);
                DB::table('lot_tracers')->where('id', $lot->id)->update([
                    'created_at' => $createdAt,
                    'updated_at' => $finishedAt ?? $createdAt,
                ]);
                return $lot->fresh();
            };

            // 1. ON PROGRESS umur 120 hari (Overdue ber-WIP) -> wajib selalu tampil di semua periode + Modal Tutup Massal
            $makeLot('26HS0001', 'ON PROGRESS', 10, 10, now()->copy()->subDays(120));
            // 2. FINISH baru dibuat 10 hari lalu, ditutup 5 hari lalu -> tampil di 30d, 90d, all
            $makeLot('26LS0002', 'FINISH', 20, 0, now()->copy()->subDays(10), now()->copy()->subDays(5));
            // 3. FINISH dibuat 120 hari lalu tapi baru ditutup 5 hari lalu -> tetap tampil di 30d karena finished_at masuk 30d
            $makeLot('26HS0003', 'FINISH', 20, 0, now()->copy()->subDays(120), now()->copy()->subDays(5));
            // 4. FINISH dibuat 60 hari lalu, ditutup 45 hari lalu -> tersembunyi di 30d, tampil di 90d & all
            $makeLot('26JS0004', 'FINISH', 20, 0, now()->copy()->subDays(60), now()->copy()->subDays(45));
            // 5. FINISH dibuat 120 hari lalu, ditutup 110 hari lalu -> hanya tampil di all & custom Agustus
            $makeLot('26HS0005', 'FINISH', 20, 0, now()->copy()->subDays(120), now()->copy()->subDays(110));

            // Mode default 30d
            $res30  = $this->actingAs($ppic)->get(route('lot_tracers.index'))->assertOk();
            $lots30 = $res30->viewData('groupedLots')->pluck('lot_number')->all();
            $this->assertSame('30d', $res30->viewData('historyPeriod')['period']);
            $this->assertContains('26HS0001', $lots30);
            $this->assertContains('26LS0002', $lots30);
            $this->assertContains('26HS0003', $lots30);
            $this->assertNotContains('26JS0004', $lots30);
            $this->assertNotContains('26HS0005', $lots30);
            $this->assertCount(1, $res30->viewData('bulkModalData')['overdue_wip_lots']);
            $this->assertSame('26HS0001', $res30->viewData('bulkModalData')['overdue_wip_lots'][0]['lot_number']);

            // Mode 90d
            $res90  = $this->actingAs($ppic)->get(route('lot_tracers.index', ['period' => '90d']))->assertOk();
            $lots90 = $res90->viewData('groupedLots')->pluck('lot_number')->all();
            $this->assertContains('26HS0001', $lots90);
            $this->assertContains('26JS0004', $lots90);
            $this->assertNotContains('26HS0005', $lots90);

            // Mode all
            $resAll  = $this->actingAs($ppic)->get(route('lot_tracers.index', ['period' => 'all']))->assertOk();
            $lotsAll = $resAll->viewData('groupedLots')->pluck('lot_number')->all();
            $this->assertCount(5, $lotsAll);

            // Mode custom Agustus (2026-08-01 s/d 2026-08-31): ON PROGRESS tetap dimuat + FINISH Agustus masuk, FINISH Desember tidak ikut
            $resCustom  = $this->actingAs($ppic)->get(route('lot_tracers.index', [
                'start_date' => '2026-08-01',
                'end_date'   => '2026-08-31',
            ]))->assertOk();
            $lotsCustom = $resCustom->viewData('groupedLots')->pluck('lot_number')->all();
            $this->assertSame('custom', $resCustom->viewData('historyPeriod')['period']);
            $this->assertContains('26HS0001', $lotsCustom);
            $this->assertContains('26HS0005', $lotsCustom);
            $this->assertNotContains('26LS0002', $lotsCustom);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_paket_e_overnight_shift_time_filter_works_across_controllers_and_exports(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP22', 'company_name' => 'PT Supplier 22', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS22', 'company_name' => 'PT Customer 22', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-E22', 'part_name' => 'SHEET SHIFT 22', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-E22', 'part_name' => 'PART SHIFT 22', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 66, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 20, 'status_stock' => 'NORMAL STOCK']);

            // 3 transaksi Inbound: 2 masuk shift malam (22:00-06:00), 1 masuk shift siang (14:00)
            Inbound::create([
                'date_time' => Carbon::create(2026, 12, 20, 23, 15, 0, config('app.timezone')),
                'item_id'   => $rm->id,
                'user_id'   => $ppic->id,
                'qty'       => 11,
                'qty_check' => 'TERCATAT',
            ]);
            Inbound::create([
                'date_time' => Carbon::create(2026, 12, 21, 4, 30, 0, config('app.timezone')),
                'item_id'   => $rm->id,
                'user_id'   => $ppic->id,
                'qty'       => 22,
                'qty_check' => 'TERCATAT',
            ]);
            Inbound::create([
                'date_time' => Carbon::create(2026, 12, 21, 14, 0, 0, config('app.timezone')),
                'item_id'   => $rm->id,
                'user_id'   => $ppic->id,
                'qty'       => 33,
                'qty_check' => 'TERCATAT',
            ]);

            // 1. Export Inbound shift malam (22:00-06:00) -> wajib menghasilkan 2 baris (22 + 11 = 33) & label Lintas Hari
            $inbExp = $this->actingAs($ppic)->get(route('exports.inbounds', [
                'start_date' => '2026-12-20',
                'end_date'   => '2026-12-21',
                'start_time' => '22:00',
                'end_time'   => '06:00',
            ]))->assertOk();

            $tmpInb = tempnam(sys_get_temp_dir(), 'inb_ov_');
            file_put_contents($tmpInb, $inbExp->streamedContent());
            try {
                $sheet   = IOFactory::load($tmpInb)->getActiveSheet();
                $metaTxt = implode(' ', [
                    (string) $sheet->getCell('A1')->getValue(),
                    (string) $sheet->getCell('A2')->getValue(),
                    (string) $sheet->getCell('A3')->getValue(),
                    (string) $sheet->getCell('A4')->getValue(),
                ]);
                $this->assertStringContainsString('Lintas Hari', $metaTxt);
                $this->assertSame('04:30', (string) $sheet->getCell('C6')->getValue());
                $this->assertEquals(22.0, (float) $sheet->getCell('H6')->getValue());
                $this->assertSame('23:15', (string) $sheet->getCell('C7')->getValue());
                $this->assertEquals(11.0, (float) $sheet->getCell('H7')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B8')->getValue());
                $this->assertEquals(33.0, (float) $sheet->getCell('H8')->getValue());
            } finally {
                @unlink($tmpInb);
            }

            // 2. Export Kartu Mutasi Item shift malam (22:00-06:00) -> wajib menghasilkan 2 mutasi identik
            $histUrl = url("/exports/items/{$rm->id}/history") . '?' . http_build_query([
                'start_date' => '2026-12-20',
                'end_date'   => '2026-12-21',
                'start_time' => '22:00',
                'end_time'   => '06:00',
            ]);
            $histExp = $this->actingAs($ppic)->get($histUrl)->assertOk();

            $tmpHist = tempnam(sys_get_temp_dir(), 'hist_ov_');
            file_put_contents($tmpHist, $histExp->streamedContent());
            try {
                $sheet = IOFactory::load($tmpHist)->getActiveSheet();
                $this->assertSame('04:30', (string) $sheet->getCell('C6')->getValue());
                $this->assertSame('23:15', (string) $sheet->getCell('C7')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B8')->getValue());
                $this->assertSame('2 Mutasi', (string) $sheet->getCell('C8')->getValue());
            } finally {
                @unlink($tmpHist);
            }

            // 3. Production NG: filter shift malam pada index() & pencarian problem_reason pada Export
            LotTracer::create([
                'lot_number' => '26LS0220', 'bom_group' => null, 'process_id' => $pStamp->id,
                'material_item_id' => $rm->id, 'target_item_id' => $fg->id,
                'qty_material_out' => 25, 'qty_material_return' => 0, 'target_qty_estimasi' => 25,
                'actual_qty_prod' => 25, 'qty_ng' => 5, 'qty_wip' => 0, 'status_lot' => 'ON PROGRESS',
            ]);

            $ngNight = ProductionNg::create([
                'date_time'      => Carbon::create(2026, 12, 21, 23, 0, 0, config('app.timezone')),
                'lot_number'     => '26LS0220',
                'item_id'        => $fg->id,
                'user_id'        => $ppic->id,
                'qty_ng'         => 2,
                'problem_reason' => 'DIES/TOOLING',
                'qty_check'      => 'TERCATAT',
            ]);
            ProductionNg::create([
                'date_time'      => Carbon::create(2026, 12, 21, 11, 0, 0, config('app.timezone')),
                'lot_number'     => '26LS0220',
                'item_id'        => $fg->id,
                'user_id'        => $ppic->id,
                'qty_ng'         => 3,
                'problem_reason' => 'MATERIAL',
                'qty_check'      => 'TERCATAT',
            ]);

            $ngIdx = $this->actingAs($ppic)->get(route('production_ngs.index', [
                'start_time' => '22:00',
                'end_time'   => '06:00',
            ]))->assertOk();
            $this->assertSame([$ngNight->id], $ngIdx->viewData('ngs')->pluck('id')->all());

            $ngExp = $this->actingAs($ppic)->get(route('exports.production_ngs', [
                'format' => 'xlsx',
                'q'      => 'DIES/TOOLING',
            ]))->assertOk();

            $tmpNg = tempnam(sys_get_temp_dir(), 'ng_q_');
            file_put_contents($tmpNg, $ngExp->streamedContent());
            try {
                $sheet = IOFactory::load($tmpNg)->getSheet(0);
                $this->assertSame('DIES/TOOLING', (string) $sheet->getCell('I6')->getValue());
                $this->assertEquals(2.0, (float) $sheet->getCell('G6')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B7')->getValue());
            } finally {
                @unlink($tmpNg);
            }

            // 4. Stock Adjustment: filter shift malam (22:00-06:00) pada index()
            $adjNight = \App\Models\StockAdjustment::create([
                'date_time'       => Carbon::create(2026, 12, 21, 22, 30, 0, config('app.timezone')),
                'item_id'         => $rm->id,
                'user_id'         => $ppic->id,
                'qty_system'      => 60,
                'qty_actual'      => 66,
                'qty_diff'        => 6,
                'adjustment_type' => 'SURPLUS',
                'notes'           => 'Temuan shift malam',
            ]);
            \App\Models\StockAdjustment::create([
                'date_time'       => Carbon::create(2026, 12, 21, 10, 0, 0, config('app.timezone')),
                'item_id'         => $rm->id,
                'user_id'         => $ppic->id,
                'qty_system'      => 60,
                'qty_actual'      => 60,
                'qty_diff'        => 0,
                'adjustment_type' => 'STOCK OPNAME',
                'notes'           => 'STO shift pagi',
            ]);

            $adjIdx = $this->actingAs($ppic)->get(route('stock_adjustments.index', [
                'start_time' => '22:00',
                'end_time'   => '06:00',
            ]))->assertOk();
            $this->assertSame([$adjNight->id], $adjIdx->viewData('adjustments')->pluck('id')->all());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_paket_e_problem_delay_history_period_and_overnight_filter(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $customer = Company::create(['company_code' => 'CUS23', 'company_name' => 'PT Customer 23', 'type_company' => 'CUSTOMER']);
            $fg       = Item::create(['part_no' => 'FG-D23', 'part_name' => 'PART DELAY 23', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            $d5d = \App\Models\ProblemDelay::create([
                'incident_date'  => '2026-12-17',
                'date_time'      => Carbon::create(2026, 12, 17, 23, 10, 0, config('app.timezone')),
                'company_id'     => $customer->id,
                'item_id'        => $fg->id,
                'user_id'        => $ppic->id,
                'problem_reason' => 'MATERIAL',
            ]);
            $d45d = \App\Models\ProblemDelay::create([
                'incident_date'  => '2026-11-07',
                'date_time'      => Carbon::create(2026, 11, 7, 5, 20, 0, config('app.timezone')),
                'company_id'     => $customer->id,
                'item_id'        => $fg->id,
                'user_id'        => $ppic->id,
                'problem_reason' => 'PROSES',
            ]);
            $d120d = \App\Models\ProblemDelay::create([
                'incident_date'  => '2026-08-24',
                'date_time'      => Carbon::create(2026, 8, 24, 14, 0, 0, config('app.timezone')),
                'company_id'     => $customer->id,
                'item_id'        => $fg->id,
                'user_id'        => $ppic->id,
                'problem_reason' => 'QC',
            ]);

            // Default 30d -> hanya $d5d
            $res30 = $this->actingAs($ppic)->get(route('problem_delays.index'))->assertOk();
            $this->assertSame('30d', $res30->viewData('historyPeriod')['period']);
            $this->assertSame([$d5d->id], $res30->viewData('delays')->pluck('id')->all());

            // 90d -> $d5d + $d45d
            $res90 = $this->actingAs($ppic)->get(route('problem_delays.index', ['period' => '90d']))->assertOk();
            $this->assertSame([$d5d->id, $d45d->id], $res90->viewData('delays')->pluck('id')->all());

            // all -> semua 3 data
            $resAll = $this->actingAs($ppic)->get(route('problem_delays.index', ['period' => 'all']))->assertOk();
            $this->assertCount(3, $resAll->viewData('delays'));

            // Custom Agustus -> hanya $d120d
            $resCustom = $this->actingAs($ppic)->get(route('problem_delays.index', [
                'start_date' => '2026-08-01',
                'end_date'   => '2026-08-31',
            ]))->assertOk();
            $this->assertSame('custom', $resCustom->viewData('historyPeriod')['period']);
            $this->assertSame([$d120d->id], $resCustom->viewData('delays')->pluck('id')->all());

            // Shift malam (22:00-06:00) pada controller & Export -> $d5d (23:10) + $d45d (05:20), tanpa $d120d (14:00)
            $resNight = $this->actingAs($ppic)->get(route('problem_delays.index', [
                'period'     => 'all',
                'start_time' => '22:00',
                'end_time'   => '06:00',
            ]))->assertOk();
            $this->assertSame([$d5d->id, $d45d->id], $resNight->viewData('delays')->pluck('id')->all());

            $expDelay = $this->actingAs($ppic)->get(route('exports.problem_delays', [
                'format'     => 'xlsx',
                'start_time' => '22:00',
                'end_time'   => '06:00',
            ]))->assertOk();

            $tmpDel = tempnam(sys_get_temp_dir(), 'del_ov_');
            file_put_contents($tmpDel, $expDelay->streamedContent());
            try {
                $sheet   = IOFactory::load($tmpDel)->getSheet(0);
                $metaTxt = implode(' ', [
                    (string) $sheet->getCell('A1')->getValue(),
                    (string) $sheet->getCell('A2')->getValue(),
                    (string) $sheet->getCell('A3')->getValue(),
                    (string) $sheet->getCell('A4')->getValue(),
                ]);
                $this->assertStringContainsString('Lintas Hari', $metaTxt);
                $this->assertSame('MATERIAL', (string) $sheet->getCell('G6')->getValue());
                $this->assertSame('PROSES', (string) $sheet->getCell('G7')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B8')->getValue());
            } finally {
                @unlink($tmpDel);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_paket_e_item_used_stats_detail_stock_wip_07_and_material_distribution_zero_sublot_filter(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP24', 'company_name' => 'PT Supplier 24', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS24', 'company_name' => 'PT Customer 24', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-E24', 'part_name' => 'COIL STAT 24', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-E24', 'part_name' => 'PART STAT 24', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id, 'qty_po' => 2000, 'working_days' => 20, 'qty_kanban' => 50]);

            // Posisi 07:00 = 100 KG; pukul 08:30 keluar 40 KG ke Lot 26LS0241 -> live gudang 60 KG, live WIP 40, WIP 07:00 = 0
            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 60, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 10, 'status_stock' => 'VERY LOW']);

            Bom::create(['bom_group' => 'SG-24-ACT', 'process_id' => $pStamp->id, 'output_item_id' => $fg->id, 'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
            $oldBom = Bom::create(['bom_group' => 'SG-24-OLD', 'process_id' => $pStamp->id, 'output_item_id' => $fg->id, 'input_item_id' => $rm->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => true]);
            $oldBom->delete();

            Inbound::create(['date_time' => Carbon::create(2026, 12, 20, 9, 0, 0, config('app.timezone')), 'item_id' => $rm->id, 'user_id' => $ppic->id, 'qty' => 50, 'qty_check' => 'TERCATAT']);
            Inbound::create(['date_time' => Carbon::create(2026, 12, 20, 10, 0, 0, config('app.timezone')), 'item_id' => $rm->id, 'user_id' => $ppic->id, 'qty' => 50, 'qty_check' => 'TERCATAT']);

            MaterialOut::create([
                'date_time'        => Carbon::create(2026, 12, 22, 8, 30, 0, config('app.timezone')),
                'user_id'          => $ppic->id,
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LS0241',
                'bom_group'        => 'SG-24-ACT',
                'qty'              => 40,
                'qty_check'        => 'TERCATAT',
            ]);
            $lot = LotTracer::create([
                'lot_number'          => '26LS0241',
                'bom_group'           => 'SG-24-ACT',
                'process_id'          => $pStamp->id,
                'material_item_id'    => $rm->id,
                'target_item_id'      => $fg->id,
                'qty_material_out'    => 40,
                'qty_material_return' => 0,
                'target_qty_estimasi' => 40,
                'actual_qty_prod'     => 0,
                'qty_ng'              => 0,
                'qty_wip'             => 40,
                'status_lot'          => 'ON PROGRESS',
            ]);
            DB::table('lot_tracers')->where('id', $lot->id)->update([
                'created_at' => Carbon::create(2026, 12, 22, 8, 30, 0, config('app.timezone')),
                'updated_at' => Carbon::create(2026, 12, 22, 8, 30, 0, config('app.timezone')),
            ]);

            // 1. ItemController::loadUsedItemStats() mengisi hitungan transaksi & BOM (aktif + arsip) dengan akurat
            $itemResp  = $this->actingAs($ppic)->get(route('items.index'))->assertOk();
            $viewItems = $itemResp->viewData('items')->keyBy('id');
            $this->assertSame(2, (int) $viewItems->get($rm->id)->inbounds_count);
            $this->assertSame(1, (int) $viewItems->get($rm->id)->material_outs_as_material_count);
            $this->assertSame(2, (int) $viewItems->get($rm->id)->boms_as_input_all_count);
            $this->assertSame(2, (int) $viewItems->get($fg->id)->boms_as_output_all_count);

            // 2. Export Detail Stock mode 07:00 memakai WIP 07:00 (= 0), bukan WIP Live (= 40)
            $stock07Exp = $this->actingAs($ppic)->get(route('exports.stock', [
                'format'        => 'xlsx',
                'source'        => 'dashboard_detail_stock',
                'group'         => 'FG_FGK',
                'snapshot_mode' => '07',
            ]))->assertOk();

            $tmpStk = tempnam(sys_get_temp_dir(), 'stk07_');
            file_put_contents($tmpStk, $stock07Exp->streamedContent());
            try {
                $sheet = IOFactory::load($tmpStk)->getActiveSheet();
                $this->assertSame('WIP 07:00', (string) $sheet->getCell('J5')->getValue());
                $this->assertSame('FG-E24', (string) $sheet->getCell('B6')->getValue());
                $this->assertEquals(0.0, (float) $sheet->getCell('J6')->getValue());
            } finally {
                @unlink($tmpStk);
            }

            $this->actingAs($ppic)->get(route('exports.stock', [
                'format'        => 'pdf',
                'source'        => 'dashboard_detail_stock',
                'group'         => 'FG_FGK',
                'snapshot_mode' => '07',
            ]))->assertOk();

            // 3. Export Sebaran Material (Rantai BOM): Lot pasca-07:00 tidak muncul di mode 07:00, tetapi muncul di mode Live
            $dist07Exp = $this->actingAs($ppic)->get(route('exports.material_distribution', [
                'format'        => 'xlsx',
                'snapshot_mode' => '07',
                'item_id'       => $rm->id,
            ]))->assertOk();

            $tmpD07 = tempnam(sys_get_temp_dir(), 'd07_');
            file_put_contents($tmpD07, $dist07Exp->streamedContent());
            try {
                $traceSheet = IOFactory::load($tmpD07)->getSheet(1);
                $lotColVals = [];
                for ($r = 6; $r <= $traceSheet->getHighestDataRow(); $r++) {
                    $lotColVals[] = (string) $traceSheet->getCell("F{$r}")->getValue();
                }
                $this->assertNotContains('LOT 26LS0241', $lotColVals);
            } finally {
                @unlink($tmpD07);
            }

            $distNowExp = $this->actingAs($ppic)->get(route('exports.material_distribution', [
                'format'        => 'xlsx',
                'snapshot_mode' => 'now',
                'item_id'       => $rm->id,
            ]))->assertOk();

            $tmpDNow = tempnam(sys_get_temp_dir(), 'dnow_');
            file_put_contents($tmpDNow, $distNowExp->streamedContent());
            try {
                $traceSheet = IOFactory::load($tmpDNow)->getSheet(1);
                $lotColVals = [];
                for ($r = 6; $r <= $traceSheet->getHighestDataRow(); $r++) {
                    $lotColVals[] = (string) $traceSheet->getCell("F{$r}")->getValue();
                }
                $this->assertContains('LOT 26LS0241', $lotColVals);
            } finally {
                @unlink($tmpDNow);
            }

            // 4. Guardrail integrasi window.DRCFilter di app.js, Modal Informasi Item, & 10 halaman desktop
            $appJs = file_get_contents(resource_path('js/app.js')) ?: '';
            $this->assertStringContainsString('window.DRCFilter', $appJs);
            $this->assertStringContainsString('matchTimeRange(', $appJs);
            $this->assertStringContainsString('handleDateChange(', $appJs);

            foreach ([
                'components/material-info-modal.blade.php',
                'inbounds/index.blade.php',
                'deliveries/index.blade.php',
                'return_to_suppliers/index.blade.php',
                'productions/index.blade.php',
                'material_outs/index.blade.php',
                'material_returns/index.blade.php',
                'production_ngs/index.blade.php',
                'stock_adjustments/index.blade.php',
                'problem_delays/index.blade.php',
                'lot_tracers/index.blade.php',
            ] as $relView) {
                $html = file_get_contents(resource_path('views/' . $relView)) ?: '';
                $this->assertStringContainsString('DRCFilter', $html, "{$relView} wajib menggunakan helper window.DRCFilter.");
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_final_audit_hardening_invalid_calendar_date_legacy_return_group_and_companion_export_search(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP25', 'company_name' => 'PT Supplier 25', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS25', 'company_name' => 'PT Customer 25', 'type_company' => 'CUSTOMER']);
            $pAssy    = Process::create(['process_name' => 'ASSY', 'process_code' => 'A']);

            $rm   = Item::create(['part_no' => 'RM-H25', 'part_name' => 'PLATE HARDEN 25', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $comp = Item::create(['part_no' => 'KM-H25', 'part_name' => 'BAUT PENDAMPING 25', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
            $fg   = Item::create(['part_no' => 'FG-H25', 'part_name' => 'ASSY HARDEN 25', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $comp->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 10, 'status_stock' => 'NORMAL STOCK']);

            Bom::create(['bom_group' => 'MI-25-01', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
            Bom::create(['bom_group' => 'MI-25-01', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $comp->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false]);

            // 1. Parameter tanggal kalender ilegal (?start_date=2026-99-99&end_date=2026-02-31) tidak boleh error 500
            $badDates = ['start_date' => '2026-99-99', 'end_date' => '2026-02-31'];

            $inbIdx = $this->actingAs($ppic)->get(route('inbounds.index', $badDates))->assertOk();
            $this->assertSame('30d', $inbIdx->viewData('historyPeriod')['period']);

            $delIdx = $this->actingAs($ppic)->get(route('problem_delays.index', $badDates))->assertOk();
            $this->assertSame('30d', $delIdx->viewData('historyPeriod')['period']);

            $this->actingAs($ppic)->get(route('exports.inbounds', $badDates))->assertOk();
            $this->actingAs($ppic)->get(route('exports.problem_delays', $badDates))->assertOk();
            $this->actingAs($ppic)->get(route('exports.lot_tracers', $badDates))->assertOk();
            $this->actingAs($ppic)->get(url("/exports/items/{$rm->id}/history") . '?' . http_build_query($badDates))->assertOk();

            // 2. Data Material Out & 2 Material Return legacy (return_batch = null) pada Lot yang sama di jam berbeda
            MaterialOut::create([
                'date_time'        => Carbon::create(2026, 12, 22, 8, 0, 0, config('app.timezone')),
                'user_id'          => $ppic->id,
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LA0251',
                'bom_group'        => 'MI-25-01',
                'qty'              => 10,
                'qty_check'        => 'TERCATAT',
            ]);
            LotTracer::create([
                'lot_number' => '26LA0251', 'bom_group' => 'MI-25-01', 'process_id' => $pAssy->id,
                'material_item_id' => $rm->id, 'target_item_id' => $fg->id,
                'qty_material_out' => 10, 'qty_material_return' => 7, 'target_qty_estimasi' => 3,
                'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 3, 'status_lot' => 'ON PROGRESS',
            ]);
            MaterialReturn::create([
                'date_time'        => Carbon::create(2026, 12, 22, 8, 30, 0, config('app.timezone')),
                'user_id'          => $ppic->id,
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LA0251',
                'return_batch'     => null,
                'bom_group'        => 'MI-25-01',
                'qty'              => 3,
                'qty_check'        => 'TERCATAT',
            ]);
            MaterialReturn::create([
                'date_time'        => Carbon::create(2026, 12, 22, 9, 15, 0, config('app.timezone')),
                'user_id'          => $ppic->id,
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LA0251',
                'return_batch'     => null,
                'bom_group'        => 'MI-25-01',
                'qty'              => 4,
                'qty_check'        => 'TERCATAT',
            ]);

            // MaterialReturnController::index() mengelompokkan 2 retur legacy berbeda jam secara terpisah (selaras mutasi item)
            $mrIdx = $this->actingAs($ppic)->get(route('material_returns.index'))->assertOk();
            $this->assertCount(2, $mrIdx->viewData('groupedReturns'));

            // 3. Pencarian nama komponen pendamping pada Export Material Out & Material Return
            $moExp = $this->actingAs($ppic)->get(route('exports.material_outs', [
                'q' => 'BAUT PENDAMPING 25',
            ]))->assertOk();

            $tmpMo = tempnam(sys_get_temp_dir(), 'mo_cmp_');
            file_put_contents($tmpMo, $moExp->streamedContent());
            try {
                $sheet = IOFactory::load($tmpMo)->getActiveSheet();
                $this->assertSame('26LA0251', (string) $sheet->getCell('D6')->getValue());
                $this->assertEquals(10.0, (float) $sheet->getCell('I6')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B7')->getValue());
            } finally {
                @unlink($tmpMo);
            }

            $mrExp = $this->actingAs($ppic)->get(route('exports.material_returns', [
                'q' => 'BAUT PENDAMPING 25',
            ]))->assertOk();

            $tmpMr = tempnam(sys_get_temp_dir(), 'mr_cmp_');
            file_put_contents($tmpMr, $mrExp->streamedContent());
            try {
                $sheet = IOFactory::load($tmpMr)->getActiveSheet();
                $this->assertSame('26LA0251', (string) $sheet->getCell('E6')->getValue());
                $this->assertSame('26LA0251', (string) $sheet->getCell('E7')->getValue());
                $this->assertSame('TOTAL', (string) $sheet->getCell('B8')->getValue());
                $this->assertEquals(7.0, (float) $sheet->getCell('I8')->getValue());
            } finally {
                @unlink($tmpMr);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_audit_batch1_bom_opsi1_blocks_duplicate_active_pair_on_store_and_restore_while_allowing_shared_and_separating(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP-B1', 'company_name' => 'PT Supplier B1', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS-B1', 'company_name' => 'PT Customer B1', 'type_company' => 'CUSTOMER']);
        $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

        $sheet1 = Item::create(['part_no' => 'RM-B1-1', 'part_name' => 'SHEET B1 A', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $sheet2 = Item::create(['part_no' => 'RM-B1-2', 'part_name' => 'SHEET B1 B', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $partA  = Item::create(['part_no' => 'FG-B1-A', 'part_name' => 'PART A', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);
        $partB  = Item::create(['part_no' => 'FG-B1-B', 'part_name' => 'PART B', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);
        $partC  = Item::create(['part_no' => 'FG-B1-C', 'part_name' => 'PART C', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        // 1. Separating / Multi-Output (1 Sheet -> Part A + Part B dalam 1 resep) -> DITERIMA
        $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $pStamp->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $sheet1->id]],
            'outputs'       => [
                ['item_id' => $partA->id, 'usages' => [0 => '1']],
                ['item_id' => $partB->id, 'usages' => [0 => '1']],
            ],
        ])->assertSessionHas('success');
        $this->assertDatabaseCount('boms', 2);

        // 2. Opsi 1: Multi-Output beririsan (Sheet 1 -> Part A + Part C) -> DITOLAK karena pasangan Sheet 1 -> Part A sudah aktif
        $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $pStamp->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $sheet1->id]],
            'outputs'       => [
                ['item_id' => $partA->id, 'usages' => [0 => '1']],
                ['item_id' => $partC->id, 'usages' => [0 => '1']],
            ],
        ])->assertSessionHas('error');
        $this->assertStringContainsString('sudah terdaftar', (string) session('error'));
        $this->assertDatabaseCount('boms', 2);

        // 3. Shared RM untuk target output berbeda (Sheet 1 -> Part C) -> DITERIMA
        $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $pStamp->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $sheet1->id]],
            'outputs'       => [['item_id' => $partC->id, 'usages' => [0 => '1']]],
        ])->assertSessionHas('success');
        $this->assertDatabaseCount('boms', 3);

        // 4. Material alternatif (Sheet 2 -> Part A) -> DITERIMA
        $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $pStamp->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $sheet2->id]],
            'outputs'       => [['item_id' => $partA->id, 'usages' => [0 => '1']]],
        ])->assertSessionHas('success');
        $this->assertDatabaseCount('boms', 4);

        // 5. Nonaktifkan BOM 1 (berriwayat Lot), buat BOM pengganti Sheet 1 -> Part A, lalu uji guard Restore
        $bom1 = Bom::where('input_item_id', $sheet1->id)->where('output_item_id', $partA->id)->firstOrFail();
        LotTracer::create([
            'lot_number'          => '26LS9101',
            'bom_group'           => $bom1->bom_group,
            'process_id'          => $pStamp->id,
            'material_item_id'    => $sheet1->id,
            'target_item_id'      => $partA->id,
            'qty_material_out'    => 10,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 10,
            'actual_qty_prod'     => 0,
            'qty_ng'              => 0,
            'qty_wip'             => 10,
            'status_lot'          => 'ON PROGRESS',
        ]);

        $this->actingAs($ppic)->delete(route('boms.destroy', $bom1->id))->assertSessionHas('success');
        $this->assertSoftDeleted('boms', ['id' => $bom1->id]);

        $this->actingAs($ppic)->post(route('boms.store'), [
            'process_id'    => $pStamp->id,
            'trigger_index' => 0,
            'inputs'        => [['item_id' => $sheet1->id]],
            'outputs'       => [['item_id' => $partA->id, 'usages' => [0 => '0.5']]],
        ])->assertSessionHas('success');

        $bomReplacement = Bom::where('input_item_id', $sheet1->id)->where('output_item_id', $partA->id)->firstOrFail();

        // Restore BOM 1 ditolak selama penggantinya masih aktif
        $this->actingAs($ppic)->post(route('boms.restore', $bom1->id))->assertSessionHas('error');
        $this->assertStringContainsString('sudah aktif', (string) session('error'));
        $this->assertSoftDeleted('boms', ['id' => $bom1->id]);

        // Hapus BOM pengganti (belum dipakai -> forceDelete, tidak salah mewarisi histori bom_group lama) lalu Restore BOM 1
        $this->actingAs($ppic)->delete(route('boms.destroy', $bomReplacement->id))->assertSessionHas('success');
        $this->assertDatabaseMissing('boms', ['id' => $bomReplacement->id]);

        $this->actingAs($ppic)->post(route('boms.restore', $bom1->id))->assertSessionHas('success');
        $this->assertNull($bom1->fresh()->deleted_at);
    }

    public function test_audit_batch1_and_2_legacy_bom_group_isolation_on_destroy_restore_resolve_meta_and_material_out(): void
    {
        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP-B2', 'company_name' => 'PT Supplier B2', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS-B2', 'company_name' => 'PT Customer B2', 'type_company' => 'CUSTOMER']);
        $pAssy    = Process::create(['process_name' => 'ASSY', 'process_code' => 'A']);

        $rmLegacy   = Item::create(['part_no' => 'RM-LG2', 'part_name' => 'RM LEGACY 2', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $rmModern   = Item::create(['part_no' => 'RM-MD2', 'part_name' => 'RM MODERN 2', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $compLegacy = Item::create(['part_no' => 'KM-LG2', 'part_name' => 'NUT LEGACY 2', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $compModern = Item::create(['part_no' => 'KM-MD2', 'part_name' => 'NUT MODERN 2', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $fg         = Item::create(['part_no' => 'FG-IS2', 'part_name' => 'ASSY ISOLASI 2', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        foreach ([$rmLegacy, $rmModern, $compLegacy, $compModern] as $it) {
            InventoryStock::create(['item_id' => $it->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);
        }
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        // BOM Legacy (bom_group = null) & BOM Baru (MI-9-MOD01) berbagi process_id dan output_item_id yang sama
        $legTrig = Bom::create([
            'bom_group' => null, 'process_id' => $pAssy->id, 'output_item_id' => $fg->id,
            'input_item_id' => $rmLegacy->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);
        $legComp = Bom::create([
            'bom_group' => null, 'process_id' => $pAssy->id, 'output_item_id' => $fg->id,
            'input_item_id' => $compLegacy->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false,
        ]);
        $modTrig = Bom::create([
            'bom_group' => 'MI-9-MOD01', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id,
            'input_item_id' => $rmModern->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);
        $modComp = Bom::create([
            'bom_group' => 'MI-9-MOD01', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id,
            'input_item_id' => $compModern->id, 'qty_usage' => 3, 'qty_usage_display' => '3', 'is_trigger' => false,
        ]);

        // 1. Bom::resolveMeta() memisahkan pendamping legacy vs modern & mengoreksi fallback group
        $allBoms      = Bom::withTrashed()->orderByRaw('deleted_at IS NULL DESC')->orderBy('id', 'asc')->get();
        $metaLegacy   = Bom::resolveMeta($rmLegacy->id, $fg->id, $allBoms, null);
        $metaFallback = Bom::resolveMeta($rmLegacy->id, $fg->id, $allBoms, 'NON-EXISTENT-GROUP');

        $this->assertNull($metaLegacy['bom_group']);
        $this->assertSame([$compLegacy->id], $metaLegacy['companions']->pluck('input_item_id')->all());
        $this->assertNull($metaFallback['bom_group']);
        $this->assertSame([$compLegacy->id], $metaFallback['companions']->pluck('input_item_id')->all());

        // 2. MaterialOutController::lookup() step 2 hanya memuat pendamping legacy (tidak bocor ke compModern)
        $lookup = $this->actingAs($ppic)->getJson(route('material_outs.lookup', [
            'step'             => 2,
            'code'             => 'ITEM:' . $fg->id,
            'material_item_id' => $rmLegacy->id,
        ]))->assertOk()->assertJsonPath('ok', true);

        $compIds = collect($lookup->json('candidate_groups.0.companions'))->pluck('input_item_id')->all();
        $this->assertSame([$compLegacy->id], $compIds);

        // 3. BomController::destroy() & restore() pada BOM legacy tidak boleh menyentuh MI-9-MOD01
        LotTracer::create([
            'lot_number'          => '26LA9201',
            'bom_group'           => null,
            'process_id'          => $pAssy->id,
            'material_item_id'    => $rmLegacy->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 10,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 10,
            'actual_qty_prod'     => 0,
            'qty_ng'              => 0,
            'qty_wip'             => 10,
            'status_lot'          => 'ON PROGRESS',
        ]);

        $this->actingAs($ppic)->delete(route('boms.destroy', $legTrig->id))->assertSessionHas('success');
        $this->assertSoftDeleted('boms', ['id' => $legTrig->id]);
        $this->assertSoftDeleted('boms', ['id' => $legComp->id]);
        $this->assertNull($modTrig->fresh()->deleted_at);
        $this->assertNull($modComp->fresh()->deleted_at);

        $this->actingAs($ppic)->post(route('boms.restore', $legTrig->id))->assertSessionHas('success');
        $this->assertNull($legTrig->fresh()->deleted_at);
        $this->assertNull($legComp->fresh()->deleted_at);
        $this->assertNull($modTrig->fresh()->deleted_at);
        $this->assertNull($modComp->fresh()->deleted_at);
    }

    public function test_audit_batch2_client_side_filters_not_truncated_by_sql_and_company_ordering(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP-Z', 'company_name' => 'PT Supplier Z', 'type_company' => 'SUPPLIER']);
            $internal = Company::create(['company_code' => 'INT-M', 'company_name' => 'PT Internal M', 'type_company' => 'INTERNAL']);
            $customer = Company::create(['company_code' => 'CUS-A', 'company_name' => 'PT Customer A', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-B2F', 'part_name' => 'SHEET B2F', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-B2F', 'part_name' => 'PART B2F', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 50, 'status_stock' => 'NORMAL STOCK']);

            \App\Models\StockAdjustment::create([
                'date_time' => now()->copy()->subHours(2), 'item_id' => $rm->id, 'user_id' => $ppic->id,
                'qty_system' => 50, 'qty_actual' => 50, 'qty_diff' => 0, 'adjustment_type' => 'STOCK OPNAME', 'notes' => 'STO',
            ]);
            \App\Models\StockAdjustment::create([
                'date_time' => now()->copy()->subHour(), 'item_id' => $rm->id, 'user_id' => $ppic->id,
                'qty_system' => 50, 'qty_actual' => 48, 'qty_diff' => -2, 'adjustment_type' => 'LOSS', 'notes' => 'Hilang',
            ]);

            ProductionNg::create([
                'date_time' => now()->copy()->subHours(2), 'lot_number' => '26LS9210', 'item_id' => $fg->id,
                'user_id' => $ppic->id, 'qty_ng' => 1, 'problem_reason' => 'MATERIAL', 'qty_check' => 'TERCATAT',
            ]);
            ProductionNg::create([
                'date_time' => now()->copy()->subHour(), 'lot_number' => '26LS9210', 'item_id' => $fg->id,
                'user_id' => $ppic->id, 'qty_ng' => 2, 'problem_reason' => 'PROSES', 'qty_check' => 'TERCATAT',
            ]);

            \App\Models\ProblemDelay::create([
                'incident_date' => '2026-12-22', 'date_time' => now(), 'company_id' => $customer->id,
                'item_id' => $fg->id, 'user_id' => $ppic->id, 'problem_reason' => 'MATERIAL',
            ]);
            \App\Models\ProblemDelay::create([
                'incident_date' => '2026-12-20', 'date_time' => now()->copy()->subDays(2), 'company_id' => $customer->id,
                'item_id' => $fg->id, 'user_id' => $ppic->id, 'problem_reason' => 'QC',
            ]);

            // 1. Urutan Master Companies seragam CUSTOMER -> INTERNAL -> SUPPLIER
            $compResp = $this->actingAs($ppic)->get(route('companies.index'))->assertOk();
            $this->assertSame(['CUSTOMER', 'INTERNAL', 'SUPPLIER'], $compResp->viewData('companies')->pluck('type_company')->all());

            // 2. StockAdjustmentController::index() tidak memangkas kategori lewat SQL; initialAdjType tetap meneruskan query
            $adjResp = $this->actingAs($ppic)->get(route('stock_adjustments.index', [
                'adjustment_type' => 'LOSS',
                'search'          => 'TIDAK-ADA',
            ]))->assertOk();
            $this->assertCount(2, $adjResp->viewData('adjustments'));
            $this->assertSame('LOSS', $adjResp->viewData('initialAdjType'));

            // 3. ProductionNgController::index() tidak memangkas kategori lewat SQL
            $ngResp = $this->actingAs($ppic)->get(route('production_ngs.index', [
                'problem_reason' => 'MATERIAL',
                'search'         => 'TIDAK-ADA',
            ]))->assertOk();
            $this->assertCount(2, $ngResp->viewData('ngs'));

            // 4. ProblemDelayController::index() memuat semua kategori + incident_date hari ini + urutan perusahaan seragam
            $delResp = $this->actingAs($ppic)->get(route('problem_delays.index', [
                'problem_reason' => 'MATERIAL',
                'search'         => 'TIDAK-ADA',
            ]))->assertOk();
            $this->assertCount(2, $delResp->viewData('delays'));
            $this->assertSame(['CUSTOMER', 'INTERNAL', 'SUPPLIER'], $delResp->viewData('companies')->pluck('type_company')->all());

            $delToday = $this->actingAs($ppic)->get(route('problem_delays.index', [
                'start_date' => '2026-12-22',
                'end_date'   => '2026-12-22',
            ]))->assertOk();
            $this->assertCount(1, $delToday->viewData('delays'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_audit_batch3_and_4_lot_tracer_export_period_sync_and_pdf_07_wip_consistency(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, config('app.timezone')));

        try {
            $ppic     = $this->createPpic();
            $supplier = Company::create(['company_code' => 'SUP-B3', 'company_name' => 'PT Supplier B3', 'type_company' => 'SUPPLIER']);
            $customer = Company::create(['company_code' => 'CUS-B3', 'company_name' => 'PT Customer B3', 'type_company' => 'CUSTOMER']);
            $pStamp   = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);

            $rm = Item::create(['part_no' => 'RM-B3', 'part_name' => 'SHEET B3', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
            $fg = Item::create(['part_no' => 'FG-B3', 'part_name' => 'PART B3', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

            InventoryStock::create(['item_id' => $rm->id, 'current_stock' => 60, 'status_stock' => 'NORMAL STOCK']);
            InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 10, 'status_stock' => 'NORMAL STOCK']);

            Bom::create([
                'bom_group' => 'SG-B3-01', 'process_id' => $pStamp->id, 'output_item_id' => $fg->id,
                'input_item_id' => $rm->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
            ]);

            $makeLot = function (string $lotNo, string $status, Carbon $createdAt, ?Carbon $finishedAt = null, float $qtyOut = 20, float $wip = 0) use ($pStamp, $rm, $fg, $ppic): LotTracer {
                $lot = LotTracer::create([
                    'lot_number'          => $lotNo,
                    'bom_group'           => 'SG-B3-01',
                    'process_id'          => $pStamp->id,
                    'material_item_id'    => $rm->id,
                    'target_item_id'      => $fg->id,
                    'qty_material_out'    => $qtyOut,
                    'qty_material_return' => 0,
                    'target_qty_estimasi' => $qtyOut,
                    'actual_qty_prod'     => max(0, $qtyOut - $wip),
                    'qty_ng'              => 0,
                    'qty_wip'             => $wip,
                    'status_lot'          => $status,
                    'finished_at'         => $finishedAt,
                    'finished_by'         => $finishedAt ? $ppic->id : null,
                ]);
                DB::table('lot_tracers')->where('id', $lot->id)->update([
                    'created_at' => $createdAt,
                    'updated_at' => $finishedAt ?? $createdAt,
                ]);
                return $lot->fresh();
            };

            // 1. Lot ON PROGRESS dibuka 08:30 hari ini (WIP Live = 40, WIP 07:00 = 0)
            MaterialOut::create([
                'date_time'        => Carbon::create(2026, 12, 22, 8, 30, 0, config('app.timezone')),
                'user_id'          => $ppic->id,
                'material_item_id' => $rm->id,
                'target_item_id'   => $fg->id,
                'lot_number'       => '26LS9301',
                'bom_group'        => 'SG-B3-01',
                'qty'              => 40,
                'qty_check'        => 'TERCATAT',
            ]);
            $makeLot('26LS9301', 'ON PROGRESS', Carbon::create(2026, 12, 22, 8, 30, 0, config('app.timezone')), null, 40, 40);
            // 2. Lot FINISH baru ditutup 5 hari lalu (masuk 30d & all)
            $makeLot('26LS9302', 'FINISH', now()->copy()->subDays(10), now()->copy()->subDays(5));
            // 3. Lot FINISH lama ditutup 60 hari lalu (keluar dari 30d, masuk all)
            $makeLot('26JS9303', 'FINISH', now()->copy()->subDays(70), now()->copy()->subDays(60));

            $readLotCol = function ($resp): array {
                $tmp = tempnam(sys_get_temp_dir(), 'lt_p_');
                file_put_contents($tmp, $resp->streamedContent());
                try {
                    $sheet = IOFactory::load($tmp)->getActiveSheet();
                    $vals  = [];
                    for ($r = 6; $r <= $sheet->getHighestDataRow(); $r++) {
                        $vals[] = (string) $sheet->getCell("B{$r}")->getValue();
                    }
                    return $vals;
                } finally {
                    @unlink($tmp);
                }
            };

            // Export Lot Tracer period=30d hanya memuat ON PROGRESS + FINISH 30 hari terakhir
            $exp30  = $this->actingAs($ppic)->get(route('exports.lot_tracers', ['period' => '30d']))->assertOk();
            $lots30 = $readLotCol($exp30);
            $this->assertContains('26LS9301', $lots30);
            $this->assertContains('26LS9302', $lots30);
            $this->assertNotContains('26JS9303', $lots30);

            // Export Lot Tracer period=all memuat seluruh Lot
            $expAll  = $this->actingAs($ppic)->get(route('exports.lot_tracers', ['period' => 'all']))->assertOk();
            $lotsAll = $readLotCol($expAll);
            $this->assertContains('26LS9301', $lotsAll);
            $this->assertContains('26LS9302', $lotsAll);
            $this->assertContains('26JS9303', $lotsAll);

            // PDF stock-snapshot mode 07:00 menampilkan header WIP 07:00 dan nilai WIP 07:00 (= 0), bukan WIP Live (= 40)
            $built   = app(StockSnapshotService::class)->buildAll();
            $fgItems = $built['items']->where('id', $fg->id)->values();
            $this->assertEquals(40.0, (float) $fgItems->first()['wip_active']);
            $this->assertEquals(0.0, (float) $fgItems->first()['wip_07']);

            $html07 = view('exports.pdf.stock-snapshot', [
                'title'         => 'Laporan Posisi Stock 07:00 (Dashboard)',
                'sourceLabel'   => 'Dashboard — Stock 07:00',
                'filterSummary' => 'Mode: Stock 07:00',
                'cutoffLabel'   => $built['cutoff_label'],
                'snapshotMode'  => '07',
                'items'         => $fgItems,
                'summary'       => ['total' => 1, 'empty' => 0, 'very_low' => 0, 'low' => 0, 'normal' => 1, 'overstock' => 0],
                'exportedAt'    => '22 Des 2026, 10:00 WIB',
                'exportedBy'    => 'Admin PPIC',
            ])->render();

            $this->assertStringContainsString('WIP 07:00', $html07);
            $this->assertDoesNotMatchRegularExpression('/<td[^>]*>\s*40\s*<\/td>/', $html07);

            $pdfResp = $this->actingAs($ppic)->get(route('exports.stock', [
                'format'        => 'pdf',
                'source'        => 'dashboard_stock_07',
                'snapshot_mode' => '07',
            ]))->assertOk();
            $this->assertStringContainsString('application/pdf', (string) $pdfResp->headers->get('Content-Type'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pre_deploy_home_route_is_cacheable_and_master_backup_includes_box_types(): void
    {
        // 1. Seluruh route web (termasuk '/') tidak boleh memakai Closure agar php artisan route:cache berhasil di produksi
        $homeRoute = app('router')->getRoutes()->getByName('home');
        $this->assertNotNull($homeRoute);
        $this->assertIsString($homeRoute->getAction('uses'), 'Route / wajib diarahkan ke controller agar route:cache lolos.');

        $this->get('/')->assertRedirect(route('login'));
        $ppic = $this->createPpic();
        $this->actingAs($ppic)->get('/')->assertRedirect(route('dashboard'));

        // 2. Backup --master-only wajib menyertakan tabel box_types agar FK items.box_type_id utuh saat restore
        \App\Models\BoxType::create(['name' => 'BOX AUDIT PRA DEPLOY']);

        $backupDir = storage_path('app/backups');
        $before    = glob($backupDir . DIRECTORY_SEPARATOR . 'drc_master_*.sql*') ?: [];

        $exitCode = \Illuminate\Support\Facades\Artisan::call('app:backup-database', ['--master-only' => true]);
        $this->assertSame(0, $exitCode);

        $after    = glob($backupDir . DIRECTORY_SEPARATOR . 'drc_master_*.sql*') ?: [];
        $newFiles = array_values(array_diff($after, $before));
        $this->assertNotEmpty($newFiles, 'Perintah app:backup-database --master-only wajib menghasilkan file backup.');

        $backupFile = $newFiles[0];
        try {
            $sql = str_ends_with($backupFile, '.gz')
                ? (string) gzdecode((string) file_get_contents($backupFile))
                : (string) file_get_contents($backupFile);

            $this->assertStringContainsString('Table: box_types', $sql);
            $this->assertStringContainsString('BOX AUDIT PRA DEPLOY', $sql);
        } finally {
            @unlink($backupFile);
        }
    }

    public function test_pre_deploy_legacy_bom_isolation_across_lot_tracer_snapshot_controller_and_item_history(): void
    {
        $this->withoutVite();

        $ppic     = $this->createPpic();
        $supplier = Company::create(['company_code' => 'SUP-PD', 'company_name' => 'PT Supplier PD', 'type_company' => 'SUPPLIER']);
        $customer = Company::create(['company_code' => 'CUS-PD', 'company_name' => 'PT Customer PD', 'type_company' => 'CUSTOMER']);
        $pAssy    = Process::create(['process_name' => 'ASSY', 'process_code' => 'A']);

        $rmLegacy   = Item::create(['part_no' => 'RM-PDL', 'part_name' => 'RM LEGACY PD', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $rmModern   = Item::create(['part_no' => 'RM-PDM', 'part_name' => 'RM MODERN PD', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $compLegacy = Item::create(['part_no' => 'KM-PDL', 'part_name' => 'NUT LEGACY PD', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $compModern = Item::create(['part_no' => 'KM-PDM', 'part_name' => 'NUT MODERN PD', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $fg         = Item::create(['part_no' => 'FG-PD',  'part_name' => 'ASSY PD', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        foreach ([$rmLegacy, $rmModern, $compLegacy, $compModern] as $it) {
            InventoryStock::create(['item_id' => $it->id, 'current_stock' => 100, 'status_stock' => 'NORMAL STOCK']);
        }
        InventoryStock::create(['item_id' => $fg->id, 'current_stock' => 0, 'status_stock' => 'EMPTY STOCK']);

        // BOM Legacy (bom_group = null) vs BOM Modern (MI-PD-01) pada proses & target output yang sama
        Bom::create(['bom_group' => null,       'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $rmLegacy->id,   'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => null,       'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $compLegacy->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false]);
        Bom::create(['bom_group' => 'MI-PD-01', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $rmModern->id,   'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'MI-PD-01', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $compModern->id, 'qty_usage' => 3, 'qty_usage_display' => '3', 'is_trigger' => false]);

        MaterialOut::create([
            'date_time' => now()->subMinutes(20), 'user_id' => $ppic->id,
            'material_item_id' => $rmLegacy->id, 'target_item_id' => $fg->id,
            'lot_number' => '26LA9401', 'bom_group' => null, 'qty' => 10, 'qty_check' => 'TERCATAT',
        ]);
        $legLot = LotTracer::create([
            'lot_number' => '26LA9401', 'bom_group' => null, 'process_id' => $pAssy->id,
            'material_item_id' => $rmLegacy->id, 'target_item_id' => $fg->id,
            'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 10,
            'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 10, 'status_lot' => 'ON PROGRESS',
        ]);

        // 1. LotTracer::companion_items (tanpa preload & dengan preload) hanya memuat compLegacy
        $this->assertSame([$compLegacy->id], collect($legLot->companion_items)->pluck('input_item_id')->all());
        $preloaded = LotTracer::where('id', $legLot->id)->get();
        LotTracer::preloadForCollection($preloaded);
        $this->assertSame([$compLegacy->id], collect($preloaded->first()->companion_items)->pluck('input_item_id')->all());

        // 2. StockSnapshotService mencatat 20 PCS di mesin hanya untuk compLegacy, 0 untuk compModern
        $built     = app(StockSnapshotService::class)->buildAll();
        $rowLegacy = $built['items']->firstWhere('id', $compLegacy->id);
        $rowModern = $built['items']->firstWhere('id', $compModern->id);
        $this->assertEquals(20.0, (float) $rowLegacy['in_machine_qty']);
        $this->assertEquals(0.0, (float) $rowModern['in_machine_qty']);

        // 3. LotTracerController::index() menampilkan pendamping legacy tanpa bocor ke compModern
        $ltResp = $this->actingAs($ppic)->get(route('lot_tracers.index'))->assertOk();
        $grpLeg = $ltResp->viewData('groupedLots')->firstWhere('lot_number', '26LA9401');
        $this->assertSame([$compLegacy->id], collect($grpLeg['first']->companion_details)->pluck('input_item_id')->all());

        // 4. Item::getStockMutationHistory() memisahkan histori pendamping legacy vs modern
        $this->assertCount(1, $compLegacy->fresh()->getStockMutationHistory());
        $this->assertEquals(-20.0, (float) $compLegacy->fresh()->getStockMutationHistory()[0]['qty_change']);
        $this->assertCount(0, $compModern->fresh()->getStockMutationHistory());
    }

    public function test_audit_wave3_error_pages_stock_adj_submit_guard_logging_default_and_backup_skips_reset_tokens(): void
    {
        // 1. Halaman error 419 & 500 bebas window.location.reload() (anti loop POST / double submit)
        $err419 = file_get_contents(resource_path('views/errors/419.blade.php')) ?: '';
        $err500 = file_get_contents(resource_path('views/errors/500.blade.php')) ?: '';
        $this->assertStringNotContainsString('window.location.reload()', $err419);
        $this->assertStringNotContainsString('window.location.reload()', $err500);
        $this->assertStringContainsString('drcRefreshPageGet()', $err419);
        $this->assertStringContainsString('drcGoBackSafe()', $err500);

        // 2. Stock Adjustment desktop punya guard anti double-click (isSubmitting) & sinkronisasi resolveDisplayPeriod;
        //    scanner punya maxlength="500"
        $adjIndex   = file_get_contents(resource_path('views/stock_adjustments/index.blade.php')) ?: '';
        $adjScanner = file_get_contents(resource_path('views/stock_adjustments/scanner.blade.php')) ?: '';
        $this->assertStringContainsString('isSubmitting: false', $adjIndex);
        $this->assertStringContainsString('if (this.isSubmitting) return;', $adjIndex);
        $this->assertStringContainsString('resolveDisplayPeriod(', $adjIndex);
        $this->assertStringContainsString('id="sc_adj_notes" type="text" name="notes" maxlength="500"', $adjScanner);

        // 3. Konfigurasi logging default stack ke daily & retensi daily berupa integer
        $loggingCfg = file_get_contents(config_path('logging.php')) ?: '';
        $this->assertStringContainsString("env('LOG_STACK', 'daily')", $loggingCfg);
        $this->assertStringContainsString("(int) env('LOG_DAILY_DAYS', 30)", $loggingCfg);
        $this->assertIsInt(config('logging.channels.daily.days'));

        // 4. Backup penuh (app:backup-database) wajib menyertakan struktur password_reset_tokens tanpa menyalin isi tokennya
        $ppic = $this->createPpic();
        DB::table('password_reset_tokens')->insert([
            'user_id'    => $ppic->id,
            'email'      => $ppic->email,
            'token'      => 'SENSITIVE_RESET_TOKEN_HASH_WAVE3',
            'created_at' => now(),
        ]);

        $backupDir = storage_path('app/backups');
        $before    = glob($backupDir . DIRECTORY_SEPARATOR . 'drc_backup_*.sql*') ?: [];

        $exitCode = \Illuminate\Support\Facades\Artisan::call('app:backup-database');
        $this->assertSame(0, $exitCode);

        $after    = glob($backupDir . DIRECTORY_SEPARATOR . 'drc_backup_*.sql*') ?: [];
        $newFiles = array_values(array_diff($after, $before));
        $this->assertNotEmpty($newFiles, 'Perintah app:backup-database wajib menghasilkan file backup.');

        $backupFile = $newFiles[0];
        try {
            $sql = str_ends_with($backupFile, '.gz')
                ? (string) gzdecode((string) file_get_contents($backupFile))
                : (string) file_get_contents($backupFile);

            $this->assertStringContainsString('Table: password_reset_tokens', $sql);
            $this->assertStringNotContainsString('SENSITIVE_RESET_TOKEN_HASH_WAVE3', $sql);
        } finally {
            @unlink($backupFile);
        }
    }

}