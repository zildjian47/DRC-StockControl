<?php

namespace App\Services;

use App\Models\Bom;
use App\Models\Delivery;
use App\Models\Inbound;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\MaterialOut;
use App\Models\MaterialReturn;
use App\Models\Production;
use App\Models\ProductionNg;
use App\Models\ReturnToSupplier;
use App\Models\StockAdjustment;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class StockSnapshotService
{
    /**
     * Sumber tunggal perhitungan Stock 07:00 untuk 1 item (digunakan oleh Kartu Info Item Mobile)
     * agar 100% identik dengan rumus Dashboard & Export (cut-off hari ini >= 07:00 WIB & max(0, ...)).
     *
     * @param  iterable<int, array<string, mixed>>  $history
     * @return array{stock_07: float, cutoff_label: string, is_past_07: bool}
     */
    public function computeItemStock07(float $currentStock, iterable $history): array
    {
        $today    = Carbon::today();
        $cutoff07 = $today->copy()->setTime(7, 0, 0);
        $isPast07 = now()->greaterThanOrEqualTo($cutoff07);

        $netAfter07 = 0.0;
        if ($isPast07) {
            $cutoffTs = $cutoff07->timestamp;
            foreach ($history as $h) {
                if ((int) ($h['timestamp'] ?? 0) >= $cutoffTs) {
                    $netAfter07 = round($netAfter07 + (float) ($h['qty_change'] ?? 0), 2);
                }
            }
        }

        return [
            'stock_07'     => round(max(0, $currentStock - $netAfter07), 2),
            'cutoff_label' => $cutoff07->format('d M Y, H:i') . ' WIB',
            'is_past_07'   => $isPast07,
        ];
    }

    /**
     * Membangun snapshot seluruh item aktif (Stock Saat Ini, Stock 07:00, WIP, Potensi Max Live & 07:00,
     * Rincian Material per Komponen, Sebaran Total Material Hilir BOM, Std Day 1/2/3, Ratio, Status,
     * & Penanda Shared RM) sebagai sumber tunggal untuk DashboardController dan ExportController.
     *
     * @return array{
     *     items: Collection<int, array<string, mixed>>,
     *     shared_materials_list: array<int, array<string, mixed>>,
     *     cutoff_label: string,
     *     is_past_07: bool
     * }
     */
    public function buildAll(): array
    {
        $today    = Carbon::today();
        $cutoff07 = $today->copy()->setTime(7, 0, 0);
        $isPast07 = now()->greaterThanOrEqualTo($cutoff07);

        $allActiveItems = Item::with([
            'company',
            'inventoryStock',
            'bomsAsOutput.inputItem.inventoryStock',
        ])->orderBy('part_name')->get();

        // BOM aktif dengan Input & Output aktif (mencegah kebocoran item ter-SoftDelete pada SHARED, has_bom_inputs, & Hilir BOM)
        $activeBomsFlat = Bom::with(['process', 'inputItem.inventoryStock', 'outputItem'])
            ->get()
            ->filter(fn (Bom $b) => $b->inputItem && !$b->inputItem->trashed() && $b->outputItem && !$b->outputItem->trashed())
            ->values();

        // BOM aktif + arsip (withTrashed): dipakai khusus untuk Lot WIP berjalan & mutasi pendamping pasca 07:00
        $allBomsWithTrashed = Bom::withTrashed()
            ->with(['inputItem.inventoryStock', 'outputItem'])
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();

        $outputCountByInputId = $activeBomsFlat
            ->groupBy('input_item_id')
            ->map(fn ($rows) => $rows->pluck('output_item_id')->unique()->count())
            ->all();

        $allRunningLots = LotTracer::with(['process', 'targetItem'])
            ->where('status_lot', 'ON PROGRESS')
            ->orderBy('id', 'desc')
            ->get();

        $wipByTargetItem           = [];
        $wipDetailsByTargetItem    = [];
        $matInMachineByItem        = [];
        $matInMachineDetailsByItem = [];

        foreach ($allRunningLots->groupBy('lot_number') as $lotNo => $lotRows) {
            $firstLot        = $lotRows->first();
            $maxUsedMaterial = 0.0;
            $targetNames     = [];

            foreach ($lotRows as $lr) {
                $tId    = (int) $lr->target_item_id;
                $wipVal = (float) $lr->qty_wip;
                $wipByTargetItem[$tId] = round(($wipByTargetItem[$tId] ?? 0) + $wipVal, 2);

                $tName = $lr->targetItem?->part_name ?? '-';
                if ($tName !== '-' && !in_array($tName, $targetNames, true)) {
                    $targetNames[] = $tName;
                }

                if ($wipVal > 0) {
                    $wipDetailsByTargetItem[$tId][] = [
                        'lot_number'   => $lr->lot_number,
                        'process_name' => $lr->process->process_name ?? '-',
                        'qty_wip'      => floatval($wipVal),
                    ];
                }

                $ctx   = $this->resolveBomContext((int) $lr->material_item_id, $tId, $allBomsWithTrashed, $lr->bom_group, (int) $lr->process_id);
                $tb    = $ctx['trigger'];
                $usage = ($tb && (float) $tb->qty_usage > 0) ? (float) $tb->qty_usage : 1.0;
                $used  = (float) $lr->actual_qty_prod * $usage;
                if ($used > $maxUsedMaterial) {
                    $maxUsedMaterial = $used;
                }

                if ($tb && (float) $tb->qty_usage > 0 && $ctx['companions']->isNotEmpty()) {
                    $estInit = (float) $lr->qty_material_out / (float) $tb->qty_usage;
                    if (abs($estInit - round($estInit)) < 0.001) {
                        $estInit = round($estInit);
                    } else {
                        $estInit = round($estInit, 2);
                    }

                    $estRet = (float) $lr->qty_material_return / (float) $tb->qty_usage;
                    if (abs($estRet - round($estRet)) < 0.001) {
                        $estRet = round($estRet);
                    } else {
                        $estRet = round($estRet, 2);
                    }

                    $estNet  = max(0, $estInit - $estRet);
                    $actProd = (float) $lr->actual_qty_prod;

                    foreach ($ctx['companions'] as $cb) {
                        $cId       = (int) $cb->input_item_id;
                        $usageComp = (float) $cb->qty_usage;
                        $netVal    = round($estNet * $usageComp, 2);
                        $usedVal   = round($actProd * $usageComp, 2);
                        $currVal   = $lr->status_lot === 'FINISH' ? 0.0 : round(max(0, $netVal - $usedVal), 2);
                        if ($cId > 0 && $currVal > 0) {
                            $matInMachineByItem[$cId] = round(($matInMachineByItem[$cId] ?? 0) + $currVal, 2);
                            $matInMachineDetailsByItem[$cId][] = [
                                'lot_number'   => (string) $lotNo,
                                'process_name' => $lr->process->process_name ?? '-',
                                'target_name'  => $tName,
                                'role'         => 'Pendamping',
                                'qty'          => $currVal,
                            ];
                        }
                    }
                }
            }

            if ($firstLot) {
                $remTrigger = round(
                    max(0, (float) $firstLot->qty_material_out - (float) $firstLot->qty_material_return - $maxUsedMaterial),
                    2
                );
                if ($remTrigger > 0) {
                    $mId = (int) $firstLot->material_item_id;
                    $matInMachineByItem[$mId] = round(($matInMachineByItem[$mId] ?? 0) + $remTrigger, 2);
                    $matInMachineDetailsByItem[$mId][] = [
                        'lot_number'   => (string) $lotNo,
                        'process_name' => $firstLot->process->process_name ?? '-',
                        'target_name'  => !empty($targetNames) ? implode(' / ', $targetNames) : '-',
                        'role'         => 'Trigger',
                        'qty'          => $remTrigger,
                    ];
                }
            }
        }

        // Hitung mutasi setelah pukul 07:00 hari ini (agregasi SQL untuk 6 mutasi sederhana + pendamping MO & MR)
        $netAfter07 = [];
        if ($isPast07) {
            $addAgg = function (iterable $rows, int $sign = 1) use (&$netAfter07): void {
                foreach ($rows as $row) {
                    $id              = (int) $row->item_id;
                    $netAfter07[$id] = round(($netAfter07[$id] ?? 0.0) + ($sign * (float) $row->total_qty), 2);
                }
            };

            $addAgg(
                Inbound::where('date_time', '>=', $cutoff07)
                    ->selectRaw('item_id, SUM(qty) as total_qty')
                    ->groupBy('item_id')
                    ->get(),
                1
            );

            foreach (MaterialOut::where('date_time', '>=', $cutoff07)->get()->groupBy('lot_number') as $lotRows) {
                $f = $lotRows->first();
                if ($f) {
                    $netAfter07[$f->material_item_id] = round(($netAfter07[$f->material_item_id] ?? 0.0) - (float) $f->qty, 2);
                }

                foreach ($lotRows as $mo) {
                    $ctx = $this->resolveBomContext((int) $mo->material_item_id, (int) $mo->target_item_id, $allBomsWithTrashed, $mo->bom_group);
                    $tb  = $ctx['trigger'];
                    if (!$tb || (float) $tb->qty_usage <= 0 || $ctx['companions']->isEmpty()) {
                        continue;
                    }

                    $estOut = (float) $mo->qty / (float) $tb->qty_usage;
                    if (abs($estOut - round($estOut)) < 0.001) {
                        $estOut = round($estOut);
                    } else {
                        $estOut = round($estOut, 2);
                    }

                    foreach ($ctx['companions'] as $cb) {
                        $deducted = round($estOut * (float) $cb->qty_usage, 2);
                        if ($deducted > 0) {
                            $cId              = (int) $cb->input_item_id;
                            $netAfter07[$cId] = round(($netAfter07[$cId] ?? 0.0) - $deducted, 2);
                        }
                    }
                }
            }

            foreach (
                MaterialReturn::where('date_time', '>=', $cutoff07)
                    ->get()
                    ->groupBy(fn ($r) => !empty($r->return_batch) ? $r->return_batch : ('LEGACY-' . $r->lot_number)) as $batchRows
            ) {
                $f = $batchRows->first();
                if ($f) {
                    $netAfter07[$f->material_item_id] = round(($netAfter07[$f->material_item_id] ?? 0.0) + (float) $f->qty, 2);
                }

                foreach ($batchRows as $mr) {
                    $ctx = $this->resolveBomContext((int) $mr->material_item_id, (int) $mr->target_item_id, $allBomsWithTrashed, $mr->bom_group);
                    $tb  = $ctx['trigger'];
                    if (!$tb || (float) $tb->qty_usage <= 0 || $ctx['companions']->isEmpty()) {
                        continue;
                    }

                    $estRet = (float) $mr->qty / (float) $tb->qty_usage;
                    if (abs($estRet - round($estRet)) < 0.001) {
                        $estRet = round($estRet);
                    } else {
                        $estRet = round($estRet, 2);
                    }

                    foreach ($ctx['companions'] as $cb) {
                        $restored = round($estRet * (float) $cb->qty_usage, 2);
                        if ($restored > 0) {
                            $cId              = (int) $cb->input_item_id;
                            $netAfter07[$cId] = round(($netAfter07[$cId] ?? 0.0) + $restored, 2);
                        }
                    }
                }
            }

            $addAgg(
                Production::where('date_time', '>=', $cutoff07)
                    ->selectRaw('item_id, SUM(qty) as total_qty')
                    ->groupBy('item_id')
                    ->get(),
                1
            );
            $addAgg(
                ProductionNg::where('date_time', '>=', $cutoff07)
                    ->selectRaw('item_id, SUM(qty_ng) as total_qty')
                    ->groupBy('item_id')
                    ->get(),
                -1
            );
            $addAgg(
                Delivery::where('date_time', '>=', $cutoff07)
                    ->selectRaw('item_id, SUM(qty) as total_qty')
                    ->groupBy('item_id')
                    ->get(),
                -1
            );
            $addAgg(
                ReturnToSupplier::where('date_time', '>=', $cutoff07)
                    ->selectRaw('item_id, SUM(qty) as total_qty')
                    ->groupBy('item_id')
                    ->get(),
                -1
            );
            $addAgg(
                StockAdjustment::where('date_time', '>=', $cutoff07)
                    ->selectRaw('item_id, SUM(qty_diff) as total_qty')
                    ->groupBy('item_id')
                    ->get(),
                1
            );
        }

        // Daftar material pembentuk aktif untuk filter Detail Stock di Dashboard
        $sharedMaterialsList = [];
        foreach ($activeBomsFlat->groupBy('input_item_id') as $bRows) {
            $inItm = $bRows->first()?->inputItem;
            if (!$inItm || $inItm->trashed()) {
                continue;
            }
            $uniqueOuts = $bRows->pluck('output_item_id')->unique();
            $sharedMaterialsList[] = [
                'id'         => $inItm->id,
                'label'      => ($inItm->part_no ? $inItm->part_no . ' — ' : '') . $inItm->part_name,
                'output_ids' => $uniqueOuts->values()->all(),
            ];
        }

        // Precompute Std Day 1/2/3 & peta stok dasar seluruh item aktif secara in-memory (0 N+1)
        $std1Map      = Item::computeStdDay1Map($allActiveItems, $activeBomsFlat);
        $stdByItemId  = [];
        $stockBaseMap = [];
        $itemsById    = $allActiveItems->keyBy('id');

        foreach ($allActiveItems as $activeItm) {
            $s1 = (float) ($std1Map[$activeItm->id] ?? 0.0);
            $activeItm->setCachedStdDay1($s1);
            $stdByItemId[$activeItm->id] = [
                'std_day_1' => $s1,
                'std_day_2' => round($s1 * 2, 2),
                'std_day_3' => round($s1 * 3, 2),
            ];

            $curr = $activeItm->inventoryStock ? (float) $activeItm->inventoryStock->current_stock : 0.0;
            $d07  = (float) ($netAfter07[$activeItm->id] ?? 0.0);
            $stockBaseMap[$activeItm->id] = [
                'live' => round($curr, 2),
                's07'  => round(max(0, $curr - $d07), 2),
            ];
        }

        $bomsByInputId = $activeBomsFlat->groupBy('input_item_id');

        $items = $allActiveItems->map(function ($itm) use (
            $wipByTargetItem,
            $wipDetailsByTargetItem,
            $matInMachineByItem,
            $matInMachineDetailsByItem,
            $netAfter07,
            $outputCountByInputId,
            $stdByItemId,
            $stockBaseMap,
            $itemsById,
            $bomsByInputId
        ) {
            $currStock = (float) ($stockBaseMap[$itm->id]['live'] ?? 0.0);
            $stock07   = (float) ($stockBaseMap[$itm->id]['s07'] ?? 0.0);
            $std1      = (float) ($stdByItemId[$itm->id]['std_day_1'] ?? 0.0);
            $std2      = (float) ($stdByItemId[$itm->id]['std_day_2'] ?? 0.0);
            $std3      = (float) ($stdByItemId[$itm->id]['std_day_3'] ?? 0.0);
            $ratioFg   = $std1 > 0 ? round($currStock / $std1, 2) : 0.0;
            $statusNow = InventoryStock::classifyStatus($currStock, $std1);
            $status07  = InventoryStock::classifyStatus($stock07, $std1);
            $ratio07   = $std1 > 0 ? round($stock07 / $std1, 2) : 0.0;

            $wipTarget = (float) ($wipByTargetItem[$itm->id] ?? 0);
            $matInMach = (float) ($matInMachineByItem[$itm->id] ?? 0);
            $wipActive = $itm->type === 'RM' ? $matInMach : round($wipTarget, 2);

            $usedOutputCount  = (int) ($outputCountByInputId[$itm->id] ?? 0);
            $isSharedMaterial = $usedOutputCount > 1;

            $outBoms = $itm->bomsAsOutput
                ->filter(fn (Bom $b) => $b->inputItem && !$b->inputItem->trashed())
                ->values();
            $hasBomInputs        = $outBoms->isNotEmpty();
            $potMax              = 0.0;
            $potMax07            = 0.0;
            $hasSharedInput      = false;
            $materialsDetailMap  = [];
            $bottleneckFormula   = '';
            $bottleneckFormula07 = '';

            if ($hasBomInputs) {
                $byGroupMax   = [];
                $byGroupMax07 = [];

                foreach ($outBoms->groupBy(fn ($b) => $b->bom_group ?: ('SG-' . $b->id)) as $gRows) {
                    $minMax         = null;
                    $minInputMeta   = null;
                    $minMax07       = null;
                    $minInputMeta07 = null;

                    foreach ($gRows as $bRow) {
                        $inItm = $bRow->inputItem;
                        $usage = (float) $bRow->qty_usage;
                        if (!$inItm || $inItm->trashed() || $usage <= 0) {
                            continue;
                        }

                        $inStock   = $inItm->inventoryStock ? (float) $inItm->inventoryStock->current_stock : 0.0;
                        $inDelta07 = (float) ($netAfter07[$inItm->id] ?? 0.0);
                        $inStock07 = round(max(0, $inStock - $inDelta07), 2);
                        $inStd1    = (float) ($stdByItemId[$inItm->id]['std_day_1'] ?? 0.0);
                        $inStd2    = (float) ($stdByItemId[$inItm->id]['std_day_2'] ?? 0.0);
                        $usedCount = (int) ($outputCountByInputId[$inItm->id] ?? 1);
                        if ($usedCount > 1) {
                            $hasSharedInput = true;
                        }

                        // Pembulatan 6 desimal sebelum floor() mencegah artefak IEEE-754 (mis. 0.3 / 0.1 = 2.9999999999999996)
                        $canMakeMax   = floor(round($inStock / $usage, 6));
                        $canMakeMax07 = floor(round($inStock07 / $usage, 6));

                        if ($minMax === null || $canMakeMax < $minMax) {
                            $minMax       = $canMakeMax;
                            $minInputMeta = [
                                'stock' => floatval($inStock),
                                'uom'   => $inItm->uom,
                                'usage' => $bRow->formatted_qty_usage,
                                'make'  => (int) $canMakeMax,
                            ];
                        }

                        if ($minMax07 === null || $canMakeMax07 < $minMax07) {
                            $minMax07       = $canMakeMax07;
                            $minInputMeta07 = [
                                'stock' => floatval($inStock07),
                                'uom'   => $inItm->uom,
                                'usage' => $bRow->formatted_qty_usage,
                                'make'  => (int) $canMakeMax07,
                            ];
                        }

                        // Deduplikasi per input_item_id agar 1 material tidak tampil ganda pada grafik Multi-Input
                        if (!isset($materialsDetailMap[$inItm->id]) || ((bool) $bRow->is_trigger && !$materialsDetailMap[$inItm->id]['is_trigger'])) {
                            $materialsDetailMap[$inItm->id] = [
                                'id'          => $inItm->id,
                                'part_no'     => $inItm->part_no ?: '',
                                'part_name'   => $inItm->part_name,
                                'name'        => ($inItm->part_no ? $inItm->part_no . ' — ' : '') . $inItm->part_name,
                                'type'        => $inItm->type,
                                'is_trigger'  => (bool) $bRow->is_trigger,
                                'stock'       => floatval($inStock),
                                'stock_07'    => floatval($inStock07),
                                'uom'         => $inItm->uom,
                                'usage'       => $bRow->formatted_qty_usage,
                                'make_max'    => (int) $canMakeMax,
                                'make_max_07' => (int) $canMakeMax07,
                                'std_day_1'   => floatval($inStd1),
                                'std_day_2'   => floatval($inStd2),
                                'is_shared'   => $usedCount > 1,
                                'used_count'  => $usedCount,
                            ];
                        }
                    }

                    if ($minMax !== null) {
                        $byGroupMax[] = [
                            'val'  => $minMax,
                            'meta' => $minInputMeta,
                        ];
                    }

                    if ($minMax07 !== null) {
                        $byGroupMax07[] = [
                            'val'  => $minMax07,
                            'meta' => $minInputMeta07,
                        ];
                    }
                }

                if (!empty($byGroupMax)) {
                    usort($byGroupMax, fn ($a, $b) => $b['val'] <=> $a['val']);
                    $bestGrp = $byGroupMax[0];
                    $potMax  = round($bestGrp['val'], 0);
                    if (!empty($bestGrp['meta'])) {
                        $m = $bestGrp['meta'];
                        $bottleneckFormula = $m['stock'] . ' ' . $m['uom'] . ' ÷ ' . $m['usage'] . ' = ' . $m['make'] . ' ' . $itm->uom;
                    }
                }

                if (!empty($byGroupMax07)) {
                    usort($byGroupMax07, fn ($a, $b) => $b['val'] <=> $a['val']);
                    $bestGrp07 = $byGroupMax07[0];
                    $potMax07  = round($bestGrp07['val'], 0);
                    if (!empty($bestGrp07['meta'])) {
                        $m07 = $bestGrp07['meta'];
                        $bottleneckFormula07 = $m07['stock'] . ' ' . $m07['uom'] . ' ÷ ' . $m07['usage'] . ' = ' . $m07['make'] . ' ' . $itm->uom;
                    }
                }
            }

            $materialsDetail = array_values($materialsDetailMap);
            usort($materialsDetail, function (array $a, array $b): int {
                if ($a['is_trigger'] !== $b['is_trigger']) {
                    return $a['is_trigger'] ? -1 : 1;
                }
                return $a['id'] <=> $b['id'];
            });

            $inputIds = $outBoms->pluck('input_item_id')->unique()->values()->all();

            // Sebaran Total Material ke Hilir BOM (khusus RM & KOMPONEN)
            $downstream = in_array($itm->type, ['RM', 'KOMPONEN'], true)
                ? $this->buildDownstreamDistribution(
                    $itm,
                    $itemsById,
                    $bomsByInputId,
                    $stockBaseMap,
                    $matInMachineByItem,
                    $matInMachineDetailsByItem
                )
                : null;

            return [
                'id'                    => $itm->id,
                'part_no'               => $itm->part_no ?: '-',
                'part_name'             => $itm->part_name,
                'type'                  => $itm->type,
                'uom'                   => $itm->uom,
                'company_id'            => $itm->company_id,
                'company_code'          => $itm->company->company_code ?? 'INTERNAL',
                'company_name'          => $itm->company->company_name ?? 'PT. Dian Raya Cipta',
                'company_type'          => $itm->company->type_company ?? 'INTERNAL',
                'qty_po'                => (float) $itm->qty_po,
                'working_days'          => (int) $itm->working_days,
                'qty_kanban'            => (float) $itm->qty_kanban,
                'current_stock'         => $currStock,
                'stock_07'              => $stock07,
                'status_07'             => $status07,
                'ratio_07'              => $ratio07,
                'wip_active'            => $wipActive,
                'in_machine_qty'        => round($matInMach, 2),
                'wip_details'           => $wipDetailsByTargetItem[$itm->id] ?? [],
                'has_bom_inputs'        => $hasBomInputs,
                'pot_max'               => $potMax,
                'pot_max_07'            => $potMax07,
                'bottleneck_formula'    => $bottleneckFormula,
                'bottleneck_formula_07' => $bottleneckFormula07,
                'has_shared_input'      => $hasSharedInput,
                'is_shared_material'    => $isSharedMaterial,
                'used_output_count'     => $usedOutputCount,
                'input_ids'             => $inputIds,
                'materials_detail'      => $materialsDetail,
                'downstream'            => $downstream,
                'std_day_1'             => $std1,
                'std_day_2'             => $std2,
                'std_day_3'             => $std3,
                'ratio_stock'           => $ratioFg,
                'status_stock'          => $statusNow,
            ];
        })->values();

        return [
            'items'                 => $items,
            'shared_materials_list' => $sharedMaterialsList,
            'cutoff_label'          => $cutoff07->format('d M Y, H:i') . ' WIB',
            'is_past_07'            => $isPast07,
        ];
    }

    /**
     * Terapkan filter aktif dari Dashboard (Prioritas Stock / Detail Stock) maupun Inventory Stock.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function applyFilters(Collection $items, array $filters): Collection
    {
        $q            = mb_strtolower(trim((string) ($filters['q'] ?? '')), 'UTF-8');
        $type         = trim((string) ($filters['type'] ?? ''));
        $group        = trim((string) ($filters['group'] ?? ''));
        $companyType  = trim((string) ($filters['company_type'] ?? ''));
        $companyId    = trim((string) ($filters['company_id'] ?? ''));
        $status       = trim((string) ($filters['status'] ?? ''));
        $materialId   = trim((string) ($filters['material_id'] ?? ''));
        $snapshotMode = trim((string) ($filters['snapshot_mode'] ?? 'now'));
        $priorityOnly = !empty($filters['priority_only']);

        $filtered = $items->filter(function (array $row) use (
            $q,
            $type,
            $group,
            $companyType,
            $companyId,
            $status,
            $materialId,
            $snapshotMode,
            $priorityOnly
        ) {
            if ($priorityOnly) {
                if (!in_array($row['status_07'] ?? '', ['EMPTY STOCK', 'VERY LOW', 'LOW STOCK'], true)) {
                    return false;
                }
            }

            if ($q !== '') {
                $haystack = mb_strtolower(
                    ($row['part_no'] ?? '') . ' ' . ($row['part_name'] ?? '') . ' ' . ($row['company_code'] ?? '') . ' ' . ($row['company_name'] ?? ''),
                    'UTF-8'
                );
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }

            if ($type !== '' && ($row['type'] ?? '') !== $type) {
                return false;
            }

            if ($group !== '' && $group !== 'ALL') {
                $rowType = (string) ($row['type'] ?? '');
                $hasBom  = !empty($row['has_bom_inputs']);

                if (in_array($group, ['TARGET_PROD', 'FG_FGK'], true)) {
                    if (!in_array($rowType, ['FG', 'FG/KOMPONEN'], true)) {
                        return false;
                    }
                } elseif ($group === 'MATERIAL') {
                    if (!in_array($rowType, ['RM', 'KOMPONEN', 'FG/KOMPONEN'], true)) {
                        return false;
                    }
                } elseif ($group === 'RM_KOMP') {
                    if (!in_array($rowType, ['RM', 'KOMPONEN'], true)) {
                        return false;
                    }
                } elseif ($group === 'ALL_PROD') {
                    if (!(in_array($rowType, ['FG', 'FG/KOMPONEN'], true) || ($rowType === 'KOMPONEN' && $hasBom))) {
                        return false;
                    }
                } elseif ($group === 'KOMPONEN_BOM') {
                    if (!($rowType === 'KOMPONEN' && $hasBom)) {
                        return false;
                    }
                } elseif ($rowType !== $group) {
                    return false;
                }
            }

            if ($companyType !== '' && ($row['company_type'] ?? '') !== $companyType) {
                return false;
            }

            if ($companyId !== '' && (string) ($row['company_id'] ?? '') !== $companyId) {
                return false;
            }

            if ($status !== '') {
                $effectiveStatus = $snapshotMode === '07' ? ($row['status_07'] ?? '') : ($row['status_stock'] ?? '');
                if ($effectiveStatus !== $status) {
                    return false;
                }
            }

            if ($materialId !== '' && is_numeric($materialId)) {
                $mId = (int) $materialId;
                if (!in_array($mId, $row['input_ids'] ?? [], true) && (int) ($row['id'] ?? 0) !== $mId) {
                    return false;
                }
            }

            return true;
        })->values();

        if ($priorityOnly) {
            $rank = fn (string $st): int => match ($st) {
                'EMPTY STOCK' => 1,
                'VERY LOW'    => 2,
                'LOW STOCK'   => 3,
                default       => 99,
            };

            $filtered = $filtered->sort(function (array $a, array $b) use ($rank) {
                $rA = $rank((string) ($a['status_07'] ?? ''));
                $rB = $rank((string) ($b['status_07'] ?? ''));
                if ($rA !== $rB) {
                    return $rA <=> $rB;
                }
                if ($a['stock_07'] !== $b['stock_07']) {
                    return $a['stock_07'] <=> $b['stock_07'];
                }
                if ($a['ratio_07'] !== $b['ratio_07']) {
                    return $a['ratio_07'] <=> $b['ratio_07'];
                }
                return $b['std_day_1'] <=> $a['std_day_1'];
            })->values();
        }

        return $filtered;
    }

    /**
     * Terapkan filter aktif khusus panel Total Sebaran Material (Hilir BOM) untuk Dashboard & Export.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function applyMaterialDistributionFilters(Collection $items, array $filters): Collection
    {
        $q            = mb_strtolower(trim((string) ($filters['q'] ?? '')), 'UTF-8');
        $type         = trim((string) ($filters['type'] ?? ''));
        $companyId    = trim((string) ($filters['company_id'] ?? ''));
        $itemId       = trim((string) ($filters['item_id'] ?? ''));
        $snapshotMode = (string) ($filters['snapshot_mode'] ?? 'now') === '07' ? '07' : 'now';

        $filtered = $items->filter(function (array $row) use ($q, $type, $companyId, $itemId) {
            if (!in_array($row['type'] ?? '', ['RM', 'KOMPONEN'], true) || empty($row['downstream'])) {
                return false;
            }
            if ($type !== '' && ($row['type'] ?? '') !== $type) {
                return false;
            }
            if ($companyId !== '' && (string) ($row['company_id'] ?? '') !== $companyId) {
                return false;
            }
            if ($itemId !== '' && (string) ($row['id'] ?? '') !== $itemId) {
                return false;
            }
            if ($q !== '') {
                $hay = mb_strtolower(
                    ($row['part_no'] ?? '') . ' ' . ($row['part_name'] ?? '') . ' ' . ($row['company_code'] ?? '') . ' ' . ($row['company_name'] ?? ''),
                    'UTF-8'
                );
                if (!str_contains($hay, $q)) {
                    return false;
                }
            }
            return true;
        })->values();

        return $filtered->sort(function (array $a, array $b) use ($snapshotMode) {
            $totA = (float) ($snapshotMode === '07' ? ($a['downstream']['total_07'] ?? 0) : ($a['downstream']['total_live'] ?? 0));
            $totB = (float) ($snapshotMode === '07' ? ($b['downstream']['total_07'] ?? 0) : ($b['downstream']['total_live'] ?? 0));
            if (abs($totB - $totA) > 0.0001) {
                return $totB <=> $totA;
            }
            return strcmp((string) ($a['part_name'] ?? ''), (string) ($b['part_name'] ?? ''));
        })->values();
    }

    /**
     * Penelusuran Sebaran Total Material ke seluruh rantai Hilir BOM (multi-level, anti-double-count):
     * 1. Gudang Utuh (saldo bebas material itu sendiri)
     * 2. WIP di Mesin langsung (sisa material di Lot ON PROGRESS sebagai Trigger maupun Pendamping)
     * 3. Terpasang di Komponen / WIP Hilir (saldo gudang + sisa di mesin tahap lanjut milik KOMPONEN & FG/KOMPONEN hilir)
     * 4. Terpasang di FG (saldo gudang + sisa di mesin milik produk FG hilir sebelum Delivery)
     *
     * Untuk BOM Multi-Output (MO-/CB- dengan is_trigger = true), kontribusi diambil nilai maksimum antar
     * sibling output agar 1 lembar/coil yang menghasilkan 2 part sekaligus tidak terhitung ganda.
     *
     * @param  Collection<int, Item>  $itemsById
     * @param  Collection<int, Collection<int, Bom>>  $bomsByInputId
     * @param  array<int, array{live: float, s07: float}>  $stockBaseMap
     * @param  array<int, float>  $matInMachineByItem
     * @param  array<int, array<int, array<string, mixed>>>  $matInMachineDetailsByItem
     * @return array<string, mixed>
     */
    private function buildDownstreamDistribution(
        Item $rootItem,
        Collection $itemsById,
        Collection $bomsByInputId,
        array $stockBaseMap,
        array $matInMachineByItem,
        array $matInMachineDetailsByItem
    ): array {
        $roundBomQty = fn (float $raw): float => abs($raw - round($raw)) < 0.001
            ? round($raw)
            : round($raw, 2);

        $warehouseLive = (float) ($stockBaseMap[$rootItem->id]['live'] ?? 0.0);
        $warehouse07   = (float) ($stockBaseMap[$rootItem->id]['s07'] ?? 0.0);
        $machineLive   = (float) ($matInMachineByItem[$rootItem->id] ?? 0.0);
        $machine07     = $machineLive;

        $trace = [];

        $trace[] = [
            'stage'         => 'warehouse',
            'stage_label'   => 'Gudang Utuh',
            'level'         => 0,
            'item_id'       => $rootItem->id,
            'part_no'       => $rootItem->part_no ?: '-',
            'part_name'     => $rootItem->part_name,
            'item_type'     => $rootItem->type,
            'item_uom'      => $rootItem->uom,
            'process_path'  => 'Gudang Bebas',
            'ratio_mult'    => 1.0,
            'ratio_text'    => '1x',
            'node_qty_live' => round($warehouseLive, 2),
            'node_qty_07'   => round($warehouse07, 2),
            'contrib_live'  => round($warehouseLive, 2),
            'contrib_07'    => round($warehouse07, 2),
            'is_mo_shared'  => false,
        ];

        foreach ($matInMachineDetailsByItem[$rootItem->id] ?? [] as $md) {
            $qVal    = round((float) ($md['qty'] ?? 0), 2);
            $procLbl = trim((string) ($md['process_name'] ?? '-'));
            $lotLbl  = trim((string) ($md['lot_number'] ?? ''));
            $tgtLbl  = trim((string) ($md['target_name'] ?? '-'));
            $trace[] = [
                'stage'         => 'machine',
                'stage_label'   => 'WIP di Mesin',
                'level'         => 0,
                'item_id'       => $rootItem->id,
                'part_no'       => $lotLbl !== '' ? ('LOT ' . $lotLbl) : '-',
                'part_name'     => $tgtLbl,
                'item_type'     => $rootItem->type,
                'item_uom'      => $rootItem->uom,
                'process_path'  => $procLbl . ' (' . ($md['role'] ?? 'Trigger') . ')',
                'ratio_mult'    => 1.0,
                'ratio_text'    => '1x',
                'node_qty_live' => $qVal,
                'node_qty_07'   => $qVal,
                'contrib_live'  => $qVal,
                'contrib_07'    => $qVal,
                'is_mo_shared'  => false,
            ];
        }

        $formatMult = function (float $mult): string {
            if (abs($mult - 1.0) < 0.0001) {
                return '1x';
            }
            if ($mult > 1.0) {
                $clean = rtrim(rtrim(number_format($mult, 2, '.', ''), '0'), '.');
                return $clean . 'x';
            }
            if ($mult > 0) {
                $inv     = 1.0 / $mult;
                $nearest = round($inv);
                if (abs($inv - $nearest) < 0.01 && $nearest >= 2) {
                    return '1/' . (int) $nearest;
                }
                return rtrim(rtrim(number_format($mult, 3, '.', ''), '0'), '.');
            }
            return '0';
        };

        $walk = function (
            int $currId,
            float $cumMult,
            int $level,
            array $visited,
            array $procPath
        ) use (
            &$walk,
            $itemsById,
            $bomsByInputId,
            $stockBaseMap,
            $matInMachineByItem,
            $formatMult,
            $roundBomQty
        ): array {
            $boms = $bomsByInputId->get($currId);
            if (!$boms || $boms->isEmpty()) {
                return ['komp_live' => 0.0, 'komp_07' => 0.0, 'fg_live' => 0.0, 'fg_07' => 0.0, 'rows' => []];
            }

            $kompLive = 0.0;
            $komp07   = 0.0;
            $fgLive   = 0.0;
            $fg07     = 0.0;
            $rows     = [];

            $moBuckets = [];
            $regular   = [];

            foreach ($boms as $bom) {
                $grp = (string) $bom->bom_group;
                if ($bom->is_trigger && $grp !== '' && (str_starts_with($grp, 'MO-') || str_starts_with($grp, 'CB-'))) {
                    $moBuckets[$grp][] = $bom;
                } else {
                    $regular[] = $bom;
                }
            }

            $evalBranch = function (Bom $bom, bool $isMoShared) use (
                &$walk,
                $itemsById,
                $stockBaseMap,
                $matInMachineByItem,
                $cumMult,
                $level,
                $visited,
                $procPath,
                $formatMult,
                $roundBomQty
            ): array {
                $outId = (int) $bom->output_item_id;
                $usage = (float) $bom->qty_usage;
                if ($usage <= 0 || in_array($outId, $visited, true)) {
                    return ['komp_live' => 0.0, 'komp_07' => 0.0, 'fg_live' => 0.0, 'fg_07' => 0.0, 'rows' => []];
                }

                $outItem = $itemsById->get($outId);
                if (!$outItem) {
                    return ['komp_live' => 0.0, 'komp_07' => 0.0, 'fg_live' => 0.0, 'fg_07' => 0.0, 'rows' => []];
                }

                $nextMult  = $cumMult * $usage;
                $procName  = $bom->process?->process_name ?? '-';
                $nextPath  = array_merge($procPath, [$procName]);
                $pathLabel = implode(' / ', $nextPath);
                $ratioText = $formatMult($nextMult);

                $nodeLive = (float) ($stockBaseMap[$outId]['live'] ?? 0.0);
                $node07   = (float) ($stockBaseMap[$outId]['s07'] ?? 0.0);
                $nodeMach = (float) ($matInMachineByItem[$outId] ?? 0.0);

                $isFgStage = $outItem->type === 'FG';
                $stageKey  = $isFgStage ? 'fg' : 'komponen';

                $contribStockLive = $nodeLive * $nextMult;
                $contribStock07   = $node07 * $nextMult;
                $contribMach      = $nodeMach * $nextMult;

                $branchRows = [];
                $branchRows[] = [
                    'stage'         => $stageKey,
                    'stage_label'   => $isFgStage ? 'Gudang FG' : 'Gudang Komponen',
                    'level'         => $level,
                    'item_id'       => $outItem->id,
                    'part_no'       => $outItem->part_no ?: '-',
                    'part_name'     => $outItem->part_name,
                    'item_type'     => $outItem->type,
                    'item_uom'      => $outItem->uom,
                    'process_path'  => $pathLabel,
                    'ratio_mult'    => $nextMult,
                    'ratio_text'    => $ratioText,
                    'node_qty_live' => round($nodeLive, 2),
                    'node_qty_07'   => round($node07, 2),
                    'contrib_live'  => $roundBomQty($contribStockLive),
                    'contrib_07'    => $roundBomQty($contribStock07),
                    'is_mo_shared'  => $isMoShared,
                ];

                if ($nodeMach > 0) {
                    $branchRows[] = [
                        'stage'         => $stageKey,
                        'stage_label'   => $isFgStage ? 'WIP Hilir (FG)' : 'WIP Proses Hilir',
                        'level'         => $level,
                        'item_id'       => $outItem->id,
                        'part_no'       => $outItem->part_no ?: '-',
                        'part_name'     => $outItem->part_name,
                        'item_type'     => $outItem->type,
                        'item_uom'      => $outItem->uom,
                        'process_path'  => $pathLabel . ' (Di Mesin)',
                        'ratio_mult'    => $nextMult,
                        'ratio_text'    => $ratioText,
                        'node_qty_live' => round($nodeMach, 2),
                        'node_qty_07'   => round($nodeMach, 2),
                        'contrib_live'  => $roundBomQty($contribMach),
                        'contrib_07'    => $roundBomQty($contribMach),
                        'is_mo_shared'  => $isMoShared,
                    ];
                }

                $sub = $walk($outId, $nextMult, $level + 1, array_merge($visited, [$outId]), $nextPath);

                $kLive = ($isFgStage ? 0.0 : ($contribStockLive + $contribMach)) + $sub['komp_live'];
                $k07   = ($isFgStage ? 0.0 : ($contribStock07 + $contribMach)) + $sub['komp_07'];
                $fLive = ($isFgStage ? ($contribStockLive + $contribMach) : 0.0) + $sub['fg_live'];
                $f07   = ($isFgStage ? ($contribStock07 + $contribMach) : 0.0) + $sub['fg_07'];

                return [
                    'komp_live' => $kLive,
                    'komp_07'   => $k07,
                    'fg_live'   => $fLive,
                    'fg_07'     => $f07,
                    'rows'      => array_merge($branchRows, $sub['rows']),
                ];
            };

            foreach ($regular as $bom) {
                $res = $evalBranch($bom, false);
                $kompLive += $res['komp_live'];
                $komp07   += $res['komp_07'];
                $fgLive   += $res['fg_live'];
                $fg07     += $res['fg_07'];
                $rows      = array_merge($rows, $res['rows']);
            }

            foreach ($moBuckets as $groupBoms) {
                $best    = null;
                $bestSum = -1.0;

                foreach ($groupBoms as $bom) {
                    $res = $evalBranch($bom, true);
                    $sum = $res['komp_live'] + $res['fg_live'];
                    if ($best === null || $sum > $bestSum) {
                        $best    = $res;
                        $bestSum = $sum;
                    }
                }

                if ($best !== null) {
                    $kompLive += $best['komp_live'];
                    $komp07   += $best['komp_07'];
                    $fgLive   += $best['fg_live'];
                    $fg07     += $best['fg_07'];
                    $rows      = array_merge($rows, $best['rows']);
                }
            }

            return [
                'komp_live' => $kompLive,
                'komp_07'   => $komp07,
                'fg_live'   => $fgLive,
                'fg_07'     => $fg07,
                'rows'      => $rows,
            ];
        };

        $down = $walk((int) $rootItem->id, 1.0, 1, [(int) $rootItem->id], []);

        $wLive = $roundBomQty($warehouseLive);
        $w07   = $roundBomQty($warehouse07);
        $mLive = $roundBomQty($machineLive);
        $m07   = $roundBomQty($machine07);
        $kLive = $roundBomQty($down['komp_live']);
        $k07   = $roundBomQty($down['komp_07']);
        $fLive = $roundBomQty($down['fg_live']);
        $f07   = $roundBomQty($down['fg_07']);

        $allTrace = array_merge($trace, $down['rows']);

        return [
            'warehouse_live' => $wLive,
            'warehouse_07'   => $w07,
            'machine_live'   => $mLive,
            'machine_07'     => $m07,
            'komponen_live'  => $kLive,
            'komponen_07'    => $k07,
            'fg_live'        => $fLive,
            'fg_07'          => $f07,
            'total_live'     => $roundBomQty($wLive + $mLive + $kLive + $fLive),
            'total_07'       => $roundBomQty($w07 + $m07 + $k07 + $f07),
            'has_downstream' => !empty($down['rows']),
            'trace'          => $allTrace,
        ];
    }

    private function resolveBomContext(
        int $materialItemId,
        int $targetItemId,
        Collection $allBoms,
        ?string $bomGroup = null,
        ?int $processId = null
    ): array {
        $triggerBom = null;

        if (!empty($bomGroup)) {
            $triggerBom = $allBoms->first(function ($b) use ($materialItemId, $targetItemId, $bomGroup) {
                return (string) $b->bom_group === $bomGroup
                    && (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId
                    && (bool) $b->is_trigger === true;
            }) ?? $allBoms->first(function ($b) use ($materialItemId, $targetItemId, $bomGroup) {
                return (string) $b->bom_group === $bomGroup
                    && (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId;
            });
        }

        if (!$triggerBom && $processId !== null) {
            $triggerBom = $allBoms->first(function ($b) use ($materialItemId, $targetItemId, $processId) {
                return (int) $b->process_id === $processId
                    && (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId
                    && (bool) $b->is_trigger === true;
            });
        }

        if (!$triggerBom) {
            $triggerBom = $allBoms->first(function ($b) use ($materialItemId, $targetItemId) {
                return (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId
                    && (bool) $b->is_trigger === true;
            }) ?? $allBoms->first(function ($b) use ($materialItemId, $targetItemId) {
                return (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId;
            });
        }

        if (!$triggerBom) {
            return [
                'trigger'    => null,
                'companions' => collect(),
            ];
        }

        $groupKey = $bomGroup ?: $triggerBom->bom_group;
        if (!empty($groupKey)) {
            $groupRows = $allBoms->where('bom_group', $groupKey);
        } else {
            $groupRows = $allBoms->where('process_id', $triggerBom->process_id)
                ->where('output_item_id', $triggerBom->output_item_id);
        }

        $companions = $groupRows->where('output_item_id', $targetItemId)
            ->where('is_trigger', false)
            ->values();

        return [
            'trigger'    => $triggerBom,
            'companions' => $companions,
        ];
    }
}