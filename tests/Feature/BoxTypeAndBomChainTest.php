<?php

namespace Tests\Feature;

use App\Models\Bom;
use App\Models\BoxType;
use App\Models\Company;
use App\Models\Inbound;
use App\Models\Item;
use App\Models\Process;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class BoxTypeAndBomChainTest extends TestCase
{
    use RefreshDatabase;

    private User $ppic;
    private User $staffMaterial;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->ppic = User::create([
            'name'              => 'Admin PPIC',
            'username'          => 'ppic.box',
            'email'             => 'ppic.box@drc.co.id',
            'role'              => User::ROLE_PPIC,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('password123'),
            'email_verified_at' => now(),
        ]);

        $this->staffMaterial = User::create([
            'name'              => 'Staff Material',
            'username'          => 'staff.box',
            'email'             => 'staff.box@drc.co.id',
            'role'              => User::ROLE_STAFF_MATERIAL,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('password123'),
            'email_verified_at' => now(),
        ]);
    }

    public function test_01_tipe_box_rbac_crud_quick_add_item_berriwayat_qr_info_excel_dan_hapus_aman(): void
    {
        $customer = Company::create(['company_code' => 'CUS-BX', 'company_name' => 'PT Customer Box', 'type_company' => 'CUSTOMER']);
        $supplier = Company::create(['company_code' => 'SUP-BX', 'company_name' => 'PT Supplier Box', 'type_company' => 'SUPPLIER']);

        // 1. Staff non-PPIC tidak boleh mengelola Tipe Box
        $this->actingAs($this->staffMaterial)
            ->post(route('box_types.store'), ['name' => 'BOX MERAH'])
            ->assertForbidden();

        // 2. PPIC menambah Tipe Box via JSON (tombol + cepat) & via form biasa
        $this->actingAs($this->ppic);
        $jsonResp = $this->postJson(route('box_types.store'), ['name' => '  box biru m  '])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('box_type.name', 'BOX BIRU M');

        $boxBlueId = (int) $jsonResp->json('box_type.id');

        $this->post(route('box_types.store'), ['name' => 'pallet kayu'])
            ->assertRedirect(route('items.index'))
            ->assertSessionHas('success');
        $boxPallet = BoxType::where('name', 'PALLET KAYU')->firstOrFail();

        // Duplikat ditolak
        $this->postJson(route('box_types.store'), ['name' => 'BOX BIRU M'])
            ->assertStatus(422);

        // 3. Simpan Master Item dengan Tipe Box (FG) & RM dengan Pallet
        $this->post(route('items.store'), [
            'part_no'      => 'FG-BX-01',
            'part_name'    => 'BRACKET BOX TEST',
            'type'         => 'FG',
            'uom'          => 'PCS',
            'company_id'   => $customer->id,
            'box_type_id'  => $boxBlueId,
            'qty_po'       => 1000,
            'working_days' => 20,
            'qty_kanban'   => 50,
        ])->assertRedirect(route('items.index'))->assertSessionHas('success');

        $fg = Item::where('part_no', 'FG-BX-01')->firstOrFail();
        $this->assertSame($boxBlueId, (int) $fg->box_type_id);

        $this->post(route('items.store'), [
            'part_no'     => null,
            'part_name'   => 'SHEET BOX TEST',
            'type'        => 'RM',
            'uom'         => 'SHEET',
            'company_id'  => $supplier->id,
            'box_type_id' => $boxPallet->id,
            'qty_kanban'  => 20,
        ])->assertRedirect(route('items.index'))->assertSessionHas('success');

        $rm = Item::where('part_name', 'SHEET BOX TEST')->firstOrFail();
        $this->assertSame($boxPallet->id, (int) $rm->box_type_id);

        // 4. Tampil di Master Item (modal kelola), Info Modal JSON, Kartu Item Mobile, & Cetak QR
        $this->get(route('items.index'))
            ->assertOk()
            ->assertSee('BOX BIRU M')
            ->assertSee('PALLET KAYU');

        $this->getJson(route('items.info', $fg->id))
            ->assertOk()
            ->assertJsonPath('box_type', 'BOX BIRU M');

        $this->get(route('item_cards.show', $fg->id))
            ->assertOk()
            ->assertSee('Tipe Box:')
            ->assertSee('BOX BIRU M');

        $qrResp = $this->get(route('items.qr_print', ['ids' => "{$fg->id},{$rm->id}"]))->assertOk();
        $qrResp->assertSee('BOX BIRU M');
        $qrResp->assertSee('PALLET KAYU');

        // 5. Export Excel Master Item memuat kolom Tipe Box & mendukung pencarian nama Tipe Box
        $expResp = $this->get(route('exports.items', ['q' => 'BOX BIRU M']))->assertOk();
        $tmp     = tempnam(sys_get_temp_dir(), 'drc_box_');
        file_put_contents($tmp, $expResp->streamedContent());
        try {
            $sheet = IOFactory::load($tmp)->getActiveSheet();
            $this->assertSame('Tipe Box', (string) $sheet->getCell('L5')->getValue());
            $this->assertSame('FG-BX-01', (string) $sheet->getCell('C6')->getValue());
            $this->assertSame('BOX BIRU M', (string) $sheet->getCell('L6')->getValue());
            $this->assertSame('', (string) $sheet->getCell('C7')->getValue());
        } finally {
            @unlink($tmp);
        }

        // 6. Item RM yang sudah berriwayat tetap dapat mengganti & mengosongkan Tipe Box
        Inbound::create([
            'date_time' => now(),
            'item_id'   => $rm->id,
            'user_id'   => $this->ppic->id,
            'qty'       => 10,
            'qty_check' => 'TERCATAT',
        ]);
        $this->assertTrue($rm->fresh()->hasTransactionHistory());

        $this->put(route('items.update', $rm->id), [
            'box_type_id' => $boxBlueId,
            'qty_kanban'  => 25,
        ])->assertRedirect(route('items.index'))->assertSessionHas('success');
        $this->assertSame($boxBlueId, (int) $rm->fresh()->box_type_id);

        $this->put(route('items.update', $rm->id), [
            'box_type_id' => '',
            'qty_kanban'  => 25,
        ])->assertRedirect(route('items.index'))->assertSessionHas('success');
        $this->assertNull($rm->fresh()->box_type_id);

        // 7. Rename Tipe Box & Hapus Tipe Box yang masih dipakai item aktif -> item aman & jadi NULL
        $this->put(route('box_types.update', $boxBlueId), ['name' => 'trolley gantung'])
            ->assertRedirect(route('items.index'))
            ->assertSessionHas('success');
        $this->assertSame('TROLLEY GANTUNG', BoxType::findOrFail($boxBlueId)->name);

        $this->delete(route('box_types.destroy', $boxBlueId))
            ->assertRedirect(route('items.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('box_types', ['id' => $boxBlueId]);
        $this->assertNull($fg->fresh()->box_type_id);
        $this->assertNull($fg->fresh()->deleted_at);
    }

    public function test_02_bom_index_menyediakan_payload_detail_rantai_bom_multi_tahap(): void
    {
        $supplier = Company::create(['company_code' => 'SUP-CH', 'company_name' => 'PT Supplier Chain', 'type_company' => 'SUPPLIER']);
        $internal = Company::create(['company_code' => 'INT-CH', 'company_name' => 'PT Internal Chain', 'type_company' => 'INTERNAL']);
        $customer = Company::create(['company_code' => 'CUS-CH', 'company_name' => 'PT Customer Chain', 'type_company' => 'CUSTOMER']);

        $pStamp = Process::create(['process_name' => 'STAMPING', 'process_code' => 'S']);
        $pSpot  = Process::create(['process_name' => 'WELDING SPOT', 'process_code' => 'W']);
        $pAssy  = Process::create(['process_name' => 'WELDING ASSY', 'process_code' => 'A']);

        $rm    = Item::create(['part_no' => null, 'part_name' => 'SHEET CHAIN', 'type' => 'RM', 'uom' => 'SHEET', 'company_id' => $supplier->id]);
        $nut   = Item::create(['part_no' => 'KM-NUT-CH', 'part_name' => 'WELD NUT CH', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $supplier->id]);
        $stamp = Item::create(['part_no' => 'KM-ST-CH', 'part_name' => 'PART STAMP CH', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $internal->id]);
        $spot  = Item::create(['part_no' => 'KM-SP-CH', 'part_name' => 'PART SPOT CH', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $internal->id]);
        $fg    = Item::create(['part_no' => 'FG-AS-CH', 'part_name' => 'PART ASSY CH', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $customer->id]);

        Bom::create(['bom_group' => 'SG-1-CH001', 'process_id' => $pStamp->id, 'output_item_id' => $stamp->id, 'input_item_id' => $rm->id, 'qty_usage' => 0.1, 'qty_usage_display' => '1/10', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'MI-2-CH002', 'process_id' => $pSpot->id, 'output_item_id' => $spot->id, 'input_item_id' => $stamp->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);
        Bom::create(['bom_group' => 'MI-2-CH002', 'process_id' => $pSpot->id, 'output_item_id' => $spot->id, 'input_item_id' => $nut->id, 'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false]);
        Bom::create(['bom_group' => 'SG-3-CH003', 'process_id' => $pAssy->id, 'output_item_id' => $fg->id, 'input_item_id' => $spot->id, 'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true]);

        $resp = $this->actingAs($this->ppic)->get(route('boms.index'))->assertOk();
        $resp->assertSee('Detail Rantai BOM');
        $resp->assertSee('openChain(', false);

        $chainGroups = collect($resp->viewData('bomChainGroups'));
        $this->assertCount(3, $chainGroups);

        $mid = $chainGroups->firstWhere('group_key', 'MI-2-CH002');
        $this->assertNotNull($mid);
        $this->assertSame('WELDING SPOT', $mid['process_name']);
        $this->assertCount(2, $mid['inputs']);
        $this->assertCount(1, $mid['outputs']);
        $this->assertCount(2, $mid['edges']);
    }

    public function test_03_scanner_layout_memakai_sudut_siku_lurus_dan_flash_hijau_merah(): void
    {
        $resp = $this->actingAs($this->ppic)
            ->get(route('inbounds.index', ['mode' => 'scanner']))
            ->assertOk();

        $html = (string) $resp->getContent();
        $this->assertStringNotContainsString('clip-path: polygon(', $html);
        $this->assertStringNotContainsString('cam-status-pill', $html);
        $this->assertStringNotContainsString('drcScanLine', $html);
        $this->assertStringContainsString('.scan-scope-guide.is-detected', $html);
        $this->assertStringContainsString('.scan-scope-guide.is-error', $html);
        $this->assertStringContainsString('flashDetected()', $html);
        $this->assertStringContainsString('flashError()', $html);
    }
}