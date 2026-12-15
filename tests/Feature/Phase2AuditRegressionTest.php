<?php

namespace Tests\Feature;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\Bom;
use App\Models\Company;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\Process;
use App\Models\StockAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase2AuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $ppic;
    private User $staffMaterial;
    private Company $supplier;
    private Company $internal;
    private Company $customer;
    private Process $stamping;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ppic = User::create([
            'name'              => 'PPIC Audit',
            'username'          => 'ppic.audit',
            'email'             => 'ppic.audit@drc.co.id',
            'password'          => Hash::make('password123'),
            'role'              => User::ROLE_PPIC,
            'status'            => User::STATUS_ACTIVE,
            'email_verified_at' => now(),
        ]);

        $this->staffMaterial = User::create([
            'name'              => 'Material Audit',
            'username'          => 'mat.audit',
            'email'             => 'mat.audit@drc.co.id',
            'password'          => Hash::make('password123'),
            'role'              => User::ROLE_STAFF_MATERIAL,
            'status'            => User::STATUS_ACTIVE,
            'email_verified_at' => now(),
        ]);

        $this->supplier = Company::create([
            'company_code' => 'SUP-AUD',
            'company_name' => 'PT Supplier Audit',
            'type_company' => 'SUPPLIER',
        ]);

        $this->internal = Company::create([
            'company_code' => 'INT-AUD',
            'company_name' => 'PT Dian Raya Cipta',
            'type_company' => 'INTERNAL',
        ]);

        $this->customer = Company::create([
            'company_code' => 'CUS-AUD',
            'company_name' => 'PT Customer Audit',
            'type_company' => 'CUSTOMER',
        ]);

        $this->stamping = Process::create([
            'process_name' => 'STAMPING',
            'process_code' => 'S',
        ]);
    }

    private function createItem(array $attrs, float $stock = 0.0): Item
    {
        $qtyPo  = (float) ($attrs['qty_po'] ?? 0);
        $wd     = (int) ($attrs['working_days'] ?? 20);
        $kanban = (float) ($attrs['qty_kanban'] ?? 0);
        $calc   = Item::calculatePoKanbanStd($qtyPo, $wd, $kanban);

        $item = Item::create(array_merge([
            'part_no'         => null,
            'part_name'       => 'ITEM-' . uniqid(),
            'type'            => 'RM',
            'uom'             => 'PCS',
            'company_id'      => $this->supplier->id,
            'qty_po'          => $qtyPo,
            'working_days'    => $wd,
            'qty_kanban'      => $kanban,
            'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
            'std_day_1'       => $calc['std_day_1'],
        ], $attrs));

        InventoryStock::create([
            'item_id'       => $item->id,
            'current_stock' => $stock,
            'status_stock'  => $stock > 0 ? 'NORMAL STOCK' : 'EMPTY STOCK',
        ]);

        return $item;
    }

    public function test_http_security_headers_are_attached_to_web_responses(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_login_throttle_key_trims_whitespace_consistently(): void
    {
        $padded = LoginRequest::create('/login', 'POST', ['email' => '  PPIC.AUDIT  ']);
        $clean  = LoginRequest::create('/login', 'POST', ['email' => 'ppic.audit']);

        $this->assertSame($clean->throttleKey(), $padded->throttleKey());
    }

    public function test_items_restore_route_rejects_non_numeric_id(): void
    {
        $this->actingAs($this->ppic)
            ->post('/items/not-a-number/restore')
            ->assertNotFound();
    }

    public function test_process_code_is_locked_when_used_by_lot_tracer_but_name_can_be_updated(): void
    {
        $rm = $this->createItem(['part_name' => 'COIL LOCK', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $this->supplier->id], 100);
        $fg = $this->createItem(['part_no' => 'FG-LOCK-01', 'part_name' => 'FG LOCK', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $this->customer->id], 0);

        LotTracer::create([
            'lot_number'          => '26AS0001',
            'bom_group'           => 'SG-1-LOCK',
            'process_id'          => $this->stamping->id,
            'material_item_id'    => $rm->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 10,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 20,
            'actual_qty_prod'     => 0,
            'qty_ng'              => 0,
            'qty_wip'             => 20,
            'status_lot'          => 'ON PROGRESS',
        ]);

        // Mengubah process_code harus ditolak
        $this->actingAs($this->ppic)
            ->put(route('processes.update', $this->stamping->id), [
                'process_name' => 'STAMPING',
                'process_code' => 'Z',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('S', $this->stamping->fresh()->process_code);

        // Mengubah process_name saja (tanpa ubah kode) tetap diizinkan
        $this->actingAs($this->ppic)
            ->put(route('processes.update', $this->stamping->id), [
                'process_name' => 'STAMPING PRESS',
                'process_code' => 'S',
            ])
            ->assertRedirect(route('processes.index'))
            ->assertSessionHas('success');

        $this->assertSame('STAMPING PRESS', $this->stamping->fresh()->process_name);
        $this->assertSame('S', $this->stamping->fresh()->process_code);
    }

    public function test_in_memory_std_day_1_map_matches_recursive_calculation_across_multilevel_bom(): void
    {
        $coil = $this->createItem(['part_name' => 'COIL MULTILVL', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $this->supplier->id], 120);
        $brk  = $this->createItem(['part_no' => 'KMP-ML-01', 'part_name' => 'BRACKET MULTILVL', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $this->internal->id], 75);
        $fg   = $this->createItem([
            'part_no'      => 'FG-ML-01',
            'part_name'    => 'STAY MULTILVL',
            'type'         => 'FG',
            'uom'          => 'PCS',
            'company_id'   => $this->customer->id,
            'qty_po'       => 1000,
            'working_days' => 20,
            'qty_kanban'   => 50,
        ], 200);

        Bom::create([
            'bom_group' => 'SG-ML-1', 'process_id' => $this->stamping->id,
            'output_item_id' => $brk->id, 'input_item_id' => $coil->id,
            'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
        ]);
        Bom::create([
            'bom_group' => 'SG-ML-2', 'process_id' => $this->stamping->id,
            'output_item_id' => $fg->id, 'input_item_id' => $brk->id,
            'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => true,
        ]);

        $stdMap = Item::computeStdDay1Map();

        $this->assertEqualsWithDelta(50.0, $stdMap[$fg->id], 0.01);
        $this->assertEqualsWithDelta(100.0, $stdMap[$brk->id], 0.01);
        $this->assertEqualsWithDelta(50.0, $stdMap[$coil->id], 0.01);

        $this->assertEqualsWithDelta($fg->computeStdDay1Recursive(), $stdMap[$fg->id], 0.01);
        $this->assertEqualsWithDelta($brk->computeStdDay1Recursive(), $stdMap[$brk->id], 0.01);
        $this->assertEqualsWithDelta($coil->computeStdDay1Recursive(), $stdMap[$coil->id], 0.01);

        InventoryStock::refreshAllActiveStatuses();

        $this->assertSame('OVERSTOCK', $fg->inventoryStock->fresh()->status_stock);
        $this->assertSame('VERY LOW', $brk->inventoryStock->fresh()->status_stock);
        $this->assertSame('NORMAL STOCK', $coil->inventoryStock->fresh()->status_stock);
    }

    public function test_material_out_step1_lookup_rejects_trigger_whose_target_outputs_are_all_soft_deleted(): void
    {
        $rm = $this->createItem(['part_name' => 'COIL ORPHAN', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $this->supplier->id], 100);
        $fg = $this->createItem(['part_no' => 'FG-ORPHAN', 'part_name' => 'FG ORPHAN', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $this->customer->id], 0);

        Bom::create([
            'bom_group' => 'SG-ORPHAN', 'process_id' => $this->stamping->id,
            'output_item_id' => $fg->id, 'input_item_id' => $rm->id,
            'qty_usage' => 0.5, 'qty_usage_display' => '0.5', 'is_trigger' => true,
        ]);

        $fg->delete();

        $this->actingAs($this->ppic)
            ->getJson(route('material_outs.lookup', ['step' => 1, 'code' => 'ITEM:' . $rm->id]))
            ->assertOk()
            ->assertJson(['ok' => false]);
    }

    public function test_stock_adjustment_rejects_invalid_expression_for_active_input_mode(): void
    {
        $rm = $this->createItem(['part_name' => 'COIL ADJ', 'type' => 'RM', 'uom' => 'KG', 'company_id' => $this->supplier->id], 50);

        // Mode diff dengan ekspresi diff rusak -> harus ditolak meskipun qty_actual valid
        $this->actingAs($this->ppic)
            ->post(route('stock_adjustments.store'), [
                'item_id'             => $rm->id,
                'adjustment_type'     => 'STOCK OPNAME',
                'input_mode'          => 'diff',
                'qty_diff'            => '10*-5',
                'qty_actual'          => '60',
                'expected_qty_system' => 50,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Mode actual dengan ekspresi actual rusak -> harus ditolak meskipun qty_diff valid
        $this->actingAs($this->ppic)
            ->post(route('stock_adjustments.store'), [
                'item_id'             => $rm->id,
                'adjustment_type'     => 'STOCK OPNAME',
                'input_mode'          => 'actual',
                'qty_actual'          => 'invalid',
                'qty_diff'            => '+10',
                'expected_qty_system' => 50,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, StockAdjustment::count());
        $this->assertEqualsWithDelta(50.0, (float) $rm->inventoryStock->fresh()->current_stock, 0.01);
    }

    public function test_item_card_shows_active_lot_for_companion_material(): void
    {
        $trigger   = $this->createItem(['part_no' => 'KMP-TRG-01', 'part_name' => 'BRACKET TRG', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $this->internal->id], 100);
        $companion = $this->createItem(['part_no' => 'KMP-CMP-01', 'part_name' => 'WELD NUT CMP', 'type' => 'KOMPONEN', 'uom' => 'PCS', 'company_id' => $this->supplier->id], 200);
        $fg        = $this->createItem(['part_no' => 'FG-CMP-01', 'part_name' => 'STAY ASSY CMP', 'type' => 'FG', 'uom' => 'PCS', 'company_id' => $this->customer->id], 0);

        Bom::create([
            'bom_group' => 'MI-1-CMP', 'process_id' => $this->stamping->id,
            'output_item_id' => $fg->id, 'input_item_id' => $trigger->id,
            'qty_usage' => 1, 'qty_usage_display' => '1', 'is_trigger' => true,
        ]);
        Bom::create([
            'bom_group' => 'MI-1-CMP', 'process_id' => $this->stamping->id,
            'output_item_id' => $fg->id, 'input_item_id' => $companion->id,
            'qty_usage' => 2, 'qty_usage_display' => '2', 'is_trigger' => false,
        ]);

        LotTracer::create([
            'lot_number'          => '26AS0099',
            'bom_group'           => 'MI-1-CMP',
            'process_id'          => $this->stamping->id,
            'material_item_id'    => $trigger->id,
            'target_item_id'      => $fg->id,
            'qty_material_out'    => 50,
            'qty_material_return' => 0,
            'target_qty_estimasi' => 50,
            'actual_qty_prod'     => 10,
            'qty_ng'              => 0,
            'qty_wip'             => 40,
            'status_lot'          => 'ON PROGRESS',
        ]);

        $this->actingAs($this->staffMaterial)
            ->get(route('item_cards.show', $companion->id))
            ->assertOk()
            ->assertSee('26AS0099')
            ->assertSee('STAY ASSY CMP');
    }

    public function test_user_approve_and_destroy_enforce_pending_only_state_transitions(): void
    {
        $pending = User::create([
            'name'           => 'Calon Operator',
            'username'       => 'calon.op',
            'email'          => 'calon.op@drc.co.id',
            'password'       => Hash::make('password123'),
            'role'           => User::ROLE_STAFF_MATERIAL,
            'requested_role' => User::ROLE_STAFF_MATERIAL,
            'status'         => User::STATUS_PENDING,
        ]);

        // ACC pertama berhasil
        $this->actingAs($this->ppic)
            ->patch(route('users.approve', $pending->id), [
                'name'     => 'Calon Operator',
                'username' => 'calon.op',
                'email'    => 'calon.op@drc.co.id',
                'role'     => User::ROLE_STAFF_FG,
            ])
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $pending->refresh();
        $this->assertSame(User::STATUS_ACTIVE, $pending->status);
        $this->assertSame(User::ROLE_STAFF_FG, $pending->role);

        // ACC ulang pada akun yang sudah aktif harus ditolak
        $this->actingAs($this->ppic)
            ->patch(route('users.approve', $pending->id), [
                'name'     => 'Calon Operator',
                'username' => 'calon.op',
                'email'    => 'calon.op@drc.co.id',
                'role'     => User::ROLE_STAFF_FG,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Hapus permanen akun aktif harus ditolak demi jejak audit
        $this->actingAs($this->ppic)
            ->delete(route('users.destroy', $pending->id))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $pending->id]);
    }

    public function test_dashboard_and_scanner_pages_render_local_inter_font_without_google_fonts(): void
    {
        $this->actingAs($this->ppic)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('vendor/fonts/inter.css')
            ->assertDontSee('fonts.googleapis.com');

        $this->actingAs($this->staffMaterial)
            ->get(route('scanner.portal'))
            ->assertOk()
            ->assertSee('vendor/fonts/inter.css')
            ->assertDontSee('fonts.googleapis.com');
    }
}