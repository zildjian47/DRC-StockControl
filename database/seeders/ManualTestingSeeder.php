<?php

namespace Database\Seeders;

use App\Models\Bom;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Inbound;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\MaterialOut;
use App\Models\MaterialReturn;
use App\Models\ProblemDelay;
use App\Models\Process;
use App\Models\Production;
use App\Models\ProductionNg;
use App\Models\ReturnToSupplier;
use App\Models\StockAdjustment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class ManualTestingSeeder extends Seeder
{
    /**
     * Seeder khusus uji manual di laptop development (TERPISAH dari DatabaseSeeder produksi).
     * Seluruh saldo gudang dihitung seragam dengan neraca mutasi (Inbound, MO, MR, Prod, NG, Delivery, RTS, Adjustment)
     * serta memiliki pemisahan transaksi sebelum & sesudah 07:00 WIB dan variasi durasi Lot (Normal vs Overdue > 30 hari).
     */
    public function run(): void
    {
        if (Item::withTrashed()->exists() || Company::withTrashed()->exists()) {
            $this->command?->warn('Database sudah berisi data Master. Jalankan "php artisan migrate:fresh --seed" terlebih dahulu sebelum menjalankan ManualTestingSeeder.');
            return;
        }

        // Pastikan akun PPIC default tersedia, lalu lengkapi 3 akun staff uji khusus development
        $this->call(DatabaseSeeder::class);

        $ppic = User::where('username', 'ppic')->firstOrFail();

        $staffMat = User::firstOrCreate(
            ['username' => 'material'],
            [
                'name'              => 'Andi Material',
                'email'             => 'material@drc.co.id',
                'role'              => User::ROLE_STAFF_MATERIAL,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        $staffFg = User::firstOrCreate(
            ['username' => 'fg'],
            [
                'name'              => 'Rina FG',
                'email'             => 'fg@drc.co.id',
                'role'              => User::ROLE_STAFF_FG,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        $staffQc = User::firstOrCreate(
            ['username' => 'qc'],
            [
                'name'              => 'Dedi QC',
                'email'             => 'qc@drc.co.id',
                'role'              => User::ROLE_STAFF_QC,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        // Tambah 1 pendaftar PENDING untuk uji menu Manajemen User (ACC Pendaftar)
        User::firstOrCreate(
            ['username' => 'dimas.op'],
            [
                'name'           => 'Dimas Pratama (Pendaftar)',
                'email'          => 'calon.operator@drc.co.id',
                'role'           => User::ROLE_STAFF_MATERIAL,
                'requested_role' => User::ROLE_STAFF_MATERIAL,
                'status'         => User::STATUS_PENDING,
                'password'       => Hash::make('password'),
            ]
        );

        $hasFinishedAt = Schema::hasColumn('lot_tracers', 'finished_at');
        $hasFinishedBy = Schema::hasColumn('lot_tracers', 'finished_by');
        $today         = Carbon::today();
        $t0830         = $today->copy()->setTime(8, 30, 0);
        $t0845         = $today->copy()->setTime(8, 45, 0);
        $t0900         = $today->copy()->setTime(9, 0, 0);
        $t0930         = $today->copy()->setTime(9, 30, 0);
        $t0945         = $today->copy()->setTime(9, 45, 0);
        $t0950         = $today->copy()->setTime(9, 50, 0);

        $makeLotNo = function (Carbon $dt, string $procCode, int $seq): string {
            return $dt->format('y')
                . chr(64 + (int) $dt->format('n'))
                . strtoupper($procCode)
                . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        };

        $stockBalances = [];
        $adjustBal     = function (int $itemId, float $delta) use (&$stockBalances): void {
            $stockBalances[$itemId] = round(($stockBalances[$itemId] ?? 0.0) + $delta, 2);
        };

        DB::transaction(function () use (
            $ppic,
            $staffMat,
            $staffFg,
            $staffQc,
            $hasFinishedAt,
            $hasFinishedBy,
            $today,
            $t0830,
            $t0845,
            $t0900,
            $t0930,
            $t0945,
            $t0950,
            $makeLotNo,
            &$stockBalances,
            $adjustBal
        ) {
            // =================================================================
            // 1. MASTER PERUSAHAAN & PROSES MANUFAKTUR (DENGAN KODE LOT 1 HURUF)
            // =================================================================
            $supKs  = Company::create(['company_code' => 'SUP-KS',  'company_name' => 'PT Krakatau Steel',    'type_company' => 'SUPPLIER']);
            $supBjt = Company::create(['company_code' => 'SUP-BJT', 'company_name' => 'PT Baja Teknik',       'type_company' => 'SUPPLIER']);
            $intDrc = Company::create(['company_code' => 'INT-DRC', 'company_name' => 'PT Dian Raya Cipta',   'type_company' => 'INTERNAL']);
            $cusDpm = Company::create(['company_code' => 'CUS-DPM', 'company_name' => 'PT Dharma Polimetal',  'type_company' => 'CUSTOMER']);
            $cusAhm = Company::create(['company_code' => 'CUS-AHM', 'company_name' => 'PT Astra Honda Motor', 'type_company' => 'CUSTOMER']);

            $pStamp = Process::create(['process_name' => 'STAMPING',     'process_code' => 'S']);
            $pSpot  = Process::create(['process_name' => 'SPOT WELDING', 'process_code' => 'W']);
            $pAssy  = Process::create(['process_name' => 'ASSY WELDING', 'process_code' => 'A']);

            // =================================================================
            // 2. MASTER ITEM (12 ITEM: RM, KOMPONEN, FG/KOMPONEN, FG, TRANSIT)
            // =================================================================
            $createItem = function (array $attrs) use (&$stockBalances): Item {
                $qtyPo   = (float) ($attrs['qty_po'] ?? 0);
                $wd      = (int) ($attrs['working_days'] ?? 20);
                $kanban  = (float) ($attrs['qty_kanban'] ?? 0);
                $stdCalc = Item::calculatePoKanbanStd($qtyPo, $wd, $kanban);

                $item = Item::create(array_merge($attrs, [
                    'std_day_1_po_wd' => $stdCalc['std_day_1_po_wd'],
                    'std_day_1'       => $stdCalc['std_day_1'],
                ]));

                InventoryStock::create([
                    'item_id'       => $item->id,
                    'current_stock' => 0,
                    'status_stock'  => 'EMPTY STOCK',
                ]);
                $stockBalances[$item->id] = 0.0;

                return $item;
            };

            $coil    = $createItem(['part_no' => null,          'part_name' => 'COIL SPHC 2.3 X 120',   'type' => 'RM',          'uom' => 'KG',     'company_id' => $supKs->id,  'qty_po' => 0,    'working_days' => 20, 'qty_kanban' => 0]);
            $sheet   = $createItem(['part_no' => null,          'part_name' => 'SHEET SPHC 2.0 X 1000', 'type' => 'RM',          'uom' => 'SHEET',  'company_id' => $supKs->id,  'qty_po' => 0,    'working_days' => 20, 'qty_kanban' => 0]);
            $pipa    = $createItem(['part_no' => null,          'part_name' => 'PIPA 2" SCH40',         'type' => 'RM',          'uom' => 'BATANG', 'company_id' => $supKs->id,  'qty_po' => 0,    'working_days' => 20, 'qty_kanban' => 0]);
            $nut     = $createItem(['part_no' => 'KMP-NUT-M8',  'part_name' => 'WELD NUT M8',           'type' => 'KOMPONEN',    'uom' => 'PCS',    'company_id' => $supBjt->id, 'qty_po' => 0,    'working_days' => 20, 'qty_kanban' => 0]);
            $brk     = $createItem(['part_no' => 'KMP-BRK-01',  'part_name' => 'BRACKET BASE',          'type' => 'KOMPONEN',    'uom' => 'PCS',    'company_id' => $intDrc->id, 'qty_po' => 0,    'working_days' => 20, 'qty_kanban' => 0]);
            $fgk     = $createItem(['part_no' => 'FGK-PLT-01',  'part_name' => 'PLATE LOWER',           'type' => 'FG/KOMPONEN', 'uom' => 'PCS',    'company_id' => $intDrc->id, 'qty_po' => 1000, 'working_days' => 20, 'qty_kanban' => 50]);
            $stay    = $createItem(['part_no' => 'FG-STAY-01',  'part_name' => 'STAY LOWER ASSY',       'type' => 'FG',          'uom' => 'PCS',    'company_id' => $cusDpm->id, 'qty_po' => 2000, 'working_days' => 20, 'qty_kanban' => 50]);
            $gusL    = $createItem(['part_no' => 'FG-GUS-L',    'part_name' => 'GUSSET LH',             'type' => 'FG',          'uom' => 'PCS',    'company_id' => $cusDpm->id, 'qty_po' => 1000, 'working_days' => 20, 'qty_kanban' => 25]);
            $gusR    = $createItem(['part_no' => 'FG-GUS-R',    'part_name' => 'GUSSET RH',             'type' => 'FG',          'uom' => 'PCS',    'company_id' => $cusDpm->id, 'qty_po' => 1200, 'working_days' => 20, 'qty_kanban' => 25]);
            $assyA   = $createItem(['part_no' => 'FG-ASSY-A',   'part_name' => 'FRAME ASSY A',          'type' => 'FG',          'uom' => 'PCS',    'company_id' => $cusAhm->id, 'qty_po' => 800,  'working_days' => 20, 'qty_kanban' => 20]);
            $assyB   = $createItem(['part_no' => 'FG-ASSY-B',   'part_name' => 'FRAME ASSY B',          'type' => 'FG',          'uom' => 'PCS',    'company_id' => $cusAhm->id, 'qty_po' => 800,  'working_days' => 20, 'qty_kanban' => 20]);
            $transit = $createItem(['part_no' => 'TRS-BOLT-01', 'part_name' => 'SPECIAL BOLT M10',      'type' => 'TRANSIT',     'uom' => 'PCS',    'company_id' => $supBjt->id, 'qty_po' => 400,  'working_days' => 20, 'qty_kanban' => 20]);

            // =================================================================
            // 3. BILL OF MATERIALS (4 TIPE BOM + KASUS SHARED RM COIL & NUT)
            // =================================================================
            Bom::create([
                'bom_group' => 'SG-1-COILBRK', 'process_id' => $pStamp->id, 'output_item_id' => $brk->id,
                'input_item_id' => $coil->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'SG-1-COILFGK', 'process_id' => $pStamp->id, 'output_item_id' => $fgk->id,
                'input_item_id' => $coil->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'MI-2-STAY01', 'process_id' => $pSpot->id, 'output_item_id' => $stay->id,
                'input_item_id' => $brk->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'MI-2-STAY01', 'process_id' => $pSpot->id, 'output_item_id' => $stay->id,
                'input_item_id' => $nut->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false,
            ]);
            Bom::create([
                'bom_group' => 'MO-1-GUSSET', 'process_id' => $pStamp->id, 'output_item_id' => $gusL->id,
                'input_item_id' => $sheet->id, 'qty_usage' => round(1 / 3, 8), 'qty_usage_display' => '1/3', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'MO-1-GUSSET', 'process_id' => $pStamp->id, 'output_item_id' => $gusR->id,
                'input_item_id' => $sheet->id, 'qty_usage' => round(1 / 3, 8), 'qty_usage_display' => '1/3', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'CB-3-FRAME', 'process_id' => $pAssy->id, 'output_item_id' => $assyA->id,
                'input_item_id' => $pipa->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'CB-3-FRAME', 'process_id' => $pAssy->id, 'output_item_id' => $assyA->id,
                'input_item_id' => $nut->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false,
            ]);
            Bom::create([
                'bom_group' => 'CB-3-FRAME', 'process_id' => $pAssy->id, 'output_item_id' => $assyB->id,
                'input_item_id' => $pipa->id, 'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
            ]);
            Bom::create([
                'bom_group' => 'CB-3-FRAME', 'process_id' => $pAssy->id, 'output_item_id' => $assyB->id,
                'input_item_id' => $nut->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => false,
            ]);

            // =================================================================
            // 4. INBOUND AWAL (+ 1 CONTOH AUDIT TRAIL DIKOREKSI PPIC)
            // =================================================================
            $dtInbCoil1 = $today->copy()->subDays(50)->setTime(8, 15);
            Inbound::create([
                'date_time'        => $dtInbCoil1,
                'item_id'          => $coil->id,
                'user_id'          => $staffMat->id,
                'qty'              => 260,
                'qty_check'        => 'DIKOREKSI',
                'qty_original'     => 250,
                'corrected_by'     => $ppic->id,
                'corrected_at'     => $dtInbCoil1->copy()->addHours(2),
                'correction_notes' => 'Penyesuaian berat aktual timbangan jembatan',
            ]);
            $adjustBal($coil->id, 260);

            Inbound::create(['date_time' => $today->copy()->subDays(45)->setTime(9, 0),  'item_id' => $sheet->id,   'user_id' => $staffMat->id, 'qty' => 70,  'qty_check' => 'TERCATAT']);
            $adjustBal($sheet->id, 70);

            Inbound::create(['date_time' => $today->copy()->subDays(45)->setTime(9, 30), 'item_id' => $nut->id,     'user_id' => $staffMat->id, 'qty' => 800, 'qty_check' => 'TERCATAT']);
            $adjustBal($nut->id, 800);

            Inbound::create(['date_time' => $today->copy()->subDays(30)->setTime(10, 0), 'item_id' => $pipa->id,    'user_id' => $staffMat->id, 'qty' => 60,  'qty_check' => 'TERCATAT']);
            $adjustBal($pipa->id, 60);

            Inbound::create(['date_time' => $today->copy()->subDays(20)->setTime(11, 0), 'item_id' => $transit->id, 'user_id' => $staffMat->id, 'qty' => 70,  'qty_check' => 'TERCATAT']);
            $adjustBal($transit->id, 70);

            ReturnToSupplier::create([
                'date_time' => $today->copy()->subDays(10)->setTime(14, 0),
                'item_id'   => $coil->id,
                'user_id'   => $staffMat->id,
                'qty'       => 10,
                'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($coil->id, -10);

            // Helper insert LotTracer dengan kontrol created_at, finished_at, & finished_by
            $createLot = function (array $data, Carbon $createdAt, ?Carbon $finishedAt = null, ?int $finishedBy = null) use ($hasFinishedAt, $hasFinishedBy): LotTracer {
                if ($hasFinishedAt) {
                    $data['finished_at'] = $finishedAt;
                }
                if ($hasFinishedBy) {
                    $data['finished_by'] = $finishedBy;
                }
                $lot = LotTracer::create($data);
                DB::table('lot_tracers')->where('id', $lot->id)->update([
                    'created_at' => $createdAt,
                    'updated_at' => $finishedAt ?? $createdAt,
                ]);
                return $lot->fresh();
            };

            // =================================================================
            // 5. 8 LOT PRODUKSI (NORMAL, OVERDUE WIP=0, OVERDUE WIP>0, OVERDUE 0%, FINISH)
            // =================================================================

            // LOT 1: FINISH · COIL -> BRACKET BASE (Durasi 4 Hr, Top/End Coil = 10 KG)
            $dtLot1 = $today->copy()->subDays(45)->setTime(8, 30);
            $dtFin1 = $today->copy()->subDays(41)->setTime(16, 0);
            $lotNo1 = $makeLotNo($dtLot1, 'S', 1);
            MaterialOut::create([
                'date_time' => $dtLot1, 'material_item_id' => $coil->id, 'target_item_id' => $brk->id,
                'user_id' => $staffMat->id, 'lot_number' => $lotNo1, 'bom_group' => 'SG-1-COILBRK', 'qty' => 100, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($coil->id, -100);
            Production::create([
                'date_time' => $today->copy()->subDays(42)->setTime(15, 0), 'item_id' => $brk->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo1, 'qty' => 180, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($brk->id, 180);
            $createLot([
                'lot_number' => $lotNo1, 'bom_group' => 'SG-1-COILBRK', 'process_id' => $pStamp->id,
                'material_item_id' => $coil->id, 'target_item_id' => $brk->id,
                'qty_material_out' => 100, 'qty_material_return' => 0, 'target_qty_estimasi' => 200,
                'actual_qty_prod' => 180, 'qty_ng' => 0, 'qty_wip' => 0, 'status_lot' => 'FINISH',
            ], $dtLot1, $dtFin1, $ppic->id);

            // LOT 2: OVERDUE 38 Hr · WIP = 0 · SIAP TUTUP (Uji Tutup Massal Tab 1: Overdue > 30 Hr)
            $dtLot2 = $today->copy()->subDays(38)->setTime(9, 0);
            $lotNo2 = $makeLotNo($dtLot2, 'S', 2);
            MaterialOut::create([
                'date_time' => $dtLot2, 'material_item_id' => $coil->id, 'target_item_id' => $brk->id,
                'user_id' => $staffMat->id, 'lot_number' => $lotNo2, 'bom_group' => 'SG-1-COILBRK', 'qty' => 60, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($coil->id, -60);
            Production::create([
                'date_time' => $today->copy()->subDays(36)->setTime(14, 0), 'item_id' => $brk->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo2, 'qty' => 120, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($brk->id, 120);
            $createLot([
                'lot_number' => $lotNo2, 'bom_group' => 'SG-1-COILBRK', 'process_id' => $pStamp->id,
                'material_item_id' => $coil->id, 'target_item_id' => $brk->id,
                'qty_material_out' => 60, 'qty_material_return' => 0, 'target_qty_estimasi' => 120,
                'actual_qty_prod' => 120, 'qty_ng' => 0, 'qty_wip' => 0, 'status_lot' => 'ON PROGRESS',
            ], $dtLot2);

            // LOT 3: OVERDUE 35 Hr · WIP > 0 · COIL (Uji Tutup Massal Tab 2 Checklist -> Top/End Coil 5 KG)
            $dtLot3 = $today->copy()->subDays(35)->setTime(10, 0);
            $lotNo3 = $makeLotNo($dtLot3, 'S', 3);
            MaterialOut::create([
                'date_time' => $dtLot3, 'material_item_id' => $coil->id, 'target_item_id' => $fgk->id,
                'user_id' => $staffMat->id, 'lot_number' => $lotNo3, 'bom_group' => 'SG-1-COILFGK', 'qty' => 40, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($coil->id, -40);
            Production::create([
                'date_time' => $today->copy()->subDays(33)->setTime(15, 30), 'item_id' => $fgk->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo3, 'qty' => 70, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($fgk->id, 70);
            $createLot([
                'lot_number' => $lotNo3, 'bom_group' => 'SG-1-COILFGK', 'process_id' => $pStamp->id,
                'material_item_id' => $coil->id, 'target_item_id' => $fgk->id,
                'qty_material_out' => 40, 'qty_material_return' => 0, 'target_qty_estimasi' => 80,
                'actual_qty_prod' => 70, 'qty_ng' => 0, 'qty_wip' => 10, 'status_lot' => 'ON PROGRESS',
            ], $dtLot3);

            // LOT 4: OVERDUE 40 Hr · WIP > 0 · MULTI-OUTPUT SHEET -> GUSSET LH & RH
            $dtLot4 = $today->copy()->subDays(40)->setTime(8, 0);
            $lotNo4 = $makeLotNo($dtLot4, 'S', 4);
            foreach ([$gusL, $gusR] as $tgt) {
                MaterialOut::create([
                    'date_time' => $dtLot4, 'material_item_id' => $sheet->id, 'target_item_id' => $tgt->id,
                    'user_id' => $staffMat->id, 'lot_number' => $lotNo4, 'bom_group' => 'MO-1-GUSSET', 'qty' => 10, 'qty_check' => 'TERCATAT',
                ]);
            }
            $adjustBal($sheet->id, -10);
            Production::create([
                'date_time' => $today->copy()->subDays(37)->setTime(11, 0), 'item_id' => $gusL->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo4, 'qty' => 25, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($gusL->id, 25);
            Production::create([
                'date_time' => $today->copy()->subDays(37)->setTime(11, 20), 'item_id' => $gusR->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo4, 'qty' => 28, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($gusR->id, 28);
            $createLot([
                'lot_number' => $lotNo4, 'bom_group' => 'MO-1-GUSSET', 'process_id' => $pStamp->id,
                'material_item_id' => $sheet->id, 'target_item_id' => $gusL->id,
                'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 30,
                'actual_qty_prod' => 25, 'qty_ng' => 0, 'qty_wip' => 5, 'status_lot' => 'ON PROGRESS',
            ], $dtLot4);
            $createLot([
                'lot_number' => $lotNo4, 'bom_group' => 'MO-1-GUSSET', 'process_id' => $pStamp->id,
                'material_item_id' => $sheet->id, 'target_item_id' => $gusR->id,
                'qty_material_out' => 10, 'qty_material_return' => 0, 'target_qty_estimasi' => 30,
                'actual_qty_prod' => 28, 'qty_ng' => 0, 'qty_wip' => 2, 'status_lot' => 'ON PROGRESS',
            ], $dtLot4);

            // LOT 5: OVERDUE 42 Hr · 0% BELUM PRODUKSI (Diblokir dari Tutup Massal, badge 0% PROD)
            $dtLot5 = $today->copy()->subDays(42)->setTime(13, 0);
            $lotNo5 = $makeLotNo($dtLot5, 'S', 5);
            MaterialOut::create([
                'date_time' => $dtLot5, 'material_item_id' => $coil->id, 'target_item_id' => $fgk->id,
                'user_id' => $staffMat->id, 'lot_number' => $lotNo5, 'bom_group' => 'SG-1-COILFGK', 'qty' => 20, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($coil->id, -20);
            $createLot([
                'lot_number' => $lotNo5, 'bom_group' => 'SG-1-COILFGK', 'process_id' => $pStamp->id,
                'material_item_id' => $coil->id, 'target_item_id' => $fgk->id,
                'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 40,
                'actual_qty_prod' => 0, 'qty_ng' => 0, 'qty_wip' => 40, 'status_lot' => 'ON PROGRESS',
            ], $dtLot5);

            // LOT 6: NORMAL 4 Hr · WIP = 0 · SIAP TUTUP + NG (dicatat oleh STAFF_QC)
            $dtLot6 = $today->copy()->subDays(4)->setTime(8, 30);
            $lotNo6 = $makeLotNo($dtLot6, 'W', 6);
            MaterialOut::create([
                'date_time' => $dtLot6, 'material_item_id' => $brk->id, 'target_item_id' => $stay->id,
                'user_id' => $staffMat->id, 'lot_number' => $lotNo6, 'bom_group' => 'MI-2-STAY01', 'qty' => 60, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($brk->id, -60);
            $adjustBal($nut->id, -120);
            Production::create([
                'date_time' => $today->copy()->subDays(3)->setTime(15, 0), 'item_id' => $stay->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo6, 'qty' => 60, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($stay->id, 60);
            ProductionNg::create([
                'date_time' => $today->copy()->subDays(2)->setTime(10, 0), 'lot_number' => $lotNo6,
                'item_id' => $stay->id, 'user_id' => $staffQc->id, 'qty_ng' => 4,
                'problem_reason' => 'DIES/TOOLING', 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($stay->id, -4);
            $createLot([
                'lot_number' => $lotNo6, 'bom_group' => 'MI-2-STAY01', 'process_id' => $pSpot->id,
                'material_item_id' => $brk->id, 'target_item_id' => $stay->id,
                'qty_material_out' => 60, 'qty_material_return' => 0, 'target_qty_estimasi' => 60,
                'actual_qty_prod' => 60, 'qty_ng' => 4, 'qty_wip' => 0, 'status_lot' => 'ON PROGRESS',
            ], $dtLot6);

            // LOT 7: NORMAL 2 Hr · WIP > 0 · MULTI-INPUT + MATERIAL RETURN + PRODUKSI SETELAH 07:00
            $dtLot7 = $today->copy()->subDays(2)->setTime(9, 0);
            $lotNo7 = $makeLotNo($dtLot7, 'W', 7);
            MaterialOut::create([
                'date_time' => $dtLot7, 'material_item_id' => $brk->id, 'target_item_id' => $stay->id,
                'user_id' => $staffMat->id, 'lot_number' => $lotNo7, 'bom_group' => 'MI-2-STAY01', 'qty' => 120, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($brk->id, -120);
            $adjustBal($nut->id, -240);
            MaterialReturn::create([
                'date_time' => $today->copy()->subDay()->setTime(16, 0), 'material_item_id' => $brk->id,
                'target_item_id' => $stay->id, 'user_id' => $staffMat->id, 'lot_number' => $lotNo7,
                'return_batch' => 'MR-DEMO-01', 'bom_group' => 'MI-2-STAY01', 'qty' => 10, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($brk->id, 10);
            $adjustBal($nut->id, 20);
            Production::create([
                'date_time' => $t0830, 'item_id' => $stay->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo7, 'qty' => 30, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($stay->id, 30);
            $createLot([
                'lot_number' => $lotNo7, 'bom_group' => 'MI-2-STAY01', 'process_id' => $pSpot->id,
                'material_item_id' => $brk->id, 'target_item_id' => $stay->id,
                'qty_material_out' => 120, 'qty_material_return' => 10, 'target_qty_estimasi' => 110,
                'actual_qty_prod' => 30, 'qty_ng' => 0, 'qty_wip' => 80, 'status_lot' => 'ON PROGRESS',
            ], $dtLot7);

            // LOT 8: HARI INI (SETELAH 07:00) · KOMBINASI PIPA + NUT -> FRAME ASSY A & B
            $lotNo8 = $makeLotNo($t0845, 'A', 8);
            foreach ([$assyA, $assyB] as $tgt) {
                MaterialOut::create([
                    'date_time' => $t0845, 'material_item_id' => $pipa->id, 'target_item_id' => $tgt->id,
                    'user_id' => $staffMat->id, 'lot_number' => $lotNo8, 'bom_group' => 'CB-3-FRAME', 'qty' => 20, 'qty_check' => 'TERCATAT',
                ]);
            }
            $adjustBal($pipa->id, -20);
            $adjustBal($nut->id, -120);
            Production::create([
                'date_time' => $t0930, 'item_id' => $assyA->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo8, 'qty' => 25, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($assyA->id, 25);
            Production::create([
                'date_time' => $t0930->copy()->addMinutes(5), 'item_id' => $assyB->id,
                'user_id' => $staffFg->id, 'lot_number' => $lotNo8, 'qty' => 10, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($assyB->id, 10);
            $createLot([
                'lot_number' => $lotNo8, 'bom_group' => 'CB-3-FRAME', 'process_id' => $pAssy->id,
                'material_item_id' => $pipa->id, 'target_item_id' => $assyA->id,
                'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 40,
                'actual_qty_prod' => 25, 'qty_ng' => 0, 'qty_wip' => 15, 'status_lot' => 'ON PROGRESS',
            ], $t0845);
            $createLot([
                'lot_number' => $lotNo8, 'bom_group' => 'CB-3-FRAME', 'process_id' => $pAssy->id,
                'material_item_id' => $pipa->id, 'target_item_id' => $assyB->id,
                'qty_material_out' => 20, 'qty_material_return' => 0, 'target_qty_estimasi' => 40,
                'actual_qty_prod' => 10, 'qty_ng' => 0, 'qty_wip' => 30, 'status_lot' => 'ON PROGRESS',
            ], $t0845);

            // =================================================================
            // 6. TRANSAKSI HARI INI SETELAH 07:00 + OPNAME & DELIVERY LAMA
            // =================================================================
            Inbound::create([
                'date_time' => $t0900, 'item_id' => $coil->id,
                'user_id' => $staffMat->id, 'qty' => 30, 'qty_check' => 'TERCATAT',
            ]);
            $adjustBal($coil->id, 30);

            StockAdjustment::create([
                'date_time' => $today->copy()->subDays(15)->setTime(16, 30), 'item_id' => $gusL->id,
                'user_id' => $ppic->id, 'qty_system' => 25, 'qty_actual' => 120, 'qty_diff' => 95,
                'adjustment_type' => 'STOCK OPNAME', 'notes' => 'Saldo awal opname bulanan',
            ]);
            $adjustBal($gusL->id, 95);

            StockAdjustment::create([
                'date_time' => $today->copy()->subDays(20)->setTime(16, 30), 'item_id' => $assyA->id,
                'user_id' => $ppic->id, 'qty_system' => 0, 'qty_actual' => 45, 'qty_diff' => 45,
                'adjustment_type' => 'STOCK OPNAME', 'notes' => 'Saldo awal opname bulanan',
            ]);
            $adjustBal($assyA->id, 45);

            StockAdjustment::create([
                'date_time' => $today->copy()->subDays(3)->setTime(15, 0), 'item_id' => $transit->id,
                'user_id' => $ppic->id, 'qty_system' => 55, 'qty_actual' => 50, 'qty_diff' => -5,
                'adjustment_type' => 'LOSS', 'notes' => 'Selisih hitung fisik rak transit',
            ]);
            $adjustBal($transit->id, -5);

            Delivery::create(['date_time' => $today->copy()->subDays(10)->setTime(13, 0), 'item_id' => $gusR->id,    'user_id' => $staffFg->id, 'qty' => 8,  'qty_check' => 'TERCATAT']);
            $adjustBal($gusR->id, -8);

            Delivery::create(['date_time' => $today->copy()->subDays(5)->setTime(14, 0),  'item_id' => $transit->id, 'user_id' => $staffFg->id, 'qty' => 15, 'qty_check' => 'TERCATAT']);
            $adjustBal($transit->id, -15);

            Delivery::create(['date_time' => $today->copy()->subDay()->setTime(15, 0),    'item_id' => $stay->id,    'user_id' => $staffFg->id, 'qty' => 26, 'qty_check' => 'TERCATAT']);
            $adjustBal($stay->id, -26);

            Delivery::create(['date_time' => $t0945, 'item_id' => $transit->id, 'user_id' => $staffFg->id, 'qty' => 10, 'qty_check' => 'TERCATAT']);
            $adjustBal($transit->id, -10);

            Delivery::create(['date_time' => $t0950, 'item_id' => $fgk->id,     'user_id' => $staffFg->id, 'qty' => 15, 'qty_check' => 'TERCATAT']);
            $adjustBal($fgk->id, -15);

            // =================================================================
            // 7. DELAY DELIVERY LINTAS BULAN
            // =================================================================
            $delays = [
                [$today->copy(),              $cusDpm->id, $stay->id,  'MATERIAL'],
                [$today->copy()->subDays(6),  $cusAhm->id, $assyB->id, 'MATERIAL'],
                [$today->copy()->subDays(12), $cusDpm->id, $gusR->id,  'PROSES'],
                [$today->copy()->subDays(28), $cusAhm->id, $assyA->id, 'QC'],
                [$today->copy()->subDays(35), $cusDpm->id, $stay->id,  'DIES'],
                [$today->copy()->subDays(62), $cusAhm->id, $assyB->id, 'BOX/PALET'],
            ];

            foreach ($delays as [$incDt, $compId, $itmId, $reason]) {
                ProblemDelay::create([
                    'date_time'      => $incDt->copy()->setTime(10, 0),
                    'incident_date'  => $incDt->toDateString(),
                    'company_id'     => $compId,
                    'item_id'        => $itmId,
                    'user_id'        => $ppic->id,
                    'problem_reason' => $reason,
                ]);
            }

            // =================================================================
            // 8. SINKRONISASI SALDO AKHIR & STATUS DINAMIS KE INVENTORY_STOCKS
            // =================================================================
            $allItems = Item::with(['inventoryStock', 'bomsAsInput.outputItem'])->get();
            foreach ($allItems as $itm) {
                $st = $itm->inventoryStock;
                if (!$st) {
                    continue;
                }
                $st->current_stock = max(0, round((float) ($stockBalances[$itm->id] ?? 0.0), 2));
                $st->status_stock  = $st->calculateDynamicStatus();
                $st->save();
            }
        });

        $this->command?->info('ManualTestingSeeder selesai: 5 Company, 3 Process, 12 Item, 5 BOM, 8 Lot (Normal/Overdue/Finish), dan seluruh transaksi uji telah terisi.');
    }
}