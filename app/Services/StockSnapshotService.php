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
     * Membangun snapshot seluruh item aktif (Stock Saat Ini, Stock 07:00, WIP Live & 07:00, Potensi Max Live & 07:00,
     * Rincian Material per Komponen, Total Sebaran Material & Rantai BOM, Std Day 1/2/3, Ratio, Status,
     * & Penanda Shared RM) sebagai sumber tunggal untuk DashboardController dan ExportController.
     *
     * @return array{
     *     items: Collection<int, array<string, mixed>>,
     *     shared_materials_list: array<int, array<string, mixed>>,
     *     cutoff_label: string,
     *     is_past_07: bool,
     *     running_lots_count: int,
     *     active_lots_top8: Collection<int, LotTracer>
     * }
     */
    public function buildAll(): array
    {
        $today    = Carbon::today();
        $cutoff07 = $today->copy()->setTime(7, 0, 0);
        $isPast07 = now()->greaterThanOrEqualTo($cutoff07);

        // 1× query item aktif (company + saldo stok) & 1× query BOM (aktif + arsip) untuk memangkas query berulang
        $allActiveItems = Item::with(['company', 'inventoryStock'])
            ->orderBy('part_name')
            ->get();

        $allBomsWithTrashed = Bom::withTrashed()
            ->with(['process', 'inputItem.inventoryStock', 'outputItem'])
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();

        Bom::buildLookupIndex($allBomsWithTrashed);

        // BOM aktif dengan Input & Output aktif (mencegah kebocoran item ter-SoftDelete pada SHARED, has_bom_inputs, & Rantai BOM)
        $activeBomsFlat = $allBomsWithTrashed
            ->filter(fn (Bom $b) => !$b->trashed() && $b->inputItem && !$b->inputItem->trashed() && $b->outputItem && !$b->outputItem->trashed())
            ->values();

        $outputCountByInputId = $activeBomsFlat
            ->groupBy('input_item_id')
            ->map(fn ($rows) => $rows->pluck('output_item_id')->unique()->count())
            ->all();

        // Hitung mutasi pasca 07:00 terlebih dahulu agar tersedia untuk rekonstruksi Gudang 07:00 & WIP/Mesin 07:00
        $netAfter07             = [];
        $moAfter07LotNos        = [];
        $mrAfter07ByLot         = [];
        $prodAfter07ByLotTarget = [];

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

            foreach (MaterialOut::where('date_time', '>=', $cutoff07)->get()->groupBy('lot_number') as $lotNo => $lotRows) {
                $moAfter07LotNos[(string) $lotNo] = true;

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
                    ->groupBy(fn ($r) => !empty($r->return_batch) ? $r->return_batch : ('LEGACY-' . $r->lot_number . '|' . $r->date_time)) as $batchRows
            ) {
                $f = $batchRows->first();
                if ($f) {
                    $netAfter07[$f->material_item_id] = round(($netAfter07[$f->material_item_id] ?? 0.0) + (float) $f->qty, 2);
                    $lotKey                           = (string) $f->lot_number;
                    $mrAfter07ByLot[$lotKey]          = round(($mrAfter07ByLot[$lotKey] ?? 0.0) + (float) $f->qty, 2);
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

            // 1 query Production pasca 07:00 dipakai sekaligus untuk netAfter07 gudang & rekonstruksi WIP 07:00
            $prodAfter07Rows = Production::where('date_time', '>=', $cutoff07)
                ->selectRaw('lot_number, item_id, SUM(qty) as total_qty')
                ->groupBy('lot_number', 'item_id')
                ->get();

            foreach ($prodAfter07Rows as $pRow) {
                $pItemId  = (int) $pRow->item_id;
                $pQty     = (float) $pRow->total_qty;
                $pLotKey  = (string) $pRow->lot_number . '|' . $pItemId;

                $netAfter07[$pItemId]            = round(($netAfter07[$pItemId] ?? 0.0) + $pQty, 2);
                $prodAfter07ByLotTarget[$pLotKey] = round(($prodAfter07ByLotTarget[$pLotKey] ?? 0.0) + $pQty, 2);
            }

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

        // Muat seluruh Lot ON PROGRESS + Lot lama yang baru ditutup FINISH setelah 07:00 hari ini (untuk rekonstruksi 07:00)
        $relevantLots = LotTracer::with(['process', 'materialItem', 'targetItem'])
            ->where(function ($q) use ($isPast07, $cutoff07) {
                $q->where('status_lot', 'ON PROGRESS');
                if ($isPast07) {
                    $q->orWhere(function ($sub) use ($cutoff07) {
                        $sub->where('status_lot', 'FINISH')
                            ->where('created_at', '<', $cutoff07)
                            ->where(function ($f) use ($cutoff07) {
                                $f->where('finished_at', '>=', $cutoff07)
                                  ->orWhere(function ($fb) use ($cutoff07) {
                                      $fb->whereNull('finished_at')
                                         ->where('updated_at', '>=', $cutoff07);
                                  });
                            });
                    });
                }
            })
            ->orderBy('id', 'desc')
            ->get();

        $liveRunningLots  = $relevantLots->where('status_lot', 'ON PROGRESS')->values();
        $runningLotsCount = $liveRunningLots->count();
        $activeLotsTop8   = $liveRunningLots->sortByDesc('updated_at')->take(8)->values();

        $wipByTargetItem           = [];
        $wip07ByTargetItem         = [];
        $wipDetailsByTargetItem    = [];
        $matInMachineByItem        = [];
        $matInMachine07ByItem      = [];
        $matInMachineDetailsByItem = [];

        $roundEst = static function (float $raw): float {
            return abs($raw - round($raw)) < 0.001 ? round($raw) : round($raw, 2);
        };

        foreach ($relevantLots->groupBy('lot_number') as $lotNo => $lotRows) {
            $firstLot      = $lotRows->first();
            $lotNoStr      = (string) $lotNo;
            $isLiveActive  = $lotRows->contains('status_lot', 'ON PROGRESS');
            $openedAfter07 = $isPast07 && (
                isset($moAfter07LotNos[$lotNoStr])
                || ($firstLot && $firstLot->created_at && Carbon::parse($firstLot->created_at)->greaterThanOrEqualTo($cutoff07))
            );
            $is07Active = $isPast07 ? !$openedAfter07 : $isLiveActive;
            $retAfter07 = $isPast07 ? (float) ($mrAfter07ByLot[$lotNoStr] ?? 0.0) : 0.0;

            $maxUsedLive     = 0.0;
            $maxUsed07       = 0.0;
            $targetNames     = [];
            $firstTriggerBom = null;
            $firstWip07      = 0.0;

            foreach ($lotRows as $lr) {
                $tId     = (int) $lr->target_item_id;
                $rowLive = $lr->status_lot === 'ON PROGRESS';
                $wipLive = $rowLive ? (float) $lr->qty_wip : 0.0;

                if ($rowLive) {
                    $wipByTargetItem[$tId] = round(($wipByTargetItem[$tId] ?? 0.0) + $wipLive, 2);
                    if ($wipLive > 0) {
                        $wipDetailsByTargetItem[$tId][] = [
                            'lot_number'   => $lr->lot_number,
                            'process_name' => $lr->process->process_name ?? '-',
                            'qty_wip'      => floatval($wipLive),
                        ];
                    }
                }

                $tName = $lr->targetItem?->part_name ?? '-';
                if ($tName !== '-' && !in_array($tName, $targetNames, true)) {
                    $targetNames[] = $tName;
                }

                $ctx = $this->resolveBomContext((int) $lr->material_item_id, $tId, $allBomsWithTrashed, $lr->bom_group, (int) $lr->process_id);
                $tb  = $ctx['trigger'];
                if ($firstTriggerBom === null && $tb) {
                    $firstTriggerBom = $tb;
                }

                $hasUsage = $tb && (float) $tb->qty_usage > 0;
                $usage    = $hasUsage ? (float) $tb->qty_usage : 1.0;

                if ($rowLive) {
                    $usedLive = (float) $lr->actual_qty_prod * $usage;
                    if ($usedLive > $maxUsedLive) {
                        $maxUsedLive = $usedLive;
                    }
                }

                // Hitung posisi 07:00 baris Lot ini (mundurkan Production & MaterialReturn pasca 07:00)
                $wip07     = 0.0;
                $estNet07  = 0.0;
                $actProd07 = 0.0;
                $estInit   = $hasUsage ? $roundEst((float) $lr->qty_material_out / $usage) : (float) $lr->target_qty_estimasi;

                if ($is07Active) {
                    if (!$isPast07) {
                        $wip07     = $wipLive;
                        $actProd07 = (float) $lr->actual_qty_prod;
                        $estRet07  = $hasUsage ? $roundEst((float) $lr->qty_material_return / $usage) : 0.0;
                        $estNet07  = $hasUsage ? max(0.0, $estInit - $estRet07) : (float) $lr->target_qty_estimasi;
                    } else {
                        $prodAfter07 = (float) ($prodAfter07ByLotTarget[$lotNoStr . '|' . $tId] ?? 0.0);
                        $qtyRet07    = round(max(0.0, (float) $lr->qty_material_return - $retAfter07), 2);
                        $actProd07   = round(max(0.0, (float) $lr->actual_qty_prod - $prodAfter07), 2);
                        $estRet07    = $hasUsage ? $roundEst($qtyRet07 / $usage) : 0.0;
                        $estNet07    = $hasUsage
                            ? max(0.0, $estInit - $estRet07)
                            : round(max(0.0, (float) $lr->target_qty_estimasi + ($retAfter07 / $usage)), 2);
                        $wip07       = round(max(0.0, $estNet07 - $actProd07), 2);
                    }

                    $wip07ByTargetItem[$tId] = round(($wip07ByTargetItem[$tId] ?? 0.0) + $wip07, 2);
                    if ($firstLot && (int) $lr->id === (int) $firstLot->id) {
                        $firstWip07 = $wip07;
                    }

                    $used07 = $actProd07 * $usage;
                    if ($used07 > $maxUsed07) {
                        $maxUsed07 = $used07;
                    }
                }

                if ($hasUsage && $ctx['companions']->isNotEmpty()) {
                    $estRetLive  = $roundEst((float) $lr->qty_material_return / $usage);
                    $estNetLive  = max(0.0, $estInit - $estRetLive);
                    $actProdLive = (float) $lr->actual_qty_prod;

                    foreach ($ctx['companions'] as $cb) {
                        $cId       = (int) $cb->input_item_id;
                        $usageComp = (float) $cb->qty_usage;

                        $currValLive = $rowLive
                            ? round(max(0.0, round($estNetLive * $usageComp, 2) - round($actProdLive * $usageComp, 2)), 2)
                            : 0.0;

                        $currVal07 = $is07Active
                            ? (!$isPast07
                                ? $currValLive
                                : round(max(0.0, round($estNet07 * $usageComp, 2) - round($actProd07 * $usageComp, 2)), 2))
                            : 0.0;

                        if ($cId > 0 && ($currValLive > 0 || $currVal07 > 0)) {
                            if ($currValLive > 0) {
                                $matInMachineByItem[$cId] = round(($matInMachineByItem[$cId] ?? 0.0) + $currValLive, 2);
                            }
                            if ($currVal07 > 0) {
                                $matInMachine07ByItem[$cId] = round(($matInMachine07ByItem[$cId] ?? 0.0) + $currVal07, 2);
                            }

                            $matInMachineDetailsByItem[$cId][] = [
                                'lot_number'      => $lotNoStr,
                                'process_name'    => $lr->process->process_name ?? '-',
                                'target_no'       => $lr->targetItem?->part_no ?: '-',
                                'target_name'     => $tName,
                                'target_uom'      => $lr->targetItem?->uom ?? 'PCS',
                                'target_qty_live' => round(max(0.0, $wipLive), 2),
                                'target_qty_07'   => round(max(0.0, $wip07), 2),
                                'usage'           => $usageComp > 0 ? $usageComp : 1.0,
                                'usage_disp'      => $cb->formatted_qty_usage,
                                'role'            => 'Pendamping',
                                'qty_live'        => $currValLive,
                                'qty_07'          => $currVal07,
                                'is_multi_out'    => false,
                            ];
                        }
                    }
                }
            }

            if ($firstLot) {
                $remTriggerLive = $isLiveActive
                    ? round(max(0.0, (float) $firstLot->qty_material_out - (float) $firstLot->qty_material_return - $maxUsedLive), 2)
                    : 0.0;

                $qtyRet07First = $isPast07
                    ? round(max(0.0, (float) $firstLot->qty_material_return - $retAfter07), 2)
                    : (float) $firstLot->qty_material_return;

                $remTrigger07 = $is07Active
                    ? (!$isPast07
                        ? $remTriggerLive
                        : round(max(0.0, (float) $firstLot->qty_material_out - $qtyRet07First - $maxUsed07), 2))
                    : 0.0;

                if ($remTriggerLive > 0 || $remTrigger07 > 0) {
                    $mId        = (int) $firstLot->material_item_id;
                    $isMultiOut = $lotRows->count() > 1;
                    $tQtyLive   = $isMultiOut
                        ? $remTriggerLive
                        : ($isLiveActive ? round(max(0.0, (float) $firstLot->qty_wip), 2) : 0.0);
                    $tQty07     = $isMultiOut
                        ? $remTrigger07
                        : ($is07Active ? round(max(0.0, $firstWip07), 2) : 0.0);
                    $tUom       = $isMultiOut
                        ? ($firstLot->materialItem?->uom ?? 'PCS')
                        : ($firstLot->targetItem?->uom ?? 'PCS');
                    $tUsage     = (!$isMultiOut && $firstTriggerBom && (float) $firstTriggerBom->qty_usage > 0)
                        ? (float) $firstTriggerBom->qty_usage
                        : 1.0;
                    $tDisp      = (!$isMultiOut && $firstTriggerBom)
                        ? $firstTriggerBom->formatted_qty_usage
                        : '1';

                    if ($remTriggerLive > 0) {
                        $matInMachineByItem[$mId] = round(($matInMachineByItem[$mId] ?? 0.0) + $remTriggerLive, 2);
                    }
                    if ($remTrigger07 > 0) {
                        $matInMachine07ByItem[$mId] = round(($matInMachine07ByItem[$mId] ?? 0.0) + $remTrigger07, 2);
                    }

                    $matInMachineDetailsByItem[$mId][] = [
                        'lot_number'      => $lotNoStr,
                        'process_name'    => $firstLot->process->process_name ?? '-',
                        'target_no'       => !$isMultiOut ? ($firstLot->targetItem?->part_no ?: '-') : '-',
                        'target_name'     => !empty($targetNames) ? implode(' / ', $targetNames) : '-',
                        'target_uom'      => $tUom,
                        'target_qty_live' => $tQtyLive,
                        'target_qty_07'   => $tQty07,
                        'usage'           => $tUsage,
                        'usage_disp'      => $tDisp,
                        'role'            => 'Trigger',
                        'qty_live'        => $remTriggerLive,
                        'qty_07'          => $remTrigger07,
                        'is_multi_out'    => $isMultiOut,
                    ];
                }
            }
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

        $bomsByInputId  = $activeBomsFlat->groupBy('input_item_id');
        $bomsByOutputId = $activeBomsFlat->groupBy('output_item_id');

        $items = $allActiveItems->map(function ($itm) use (
            $wipByTargetItem,
            $wip07ByTargetItem,
            $wipDetailsByTargetItem,
            $matInMachineByItem,
            $matInMachine07ByItem,
            $matInMachineDetailsByItem,
            $netAfter07,
            $outputCountByInputId,
            $stdByItemId,
            $stockBaseMap,
            $itemsById,
            $bomsByInputId,
            $bomsByOutputId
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

            $wipTarget   = (float) ($wipByTargetItem[$itm->id] ?? 0);
            $wipTarget07 = (float) ($wip07ByTargetItem[$itm->id] ?? 0);
            $matInMach   = (float) ($matInMachineByItem[$itm->id] ?? 0);
            $matInMach07 = (float) ($matInMachine07ByItem[$itm->id] ?? 0);
            $wipActive   = $itm->type === 'RM' ? $matInMach : round($wipTarget, 2);
            $wip07       = $itm->type === 'RM' ? $matInMach07 : round($wipTarget07, 2);

            $usedOutputCount  = (int) ($outputCountByInputId[$itm->id] ?? 0);
            $isSharedMaterial = $usedOutputCount > 1;

            $outBoms             = $bomsByOutputId->get($itm->id, collect())->values();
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

            // Total Sebaran Material & Rantai BOM (khusus RM & KOMPONEN)
            $downstream = in_array($itm->type, ['RM', 'KOMPONEN'], true)
                ? $this->buildDownstreamDistribution(
                    $itm,
                    $itemsById,
                    $bomsByInputId,
                    $bomsByOutputId,
                    $stockBaseMap,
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
                'wip_07'                => $wip07,
                'in_machine_qty'        => round($matInMach, 2),
                'in_machine_qty_07'     => round($matInMach07, 2),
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
            'running_lots_count'    => $runningLotsCount,
            'active_lots_top8'      => $activeLotsTop8,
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
        $snapshotMode = (string) ($filters['snapshot_mode'] ?? 'now') === '07' ? '07' : 'now';
        $priorityOnly = !empty($filters['priority_only']);
        $shortOnly    = !empty($filters['short_only']);

        $filtered = $items->filter(function (array $row) use (
            $q,
            $type,
            $group,
            $companyType,
            $companyId,
            $status,
            $materialId,
            $snapshotMode,
            $priorityOnly,
            $shortOnly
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

            if ($shortOnly) {
                $std2     = (float) ($row['std_day_2'] ?? 0);
                $fgStock  = (float) ($snapshotMode === '07' ? ($row['stock_07'] ?? 0) : ($row['current_stock'] ?? 0));
                $fgShort  = $std2 > 0 && round($fgStock - $std2, 2) < 0;
                $matShort = false;

                foreach ($row['materials_detail'] ?? [] as $md) {
                    $mStd2  = (float) ($md['std_day_2'] ?? 0);
                    $mStock = (float) ($snapshotMode === '07' ? ($md['stock_07'] ?? $md['stock'] ?? 0) : ($md['stock'] ?? 0));
                    if ($mStd2 > 0 && round($mStock - $mStd2, 2) < 0) {
                        $matShort = true;
                        break;
                    }
                }

                if (!$fgShort && !$matShort) {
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
     * Terapkan filter aktif khusus panel Total Sebaran Material untuk Dashboard & Export.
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
        $shortOnly    = !empty($filters['short_only']);

        $filtered = $items->filter(function (array $row) use ($q, $type, $companyId, $itemId, $snapshotMode, $shortOnly) {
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
            if ($shortOnly) {
                $std2    = (float) ($row['std_day_2'] ?? 0);
                $whStock = (float) ($snapshotMode === '07'
                    ? ($row['downstream']['warehouse_07'] ?? 0)
                    : ($row['downstream']['warehouse_live'] ?? 0));
                if (!($std2 > 0 && round($whStock - $std2, 2) < 0)) {
                    return false;
                }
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
     * Penelusuran Total Sebaran Material ke seluruh Rantai BOM (multi-level, kronologis, anti-double-count):
     * 1. Gudang Asal (Gudang RM / Gudang Komponen / Gudang [Proses Pembuat])
     * 2. WIP di [Proses] (Live & rekonstruksi 07:00 terpisah, dapat dibuka per No Lot)
     * 3. Gudang [Proses] Komponen (saldo gudang komponen & FG/KOMPONEN hilir)
     * 4. Gudang [Proses] FG (saldo gudang produk akhir FG sebelum Delivery)
     *
     * Untuk BOM Multi-Output (MO-/CB- dengan is_trigger = true), kontribusi diambil nilai maksimum antar
     * sibling output agar 1 lembar/coil yang menghasilkan 2 part sekaligus tidak terhitung ganda.
     *
     * @param  Collection<int, Item>  $itemsById
     * @param  Collection<int, Collection<int, Bom>>  $bomsByInputId
     * @param  Collection<int, Collection<int, Bom>>  $bomsByOutputId
     * @param  array<int, array{live: float, s07: float}>  $stockBaseMap
     * @param  array<int, array<int, array<string, mixed>>>  $matInMachineDetailsByItem
     * @return array<string, mixed>
     */
    private function buildDownstreamDistribution(
        Item $rootItem,
        Collection $itemsById,
        Collection $bomsByInputId,
        Collection $bomsByOutputId,
        array $stockBaseMap,
        array $matInMachineDetailsByItem
    ): array {
        $roundBomQty = fn (float $raw): float => abs($raw - round($raw)) < 0.001
            ? round($raw)
            : round($raw, 2);

        $rootUom       = (string) ($rootItem->uom ?: 'PCS');
        $warehouseLive = $roundBomQty((float) ($stockBaseMap[$rootItem->id]['live'] ?? 0.0));
        $warehouse07   = $roundBomQty((float) ($stockBaseMap[$rootItem->id]['s07'] ?? 0.0));

        // Penamaan Gudang Asal otomatis berdasarkan tipe item & proses BOM pembuatnya
        $rootWarehouseLabel = $this->resolveRootWarehouseLabel($rootItem, $bomsByOutputId);

        $trace = [];
        $trace[] = [
            'key'           => 'wh-' . $rootItem->id,
            'is_wip_group'  => false,
            'stage'         => 'warehouse',
            'stage_label'   => $rootWarehouseLabel,
            'level'         => 0,
            'item_id'       => $rootItem->id,
            'part_no'       => $rootItem->part_no ?: '-',
            'part_name'     => $rootItem->part_name,
            'item_type'     => $rootItem->type,
            'item_uom'      => $rootUom,
            'process_path'  => 'Gudang Asal',
            'ratio_mult'    => 1.0,
            'ratio_text'    => $this->formatCumulativeRatio(1.0, '1', $rootUom),
            'node_qty_live' => $warehouseLive,
            'node_qty_07'   => $warehouse07,
            'contrib_live'  => $warehouseLive,
            'contrib_07'    => $warehouse07,
            'lot_count'     => 0,
            'lots'          => [],
            'is_mo_shared'  => false,
        ];

        $buildWipGroupRows = function (
            int $nodeItemId,
            float $cumMult,
            ?string $cumDisplay,
            int $level,
            array $procPath,
            bool $isMoShared
        ) use (
            $rootItem,
            $rootUom,
            $itemsById,
            $matInMachineDetailsByItem,
            $roundBomQty
        ): array {
            $details = $matInMachineDetailsByItem[$nodeItemId] ?? [];
            if (empty($details)) {
                return ['mach_live' => 0.0, 'mach_07' => 0.0, 'rows' => []];
            }

            $byProcess = [];
            foreach ($details as $md) {
                $pName = trim((string) ($md['process_name'] ?? '-'));
                $byProcess[$pName][] = $md;
            }

            $nodeItem      = $itemsById->get($nodeItemId);
            $nodeUom       = $nodeItem ? (string) $nodeItem->uom : $rootUom;
            $machTotalLive = 0.0;
            $machTotal07   = 0.0;
            $rows          = [];

            foreach ($byProcess as $procName => $procLots) {
                $lots             = [];
                $sumContribLive   = 0.0;
                $sumContrib07     = 0.0;
                $sumTargetQtyLive = 0.0;
                $sumTargetQty07   = 0.0;
                $uoms             = [];
                $ratios           = [];
                $targetNames      = [];

                foreach ($procLots as $md) {
                    $lotMatQtyLive  = (float) ($md['qty_live'] ?? 0);
                    $lotMatQty07    = (float) ($md['qty_07'] ?? 0);
                    $lotContribLive = $roundBomQty($lotMatQtyLive * $cumMult);
                    $lotContrib07   = $roundBomQty($lotMatQty07 * $cumMult);

                    if ($lotContribLive <= 0 && $lotContrib07 <= 0) {
                        continue;
                    }

                    $lotUsage         = (float) ($md['usage'] ?? 1.0);
                    $lotUsageDisp     = isset($md['usage_disp']) ? (string) $md['usage_disp'] : null;
                    $lotTargetQtyLive = (float) ($md['target_qty_live'] ?? 0);
                    $lotTargetQty07   = (float) ($md['target_qty_07'] ?? 0);
                    $lotTargetUom     = (string) ($md['target_uom'] ?? $nodeUom);

                    if (empty($md['is_multi_out']) && ($lotTargetQtyLive > 0 || $lotTargetQty07 > 0)) {
                        $lotCumMult   = $cumMult * ($lotUsage > 0 ? $lotUsage : 1.0);
                        $lotCumDisp   = $this->combineRatioDisplay($cumDisplay, $lotUsage > 0 ? $lotUsage : 1.0, $lotUsageDisp);
                        $lotRatioText = $this->formatCumulativeRatio($lotCumMult, $lotCumDisp, $rootUom);
                    } else {
                        $lotTargetQtyLive = $roundBomQty($lotMatQtyLive);
                        $lotTargetQty07   = $roundBomQty($lotMatQty07);
                        $lotTargetUom     = $nodeUom;
                        $lotRatioText     = $this->formatCumulativeRatio($cumMult, $cumDisplay, $rootUom);
                    }

                    $tName = trim((string) ($md['target_name'] ?? '-'));
                    if ($tName !== '' && !in_array($tName, $targetNames, true)) {
                        $targetNames[] = $tName;
                    }
                    if (!in_array($lotTargetUom, $uoms, true)) {
                        $uoms[] = $lotTargetUom;
                    }
                    if (!in_array($lotRatioText, $ratios, true)) {
                        $ratios[] = $lotRatioText;
                    }

                    $sumContribLive   = round($sumContribLive + $lotContribLive, 2);
                    $sumContrib07     = round($sumContrib07 + $lotContrib07, 2);
                    $sumTargetQtyLive = round($sumTargetQtyLive + $lotTargetQtyLive, 2);
                    $sumTargetQty07   = round($sumTargetQty07 + $lotTargetQty07, 2);

                    $lots[] = [
                        'lot_number'    => (string) ($md['lot_number'] ?? '-'),
                        'part_no'       => (string) ($md['target_no'] ?? '-'),
                        'part_name'     => $tName,
                        'process_name'  => $procName,
                        'role'          => (string) ($md['role'] ?? 'Trigger'),
                        'ratio_text'    => $lotRatioText,
                        'node_qty_live' => $roundBomQty($lotTargetQtyLive),
                        'node_qty_07'   => $roundBomQty($lotTargetQty07),
                        'item_uom'      => $lotTargetUom,
                        'contrib_live'  => $lotContribLive,
                        'contrib_07'    => $lotContrib07,
                    ];
                }

                if (empty($lots)) {
                    continue;
                }

                $sumContribLive   = $roundBomQty($sumContribLive);
                $sumContrib07     = $roundBomQty($sumContrib07);
                $sumTargetQtyLive = $roundBomQty($sumTargetQtyLive);
                $sumTargetQty07   = $roundBomQty($sumTargetQty07);
                $machTotalLive    = round($machTotalLive + $sumContribLive, 2);
                $machTotal07      = round($machTotal07 + $sumContrib07, 2);
                $fullPath         = array_merge($procPath, [$procName]);
                $procNice         = $this->formatProcessLabel($procName);

                $rows[] = [
                    'key'           => 'wip-' . $rootItem->id . '-' . $level . '-' . $nodeItemId . '-' . md5($procName),
                    'is_wip_group'  => true,
                    'stage'         => 'machine',
                    'stage_label'   => $procNice !== '-' ? ('WIP di ' . $procNice) : 'WIP di Mesin',
                    'level'         => $level,
                    'item_id'       => $nodeItemId,
                    'part_no'       => count($lots) . ' LOT',
                    'part_name'     => !empty($targetNames) ? implode(', ', $targetNames) : ($nodeItem?->part_name ?? '-'),
                    'item_type'     => 'WIP',
                    'item_uom'      => count($uoms) === 1 ? $uoms[0] : '',
                    'process_path'  => implode(' / ', $fullPath),
                    'ratio_mult'    => $cumMult,
                    'ratio_text'    => count($ratios) === 1 ? $ratios[0] : 'Beragam',
                    'node_qty_live' => count($uoms) === 1 ? $sumTargetQtyLive : null,
                    'node_qty_07'   => count($uoms) === 1 ? $sumTargetQty07 : null,
                    'contrib_live'  => $sumContribLive,
                    'contrib_07'    => $sumContrib07,
                    'lot_count'     => count($lots),
                    'lots'          => $lots,
                    'is_mo_shared'  => $isMoShared,
                ];
            }

            return [
                'mach_live' => $roundBomQty($machTotalLive),
                'mach_07'   => $roundBomQty($machTotal07),
                'rows'      => $rows,
            ];
        };

        // WIP langsung dari item asal (Level 0)
        $rootWip = $buildWipGroupRows((int) $rootItem->id, 1.0, null, 0, [], false);
        $trace   = array_merge($trace, $rootWip['rows']);

        $walk = function (
            int $currId,
            float $cumMult,
            ?string $cumDisplay,
            int $level,
            array $visited,
            array $procPath
        ) use (
            &$walk,
            $rootItem,
            $rootUom,
            $itemsById,
            $bomsByInputId,
            $stockBaseMap,
            $buildWipGroupRows,
            $roundBomQty
        ): array {
            $boms = $bomsByInputId->get($currId);
            if (!$boms || $boms->isEmpty()) {
                return [
                    'mach_live' => 0.0,
                    'mach_07'   => 0.0,
                    'komp_live' => 0.0,
                    'komp_07'   => 0.0,
                    'fg_live'   => 0.0,
                    'fg_07'     => 0.0,
                    'rows'      => [],
                ];
            }

            $machLive = 0.0;
            $mach07   = 0.0;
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
                $rootItem,
                $rootUom,
                $itemsById,
                $stockBaseMap,
                $buildWipGroupRows,
                $cumMult,
                $cumDisplay,
                $level,
                $visited,
                $procPath,
                $roundBomQty
            ): array {
                $outId = (int) $bom->output_item_id;
                $usage = (float) $bom->qty_usage;
                if ($usage <= 0 || in_array($outId, $visited, true)) {
                    return [
                        'mach_live' => 0.0,
                        'mach_07'   => 0.0,
                        'komp_live' => 0.0,
                        'komp_07'   => 0.0,
                        'fg_live'   => 0.0,
                        'fg_07'     => 0.0,
                        'rows'      => [],
                    ];
                }

                $outItem = $itemsById->get($outId);
                if (!$outItem) {
                    return [
                        'mach_live' => 0.0,
                        'mach_07'   => 0.0,
                        'komp_live' => 0.0,
                        'komp_07'   => 0.0,
                        'fg_live'   => 0.0,
                        'fg_07'     => 0.0,
                        'rows'      => [],
                    ];
                }

                $nextMult  = $cumMult * $usage;
                $nextDisp  = $this->combineRatioDisplay($cumDisplay, $usage, $bom->formatted_qty_usage);
                $procName  = trim((string) ($bom->process?->process_name ?? '-'));
                $procNice  = $this->formatProcessLabel($procName);
                $nextPath  = array_merge($procPath, [$procName]);
                $pathLabel = implode(' / ', $nextPath);
                $ratioText = $this->formatCumulativeRatio($nextMult, $nextDisp, $rootUom);

                $nodeLive = $roundBomQty((float) ($stockBaseMap[$outId]['live'] ?? 0.0));
                $node07   = $roundBomQty((float) ($stockBaseMap[$outId]['s07'] ?? 0.0));

                $isFgStage = $outItem->type === 'FG';
                $stageKey  = $isFgStage ? 'fg' : 'komponen';
                $whLabel   = $procNice !== '-'
                    ? ('Gudang ' . $procNice)
                    : ($isFgStage ? 'Gudang FG' : 'Gudang Komponen');

                $contribStockLive = $roundBomQty($nodeLive * $nextMult);
                $contribStock07   = $roundBomQty($node07 * $nextMult);

                $branchRows = [];
                $branchRows[] = [
                    'key'           => 'node-' . $rootItem->id . '-' . $level . '-' . $outId . '-' . $bom->id,
                    'is_wip_group'  => false,
                    'stage'         => $stageKey,
                    'stage_label'   => $whLabel,
                    'level'         => $level,
                    'item_id'       => $outItem->id,
                    'part_no'       => $outItem->part_no ?: '-',
                    'part_name'     => $outItem->part_name,
                    'item_type'     => $outItem->type,
                    'item_uom'      => $outItem->uom,
                    'process_path'  => $pathLabel,
                    'ratio_mult'    => $nextMult,
                    'ratio_text'    => $ratioText,
                    'node_qty_live' => $nodeLive,
                    'node_qty_07'   => $node07,
                    'contrib_live'  => $contribStockLive,
                    'contrib_07'    => $contribStock07,
                    'lot_count'     => 0,
                    'lots'          => [],
                    'is_mo_shared'  => $isMoShared,
                ];

                // WIP berjalan tahap lanjut dari node ini (kronologis sebelum gudang tahap berikutnya)
                $nodeWip    = $buildWipGroupRows($outId, $nextMult, $nextDisp, $level, $nextPath, $isMoShared);
                $branchRows = array_merge($branchRows, $nodeWip['rows']);

                $sub = $walk($outId, $nextMult, $nextDisp, $level + 1, array_merge($visited, [$outId]), $nextPath);

                $mLive = round($nodeWip['mach_live'] + $sub['mach_live'], 2);
                $m07   = round($nodeWip['mach_07'] + $sub['mach_07'], 2);
                $kLive = round(($isFgStage ? 0.0 : $contribStockLive) + $sub['komp_live'], 2);
                $k07   = round(($isFgStage ? 0.0 : $contribStock07) + $sub['komp_07'], 2);
                $fLive = round(($isFgStage ? $contribStockLive : 0.0) + $sub['fg_live'], 2);
                $f07   = round(($isFgStage ? $contribStock07 : 0.0) + $sub['fg_07'], 2);

                return [
                    'mach_live' => $mLive,
                    'mach_07'   => $m07,
                    'komp_live' => $kLive,
                    'komp_07'   => $k07,
                    'fg_live'   => $fLive,
                    'fg_07'     => $f07,
                    'rows'      => array_merge($branchRows, $sub['rows']),
                ];
            };

            foreach ($regular as $bom) {
                $res = $evalBranch($bom, false);
                $machLive += $res['mach_live'];
                $mach07   += $res['mach_07'];
                $kompLive += $res['komp_live'];
                $komp07   += $res['komp_07'];
                $fgLive   += $res['fg_live'];
                $fg07     += $res['fg_07'];
                $rows      = array_merge($rows, $res['rows']);
            }

            foreach ($moBuckets as $groupBoms) {
                $best      = null;
                $bestLive  = -1.0;
                $best07    = -1.0;

                foreach ($groupBoms as $bom) {
                    $res     = $evalBranch($bom, true);
                    $sumLive = $res['mach_live'] + $res['komp_live'] + $res['fg_live'];
                    $sum07   = $res['mach_07'] + $res['komp_07'] + $res['fg_07'];
                    if ($best === null || $sumLive > $bestLive || (abs($sumLive - $bestLive) < 0.0001 && $sum07 > $best07)) {
                        $best     = $res;
                        $bestLive = $sumLive;
                        $best07   = $sum07;
                    }
                }

                if ($best !== null) {
                    $machLive += $best['mach_live'];
                    $mach07   += $best['mach_07'];
                    $kompLive += $best['komp_live'];
                    $komp07   += $best['komp_07'];
                    $fgLive   += $best['fg_live'];
                    $fg07     += $best['fg_07'];
                    $rows      = array_merge($rows, $best['rows']);
                }
            }

            return [
                'mach_live' => $roundBomQty($machLive),
                'mach_07'   => $roundBomQty($mach07),
                'komp_live' => $roundBomQty($kompLive),
                'komp_07'   => $roundBomQty($komp07),
                'fg_live'   => $roundBomQty($fgLive),
                'fg_07'     => $roundBomQty($fg07),
                'rows'      => $rows,
            ];
        };

        $down = $walk((int) $rootItem->id, 1.0, null, 1, [(int) $rootItem->id], []);

        $wLive = $warehouseLive;
        $w07   = $warehouse07;
        $mLive = $roundBomQty($rootWip['mach_live'] + $down['mach_live']);
        $m07   = $roundBomQty($rootWip['mach_07'] + $down['mach_07']);
        $kLive = $roundBomQty($down['komp_live']);
        $k07   = $roundBomQty($down['komp_07']);
        $fLive = $roundBomQty($down['fg_live']);
        $f07   = $roundBomQty($down['fg_07']);

        $allTrace = array_merge($trace, $down['rows']);

        return [
            'warehouse_label' => $rootWarehouseLabel,
            'warehouse_live'  => $wLive,
            'warehouse_07'    => $w07,
            'machine_live'    => $mLive,
            'machine_07'      => $m07,
            'komponen_live'   => $kLive,
            'komponen_07'     => $k07,
            'fg_live'         => $fLive,
            'fg_07'           => $f07,
            'total_live'      => $roundBomQty($wLive + $mLive + $kLive + $fLive),
            'total_07'        => $roundBomQty($w07 + $m07 + $k07 + $f07),
            'has_downstream'  => !empty($down['rows']),
            'trace'           => $allTrace,
        ];
    }

    /**
     * Tentukan nama Gudang Asal baris 1 secara otomatis:
     * - RM -> Gudang RM
     * - KOMPONEN Internal ber-BOM pembuat -> Gudang [Nama Proses Pembuat] (mis. Gudang Stamping)
     * - KOMPONEN Supplier / tanpa BOM pembuat -> Gudang Komponen
     *
     * @param  Collection<int, Collection<int, Bom>>  $bomsByOutputId
     */
    private function resolveRootWarehouseLabel(Item $item, Collection $bomsByOutputId): string
    {
        if ($item->type === 'RM') {
            return 'Gudang RM';
        }

        $producingBoms = $bomsByOutputId->get($item->id);
        if ($producingBoms && $producingBoms->isNotEmpty()) {
            $firstProc = trim((string) ($producingBoms->first()?->process?->process_name ?? ''));
            $nice      = $this->formatProcessLabel($firstProc);
            if ($nice !== '' && $nice !== '-') {
                return 'Gudang ' . $nice;
            }
        }

        return 'Gudang Komponen';
    }

    private function formatProcessLabel(string $raw): string
    {
        $trimmed = trim((string) preg_replace('/\s+/', ' ', $raw));
        if ($trimmed === '' || $trimmed === '-') {
            return '-';
        }

        $keepUpper = ['CNC', 'QC', 'EDM', 'HT', 'ED', 'NC', 'WIP', 'FG', 'RM', 'MIG', 'TIG', 'CO2'];
        $words     = explode(' ', $trimmed);
        $formatted = array_map(function (string $w) use ($keepUpper): string {
            $up = mb_strtoupper($w, 'UTF-8');
            if (in_array($up, $keepUpper, true)) {
                return $up;
            }
            return mb_convert_case($w, MB_CASE_TITLE, 'UTF-8');
        }, $words);

        return implode(' ', $formatted);
    }

    private function combineRatioDisplay(?string $prevDisplay, float $stepUsage, ?string $stepDisplay): ?string
    {
        if ($prevDisplay === null) {
            return ($stepDisplay !== null && trim($stepDisplay) !== '') ? trim($stepDisplay) : null;
        }

        // Langkah lanjutan 1:1 mewarisi persis tampilan rasio awal dari input BOM (mis. 1/13 atau 2.5)
        if (abs($stepUsage - 1.0) < 0.0001) {
            return trim($prevDisplay);
        }

        // Pecahan A/B dikalikan bilangan bulat >= 2 direduksi dengan FPB
        if (preg_match('/^\s*(\d+)\s*\/\s*(\d+)\s*$/', $prevDisplay, $m)) {
            $num = (int) $m[1];
            $den = (int) $m[2];
            if ($den > 0 && abs($stepUsage - round($stepUsage)) < 0.0001 && round($stepUsage) >= 1) {
                $newNum = $num * (int) round($stepUsage);
                $g      = $this->gcdInt($newNum, $den);
                $newNum = intdiv($newNum, $g);
                $newDen = intdiv($den, $g);
                return $newDen === 1 ? (string) $newNum : ($newNum . '/' . $newDen);
            }
        }

        return null;
    }

    private function formatCumulativeRatio(float $mult, ?string $inheritedDisplay, string $rootUom): string
    {
        $uomClean = trim($rootUom);
        $suffix   = $uomClean !== '' ? (' ' . $uomClean) : '';

        if ($inheritedDisplay !== null && trim($inheritedDisplay) !== '') {
            return trim($inheritedDisplay) . $suffix;
        }

        if ($mult <= 0) {
            return '0' . $suffix;
        }

        $weightVolUoms = ['KG', 'LTR', 'L', 'G', 'GR', 'GRAM', 'ML'];
        $isWeightVol   = in_array(mb_strtoupper($uomClean, 'UTF-8'), $weightVolUoms, true);

        if (!$isWeightVol && $mult < 1.0) {
            $inv     = 1.0 / $mult;
            $nearest = round($inv);
            if (abs($inv - $nearest) < 0.005 && $nearest >= 2) {
                return '1/' . (int) $nearest . $suffix;
            }
        }

        $decimals = $isWeightVol ? 4 : 3;
        $clean    = rtrim(rtrim(number_format($mult, $decimals, '.', ''), '0'), '.');
        return $clean . $suffix;
    }

    private function gcdInt(int $a, int $b): int
    {
        $a = abs($a);
        $b = abs($b);
        while ($b !== 0) {
            $t = $b;
            $b = $a % $b;
            $a = $t;
        }
        return $a > 0 ? $a : 1;
    }

    private function resolveBomContext(
        int $materialItemId,
        int $targetItemId,
        Collection $allBoms,
        ?string $bomGroup = null,
        ?int $processId = null
    ): array {
        $index          = Bom::buildLookupIndex($allBoms);
        $bomGroupClean  = trim((string) ($bomGroup ?? ''));
        $triggerBom     = null;
        $matchedByGroup = false;

        if ($bomGroupClean !== '') {
            $entry      = $index['by_group_in_out'][$bomGroupClean . '|' . $materialItemId . '|' . $targetItemId] ?? null;
            $triggerBom = $entry ? ($entry['trigger'] ?? $entry['any']) : null;
            if ($triggerBom !== null) {
                $matchedByGroup = true;
            }
        }

        if (!$triggerBom && $processId !== null) {
            $triggerBom = $index['by_proc_in_out'][$processId . '|' . $materialItemId . '|' . $targetItemId]['trigger'] ?? null;
        }

        if (!$triggerBom) {
            $entry      = $index['by_in_out'][$materialItemId . '|' . $targetItemId] ?? null;
            $triggerBom = $entry ? ($entry['trigger'] ?? $entry['any']) : null;
        }

        if (!$triggerBom) {
            return [
                'trigger'    => null,
                'companions' => collect(),
            ];
        }

        $groupKey = $matchedByGroup ? $bomGroupClean : trim((string) ($triggerBom->bom_group ?? ''));
        if ($groupKey !== '') {
            $groupRows = $index['by_group'][$groupKey] ?? [];
        } else {
            $candidates = $index['by_proc_out'][(int) $triggerBom->process_id . '|' . (int) $triggerBom->output_item_id] ?? [];
            $groupRows  = array_values(array_filter(
                $candidates,
                fn (Bom $r) => trim((string) ($r->bom_group ?? '')) === ''
            ));
        }

        $companions = [];
        foreach ($groupRows as $row) {
            if ((int) $row->output_item_id === $targetItemId && !(bool) $row->is_trigger) {
                $companions[] = $row;
            }
        }

        return [
            'trigger'    => $triggerBom,
            'companions' => collect($companions),
        ];
    }
}