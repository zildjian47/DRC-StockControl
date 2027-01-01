<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Delivery;
use App\Models\Inbound;
use App\Models\Item;
use App\Models\MaterialOut;
use App\Models\Production;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class ActivityRecapTest extends TestCase
{
    use RefreshDatabase;

    private User $ppic;
    private User $staffMaterial;
    private User $staffFg;
    private User $staffQc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->ppic = User::create([
            'name'              => 'Admin PPIC',
            'username'          => 'ppic.act',
            'email'             => 'ppic.act@drc.co.id',
            'role'              => User::ROLE_PPIC,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);

        $this->staffMaterial = User::create([
            'name'              => 'Staff Material',
            'username'          => 'mat.act',
            'email'             => 'mat.act@drc.co.id',
            'role'              => User::ROLE_STAFF_MATERIAL,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);

        $this->staffFg = User::create([
            'name'              => 'Staff FG',
            'username'          => 'fg.act',
            'email'             => 'fg.act@drc.co.id',
            'role'              => User::ROLE_STAFF_FG,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);

        $this->staffQc = User::create([
            'name'              => 'Staff QC',
            'username'          => 'qc.act',
            'email'             => 'qc.act@drc.co.id',
            'role'              => User::ROLE_STAFF_QC,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);
    }

    private function readXlsx($response): Spreadsheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'act_recap_');
        file_put_contents($tmp, $response->streamedContent());

        try {
            return IOFactory::load($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public function test_01_rute_rekap_aktivitas_dan_export_terkunci_khusus_ppic(): void
    {
        foreach ([$this->staffMaterial, $this->staffFg, $this->staffQc] as $staff) {
            $this->actingAs($staff)
                ->getJson(route('dashboard.activity_recap'))
                ->assertForbidden();

            $this->actingAs($staff)
                ->get(route('exports.activity_recap'))
                ->assertForbidden();
        }

        $this->actingAs($this->ppic)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Rekap Aktivitas');

        $this->actingAs($this->ppic)
            ->getJson(route('dashboard.activity_recap'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.meta.module', 'production');
    }

    public function test_02_drill_down_production_tahun_bulan_minggu_blok_tanggal_hari_dan_detail_scan(): void
    {
        $cusA = Company::create(['company_code' => 'CUS-A', 'company_name' => 'PT Customer A', 'type_company' => 'CUSTOMER']);
        $cusB = Company::create(['company_code' => 'CUS-B', 'company_name' => 'PT Customer B', 'type_company' => 'CUSTOMER']);

        $fgA = Item::create([
            'part_no' => 'FG-ACT-A', 'part_name' => 'BRACKET ALPHA', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $cusA->id,
        ]);
        $fgB = Item::create([
            'part_no' => 'FG-ACT-B', 'part_name' => 'BRACKET BETA', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $cusB->id,
        ]);

        // Januari 2027: M1 (2 Jan + 7 Jan), M3 (15 Jan), M5 (30 Jan)
        Production::create([
            'date_time'  => Carbon::create(2027, 1, 2, 8, 30, 0, config('app.timezone')),
            'item_id'    => $fgA->id,
            'user_id'    => $this->staffFg->id,
            'lot_number' => '27AS0001',
            'qty'        => 100,
            'qty_check'  => 'TERCATAT',
        ]);
        Production::create([
            'date_time'  => Carbon::create(2027, 1, 7, 14, 15, 0, config('app.timezone')),
            'item_id'    => $fgB->id,
            'user_id'    => $this->staffFg->id,
            'lot_number' => '27AS0002',
            'qty'        => 50,
            'qty_check'  => 'TERCATAT',
        ]);
        Production::create([
            'date_time'  => Carbon::create(2027, 1, 15, 10, 0, 0, config('app.timezone')),
            'item_id'    => $fgA->id,
            'user_id'    => $this->staffFg->id,
            'lot_number' => '27AS0003',
            'qty'        => 80,
            'qty_check'  => 'TERCATAT',
        ]);
        Production::create([
            'date_time'  => Carbon::create(2027, 1, 30, 16, 45, 0, config('app.timezone')),
            'item_id'    => $fgA->id,
            'user_id'    => $this->staffFg->id,
            'lot_number' => '27AS0004',
            'qty'        => 40,
            'qty_check'  => 'DIKOREKSI',
        ]);

        // Maret 2027: M2 (10 Mar)
        Production::create([
            'date_time'  => Carbon::create(2027, 3, 10, 9, 0, 0, config('app.timezone')),
            'item_id'    => $fgA->id,
            'user_id'    => $this->staffFg->id,
            'lot_number' => '27CS0005',
            'qty'        => 120,
            'qty_check'  => 'TERCATAT',
        ]);

        // 1. Level 1 + Level 2 & 3 (Bulan Januari 2027)
        $resJan = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module' => 'production',
            'year'   => 2027,
            'month'  => 1,
        ]))->assertOk()->assertJsonPath('ok', true);

        $data = $resJan->json('data');
        $this->assertFalse($data['meta']['is_mixed_uom']);
        $this->assertSame('qty', $data['meta']['metric_mode']);
        $this->assertSame('PCS', $data['meta']['metric_unit']);
        $this->assertSame(5, $data['year_summary']['scans']);
        $this->assertEquals(390.0, (float) $data['year_summary']['qty']);
        $this->assertSame(2, $data['year_summary']['active_months']);

        $this->assertCount(12, $data['months']);
        $this->assertEquals(270.0, (float) $data['months'][0]['qty']); // Januari
        $this->assertEquals(120.0, (float) $data['months'][2]['qty']); // Maret

        // Pembagian blok tanggal tetap: 5 minggu untuk Januari (31 hari)
        $this->assertCount(5, $data['weeks']);
        $this->assertSame('1-7 Jan', $data['weeks'][0]['range_label']);
        $this->assertEquals(150.0, (float) $data['weeks'][0]['qty']); // 2 Jan (100) + 7 Jan (50)
        $this->assertEquals(0.0, (float) $data['weeks'][1]['qty']);
        $this->assertEquals(80.0, (float) $data['weeks'][2]['qty']);  // 15 Jan (80)
        $this->assertSame('29-31 Jan', $data['weeks'][4]['range_label']);
        $this->assertEquals(40.0, (float) $data['weeks'][4]['qty']);  // 30 Jan (40)

        $this->assertCount(31, $data['days']);
        $this->assertEquals(100.0, (float) $data['days'][1]['qty']);  // 2 Jan

        // 2. Level 4 (Detail scan khusus tanggal 2 Januari 2027)
        $resDetail = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module'      => 'production',
            'year'        => 2027,
            'date'        => '2027-01-02',
            'detail_only' => '1',
        ]))->assertOk();

        $scans = $resDetail->json('data.scans');
        $this->assertCount(1, $scans);
        $this->assertSame('27AS0001', $scans[0]['lot_number']);
        $this->assertSame('FG-ACT-A', $scans[0]['part_no']);
        $this->assertEquals(100.0, (float) $scans[0]['qty']);

        // 3. Filter perusahaan CUS-B + pencarian part
        $resFilter = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module'     => 'production',
            'year'       => 2027,
            'company_id' => $cusB->id,
            'q'          => 'BETA',
        ]))->assertOk();

        $this->assertSame(1, $resFilter->json('data.year_summary.scans'));
        $this->assertEquals(50.0, (float) $resFilter->json('data.year_summary.qty'));
    }

    public function test_03_inbound_campuran_uom_otomatis_mode_scan_dan_filter_per_satuan(): void
    {
        $sup = Company::create(['company_code' => 'SUP-UOM', 'company_name' => 'PT Supplier UOM', 'type_company' => 'SUPPLIER']);

        $coil = Item::create([
            'part_no' => null, 'part_name' => 'COIL SPHC', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $sup->id,
        ]);
        $bolt = Item::create([
            'part_no' => 'KM-BLT', 'part_name' => 'BOLT M8', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $sup->id,
        ]);

        Inbound::create([
            'date_time' => Carbon::create(2027, 2, 5, 9, 0, 0, config('app.timezone')),
            'item_id'   => $coil->id,
            'user_id'   => $this->staffMaterial->id,
            'qty'       => 250,
            'qty_check' => 'TERCATAT',
        ]);
        Inbound::create([
            'date_time' => Carbon::create(2027, 2, 5, 11, 0, 0, config('app.timezone')),
            'item_id'   => $bolt->id,
            'user_id'   => $this->staffMaterial->id,
            'qty'       => 1000,
            'qty_check' => 'TERCATAT',
        ]);

        // Tanpa filter UOM -> terdeteksi campuran (KG + PCS), grafik memakai jumlah scan
        $resMixed = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module' => 'inbound',
            'year'   => 2027,
            'month'  => 2,
        ]))->assertOk();

        $dMix = $resMixed->json('data');
        $this->assertTrue($dMix['meta']['is_mixed_uom']);
        $this->assertSame('scans', $dMix['meta']['metric_mode']);
        $this->assertSame(['KG', 'PCS'], $dMix['meta']['available_uoms']);
        $this->assertSame(2, $dMix['months'][1]['plot_val']); // Februari = 2 scan
        $this->assertStringContainsString('250 KG', $dMix['months'][1]['uom_summary_text']);
        $this->assertStringContainsString('1.000 PCS', $dMix['months'][1]['uom_summary_text']);
        // Februari 2027 (28 hari) hanya memiliki 4 minggu
        $this->assertCount(4, $dMix['weeks']);

        // Filter khusus satuan KG -> kembali ke mode Qty murni
        $resKg = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module' => 'inbound',
            'year'   => 2027,
            'uom'    => 'KG',
        ]))->assertOk();

        $dKg = $resKg->json('data');
        $this->assertFalse($dKg['meta']['is_mixed_uom']);
        $this->assertSame('qty', $dKg['meta']['metric_mode']);
        $this->assertSame('KG', $dKg['meta']['metric_unit']);
        $this->assertEquals(250.0, (float) $dKg['year_summary']['qty']);
        $this->assertSame(1, $dKg['year_summary']['scans']);
    }

    public function test_04_material_out_multi_output_anti_double_dan_export_excel_3_sheet(): void
    {
        $sup = Company::create(['company_code' => 'SUP-MO', 'company_name' => 'PT Supplier MO', 'type_company' => 'SUPPLIER']);
        $cus = Company::create(['company_code' => 'CUS-MO', 'company_name' => 'PT Customer MO', 'type_company' => 'CUSTOMER']);

        $sheetRm = Item::create(['part_no' => 'RM-SH1', 'part_name' => 'SHEET 1.2', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $sup->id]);
        $fg1     = Item::create(['part_no' => 'FG-L1', 'part_name' => 'PART LH', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $cus->id]);
        $fg2     = Item::create(['part_no' => 'FG-R1', 'part_name' => 'PART RH', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $cus->id]);

        // Multi-Output Material Out: 1 Lot (27AS0100) keluar fisik 15 SHEET untuk 2 output -> tidak boleh jadi 30 SHEET / 2 scan
        $ts = Carbon::create(2027, 1, 4, 8, 0, 0, config('app.timezone'));
        MaterialOut::create([
            'date_time' => $ts, 'material_item_id' => $sheetRm->id, 'target_item_id' => $fg1->id,
            'user_id' => $this->staffMaterial->id, 'lot_number' => '27AS0100', 'bom_group' => 'MO-1-TEST',
            'qty' => 15, 'qty_check' => 'TERCATAT',
        ]);
        MaterialOut::create([
            'date_time' => $ts, 'material_item_id' => $sheetRm->id, 'target_item_id' => $fg2->id,
            'user_id' => $this->staffMaterial->id, 'lot_number' => '27AS0100', 'bom_group' => 'MO-1-TEST',
            'qty' => 15, 'qty_check' => 'TERCATAT',
        ]);

        $resMo = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module' => 'material_out',
            'year'   => 2027,
            'date'   => '2027-01-04',
        ]))->assertOk();

        $this->assertSame(1, $resMo->json('data.year_summary.scans'));
        $this->assertEquals(15.0, (float) $resMo->json('data.year_summary.qty'));
        $this->assertSame('PART LH + PART RH', $resMo->json('data.detail_scans.0.extra_info'));

        // Seed Delivery untuk uji Export Excel 3 Sheet dengan fokus Bulan 1 Minggu 1
        Delivery::create([
            'date_time' => Carbon::create(2027, 1, 3, 10, 30, 0, config('app.timezone')),
            'item_id'   => $fg1->id,
            'user_id'   => $this->staffFg->id,
            'qty'       => 60,
            'qty_check' => 'TERCATAT',
        ]);
        Delivery::create([
            'date_time' => Carbon::create(2027, 1, 18, 13, 0, 0, config('app.timezone')),
            'item_id'   => $fg2->id,
            'user_id'   => $this->staffFg->id,
            'qty'       => 90,
            'qty_check' => 'TERCATAT',
        ]);

        $expResp = $this->actingAs($this->ppic)->get(route('exports.activity_recap', [
            'module' => 'delivery',
            'year'   => 2027,
            'month'  => 1,
            'week'   => 1,
        ]))->assertOk();

        $wb = $this->readXlsx($expResp);
        $this->assertSame(3, $wb->getSheetCount());
        $this->assertSame('Rekap Bulanan', $wb->getSheet(0)->getTitle());
        $this->assertSame('Mingguan & Harian', $wb->getSheet(1)->getTitle());
        $this->assertSame('Detail Data Scan', $wb->getSheet(2)->getTitle());

        // Sheet 1: Januari = 150 PCS, Total 2027 = 150 PCS
        $s1 = $wb->getSheet(0);
        $this->assertSame('Januari 2027', (string) $s1->getCell('B6')->getValue());
        $this->assertEquals(150.0, (float) $s1->getCell('D6')->getValue());
        $this->assertSame('TOTAL 2027', (string) $s1->getCell('B18')->getValue());
        $this->assertEquals(150.0, (float) $s1->getCell('D18')->getValue());

        // Sheet 2: 2 hari aktif di Januari (3 Jan & 18 Jan)
        $s2 = $wb->getSheet(1);
        $this->assertSame('2027-01-03', (string) $s2->getCell('D6')->getValue());
        $this->assertSame('2027-01-18', (string) $s2->getCell('D7')->getValue());
        $this->assertSame('TOTAL', (string) $s2->getCell('B8')->getValue());

        // Sheet 3: Fokus Minggu 1 -> hanya transaksi tanggal 3 Jan (60 PCS)
        $s3 = $wb->getSheet(2);
        $this->assertSame('2027-01-03', (string) $s3->getCell('B6')->getValue());
        $this->assertEquals(60.0, (float) $s3->getCell('H6')->getValue());
        $this->assertSame('TOTAL', (string) $s3->getCell('B7')->getValue());
    }

    public function test_05_audit_wave2_tahun_kosong_arsip_item_skala_grafik_dan_guardrail_layout(): void
    {
        $cus = Company::create(['company_code' => 'CUS-ARC', 'company_name' => 'PT Customer Arsip', 'type_company' => 'CUSTOMER']);
        $fg  = Item::create([
            'part_no' => 'FG-ARC-01', 'part_name' => 'PART ARSIP HISTORI', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $cus->id,
        ]);

        Production::create([
            'date_time'  => Carbon::create(2027, 4, 10, 9, 15, 0, config('app.timezone')),
            'item_id'    => $fg->id,
            'user_id'    => $this->staffFg->id,
            'lot_number' => '27DS0009',
            'qty'        => 75,
            'qty_check'  => 'TERCATAT',
        ]);

        // Arsipkan (soft-delete) item -> Query Builder fetchNormalizedRows wajib tetap memuat histori & identitasnya
        $fg->delete();

        $resArc = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module' => 'production',
            'year'   => 2027,
            'date'   => '2027-04-10',
        ]))->assertOk();

        $this->assertSame(1, $resArc->json('data.year_summary.scans'));
        $this->assertEquals(75.0, (float) $resArc->json('data.year_summary.qty'));
        $this->assertSame('PART ARSIP HISTORI', $resArc->json('data.detail_scans.0.part_name'));
        $this->assertSame('CUS-ARC', $resArc->json('data.detail_scans.0.company_code'));

        // Tahun kosong tanpa transaksi -> metric_unit kosong (tidak memaksa PCS) & header Excel bersih ("Total Qty")
        $resEmpty = $this->actingAs($this->ppic)->getJson(route('dashboard.activity_recap', [
            'module' => 'inbound',
            'year'   => 2028,
        ]))->assertOk();

        $this->assertSame('', $resEmpty->json('data.meta.metric_unit'));

        $expEmpty = $this->actingAs($this->ppic)->get(route('exports.activity_recap', [
            'module' => 'inbound',
            'year'   => 2028,
        ]))->assertOk();

        $wbEmpty = $this->readXlsx($expEmpty);
        $this->assertSame('Total Qty', (string) $wbEmpty->getSheet(0)->getCell('D5')->getValue());
        $this->assertSame('Total Qty', (string) $wbEmpty->getSheet(1)->getCell('G5')->getValue());

        // Guardrail UI Gelombang 2: skala grafik presisi (160px & 140px), x-ref modul, logout sidebar scope=all, badge kotak
        $recapBlade   = file_get_contents(resource_path('views/dashboard/partials/activity-recap.blade.php')) ?: '';
        $appLayout    = file_get_contents(resource_path('views/layouts/app.blade.php')) ?: '';
        $scannerBlade = file_get_contents(resource_path('views/layouts/scanner.blade.php')) ?: '';

        $this->assertStringContainsString('tk.ratio * 160', $recapBlade);
        $this->assertStringContainsString('tk.ratio * 140', $recapBlade);
        $this->assertStringContainsString('x-ref="recapModuleSelect"', $recapBlade);
        $this->assertStringNotContainsString('tk.ratio * 185', $recapBlade);
        $this->assertStringNotContainsString('tk.ratio * 165', $recapBlade);

        $sbFootPos = strpos($appLayout, 'class="sb-foot"');
        $this->assertNotFalse($sbFootPos);
        $sbFootHtml = substr($appLayout, $sbFootPos, 400);
        $this->assertStringContainsString('name="scope" value="all"', $sbFootHtml);

        $this->assertStringContainsString('rounded-[3px]', $scannerBlade);
        $this->assertStringNotContainsString('rounded-full bg-emerald-500', $scannerBlade);
    }
}