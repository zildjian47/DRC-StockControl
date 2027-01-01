<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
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
use App\Services\ActivityRecapService;
use App\Services\ExcelExportService;
use App\Services\PdfExportService;
use App\Services\StockSnapshotService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ExportController extends Controller
{
    use ResolvesHistoryPeriod;

    public function __construct(
        private readonly ExcelExportService $excel,
        private readonly PdfExportService $pdf,
        private readonly StockSnapshotService $snapshot,
        private readonly ActivityRecapService $activityRecap
    ) {
    }

    /**
     * 1. Export Dashboard (Prioritas Stock 07:00 / Stock 07:00 / Detail Stock) & Inventory Stock — .xlsx & .pdf
     */
    public function stock(Request $request)
    {
        $format       = strtolower((string) $request->query('format', 'xlsx'));
        $snapshotMode = (string) $request->query('snapshot_mode', 'now') === '07' ? '07' : 'now';
        $priorityOnly = $request->boolean('priority_only');
        $shortOnly    = $request->boolean('short_only');
        $chartView    = (string) $request->query('chart_view', 'grouped') === 'stacked' ? 'stacked' : 'grouped';
        $scaleMode    = (string) $request->query('scale_mode', 'qty') === 'days' ? 'days' : 'qty';
        $group        = trim((string) $request->query('group', ''));
        $source       = trim((string) $request->query('source', ''));

        if ($source === '') {
            if ($priorityOnly) {
                $source = 'dashboard_priority';
            } elseif ($snapshotMode === '07') {
                $source = 'dashboard_stock_07';
            } else {
                $source = 'inventory_stock';
            }
        }

        [$filePrefix, $sourceLabel, $docTitle] = match ($source) {
            'dashboard_priority'     => [
                'DRC_Dashboard-PrioritasStock07',
                'Dashboard — Prioritas Stock 07:00',
                'Laporan Prioritas Stock 07:00 (Kritis & Rendah)',
            ],
            'dashboard_stock_07'     => [
                'DRC_Dashboard-Stock07',
                'Dashboard — Stock 07:00',
                'Laporan Posisi Stock 07:00 (Dashboard)',
            ],
            'dashboard_detail_stock' => [
                'DRC_Dashboard-DetailStock',
                'Dashboard — Detail Stock (Kesiapan Produk)',
                'Laporan Detail Stock (Kesiapan Produk)',
            ],
            default                  => [
                'DRC_InventoryStock',
                'Inventory Stock',
                'Laporan Posisi Inventory Stock Gudang',
            ],
        };

        $built    = $this->snapshot->buildAll();
        $filtered = $this->snapshot->applyFilters($built['items'], [
            'q'             => $request->query('q', ''),
            'type'          => $request->query('type', ''),
            'group'         => $group,
            'company_type'  => $request->query('company_type', ''),
            'company_id'    => $request->query('company_id', ''),
            'status'        => $request->query('status', ''),
            'material_id'   => $request->query('material_id', ''),
            'snapshot_mode' => $snapshotMode,
            'priority_only' => $priorityOnly,
            'short_only'    => $shortOnly,
        ]);

        // Urutkan Detail Stock sama persis dengan Dashboard (stok/hari terendah di atas)
        if ($source === 'dashboard_detail_stock') {
            $is07   = $snapshotMode === '07';
            $isDays = $scaleMode === 'days';

            $filtered = $filtered->sort(function (array $a, array $b) use ($is07, $isDays): int {
                $sA = (float) ($is07 ? ($a['stock_07'] ?? 0) : ($a['current_stock'] ?? 0));
                $sB = (float) ($is07 ? ($b['stock_07'] ?? 0) : ($b['current_stock'] ?? 0));
                if ($isDays) {
                    $d1A = (float) ($a['std_day_1'] ?? 0);
                    $d1B = (float) ($b['std_day_1'] ?? 0);
                    if ($d1A > 0 && $d1B <= 0) {
                        return -1;
                    }
                    if ($d1A <= 0 && $d1B > 0) {
                        return 1;
                    }
                    if ($d1A > 0 && $d1B > 0) {
                        $rA = round($sA / $d1A, 4);
                        $rB = round($sB / $d1B, 4);
                        if (abs($rA - $rB) > 0.0001) {
                            return $rA <=> $rB;
                        }
                    }
                }
                if (abs($sA - $sB) > 0.0001) {
                    return $sA <=> $sB;
                }
                return ((float) ($a['std_day_1'] ?? 0)) <=> ((float) ($b['std_day_1'] ?? 0));
            })->values();
        }

        $filterParts = [];
        if ($priorityOnly) {
            $filterParts[] = 'Prioritas Stock 07:00 (Empty / Very Low / Low)';
        } else {
            $filterParts[] = $snapshotMode === '07'
                ? 'Mode: Stock 07:00 (' . $built['cutoff_label'] . ')'
                : 'Mode: Stock Saat Ini (Live)';
        }

        if ($request->filled('q')) {
            $filterParts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }
        if ($request->filled('type')) {
            $filterParts[] = 'Tipe: ' . $request->query('type');
        }
        if ($group !== '' && $group !== 'ALL') {
            $groupLabels = [
                'TARGET_PROD'  => 'FG + FG/KOMPONEN',
                'FG_FGK'       => 'FG + FG/KOMPONEN',
                'MATERIAL'     => 'Material (RM + KOMPONEN + FG/KOMPONEN)',
                'RM_KOMP'      => 'RM & Komponen (Real Stock)',
                'ALL_PROD'     => 'FG + FG/KOMPONEN + KOMPONEN (BOM)',
                'KOMPONEN_BOM' => 'KOMPONEN (BOM)',
            ];
            $filterParts[] = 'Kelompok: ' . ($groupLabels[$group] ?? $group);
        }
        if ($request->filled('company_type')) {
            $filterParts[] = 'Kategori Perusahaan: ' . $request->query('company_type');
        }
        if ($request->filled('company_id') && is_numeric($request->query('company_id'))) {
            $comp = Company::find((int) $request->query('company_id'));
            if ($comp) {
                $filterParts[] = 'Perusahaan: ' . $comp->company_code . ' — ' . $comp->company_name;
            }
        }
        if ($request->filled('status')) {
            $filterParts[] = 'Status Stok: ' . $request->query('status');
        }
        if ($request->filled('material_id') && is_numeric($request->query('material_id'))) {
            $mat = Item::find((int) $request->query('material_id'));
            if ($mat) {
                $filterParts[] = 'Material Pembentuk: ' . $mat->part_name;
            }
        }
        if ($shortOnly) {
            $filterParts[] = 'Filter: Khusus Kurang (< Target 2 Hr)';
        }
        if ($source === 'dashboard_detail_stock') {
            $filterParts[] = 'Tampilan: ' . ($chartView === 'stacked' ? 'Potensi' : 'Per Item');
            $filterParts[] = 'Skala Grafik: ' . ($scaleMode === 'days' ? 'Hari (Hr)' : 'Qty');
        }

        $filterSummary = $this->buildFilterSummary($filterParts);
        $stamp         = Carbon::now()->format('d-m-Y_Hi');

        if ($format === 'pdf' && $source === 'dashboard_detail_stock') {
            $is07        = $snapshotMode === '07';
            $isDays      = $scaleMode === 'days';
            $isStacked   = $chartView === 'stacked';
            $maxScaleVal = 0.0;
            $sumFg       = 0.0;
            $sumWip      = 0.0;
            $sumPot      = 0.0;
            $sumPipe     = 0.0;
            $shortCount  = 0;

            foreach ($filtered as $r) {
                $fg   = (float) ($is07 ? ($r['stock_07'] ?? 0) : ($r['current_stock'] ?? 0));
                $wip  = (float) ($is07 ? ($r['wip_07'] ?? $r['wip_active'] ?? 0) : ($r['wip_active'] ?? 0));
                $pot  = (float) ($is07 ? ($r['pot_max_07'] ?? $r['pot_max'] ?? 0) : ($r['pot_max'] ?? 0));
                $std1 = (float) ($r['std_day_1'] ?? 0);
                $std2 = (float) ($r['std_day_2'] ?? 0);
                $pipe = round($fg + $wip + $pot, 2);

                $sumFg   = round($sumFg + $fg, 2);
                $sumWip  = round($sumWip + $wip, 2);
                $sumPot  = round($sumPot + $pot, 2);
                $sumPipe = round($sumPipe + $pipe, 2);

                $isShort = $std2 > 0 && round($fg - $std2, 2) < 0;
                if (!$isShort) {
                    foreach ($r['materials_detail'] ?? [] as $md) {
                        $mStd2  = (float) ($md['std_day_2'] ?? 0);
                        $mStock = (float) ($is07 ? ($md['stock_07'] ?? $md['stock'] ?? 0) : ($md['stock'] ?? 0));
                        if ($mStd2 > 0 && round($mStock - $mStd2, 2) < 0) {
                            $isShort = true;
                            break;
                        }
                    }
                }
                if ($isShort) {
                    $shortCount++;
                }

                if ($isStacked) {
                    if ($isDays) {
                        if ($std1 > 0) {
                            $dPipe = round(($pot / $std1) + ($wip / $std1) + ($fg / $std1), 2);
                            if ($dPipe > $maxScaleVal) {
                                $maxScaleVal = $dPipe;
                            }
                        }
                    } elseif ($pipe > $maxScaleVal) {
                        $maxScaleVal = $pipe;
                    }
                } else {
                    if ($isDays) {
                        $localMax = 0.0;
                        if ($std1 > 0) {
                            $localMax = max($localMax, round($fg / $std1, 2), round($wip / $std1, 2));
                            if ($std2 > 0) {
                                $localMax = max($localMax, 2.0);
                            }
                        }
                        foreach ($r['materials_detail'] ?? [] as $md) {
                            $mStd1  = (float) ($md['std_day_1'] ?? 0);
                            $mStd2  = (float) ($md['std_day_2'] ?? 0);
                            $mStock = (float) ($is07 ? ($md['stock_07'] ?? $md['stock'] ?? 0) : ($md['stock'] ?? 0));
                            if ($mStd1 > 0) {
                                $localMax = max($localMax, round($mStock / $mStd1, 2));
                                if ($mStd2 > 0) {
                                    $localMax = max($localMax, 2.0);
                                }
                            }
                        }
                        if ($localMax > $maxScaleVal) {
                            $maxScaleVal = $localMax;
                        }
                    } else {
                        $localMax = max($fg, $wip, $std2);
                        foreach ($r['materials_detail'] ?? [] as $md) {
                            $mStock   = (float) ($is07 ? ($md['stock_07'] ?? $md['stock'] ?? 0) : ($md['stock'] ?? 0));
                            $mStd2    = (float) ($md['std_day_2'] ?? 0);
                            $localMax = max($localMax, $mStock, $mStd2);
                        }
                        if ($localMax > $maxScaleVal) {
                            $maxScaleVal = $localMax;
                        }
                    }
                }
            }

            $maxScaleVal = $isDays ? max(2.5, $maxScaleVal) : max(1.0, $maxScaleVal);

            return $this->pdf->renderView(
                'exports.pdf.detail-stock',
                [
                    'title'         => $docTitle,
                    'sourceLabel'   => $sourceLabel,
                    'filterSummary' => $filterSummary,
                    'cutoffLabel'   => $built['cutoff_label'],
                    'snapshotMode'  => $snapshotMode,
                    'chartView'     => $chartView,
                    'scaleMode'     => $scaleMode,
                    'items'         => $filtered,
                    'maxScaleVal'   => $maxScaleVal,
                    'summary'       => [
                        'count'          => $filtered->count(),
                        'stock_fg'       => $sumFg,
                        'wip'            => $sumWip,
                        'pot_max'        => $sumPot,
                        'total_pipeline' => $sumPipe,
                        'short_count'    => $shortCount,
                    ],
                    'exportedAt'    => Carbon::now()->format('d M Y, H:i') . ' WIB',
                    'exportedBy'    => $request->user()?->name ?? 'PPIC',
                ],
                "{$filePrefix}_{$stamp}.pdf",
                'a4',
                'landscape'
            );
        }

        if ($format === 'pdf') {
            $summary = [
                'total'     => $filtered->count(),
                'empty'     => $filtered->filter(fn ($r) => ($snapshotMode === '07' ? $r['status_07'] : $r['status_stock']) === 'EMPTY STOCK')->count(),
                'very_low'  => $filtered->filter(fn ($r) => ($snapshotMode === '07' ? $r['status_07'] : $r['status_stock']) === 'VERY LOW')->count(),
                'low'       => $filtered->filter(fn ($r) => ($snapshotMode === '07' ? $r['status_07'] : $r['status_stock']) === 'LOW STOCK')->count(),
                'normal'    => $filtered->filter(fn ($r) => ($snapshotMode === '07' ? $r['status_07'] : $r['status_stock']) === 'NORMAL STOCK')->count(),
                'overstock' => $filtered->filter(fn ($r) => ($snapshotMode === '07' ? $r['status_07'] : $r['status_stock']) === 'OVERSTOCK')->count(),
            ];

            return $this->pdf->renderView(
                'exports.pdf.stock-snapshot',
                [
                    'title'         => $docTitle,
                    'sourceLabel'   => $sourceLabel,
                    'filterSummary' => $filterSummary,
                    'cutoffLabel'   => $built['cutoff_label'],
                    'snapshotMode'  => $snapshotMode,
                    'items'         => $filtered,
                    'summary'       => $summary,
                    'exportedAt'    => Carbon::now()->format('d M Y, H:i') . ' WIB',
                    'exportedBy'    => $request->user()?->name ?? 'PPIC',
                ],
                "{$filePrefix}_{$stamp}.pdf",
                'a4',
                'landscape'
            );
        }

        $is07Excel = $snapshotMode === '07';

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 30],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 13],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Perusahaan', 'type' => 'text', 'width' => 16],
            ['label' => 'Stock 07:00', 'type' => 'number', 'width' => 14],
            ['label' => 'Status 07:00', 'type' => 'center', 'width' => 15],
            ['label' => 'Current Stock', 'type' => 'number', 'width' => 15],
            ['label' => $is07Excel ? 'WIP 07:00' : 'WIP Aktif', 'type' => 'number', 'width' => 13],
            ['label' => 'Potensi Max', 'type' => 'number', 'width' => 13],
            ['label' => 'Std Day 1', 'type' => 'number', 'width' => 12],
            ['label' => 'Std Day 2', 'type' => 'number', 'width' => 12],
            ['label' => 'Std Day 3', 'type' => 'number', 'width' => 12],
            ['label' => 'Ratio (Hr)', 'type' => 'number', 'width' => 12],
            ['label' => 'Status Saat Ini', 'type' => 'center', 'width' => 16],
        ];

        $rows   = [];
        $sumWip = 0.0;
        foreach ($filtered as $idx => $r) {
            $potMaxVal = $is07Excel ? ($r['pot_max_07'] ?? $r['pot_max']) : $r['pot_max'];
            $wipVal    = (float) ($is07Excel ? ($r['wip_07'] ?? $r['wip_active']) : $r['wip_active']);
            $sumWip    = round($sumWip + $wipVal, 2);

            $rows[] = [
                $idx + 1,
                $r['part_no'],
                $r['part_name'],
                $r['type'],
                $r['uom'],
                $r['company_code'],
                $r['stock_07'],
                $r['status_07'],
                $r['current_stock'],
                $wipVal,
                $r['has_bom_inputs'] ? $potMaxVal : '-',
                $r['std_day_1'],
                $r['std_day_2'],
                $r['std_day_3'],
                $is07Excel ? $r['ratio_07'] : $r['ratio_stock'],
                $r['status_stock'],
            ];
        }

        $totals = [
            '',
            'TOTAL',
            $filtered->count() . ' Item',
            '',
            '',
            '',
            round((float) $filtered->sum('stock_07'), 2),
            '',
            round((float) $filtered->sum('current_stock'), 2),
            $sumWip,
            '',
            '',
            '',
            '',
            '',
            '',
        ];

        return $this->excel->downloadSingleSheet(
            "{$filePrefix}_{$stamp}.xlsx",
            $priorityOnly ? 'Prioritas Stock' : 'Posisi Stock',
            $docTitle,
            $filterSummary,
            $columns,
            $rows,
            $totals,
            $sourceLabel
        );
    }

    /**
     * 1B. Export Total Sebaran Material — .xlsx (2 sheet: Rekap Sebaran + Rantai BOM) & .pdf (dengan Grafik)
     */
    public function materialDistribution(Request $request)
    {
        $format       = strtolower((string) $request->query('format', 'xlsx'));
        $snapshotMode = (string) $request->query('snapshot_mode', 'now') === '07' ? '07' : 'now';
        $scaleMode    = (string) $request->query('scale_mode', 'qty') === 'days' ? 'days' : 'qty';
        $shortOnly    = $request->boolean('short_only');
        $type         = trim((string) $request->query('type', ''));
        $companyId    = trim((string) $request->query('company_id', ''));
        $itemId       = trim((string) $request->query('item_id', ''));
        $q            = trim((string) $request->query('q', ''));

        $built    = $this->snapshot->buildAll();
        $filtered = $this->snapshot->applyMaterialDistributionFilters($built['items'], [
            'q'             => $q,
            'type'          => $type,
            'company_id'    => $companyId,
            'item_id'       => $itemId,
            'snapshot_mode' => $snapshotMode,
            'short_only'    => $shortOnly,
        ]);

        $is07   = $snapshotMode === '07';
        $isDays = $scaleMode === 'days';

        if ($isDays) {
            $filtered = $filtered->sort(function (array $a, array $b) use ($is07): int {
                $std1A = (float) ($a['std_day_1'] ?? 0);
                $std1B = (float) ($b['std_day_1'] ?? 0);
                if ($std1A > 0 && $std1B <= 0) {
                    return -1;
                }
                if ($std1A <= 0 && $std1B > 0) {
                    return 1;
                }
                if ($std1A > 0 && $std1B > 0) {
                    $totA = (float) ($is07 ? ($a['downstream']['total_07'] ?? 0) : ($a['downstream']['total_live'] ?? 0));
                    $totB = (float) ($is07 ? ($b['downstream']['total_07'] ?? 0) : ($b['downstream']['total_live'] ?? 0));
                    $dA   = round($totA / $std1A, 4);
                    $dB   = round($totB / $std1B, 4);
                    if (abs($dB - $dA) > 0.0001) {
                        return $dB <=> $dA;
                    }
                }
                return strcmp((string) ($a['part_name'] ?? ''), (string) ($b['part_name'] ?? ''));
            })->values();
        }

        $filterParts = [
            $snapshotMode === '07'
                ? 'Mode: Stock 07:00 (' . $built['cutoff_label'] . ')'
                : 'Mode: Stock Saat Ini (Live)',
        ];
        if ($type !== '') {
            $filterParts[] = 'Tipe: ' . $type;
        } else {
            $filterParts[] = 'Tipe: RM & KOMPONEN';
        }
        if ($companyId !== '' && is_numeric($companyId)) {
            $comp = Company::find((int) $companyId);
            if ($comp) {
                $filterParts[] = 'Perusahaan: ' . $comp->company_code . ' — ' . $comp->company_name;
            }
        }
        if ($itemId !== '' && is_numeric($itemId)) {
            $mat = Item::find((int) $itemId);
            if ($mat) {
                $filterParts[] = 'Material: ' . ($mat->part_no ? $mat->part_no . ' — ' : '') . $mat->part_name;
            }
        }
        if ($shortOnly) {
            $filterParts[] = 'Filter: Khusus Kurang (< Target 2 Hr)';
        }
        if ($format === 'pdf') {
            $filterParts[] = 'Skala Grafik: ' . ($isDays ? 'Hari (Hr)' : 'Qty');
        }
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . $q . '"';
        }

        $filterSummary = $this->buildFilterSummary($filterParts);
        $stamp         = Carbon::now()->format('d-m-Y_Hi');
        $sourceLabel   = 'Dashboard — Total Sebaran Material';
        $docTitle      = 'Laporan Total Sebaran Material';

        if ($format === 'pdf') {
            $maxTotal    = 0.0;
            $maxScaleVal = 0.0;
            $sumWh       = 0.0;
            $sumMach     = 0.0;
            $sumKomp     = 0.0;
            $sumFg       = 0.0;
            $sumAll      = 0.0;

            foreach ($filtered as $r) {
                $ds    = $r['downstream'] ?? [];
                $wh    = (float) ($is07 ? ($ds['warehouse_07'] ?? 0) : ($ds['warehouse_live'] ?? 0));
                $mach  = (float) ($is07 ? ($ds['machine_07'] ?? 0) : ($ds['machine_live'] ?? 0));
                $komp  = (float) ($is07 ? ($ds['komponen_07'] ?? 0) : ($ds['komponen_live'] ?? 0));
                $fg    = (float) ($is07 ? ($ds['fg_07'] ?? 0) : ($ds['fg_live'] ?? 0));
                $total = (float) ($is07 ? ($ds['total_07'] ?? 0) : ($ds['total_live'] ?? 0));
                $std1  = (float) ($r['std_day_1'] ?? 0);

                if ($total > $maxTotal) {
                    $maxTotal = $total;
                }
                if ($isDays) {
                    if ($std1 > 0) {
                        $dTot = round(($wh / $std1) + ($mach / $std1) + ($komp / $std1) + ($fg / $std1), 2);
                        if ($dTot > $maxScaleVal) {
                            $maxScaleVal = $dTot;
                        }
                    }
                } elseif ($total > $maxScaleVal) {
                    $maxScaleVal = $total;
                }

                $sumWh   = round($sumWh + $wh, 2);
                $sumMach = round($sumMach + $mach, 2);
                $sumKomp = round($sumKomp + $komp, 2);
                $sumFg   = round($sumFg + $fg, 2);
                $sumAll  = round($sumAll + $total, 2);
            }

            return $this->pdf->renderView(
                'exports.pdf.material-distribution',
                [
                    'title'         => $docTitle,
                    'sourceLabel'   => $sourceLabel,
                    'filterSummary' => $filterSummary,
                    'cutoffLabel'   => $built['cutoff_label'],
                    'snapshotMode'  => $snapshotMode,
                    'scaleMode'     => $scaleMode,
                    'items'         => $filtered,
                    'maxTotal'      => max(1.0, $maxTotal),
                    'maxScaleVal'   => $isDays ? max(2.5, $maxScaleVal) : max(1.0, $maxScaleVal),
                    'summary'       => [
                        'count'     => $filtered->count(),
                        'warehouse' => $sumWh,
                        'machine'   => $sumMach,
                        'komponen'  => $sumKomp,
                        'fg'        => $sumFg,
                        'total'     => $sumAll,
                    ],
                    'exportedAt'    => Carbon::now()->format('d M Y, H:i') . ' WIB',
                    'exportedBy'    => $request->user()?->name ?? 'PPIC',
                ],
                "DRC_SebaranMaterial_{$stamp}.pdf",
                'a4',
                'landscape'
            );
        }

        $rekapCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Material / Komponen', 'type' => 'text', 'width' => 30],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Perusahaan', 'type' => 'text', 'width' => 15],
            ['label' => 'Gudang Asal', 'type' => 'number', 'width' => 14],
            ['label' => 'Target 2 Hr', 'type' => 'number', 'width' => 14],
            ['label' => 'WIP di Mesin', 'type' => 'number', 'width' => 14],
            ['label' => 'Di Komponen', 'type' => 'number', 'width' => 14],
            ['label' => 'Di FG', 'type' => 'number', 'width' => 14],
            ['label' => 'Total di Pabrik', 'type' => 'number', 'width' => 16],
            ['label' => 'Status Gudang', 'type' => 'center', 'width' => 15],
        ];

        $rekapRows = [];
        $traceRows = [];
        $traceIdx  = 1;
        $sumWh     = 0.0;
        $sumMach   = 0.0;
        $sumKomp   = 0.0;
        $sumFg     = 0.0;
        $sumTotal  = 0.0;

        foreach ($filtered as $idx => $r) {
            $ds    = $r['downstream'] ?? [];
            $wh    = (float) ($is07 ? ($ds['warehouse_07'] ?? 0) : ($ds['warehouse_live'] ?? 0));
            $mach  = (float) ($is07 ? ($ds['machine_07'] ?? 0) : ($ds['machine_live'] ?? 0));
            $komp  = (float) ($is07 ? ($ds['komponen_07'] ?? 0) : ($ds['komponen_live'] ?? 0));
            $fg    = (float) ($is07 ? ($ds['fg_07'] ?? 0) : ($ds['fg_live'] ?? 0));
            $total = (float) ($is07 ? ($ds['total_07'] ?? 0) : ($ds['total_live'] ?? 0));

            $sumWh    = round($sumWh + $wh, 2);
            $sumMach  = round($sumMach + $mach, 2);
            $sumKomp  = round($sumKomp + $komp, 2);
            $sumFg    = round($sumFg + $fg, 2);
            $sumTotal = round($sumTotal + $total, 2);

            $rekapRows[] = [
                $idx + 1,
                $r['part_no'],
                $r['part_name'],
                $r['type'],
                $r['uom'],
                $r['company_code'],
                $wh,
                $r['std_day_2'] > 0 ? $r['std_day_2'] : '-',
                $mach,
                $komp,
                $fg,
                $total,
                $is07 ? $r['status_07'] : $r['status_stock'],
            ];

            foreach ($ds['trace'] ?? [] as $tr) {
                if (!empty($tr['is_wip_group']) && !empty($tr['lots'])) {
                    foreach ($tr['lots'] as $lot) {
                        $lotContrib = (float) ($is07 ? ($lot['contrib_07'] ?? 0) : ($lot['contrib_live'] ?? 0));
                        if ($lotContrib <= 0) {
                            continue;
                        }

                        $traceRows[] = [
                            $traceIdx++,
                            $r['part_no'],
                            $r['part_name'],
                            $r['uom'],
                            $tr['stage_label'] ?? 'WIP di Mesin',
                            'LOT ' . ($lot['lot_number'] ?? '-'),
                            $lot['part_name'] ?? '-',
                            ($tr['process_path'] ?? '-') . ' (' . ($lot['role'] ?? 'Trigger') . ')',
                            (float) ($is07 ? ($lot['node_qty_07'] ?? 0) : ($lot['node_qty_live'] ?? 0)),
                            $lot['item_uom'] ?? '-',
                            $lot['ratio_text'] ?? ('1 ' . $r['uom']),
                            $lotContrib,
                            $r['uom'],
                        ];
                    }
                    continue;
                }

                $trContrib = (float) ($is07 ? ($tr['contrib_07'] ?? 0) : ($tr['contrib_live'] ?? 0));
                if (!empty($tr['is_wip_group']) && $trContrib <= 0) {
                    continue;
                }

                $nq = $is07 ? ($tr['node_qty_07'] ?? null) : ($tr['node_qty_live'] ?? null);
                $traceRows[] = [
                    $traceIdx++,
                    $r['part_no'],
                    $r['part_name'],
                    $r['uom'],
                    $tr['stage_label'] ?? '-',
                    $tr['part_no'] ?? '-',
                    $tr['part_name'] ?? '-',
                    $tr['process_path'] ?? '-',
                    $nq !== null ? (float) $nq : '-',
                    $tr['item_uom'] ?: '-',
                    $tr['ratio_text'] ?? ('1 ' . $r['uom']),
                    $trContrib,
                    $r['uom'],
                ];
            }
        }

        $traceCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Part No Material', 'type' => 'text', 'width' => 17],
            ['label' => 'Material / Komponen', 'type' => 'text', 'width' => 26],
            ['label' => 'UOM Mat', 'type' => 'center', 'width' => 9],
            ['label' => 'Lokasi', 'type' => 'text', 'width' => 20],
            ['label' => 'Part No / No Lot', 'type' => 'text', 'width' => 18],
            ['label' => 'Nama Part / Tujuan', 'type' => 'text', 'width' => 28],
            ['label' => 'Alur Proses', 'type' => 'text', 'width' => 24],
            ['label' => 'Qty Part', 'type' => 'number', 'width' => 13],
            ['label' => 'UOM Part', 'type' => 'center', 'width' => 10],
            ['label' => 'Rasio', 'type' => 'center', 'width' => 14],
            ['label' => 'Jumlah', 'type' => 'number', 'width' => 14],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
        ];

        return $this->excel->downloadMultiSheet("DRC_SebaranMaterial_{$stamp}.xlsx", [
            [
                'sheet_title'    => 'Rekap Sebaran',
                'report_title'   => $docTitle,
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $rekapCols,
                'rows'           => $rekapRows,
                'totals_row'     => ['', 'TOTAL', $filtered->count() . ' Material', '', '', '', $sumWh, '', $sumMach, $sumKomp, $sumFg, $sumTotal, ''],
            ],
            [
                'sheet_title'    => 'Rantai BOM',
                'report_title'   => 'Rincian Rantai BOM Sebaran Material per Proses',
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $traceCols,
                'rows'           => $traceRows,
                'totals_row'     => null,
            ],
        ]);
    }

    /**
     * 1C. Export Dashboard Rekap Aktivitas — .xlsx (3 Sheet: Rekap Bulanan, Mingguan & Harian, Detail Data Scan)
     */
    public function activityRecap(Request $request)
    {
        $data          = $this->activityRecap->build($request->query(), true);
        $meta          = $data['meta'];
        $yearSummary   = $data['year_summary'];
        $months        = $data['months'];
        $dailyRowsSrc  = $data['export_daily_rows'] ?? [];
        $detailRowsSrc = $data['export_detail_rows'] ?? [];
        $detailSum     = $data['export_detail_sum'] ?? ['scans' => 0, 'qty' => 0.0, 'unique_parts' => 0, 'uom_summary_text' => '-'];
        $scopeLabel    = (string) ($data['export_scope_label'] ?? ('Tahun ' . $meta['year']));

        $year          = (int) $meta['year'];
        $selectedMonth = $meta['month'];
        $isMixedUom    = (bool) $meta['is_mixed_uom'];
        $unit          = trim((string) $meta['metric_unit']);
        $qtyColLabel   = $unit !== '' ? "Total Qty ({$unit})" : 'Total Qty';
        $hasLot        = (bool) $meta['has_lot'];
        $extraColLabel = $meta['extra_col_label'];
        $sourceLabel   = 'Dashboard — Rekap Aktivitas (' . $meta['module_label'] . ')';
        $filterSummary = (string) $meta['filter_summary'];
        $stamp         = Carbon::now()->format('d-m-Y_Hi');
        $moduleSlug    = str_replace(' ', '', ucwords(str_replace('_', ' ', (string) $meta['module'])));

        // =====================================================================
        // SHEET 1: REKAP BULANAN (12 BULAN PENUH JANUARI - DESEMBER)
        // =====================================================================
        $monthlyCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Bulan', 'type' => 'text', 'width' => 18],
            ['label' => 'Jumlah Scan', 'type' => 'int', 'width' => 14],
            $isMixedUom
                ? ['label' => 'Rincian Qty per Satuan', 'type' => 'text', 'width' => 32]
                : ['label' => $qtyColLabel, 'type' => 'number', 'width' => 18],
            ['label' => 'Part Unik', 'type' => 'int', 'width' => 12],
        ];

        $monthlyRows = [];
        foreach ($months as $m) {
            $monthlyRows[] = [
                (int) $m['month'],
                $m['full'] . ' ' . $year,
                (int) $m['scans'],
                $isMixedUom ? $m['uom_summary_text'] : (float) ($m['qty'] ?? 0),
                (int) $m['unique_parts'],
            ];
        }

        $monthlyTotals = [
            '',
            'TOTAL ' . $year,
            (int) $yearSummary['scans'],
            $isMixedUom ? $yearSummary['uom_summary_text'] : (float) $yearSummary['qty'],
            (int) $yearSummary['unique_parts'],
        ];

        // =====================================================================
        // SHEET 2: REKAP MINGGUAN & HARIAN
        // =====================================================================
        $dailyCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Bulan', 'type' => 'text', 'width' => 14],
            ['label' => 'Minggu', 'type' => 'center', 'width' => 12],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Hari', 'type' => 'center', 'width' => 8],
            ['label' => 'Jumlah Scan', 'type' => 'int', 'width' => 14],
            $isMixedUom
                ? ['label' => 'Rincian Qty per Satuan', 'type' => 'text', 'width' => 32]
                : ['label' => $qtyColLabel, 'type' => 'number', 'width' => 18],
            ['label' => 'Part Unik', 'type' => 'int', 'width' => 12],
        ];

        $dailyRows      = [];
        $dailyScanTotal = 0;
        $dailyQtyTotal  = 0.0;

        foreach ($dailyRowsSrc as $idx => $d) {
            $dailyScanTotal += (int) $d['scans'];
            if (!$isMixedUom) {
                $dailyQtyTotal = round($dailyQtyTotal + (float) ($d['qty'] ?? 0), 2);
            }

            $dailyRows[] = [
                $idx + 1,
                $d['month_label'],
                $d['week_label'],
                $d['date'],
                $d['day_short'],
                (int) $d['scans'],
                $isMixedUom ? $d['uom_summary_text'] : (float) ($d['qty'] ?? 0),
                (int) $d['unique_parts'],
            ];
        }

        $dailyRefSummary = ($selectedMonth !== null && isset($months[$selectedMonth - 1]))
            ? $months[$selectedMonth - 1]
            : $yearSummary;

        $dailyTotals = !empty($dailyRows) ? [
            '',
            'TOTAL',
            count($dailyRows) . ' Hari Aktif',
            '',
            '',
            $dailyScanTotal,
            $isMixedUom ? ($dailyRefSummary['uom_summary_text'] ?? '-') : $dailyQtyTotal,
            (int) ($dailyRefSummary['unique_parts'] ?? 0),
        ] : null;

        $dailyTitle = $selectedMonth !== null
            ? ('Rekap Mingguan & Harian ' . $meta['module_label'] . ' — ' . $meta['month_label'])
            : ('Rekap Mingguan & Harian ' . $meta['module_label'] . ' — Tahun ' . $year);

        // =====================================================================
        // SHEET 3: DETAIL DATA SCAN (SESUAI LEVEL DRILL-DOWN TERDALAM)
        // =====================================================================
        $detailCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'Perusahaan', 'type' => 'text', 'width' => 16],
        ];
        if ($hasLot) {
            $detailCols[] = ['label' => 'Nomor Lot', 'type' => 'center', 'width' => 14];
        }
        if ($extraColLabel !== null) {
            $detailCols[] = ['label' => $extraColLabel, 'type' => 'text', 'width' => 24];
        }
        $detailCols[] = ['label' => 'Qty', 'type' => 'number', 'width' => 13];
        $detailCols[] = ['label' => 'UOM', 'type' => 'center', 'width' => 9];
        $detailCols[] = ['label' => 'Petugas', 'type' => 'text', 'width' => 18];
        $detailCols[] = ['label' => 'Status Check', 'type' => 'center', 'width' => 14];
        $detailCols[] = ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26];

        $detailRows = [];
        foreach ($detailRowsSrc as $idx => $s) {
            $row = [
                $idx + 1,
                $s['date'],
                $s['time'],
                $s['part_no'],
                $s['part_name'],
                $s['item_type'],
                $s['company_code'],
            ];
            if ($hasLot) {
                $row[] = $s['lot_number'];
            }
            if ($extraColLabel !== null) {
                $row[] = $s['extra_info'];
            }
            $row[] = (float) $s['qty'];
            $row[] = $s['uom'];
            $row[] = $s['user_name'];
            $row[] = $s['qty_check'];
            $row[] = $s['correction_notes'] !== '' ? $s['correction_notes'] : '-';

            $detailRows[] = $row;
        }

        $detailTotals = null;
        if (!empty($detailRows)) {
            $detailTotals = ['', 'TOTAL', (int) $detailSum['scans'] . ' Data', '', '', '', ''];
            if ($hasLot) {
                $detailTotals[] = '';
            }
            if ($extraColLabel !== null) {
                $detailTotals[] = '';
            }
            $detailTotals[] = $isMixedUom ? '-' : (float) $detailSum['qty'];
            $detailTotals[] = $isMixedUom ? 'CAMPURAN' : ($unit !== '' ? $unit : '-');
            $detailTotals[] = $isMixedUom ? ($detailSum['uom_summary_text'] ?? '-') : '';
            $detailTotals[] = '';
            $detailTotals[] = '';
        }

        return $this->excel->downloadMultiSheet("DRC_RekapAktivitas_{$moduleSlug}_{$year}_{$stamp}.xlsx", [
            [
                'sheet_title'    => 'Rekap Bulanan',
                'report_title'   => "Rekap Aktivitas Bulanan {$meta['module_label']} — Tahun {$year}",
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $monthlyCols,
                'rows'           => $monthlyRows,
                'totals_row'     => $monthlyTotals,
            ],
            [
                'sheet_title'    => 'Mingguan & Harian',
                'report_title'   => $dailyTitle,
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $dailyCols,
                'rows'           => $dailyRows,
                'totals_row'     => $dailyTotals,
            ],
            [
                'sheet_title'    => 'Detail Data Scan',
                'report_title'   => "Detail Data Scan {$meta['module_label']} — {$scopeLabel}",
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $detailCols,
                'rows'           => $detailRows,
                'totals_row'     => $detailTotals,
            ],
        ]);
    }

    /**
     * 2. Export Lot Tracer (WIP, Durasi Lot, Petugas Penutup, & Top/End Coil) — .xlsx (preloaded anti-N+1)
     */
    public function lotTracers(Request $request)
    {
        $historyPeriod = $this->resolveHistoryPeriod($request, 'all');

        $query = LotTracer::with(['process', 'materialItem', 'targetItem', 'finishedBy'])
            ->orderByDesc('id');

        // Selaras dengan LotTracerController::index(): Lot ON PROGRESS selalu dimuat penuh;
        // bila parameter period (30d / 90d / month) dikirim, batasi hanya Lot FINISH sesuai periode
        if (in_array($historyPeriod['period'], ['30d', '90d', 'month'], true)) {
            $fromDt = $historyPeriod['from_dt'];
            $toDt   = $historyPeriod['to_dt'];

            $query->where(function ($q) use ($fromDt, $toDt) {
                $q->where('status_lot', 'ON PROGRESS')
                  ->orWhere(function ($finQ) use ($fromDt, $toDt) {
                      $finQ->where('status_lot', 'FINISH');

                      if ($fromDt) {
                          $finQ->where(function ($dtQ) use ($fromDt) {
                              $dtQ->where('finished_at', '>=', $fromDt)
                                  ->orWhere('created_at', '>=', $fromDt);
                          });
                      }
                      if ($toDt) {
                          $finQ->where(function ($dtQ) use ($toDt) {
                              $dtQ->where('finished_at', '<=', $toDt)
                                  ->orWhere(function ($sub) use ($toDt) {
                                      $sub->whereNull('finished_at')
                                          ->where('created_at', '<=', $toDt);
                                  });
                          });
                      }
                  });
            });
        }

        if ($request->filled('status')) {
            $query->where('status_lot', $request->query('status'));
        }
        if ($request->filled('process_id') && is_numeric($request->query('process_id'))) {
            $query->where('process_id', (int) $request->query('process_id'));
        }

        $records = $query->get();

        // Klasifikasi tingkat kelompok Lot sebelum filter agar konsisten dengan halaman Lot Tracer (Multi-Output/Kombinasi)
        $groupMetaByLot = $records
            ->groupBy('lot_number')
            ->map(fn (Collection $rows) => LotTracer::classifyGroup($rows));

        $startDate = $this->normalizeDateYmd((string) $request->query('start_date', ''));
        $endDate   = $this->normalizeDateYmd((string) $request->query('end_date', ''));
        $wipState  = trim((string) $request->query('wip_state', ''));
        $ageGroup  = trim((string) $request->query('age_group', ''));

        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        if ($startDate !== '' || $endDate !== '' || $wipState !== '' || $ageGroup !== '') {
            $records = $records->filter(function ($lt) use ($groupMetaByLot, $startDate, $endDate, $wipState, $ageGroup) {
                $meta = $groupMetaByLot->get($lt->lot_number);
                if (!$meta) {
                    return false;
                }

                $cDate = (string) ($meta['created_date'] ?? '');
                if ($startDate !== '' && ($cDate === '' || $cDate < $startDate)) {
                    return false;
                }
                if ($endDate !== '' && ($cDate === '' || $cDate > $endDate)) {
                    return false;
                }

                $wipCat = (string) ($meta['wip_category'] ?? '');
                if ($wipState === 'ready_zero' && $wipCat !== 'ready_zero') {
                    return false;
                } elseif ($wipState === 'wip_positive' && !in_array($wipCat, ['wip_progress', 'wip_zero_prod'], true)) {
                    return false;
                } elseif ($wipState === 'wip_progress' && $wipCat !== 'wip_progress') {
                    return false;
                } elseif ($wipState === 'wip_zero_prod' && $wipCat !== 'wip_zero_prod') {
                    return false;
                }

                if ($ageGroup === 'overdue') {
                    if (empty($meta['is_overdue'])) {
                        return false;
                    }
                } elseif ($ageGroup === 'normal') {
                    $ageDays = $meta['age_days'] ?? null;
                    if ($ageDays === null || $ageDays > LotTracer::OVERDUE_DAYS) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        // Preload sibling Lot & daftar BOM sebelum filter kata kunci agar komponen pendamping & tipe BOM ikut terindeks (0 N+1)
        LotTracer::preloadForCollection($records);

        $q = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');
        if ($q !== '') {
            $records = $records->filter(function ($lt) use ($q, $groupMetaByLot) {
                $meta     = $groupMetaByLot->get($lt->lot_number);
                $closedBy = ($meta && ($meta['finished_by_name'] ?? '-') !== '-') ? $meta['finished_by_name'] : '';
                $compText = collect($lt->companion_items)
                    ->map(fn ($c) => trim(($c['part_no'] ?? '') . ' ' . ($c['part_name'] ?? '')))
                    ->filter()
                    ->implode(' ');

                $haystack = mb_strtolower(implode(' ', [
                    $lt->lot_number,
                    $lt->bom_group,
                    $this->resolveBomType($lt->bom_group),
                    $lt->process?->process_name ?? '',
                    $lt->materialItem?->part_no ?? '',
                    $lt->materialItem?->part_name ?? '',
                    $compText,
                    $lt->targetItem?->part_no ?? '',
                    $lt->targetItem?->part_name ?? '',
                    $closedBy,
                ]), 'UTF-8');
                return str_contains($haystack, $q);
            })->values();
        }

        if ($request->boolean('coil_only')) {
            $records = $records->filter(fn ($lt) => $lt->is_coil)->values();
        }

        $filterParts = [];
        if ($startDate === '' && $endDate === '' && in_array($historyPeriod['period'], ['30d', '90d', 'month'], true)) {
            $filterParts[] = 'Periode: Aktif + ' . $historyPeriod['label'];
        }
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }
        if ($startDate !== '' || $endDate !== '') {
            $filterParts[] = 'Tgl Dibuat: ' . ($startDate ?: 'Awal') . ' s/d ' . ($endDate ?: 'Sekarang');
        }
        if ($request->filled('status')) {
            $filterParts[] = 'Status Lot: ' . $request->query('status');
        }
        if ($request->filled('process_id') && is_numeric($request->query('process_id'))) {
            $proc = Process::find((int) $request->query('process_id'));
            if ($proc) {
                $filterParts[] = 'Proses: ' . $proc->process_name;
            }
        }
        if ($wipState !== '') {
            $wipLabels = [
                'ready_zero'    => 'WIP = 0 (Siap Tutup)',
                'wip_positive'  => 'WIP > 0 (Semua Masih Ada WIP)',
                'wip_progress'  => 'WIP > 0 · Sedang Berjalan (> 0%)',
                'wip_zero_prod' => 'WIP > 0 · Belum Produksi (0%)',
            ];
            $filterParts[] = 'Kondisi WIP: ' . ($wipLabels[$wipState] ?? $wipState);
        }
        if ($ageGroup !== '') {
            $ageLabels = [
                'normal'  => '≤ ' . LotTracer::OVERDUE_DAYS . ' Hari (Normal)',
                'overdue' => '> ' . LotTracer::OVERDUE_DAYS . ' Hari (Overdue)',
            ];
            $filterParts[] = 'Durasi Lot: ' . ($ageLabels[$ageGroup] ?? $ageGroup);
        }
        if ($request->boolean('coil_only')) {
            $filterParts[] = 'Khusus Material Coil';
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Nomor Lot', 'type' => 'center', 'width' => 14],
            ['label' => 'Status Lot', 'type' => 'center', 'width' => 14],
            ['label' => 'Tgl Dibuat', 'type' => 'center', 'width' => 18],
            ['label' => 'Tgl Close', 'type' => 'center', 'width' => 18],
            ['label' => 'Durasi (Hr)', 'type' => 'int', 'width' => 11],
            ['label' => 'Ditutup Oleh', 'type' => 'text', 'width' => 20],
            ['label' => 'Proses', 'type' => 'text', 'width' => 16],
            ['label' => 'Material (Trigger)', 'type' => 'text', 'width' => 26],
            ['label' => 'UOM Mat', 'type' => 'center', 'width' => 9],
            ['label' => 'Qty Out', 'type' => 'number', 'width' => 11],
            ['label' => 'Qty Return', 'type' => 'number', 'width' => 12],
            ['label' => 'Mat Saat Ini', 'type' => 'number', 'width' => 13],
            ['label' => 'Top/End Coil', 'type' => 'number', 'width' => 14],
            ['label' => 'Target Part No', 'type' => 'text', 'width' => 16],
            ['label' => 'Target Part Name', 'type' => 'text', 'width' => 26],
            ['label' => 'Est Output', 'type' => 'number', 'width' => 12],
            ['label' => 'Act Prod', 'type' => 'number', 'width' => 11],
            ['label' => 'Qty NG', 'type' => 'number', 'width' => 10],
            ['label' => 'Act FG', 'type' => 'number', 'width' => 11],
            ['label' => 'Sisa WIP', 'type' => 'number', 'width' => 11],
            ['label' => 'Komponen Pendamping', 'type' => 'text', 'width' => 34],
        ];

        $rows         = [];
        $sumTopEnd    = 0.0;
        $seenCoilLots = [];

        foreach ($records as $idx => $lt) {
            $meta   = $groupMetaByLot->get($lt->lot_number);
            $topEnd = $lt->top_end_coil;
            if ($topEnd !== null && !isset($seenCoilLots[$lt->lot_number])) {
                $seenCoilLots[$lt->lot_number] = true;
                $sumTopEnd += (float) $topEnd;
            }

            $compStr = collect($lt->companion_items)
                ->map(fn ($c) => $c['part_name'] . ' (Out:' . $c['qty_out'] . ', Ret:' . $c['qty_return'] . ', Sisa:' . $c['qty_saat_ini'] . ' ' . $c['uom'] . ')')
                ->implode('; ');

            $createdExport    = ($meta && $meta['created_at']) ? $meta['created_at']->format('Y-m-d H:i') : '-';
            $finishedExport   = ($meta && $meta['finished_at']) ? $meta['finished_at']->format('Y-m-d H:i') : '-';
            $ageExport        = ($meta && $meta['age_days'] !== null) ? (int) $meta['age_days'] : '-';
            $finishedByExport = ($meta && !empty($meta['finished_by_name'])) ? $meta['finished_by_name'] : '-';

            $rows[] = [
                $idx + 1,
                $lt->lot_number,
                $lt->status_lot,
                $createdExport,
                $finishedExport,
                $ageExport,
                $finishedByExport,
                $lt->process?->process_name ?? '-',
                $lt->materialItem?->part_name ?? '-',
                $lt->materialItem?->uom ?? '-',
                (float) $lt->qty_material_out,
                (float) $lt->qty_material_return,
                (float) $lt->material_saat_ini,
                $topEnd !== null ? (float) $topEnd : '-',
                $lt->targetItem?->part_no ?: '-',
                $lt->targetItem?->part_name ?? '-',
                (float) $lt->target_qty_estimasi,
                (float) $lt->actual_qty_prod,
                (float) $lt->qty_ng,
                (float) $lt->act_fg,
                (float) $lt->qty_wip,
                $compStr !== '' ? $compStr : '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $records->count() . ' Baris', '', '', '', '', '', '', '', '', '', '',
            round($sumTopEnd, 2),
            '', '',
            round((float) $records->sum('target_qty_estimasi'), 2),
            round((float) $records->sum('actual_qty_prod'), 2),
            round((float) $records->sum('qty_ng'), 2),
            round((float) $records->sum(fn ($lt) => $lt->act_fg), 2),
            round((float) $records->sum('qty_wip'), 2),
            '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_LotTracer_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Lot Tracer',
            'Laporan Lot Tracer, WIP, & Top/End Coil',
            $this->buildFilterSummary($filterParts),
            $columns,
            $rows,
            $totals,
            'Lot Tracer'
        );
    }

    /**
     * 3. Export Inbound — .xlsx
     */
    public function inbounds(Request $request)
    {
        $query = Inbound::with(['item.company', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applySimpleItemTxFilters($records, $request);

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'Supplier', 'type' => 'text', 'width' => 18],
            ['label' => 'Qty', 'type' => 'number', 'width' => 12],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Waktu Koreksi', 'type' => 'center', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->item?->part_no ?: '-',
                $r->item?->part_name ?? '-',
                $r->item?->type ?? '-',
                $r->item?->company?->company_code ?? '-',
                (float) $r->qty,
                $r->item?->uom ?? '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->corrected_at ? Carbon::parse($r->corrected_at)->format('Y-m-d H:i') : '-',
                $r->correction_notes ?: '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $records->count() . ' Data', '', '', '', '',
            round((float) $records->sum('qty'), 2),
            '', '', '', '', '', '', '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_Inbound_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Inbound',
            'Laporan Transaksi Inbound (Penerimaan Barang)',
            $this->buildTxFilterSummary($request),
            $columns,
            $rows,
            $totals,
            'Inbound'
        );
    }

    /**
     * 4. Export Material Out — .xlsx
     */
    public function materialOuts(Request $request)
    {
        $query = MaterialOut::with(['materialItem', 'targetItem', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applyMaterialLotTxFilters($records, $request);

        $extraParts = [];
        if ($request->filled('bom_type')) {
            $extraParts[] = 'Tipe BOM: ' . $request->query('bom_type');
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Nomor Lot', 'type' => 'center', 'width' => 13],
            ['label' => 'BOM Group', 'type' => 'center', 'width' => 15],
            ['label' => 'Tipe BOM', 'type' => 'center', 'width' => 14],
            ['label' => 'Material Part No', 'type' => 'text', 'width' => 16],
            ['label' => 'Material Name', 'type' => 'text', 'width' => 26],
            ['label' => 'Qty Out', 'type' => 'number', 'width' => 12],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Target Part No', 'type' => 'text', 'width' => 16],
            ['label' => 'Target Name', 'type' => 'text', 'width' => 26],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->lot_number,
                $r->bom_group ?: '-',
                $this->resolveBomType($r->bom_group),
                $r->materialItem?->part_no ?: '-',
                $r->materialItem?->part_name ?? '-',
                (float) $r->qty,
                $r->materialItem?->uom ?? '-',
                $r->targetItem?->part_no ?: '-',
                $r->targetItem?->part_name ?? '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->correction_notes ?: '-',
            ];
        }

        $uniqueLotQty = $records->groupBy('lot_number')->sum(fn ($grp) => (float) $grp->first()->qty);

        $totals = [
            '', 'TOTAL', $records->count() . ' Baris', '', '', '', '', 'Total Fisik Lot Unik:',
            round((float) $uniqueLotQty, 2),
            '', '', '', '', '', '', '', '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_MaterialOut_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Material Out',
            'Laporan Transaksi Material Out',
            $this->buildTxFilterSummary($request, $extraParts),
            $columns,
            $rows,
            $totals,
            'Material Out'
        );
    }

    /**
     * 5. Export Material Return — .xlsx
     */
    public function materialReturns(Request $request)
    {
        $query = MaterialReturn::with(['materialItem', 'targetItem', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applyMaterialLotTxFilters($records, $request);

        $extraParts = [];
        if ($request->filled('bom_type')) {
            $extraParts[] = 'Tipe BOM: ' . $request->query('bom_type');
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Batch Retur', 'type' => 'center', 'width' => 16],
            ['label' => 'Nomor Lot', 'type' => 'center', 'width' => 13],
            ['label' => 'Tipe BOM', 'type' => 'center', 'width' => 14],
            ['label' => 'Material Part No', 'type' => 'text', 'width' => 16],
            ['label' => 'Material Name', 'type' => 'text', 'width' => 26],
            ['label' => 'Qty Return', 'type' => 'number', 'width' => 12],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Target Part No', 'type' => 'text', 'width' => 16],
            ['label' => 'Target Name', 'type' => 'text', 'width' => 26],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->return_batch ?: '-',
                $r->lot_number,
                $this->resolveBomType($r->bom_group),
                $r->materialItem?->part_no ?: '-',
                $r->materialItem?->part_name ?? '-',
                (float) $r->qty,
                $r->materialItem?->uom ?? '-',
                $r->targetItem?->part_no ?: '-',
                $r->targetItem?->part_name ?? '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->correction_notes ?: '-',
            ];
        }

        $uniqueBatchQty = $records
            ->groupBy(fn ($r) => !empty($r->return_batch) ? $r->return_batch : ('LEGACY-' . $r->lot_number . '|' . $r->date_time))
            ->sum(fn ($grp) => (float) $grp->first()->qty);

        $totals = [
            '', 'TOTAL', $records->count() . ' Baris', '', '', '', '', 'Total Fisik Batch Unik:',
            round((float) $uniqueBatchQty, 2),
            '', '', '', '', '', '', '', '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_MaterialReturn_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Material Return',
            'Laporan Transaksi Material Return',
            $this->buildTxFilterSummary($request, $extraParts),
            $columns,
            $rows,
            $totals,
            'Material Return'
        );
    }

    /**
     * 6. Export Production — .xlsx
     */
    public function productions(Request $request)
    {
        $query = Production::with(['item.company', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applySimpleItemTxFilters($records, $request, true);

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Nomor Lot', 'type' => 'center', 'width' => 13],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'Qty Produksi', 'type' => 'number', 'width' => 13],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Waktu Koreksi', 'type' => 'center', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->lot_number,
                $r->item?->part_no ?: '-',
                $r->item?->part_name ?? '-',
                $r->item?->type ?? '-',
                (float) $r->qty,
                $r->item?->uom ?? '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->corrected_at ? Carbon::parse($r->corrected_at)->format('Y-m-d H:i') : '-',
                $r->correction_notes ?: '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $records->count() . ' Data', '', '', '', '',
            round((float) $records->sum('qty'), 2),
            '', '', '', '', '', '', '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_Production_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Production',
            'Laporan Hasil Produksi',
            $this->buildTxFilterSummary($request),
            $columns,
            $rows,
            $totals,
            'Production'
        );
    }

    /**
     * 7. Export Delivery — .xlsx
     */
    public function deliveries(Request $request)
    {
        $query = Delivery::with(['item.company', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applySimpleItemTxFilters($records, $request);

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'Customer / Asal', 'type' => 'text', 'width' => 18],
            ['label' => 'Qty Delivery', 'type' => 'number', 'width' => 13],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Waktu Koreksi', 'type' => 'center', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->item?->part_no ?: '-',
                $r->item?->part_name ?? '-',
                $r->item?->type ?? '-',
                $r->item?->company?->company_code ?? '-',
                (float) $r->qty,
                $r->item?->uom ?? '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->corrected_at ? Carbon::parse($r->corrected_at)->format('Y-m-d H:i') : '-',
                $r->correction_notes ?: '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $records->count() . ' Data', '', '', '', '',
            round((float) $records->sum('qty'), 2),
            '', '', '', '', '', '', '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_Delivery_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Delivery',
            'Laporan Transaksi Delivery (Pengiriman Barang)',
            $this->buildTxFilterSummary($request),
            $columns,
            $rows,
            $totals,
            'Delivery'
        );
    }

    /**
     * 8. Export Return to Supplier — .xlsx
     */
    public function returnToSuppliers(Request $request)
    {
        $query = ReturnToSupplier::with(['item.company', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applySimpleItemTxFilters($records, $request);

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'Supplier', 'type' => 'text', 'width' => 18],
            ['label' => 'Qty Retur', 'type' => 'number', 'width' => 12],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Waktu Koreksi', 'type' => 'center', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->item?->part_no ?: '-',
                $r->item?->part_name ?? '-',
                $r->item?->type ?? '-',
                $r->item?->company?->company_code ?? '-',
                (float) $r->qty,
                $r->item?->uom ?? '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->corrected_at ? Carbon::parse($r->corrected_at)->format('Y-m-d H:i') : '-',
                $r->correction_notes ?: '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $records->count() . ' Data', '', '', '', '',
            round((float) $records->sum('qty'), 2),
            '', '', '', '', '', '', '',
        ];

        return $this->excel->downloadSingleSheet(
            'DRC_ReturnToSupplier_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Return to Supplier',
            'Laporan Return to Supplier',
            $this->buildTxFilterSummary($request),
            $columns,
            $rows,
            $totals,
            'Return to Supplier'
        );
    }

    /**
     * 9. Export Stock Adjustment — .xlsx & .pdf (Mode Riwayat Transaksi & Mode Rekap per Item anti-double)
     */
    public function stockAdjustments(Request $request)
    {
        $format   = strtolower((string) $request->query('format', 'xlsx'));
        $viewMode = strtolower(trim((string) $request->query('view', 'history'))) === 'recap' ? 'recap' : 'history';

        $query = StockAdjustment::with(['item.company', 'user'])
            ->orderByDesc('date_time')
            ->orderByDesc('id');
        $this->applySqlDateRange($query, 'date_time', $request);

        if ($request->filled('adjustment_type')) {
            $query->where('adjustment_type', $request->query('adjustment_type'));
        }

        $timeFilteredRecords = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);

        // Filter Akurasi STO < X%
        $accBelowRaw = trim((string) $request->query('accuracy_below', ''));
        $accBelow    = null;
        if ($accBelowRaw !== '' && is_numeric($accBelowRaw)) {
            $parsed = round((float) $accBelowRaw, 2);
            if ($parsed >= 0 && $parsed <= 100) {
                $accBelow = $parsed;
            }
        }

        // Pengurutan: terbaru (default), akurasi terendah, atau akurasi tertinggi
        $sort = trim((string) $request->query('sort', 'latest'));
        if (!in_array($sort, ['latest', 'accuracy_asc', 'accuracy_desc'], true)) {
            $sort = 'latest';
        }

        $stamp = Carbon::now()->format('d-m-Y_Hi');

        // =====================================================================
        // MODE REKAP PER ITEM (CUSTOMER -> INTERNAL -> SUPPLIER, ANTI-DOUBLE)
        // =====================================================================
        if ($viewMode === 'recap') {
            $stoStatus = strtolower(trim((string) $request->query('sto_status', '')));
            if (!in_array($stoStatus, ['', 'checked', 'unchecked'], true)) {
                $stoStatus = '';
            }

            $activeItems = Item::with(['company', 'inventoryStock'])
                ->orderBy('part_name')
                ->get();

            $recap = StockAdjustment::buildItemRecap($activeItems, $timeFilteredRecords, [
                'adjustment_type' => (string) $request->query('adjustment_type', ''),
                'q'               => (string) $request->query('q', ''),
                'accuracy_below'  => $accBelow,
                'sort'            => $sort,
                'sto_status'      => $stoStatus,
            ]);

            $isStoMode   = (bool) $recap['is_sto_mode'];
            $sourceLabel = 'Stock Adjustment — Rekap per Item';
            $docTitle    = $isStoMode
                ? 'Laporan Rekap Stock Opname (STO) per Item'
                : 'Laporan Rekap Stock Adjustment per Item';
            $filePrefix  = $isStoMode ? 'DRC_RekapSTO' : 'DRC_RekapAdjustment';

            $filterParts = ['Tampilan: Rekap per Item'];
            if ($request->filled('adjustment_type')) {
                $filterParts[] = 'Kategori: ' . $request->query('adjustment_type');
            }
            if ($stoStatus === 'checked') {
                $filterParts[] = 'Status: ' . ($isStoMode ? 'Sudah STO' : 'Sudah Ada');
            } elseif ($stoStatus === 'unchecked') {
                $filterParts[] = 'Status: ' . ($isStoMode ? 'Belum STO' : 'Belum Ada');
            }
            if ($accBelow !== null) {
                $filterParts[] = 'Akurasi STO < ' . rtrim(rtrim(number_format($accBelow, 2, '.', ''), '0'), '.') . '%';
            }
            if ($sort === 'accuracy_asc') {
                $filterParts[] = 'Urutan: Akurasi Terendah';
            } elseif ($sort === 'accuracy_desc') {
                $filterParts[] = 'Urutan: Akurasi Tertinggi';
            }

            $filterSummary = $this->buildTxFilterSummary($request, $filterParts);

            if ($format === 'pdf') {
                return $this->pdf->renderView(
                    'exports.pdf.stock-adjustments',
                    [
                        'viewMode'            => 'recap',
                        'title'               => $isStoMode
                            ? 'Berita Acara Rekap Stock Opname (STO) per Item'
                            : 'Berita Acara Rekap Stock Adjustment per Item',
                        'sourceLabel'         => $sourceLabel,
                        'filterSummary'       => $filterSummary,
                        'recap'               => $recap,
                        'records'             => collect(),
                        'byType'              => collect(),
                        'netDiffTotal'        => (float) ($recap['totals']['net_diff'] ?? 0),
                        'stoCount'            => (int) ($recap['totals']['sto_count'] ?? 0),
                        'avgStoAccuracy'      => $recap['totals']['avg_accuracy'],
                        'avgStoAccuracyLabel' => $recap['totals']['avg_accuracy_label'],
                        'exportedAt'          => Carbon::now()->format('d M Y, H:i') . ' WIB',
                        'exportedBy'          => $request->user()?->name ?? 'PPIC',
                    ],
                    "{$filePrefix}_{$stamp}.pdf",
                    'a4',
                    'landscape'
                );
            }

            // Sheet 1: Rekap per Item (dikelompokkan per perusahaan CUSTOMER -> INTERNAL -> SUPPLIER)
            $recapCols = [
                ['label' => 'No', 'type' => 'center', 'width' => 6],
                ['label' => 'Part No', 'type' => 'text', 'width' => 18],
                ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
                ['label' => 'Tipe', 'type' => 'center', 'width' => 13],
                ['label' => 'UOM', 'type' => 'center', 'width' => 8],
                ['label' => $isStoMode ? 'Status STO' : 'Status / Kategori', 'type' => 'center', 'width' => 17],
                ['label' => $isStoMode ? 'Tgl & Jam STO' : 'Tgl & Jam', 'type' => 'center', 'width' => 17],
                ['label' => 'Stock Sistem', 'type' => 'number', 'width' => 13],
                ['label' => 'Stock Aktual', 'type' => 'number', 'width' => 13],
                ['label' => 'Selisih (+/-)', 'type' => 'number', 'width' => 13],
                ['label' => 'Akurasi (%)', 'type' => 'number', 'width' => 13],
                ['label' => 'Petugas PPIC', 'type' => 'text', 'width' => 18],
                ['label' => 'Catatan', 'type' => 'text', 'width' => 28],
            ];

            $recapRows     = [];
            $recapRowMeta  = [];
            $recapItemIds  = [];
            $seqNo         = 1;

            foreach ($recap['groups'] as $grp) {
                $recapRowMeta[count($recapRows)] = 'group';
                $recapRows[]                     = [$grp['header_label']];

                foreach ($grp['rows'] as $row) {
                    $recapItemIds[$row['item_id']] = true;
                    $recapRows[]                   = [
                        $seqNo++,
                        $row['part_no'],
                        $row['part_name'],
                        $row['item_type'],
                        $row['uom'],
                        $row['status_label'],
                        $row['datetime_excel'],
                        (float) $row['qty_system'],
                        $row['qty_actual'] !== null ? (float) $row['qty_actual'] : '-',
                        $row['qty_diff'] !== null ? (float) $row['qty_diff'] : '-',
                        $row['accuracy_pct'] !== null ? (float) $row['accuracy_pct'] : '-',
                        $row['user_name'],
                        $row['notes'],
                    ];
                }

                $sub                             = $grp['subtotal'];
                $recapRowMeta[count($recapRows)] = 'subtotal';
                $recapRows[]                     = [
                    '',
                    $sub['label'],
                    $sub['summary_text'],
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    $sub['net_diff'] !== null ? (float) $sub['net_diff'] : '-',
                    $sub['avg_accuracy'] !== null ? (float) $sub['avg_accuracy'] : '-',
                    '',
                    '',
                ];
            }

            $gt          = $recap['totals'];
            $recapTotals = !empty($recapRows) ? [
                '',
                'GRAND TOTAL',
                $gt['summary_text'],
                '',
                '',
                '',
                '',
                '',
                '',
                $gt['net_diff'] !== null ? (float) $gt['net_diff'] : '-',
                $gt['avg_accuracy'] !== null ? (float) $gt['avg_accuracy'] : '-',
                '',
                '',
            ] : null;

            // Sheet 2: Log Riwayat (seluruh baris transaksi mentah milik item yang tampil pada Sheet 1)
            $logRecords = $timeFilteredRecords
                ->filter(fn (StockAdjustment $r) => isset($recapItemIds[(int) $r->item_id]))
                ->values();

            $logCols = [
                ['label' => 'No', 'type' => 'center', 'width' => 6],
                ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
                ['label' => 'Jam', 'type' => 'center', 'width' => 9],
                ['label' => 'Kategori', 'type' => 'center', 'width' => 16],
                ['label' => 'Perusahaan', 'type' => 'text', 'width' => 16],
                ['label' => 'Part No', 'type' => 'text', 'width' => 18],
                ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
                ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
                ['label' => 'Stock Sistem', 'type' => 'number', 'width' => 13],
                ['label' => 'Stock Aktual', 'type' => 'number', 'width' => 13],
                ['label' => 'Selisih (+/-)', 'type' => 'number', 'width' => 13],
                ['label' => 'UOM', 'type' => 'center', 'width' => 9],
                ['label' => 'Akurasi STO (%)', 'type' => 'number', 'width' => 16],
                ['label' => 'Catatan / Keterangan', 'type' => 'text', 'width' => 30],
                ['label' => 'Petugas PPIC', 'type' => 'text', 'width' => 18],
            ];

            $logRows = [];
            foreach ($logRecords as $idx => $r) {
                $dt        = Carbon::parse($r->date_time);
                $logRows[] = [
                    $idx + 1,
                    $dt->format('Y-m-d'),
                    $dt->format('H:i'),
                    $r->adjustment_type,
                    $r->item?->company?->company_code ?? 'INTERNAL',
                    $r->item?->part_no ?: '-',
                    $r->item?->part_name ?? '-',
                    $r->item?->type ?? '-',
                    (float) $r->qty_system,
                    (float) $r->qty_actual,
                    (float) $r->qty_diff,
                    $r->item?->uom ?? '-',
                    $r->accuracy_pct !== null ? (float) $r->accuracy_pct : '-',
                    $r->notes ?: '-',
                    $r->user?->name ?? '-',
                ];
            }

            $logStoRecords = $logRecords->filter(fn ($r) => $r->accuracy_pct !== null);
            $logStoCount   = $logStoRecords->count();
            $logStoAvg     = $logStoCount > 0 ? round((float) $logStoRecords->avg('accuracy_pct'), 2) : null;

            $logTotals = [
                '', 'TOTAL', $logRecords->count() . ' Data', '', '', '', '', '', '', 'Netto Selisih:',
                round((float) $logRecords->sum('qty_diff'), 2),
                $logStoCount > 0 ? 'Rata Log:' : '',
                $logStoAvg !== null ? $logStoAvg : '-',
                $logStoCount > 0 ? ($logStoCount . ' Baris STO') : '',
                '',
            ];

            return $this->excel->downloadMultiSheet("{$filePrefix}_{$stamp}.xlsx", [
                [
                    'sheet_title'    => 'Rekap per Item',
                    'report_title'   => $docTitle,
                    'source_feature' => $sourceLabel,
                    'filter_summary' => $filterSummary,
                    'columns'        => $recapCols,
                    'rows'           => $recapRows,
                    'row_meta'       => $recapRowMeta,
                    'data_count'     => (int) $gt['total_items'],
                    'totals_row'     => $recapTotals,
                ],
                [
                    'sheet_title'    => 'Log Riwayat',
                    'report_title'   => 'Log Riwayat Transaksi Stock Adjustment (Audit)',
                    'source_feature' => $sourceLabel,
                    'filter_summary' => $filterSummary,
                    'columns'        => $logCols,
                    'rows'           => $logRows,
                    'totals_row'     => $logTotals,
                ],
            ]);
        }

        // =====================================================================
        // MODE RIWAYAT TRANSAKSI (DEFAULT — LOG MENTAH)
        // =====================================================================
        $records = $this->applySimpleItemTxFilters($timeFilteredRecords, $request, false, true);

        if ($accBelow !== null) {
            $records = $records->filter(
                fn ($r) => $r->accuracy_pct !== null && $r->accuracy_pct < $accBelow
            )->values();
        }

        if ($sort === 'accuracy_asc' || $sort === 'accuracy_desc') {
            $records = $records->sort(function ($a, $b) use ($sort) {
                $accA = $a->accuracy_pct;
                $accB = $b->accuracy_pct;

                if ($accA === null && $accB === null) {
                    return $b->id <=> $a->id;
                }
                if ($accA === null) {
                    return 1;
                }
                if ($accB === null) {
                    return -1;
                }

                $cmp = $sort === 'accuracy_asc'
                    ? ($accA <=> $accB)
                    : ($accB <=> $accA);

                return $cmp !== 0 ? $cmp : ($b->id <=> $a->id);
            })->values();
        }

        $stoRecords          = $records->filter(fn ($r) => $r->accuracy_pct !== null);
        $stoCount            = $stoRecords->count();
        $avgStoAccuracy      = $stoCount > 0 ? round((float) $stoRecords->avg('accuracy_pct'), 2) : null;
        $avgStoAccuracyLabel = StockAdjustment::formatAccuracyPct($avgStoAccuracy);

        $filterParts = [];
        if ($request->filled('adjustment_type')) {
            $filterParts[] = 'Kategori: ' . $request->query('adjustment_type');
        }
        if ($accBelow !== null) {
            $filterParts[] = 'Akurasi STO < ' . rtrim(rtrim(number_format($accBelow, 2, '.', ''), '0'), '.') . '%';
        }
        if ($sort === 'accuracy_asc') {
            $filterParts[] = 'Urutan: Akurasi Terendah';
        } elseif ($sort === 'accuracy_desc') {
            $filterParts[] = 'Urutan: Akurasi Tertinggi';
        }

        $filterSummary = $this->buildTxFilterSummary($request, $filterParts);
        $sourceLabel   = 'Stock Adjustment';

        if ($format === 'pdf') {
            $byType = $records->groupBy('adjustment_type')->map(fn ($grp, $key) => [
                'type'     => $key,
                'count'    => $grp->count(),
                'net_diff' => round((float) $grp->sum('qty_diff'), 2),
            ])->values();

            return $this->pdf->renderView(
                'exports.pdf.stock-adjustments',
                [
                    'viewMode'            => 'history',
                    'title'               => 'Berita Acara Penyesuaian Stock (Stock Adjustment)',
                    'sourceLabel'         => $sourceLabel,
                    'filterSummary'       => $filterSummary,
                    'recap'               => null,
                    'records'             => $records,
                    'byType'              => $byType,
                    'netDiffTotal'        => round((float) $records->sum('qty_diff'), 2),
                    'stoCount'            => $stoCount,
                    'avgStoAccuracy'      => $avgStoAccuracy,
                    'avgStoAccuracyLabel' => $avgStoAccuracyLabel,
                    'exportedAt'          => Carbon::now()->format('d M Y, H:i') . ' WIB',
                    'exportedBy'          => $request->user()?->name ?? 'PPIC',
                ],
                "DRC_StockAdjustment_{$stamp}.pdf",
                'a4',
                'landscape'
            );
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Kategori', 'type' => 'center', 'width' => 16],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 12],
            ['label' => 'Stock Sistem', 'type' => 'number', 'width' => 13],
            ['label' => 'Stock Aktual', 'type' => 'number', 'width' => 13],
            ['label' => 'Selisih (+/-)', 'type' => 'number', 'width' => 13],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Akurasi STO (%)', 'type' => 'number', 'width' => 16],
            ['label' => 'Catatan / Keterangan', 'type' => 'text', 'width' => 30],
            ['label' => 'Petugas PPIC', 'type' => 'text', 'width' => 18],
        ];

        $rows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $rows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->adjustment_type,
                $r->item?->part_no ?: '-',
                $r->item?->part_name ?? '-',
                $r->item?->type ?? '-',
                (float) $r->qty_system,
                (float) $r->qty_actual,
                (float) $r->qty_diff,
                $r->item?->uom ?? '-',
                $r->accuracy_pct !== null ? (float) $r->accuracy_pct : '-',
                $r->notes ?: '-',
                $r->user?->name ?? '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $records->count() . ' Data', '', '', '', '', '', 'Netto Selisih:',
            round((float) $records->sum('qty_diff'), 2),
            $stoCount > 0 ? 'Rata STO:' : '',
            $avgStoAccuracy !== null ? $avgStoAccuracy : '-',
            $stoCount > 0 ? ($stoCount . ' Data STO') : '',
            '',
        ];

        return $this->excel->downloadSingleSheet(
            "DRC_StockAdjustment_{$stamp}.xlsx",
            'Stock Adjustment',
            'Laporan Stock Adjustment (Penyesuaian Stok)',
            $filterSummary,
            $columns,
            $rows,
            $totals,
            $sourceLabel
        );
    }

    /**
     * 10. Export Form NG (Production NG) — .xlsx (2 sheet: Detail + Rekap Penyebab) & .pdf
     */
    public function productionNgs(Request $request)
    {
        $format = strtolower((string) $request->query('format', 'xlsx'));

        $query = ProductionNg::with(['item.company', 'user', 'correctedBy'])->orderByDesc('date_time');
        $this->applySqlDateRange($query, 'date_time', $request);
        $this->applyQtyCheckFilter($query, $request);

        if ($request->filled('problem_reason')) {
            $query->where('problem_reason', $request->query('problem_reason'));
        }

        $records = $this->applyTimeRangeFilter($query->get(), 'date_time', $request);
        $records = $this->applySimpleItemTxFilters($records, $request, true, false, true);

        $filterParts = [];
        if ($request->filled('problem_reason')) {
            $filterParts[] = 'Penyebab NG: ' . $request->query('problem_reason');
        }
        $filterSummary = $this->buildTxFilterSummary($request, $filterParts);
        $stamp         = Carbon::now()->format('d-m-Y_Hi');
        $sourceLabel   = 'Form NG';

        $totalNgQty  = round((float) $records->sum('qty_ng'), 2);
        $rekapReason = $records->groupBy('problem_reason')
            ->map(function ($grp, $reason) use ($totalNgQty) {
                $qty = round((float) $grp->sum('qty_ng'), 2);
                $pct = $totalNgQty > 0 ? round(($qty / $totalNgQty) * 100, 1) : 0.0;
                return [
                    'reason' => $reason ?: '-',
                    'cases'  => $grp->count(),
                    'qty_ng' => $qty,
                    'pct'    => $pct,
                ];
            })
            ->sortByDesc('qty_ng')
            ->values();

        if ($format === 'pdf') {
            return $this->pdf->renderView(
                'exports.pdf.production-ngs',
                [
                    'title'         => 'Laporan Form NG / Temuan Reject QC',
                    'sourceLabel'   => $sourceLabel,
                    'filterSummary' => $filterSummary,
                    'records'       => $records,
                    'rekapReason'   => $rekapReason,
                    'totalNgQty'    => $totalNgQty,
                    'exportedAt'    => Carbon::now()->format('d M Y, H:i') . ' WIB',
                    'exportedBy'    => $request->user()?->name ?? 'PPIC',
                ],
                "DRC_FormNG_{$stamp}.pdf",
                'a4',
                'landscape'
            );
        }

        $detailCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Nomor Lot', 'type' => 'center', 'width' => 13],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Qty NG', 'type' => 'number', 'width' => 11],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Penyebab NG', 'type' => 'center', 'width' => 18],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Status Check', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 11],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $detailRows = [];
        foreach ($records as $idx => $r) {
            $dt = Carbon::parse($r->date_time);
            $detailRows[] = [
                $idx + 1,
                $dt->format('Y-m-d'),
                $dt->format('H:i'),
                $r->lot_number,
                $r->item?->part_no ?: '-',
                $r->item?->part_name ?? '-',
                (float) $r->qty_ng,
                $r->item?->uom ?? '-',
                $r->problem_reason ?: '-',
                $r->user?->name ?? '-',
                $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                $r->qty_original !== null ? (float) $r->qty_original : '-',
                $r->correctedBy?->name ?? '-',
                $r->correction_notes ?: '-',
            ];
        }

        $rekapCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Penyebab NG', 'type' => 'text', 'width' => 24],
            ['label' => 'Jumlah Kejadian', 'type' => 'int', 'width' => 18],
            ['label' => 'Total Qty NG', 'type' => 'number', 'width' => 16],
            ['label' => 'Persentase (%)', 'type' => 'number', 'width' => 16],
        ];

        $rekapRows = [];
        foreach ($rekapReason as $idx => $rk) {
            $rekapRows[] = [
                $idx + 1,
                $rk['reason'],
                $rk['cases'],
                $rk['qty_ng'],
                $rk['pct'],
            ];
        }

        return $this->excel->downloadMultiSheet("DRC_FormNG_{$stamp}.xlsx", [
            [
                'sheet_title'    => 'Detail NG',
                'report_title'   => 'Laporan Detail Form NG (Production NG)',
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $detailCols,
                'rows'           => $detailRows,
                'totals_row'     => ['', 'TOTAL', $records->count() . ' Kasus', '', '', '', $totalNgQty, '', '', '', '', '', '', ''],
            ],
            [
                'sheet_title'    => 'Rekap Penyebab',
                'report_title'   => 'Rekapitulasi NG Berdasarkan Penyebab',
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $rekapCols,
                'rows'           => $rekapRows,
                'totals_row'     => ['', 'TOTAL', $records->count(), $totalNgQty, $totalNgQty > 0 ? 100.0 : 0.0],
            ],
        ]);
    }

    /**
     * 11. Export Delay Delivery (Problem Delay) — .xlsx (2 sheet) & .pdf
     */
    public function problemDelays(Request $request)
    {
        $format = strtolower((string) $request->query('format', 'xlsx'));
        $source = trim((string) $request->query('source', ''));

        [$filePrefix, $sourceLabel, $docTitle] = $source === 'dashboard_delay'
            ? ['DRC_Dashboard-DelayDelivery', 'Dashboard — Grafik Delay Delivery', 'Laporan Analitik Delay Delivery (Dashboard)']
            : ['DRC_DelayDelivery', 'Delay Delivery', 'Laporan Delay Delivery (Keterlambatan Pengiriman)'];

        $startDate = $this->normalizeDateYmd((string) $request->query('start_date', ''));
        $endDate   = $this->normalizeDateYmd((string) $request->query('end_date', ''));
        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $startTime = $this->normalizeTimeHm((string) $request->query('start_time', ''));
        $endTime   = $this->normalizeTimeHm((string) $request->query('end_time', ''));
        $year      = trim((string) $request->query('year', ''));
        $month     = trim((string) $request->query('month', ''));
        $monthsRaw = trim((string) $request->query('months', ''));
        $monthsArr = [];
        if ($monthsRaw !== '') {
            $monthsArr = array_values(array_unique(array_filter(
                array_map('intval', explode(',', $monthsRaw)),
                fn ($m) => $m >= 1 && $m <= 12
            )));
        }

        $companyId = trim((string) $request->query('company_id', ''));
        $reason    = trim((string) $request->query('problem_reason', ''));
        $q         = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');

        // Dorong filter utama ke SQL terlebih dahulu agar tidak memuat seluruh tabel saat data membesar
        $query = ProblemDelay::with(['company', 'item', 'user'])
            ->orderByDesc('incident_date')
            ->orderByDesc('date_time');

        if ($companyId !== '' && is_numeric($companyId)) {
            $query->where('company_id', (int) $companyId);
        }
        if ($reason !== '') {
            $query->where('problem_reason', $reason);
        }
        if ($startDate !== '') {
            $query->where(function ($sub) use ($startDate) {
                $sub->where('incident_date', '>=', $startDate)
                    ->orWhere(function ($fallback) use ($startDate) {
                        $fallback->whereNull('incident_date')
                            ->where('date_time', '>=', $startDate . ' 00:00:00');
                    });
            });
        }
        if ($endDate !== '') {
            // MySQL/MariaDB menggunakan tipe DATE murni; SQLite menyimpan cast 'date' sebagai 'Y-m-d 00:00:00'
            $isMySql     = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
            $incidentEnd = $isMySql ? $endDate : ($endDate . ' 23:59:59');

            $query->where(function ($sub) use ($incidentEnd, $endDate) {
                $sub->where('incident_date', '<=', $incidentEnd)
                    ->orWhere(function ($fallback) use ($endDate) {
                        $fallback->whereNull('incident_date')
                            ->where('date_time', '<=', $endDate . ' 23:59:59');
                    });
            });
        }

        $records = $query->get();

        $records = $records->filter(function ($d) use (
            $startDate,
            $endDate,
            $startTime,
            $endTime,
            $year,
            $month,
            $monthsArr,
            $companyId,
            $reason,
            $q
        ) {
            $incDt = $d->incident_date ? Carbon::parse($d->incident_date) : Carbon::parse($d->date_time);
            $recDt = Carbon::parse($d->date_time);
            $dStr  = $incDt->format('Y-m-d');
            $tStr  = $recDt->format('H:i');

            if ($startDate !== '' && $dStr < $startDate) {
                return false;
            }
            if ($endDate !== '' && $dStr > $endDate) {
                return false;
            }
            if (!$this->matchesTimeRange($tStr, $startTime, $endTime)) {
                return false;
            }
            if ($year !== '' && $incDt->format('Y') !== $year) {
                return false;
            }
            if ($month !== '' && (int) $incDt->format('n') !== (int) $month) {
                return false;
            }
            if (!empty($monthsArr) && !in_array((int) $incDt->format('n'), $monthsArr, true)) {
                return false;
            }
            if ($companyId !== '' && (string) $d->company_id !== $companyId) {
                return false;
            }
            if ($reason !== '' && (string) $d->problem_reason !== $reason) {
                return false;
            }
            if ($q !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $d->company?->company_code ?? '',
                    $d->company?->company_name ?? '',
                    $d->item?->part_no ?? '',
                    $d->item?->part_name ?? '',
                    $d->problem_reason ?? '',
                    $d->user?->name ?? '',
                ]), 'UTF-8');
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }
            return true;
        })->values();

        $monthNames = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];

        $filterParts = [];
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }
        if ($startDate !== '' || $endDate !== '') {
            $filterParts[] = 'Tgl Kejadian: ' . ($startDate ?: 'Awal') . ' s/d ' . ($endDate ?: 'Sekarang');
        }
        $timeLbl = $this->formatTimeRangeLabel($startTime, $endTime, 'Jam Catat/Hr');
        if ($timeLbl !== null) {
            $filterParts[] = $timeLbl;
        }
        if ($year !== '') {
            $filterParts[] = 'Tahun: ' . $year;
        }
        if ($month !== '') {
            $filterParts[] = 'Bulan: ' . ($monthNames[(int) $month] ?? $month);
        } elseif (!empty($monthsArr) && count($monthsArr) < 12) {
            $filterParts[] = 'Bulan: ' . implode(', ', array_map(fn ($m) => $monthNames[$m] ?? (string) $m, $monthsArr));
        }
        if ($companyId !== '' && is_numeric($companyId)) {
            $comp = Company::find((int) $companyId);
            if ($comp) {
                $filterParts[] = 'Customer: ' . $comp->company_code . ' — ' . $comp->company_name;
            }
        }
        if ($reason !== '') {
            $filterParts[] = 'Penyebab: ' . $reason;
        }

        $filterSummary = $this->buildFilterSummary($filterParts);
        $stamp         = Carbon::now()->format('d-m-Y_Hi');
        $totalCases    = $records->count();

        $rekapReason = $records->groupBy('problem_reason')
            ->map(function ($grp, $key) use ($totalCases) {
                $cnt = $grp->count();
                $pct = $totalCases > 0 ? round(($cnt / $totalCases) * 100, 1) : 0.0;
                return [
                    'reason' => $key ?: '-',
                    'cases'  => $cnt,
                    'pct'    => $pct,
                ];
            })
            ->sortByDesc('cases')
            ->values();

        if ($format === 'pdf') {
            return $this->pdf->renderView(
                'exports.pdf.problem-delays',
                [
                    'title'         => $docTitle,
                    'sourceLabel'   => $sourceLabel,
                    'filterSummary' => $filterSummary,
                    'records'       => $records,
                    'rekapReason'   => $rekapReason,
                    'totalCases'    => $totalCases,
                    'exportedAt'    => Carbon::now()->format('d M Y, H:i') . ' WIB',
                    'exportedBy'    => $request->user()?->name ?? 'PPIC',
                ],
                "{$filePrefix}_{$stamp}.pdf",
                'a4',
                'landscape'
            );
        }

        $detailCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal Kejadian', 'type' => 'center', 'width' => 17],
            ['label' => 'Customer Code', 'type' => 'text', 'width' => 15],
            ['label' => 'Nama Customer', 'type' => 'text', 'width' => 26],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Penyebab Delay', 'type' => 'center', 'width' => 20],
            ['label' => 'Dicatat Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Waktu Input', 'type' => 'center', 'width' => 18],
        ];

        $detailRows = [];
        foreach ($records as $idx => $d) {
            $incDt = $d->incident_date ? Carbon::parse($d->incident_date) : Carbon::parse($d->date_time);
            $detailRows[] = [
                $idx + 1,
                $incDt->format('Y-m-d'),
                $d->company?->company_code ?? '-',
                $d->company?->company_name ?? '-',
                $d->item?->part_no ?: '-',
                $d->item?->part_name ?? '-',
                $d->problem_reason ?: '-',
                $d->user?->name ?? '-',
                $d->date_time ? Carbon::parse($d->date_time)->format('Y-m-d H:i') : '-',
            ];
        }

        $rekapCols = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Penyebab Delay', 'type' => 'text', 'width' => 26],
            ['label' => 'Jumlah Kasus', 'type' => 'int', 'width' => 16],
            ['label' => 'Persentase (%)', 'type' => 'number', 'width' => 16],
        ];

        $rekapRows = [];
        foreach ($rekapReason as $idx => $rk) {
            $rekapRows[] = [
                $idx + 1,
                $rk['reason'],
                $rk['cases'],
                $rk['pct'],
            ];
        }

        return $this->excel->downloadMultiSheet("{$filePrefix}_{$stamp}.xlsx", [
            [
                'sheet_title'    => 'Detail Delay',
                'report_title'   => $docTitle,
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $detailCols,
                'rows'           => $detailRows,
                'totals_row'     => ['', 'TOTAL', $totalCases . ' Kejadian', '', '', '', '', '', ''],
            ],
            [
                'sheet_title'    => 'Rekap Penyebab',
                'report_title'   => 'Rekapitulasi Delay Berdasarkan Penyebab',
                'source_feature' => $sourceLabel,
                'filter_summary' => $filterSummary,
                'columns'        => $rekapCols,
                'rows'           => $rekapRows,
                'totals_row'     => ['', 'TOTAL', $totalCases, $totalCases > 0 ? 100.0 : 0.0],
            ],
        ]);
    }

    /**
     * 12. Export Master Item Aktif — .xlsx (Std Day 1 in-memory bebas N+1 BOM multi-level)
     */
    public function items(Request $request)
    {
        $items = Item::with(['company', 'boxType', 'inventoryStock'])
            ->orderByDesc('id')
            ->get();

        $stdMap = Item::computeStdDay1Map($items);

        $q        = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');
        $type     = trim((string) $request->query('type', ''));
        $compType = trim((string) $request->query('company_type', ''));

        $items = $items->filter(function ($it) use ($q, $type, $compType) {
            $cCode   = $it->company->company_code ?? 'INTERNAL';
            $cType   = $it->company->type_company ?? 'INTERNAL';
            $boxName = $it->boxType?->name ?? '';

            if ($q !== '') {
                $haystack = mb_strtolower(($it->part_no ?? '') . ' ' . $it->part_name . ' ' . $cCode . ' ' . $boxName, 'UTF-8');
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }
            if ($type !== '' && $it->type !== $type) {
                return false;
            }
            if ($compType !== '' && $cType !== $compType) {
                return false;
            }
            return true;
        })->values();

        $filterParts = [];
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }
        if ($type !== '') {
            $filterParts[] = 'Tipe Item: ' . $type;
        }
        if ($compType !== '') {
            $filterParts[] = 'Tipe Perusahaan: ' . $compType;
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'ID', 'type' => 'center', 'width' => 8],
            ['label' => 'Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Part Name', 'type' => 'text', 'width' => 30],
            ['label' => 'Tipe', 'type' => 'center', 'width' => 13],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Kode Perusahaan', 'type' => 'text', 'width' => 16],
            ['label' => 'Tipe Perusahaan', 'type' => 'center', 'width' => 15],
            ['label' => 'Qty PO', 'type' => 'number', 'width' => 12],
            ['label' => 'WD', 'type' => 'int', 'width' => 8],
            ['label' => 'Kanban', 'type' => 'number', 'width' => 11],
            ['label' => 'Tipe Box', 'type' => 'text', 'width' => 16],
            ['label' => 'Std Day 1', 'type' => 'number', 'width' => 12],
            ['label' => 'Std Day 2', 'type' => 'number', 'width' => 12],
            ['label' => 'Std Day 3', 'type' => 'number', 'width' => 12],
            ['label' => 'Current Stock', 'type' => 'number', 'width' => 14],
            ['label' => 'Status Stock', 'type' => 'center', 'width' => 15],
        ];

        $rows = [];
        foreach ($items as $idx => $it) {
            $st        = $it->inventoryStock;
            $currStock = $st ? (float) $st->current_stock : 0.0;
            $std1      = (float) ($stdMap[$it->id] ?? 0.0);
            $std2      = round($std1 * 2, 2);
            $std3      = round($std1 * 3, 2);
            $status    = InventoryStock::classifyStatus($currStock, $std1);

            $rows[] = [
                $idx + 1,
                $it->id,
                $it->part_no ?: '-',
                $it->part_name,
                $it->type,
                $it->uom,
                $it->company->company_code ?? 'INTERNAL',
                $it->company->type_company ?? 'INTERNAL',
                (float) $it->qty_po,
                (int) $it->working_days,
                (float) $it->qty_kanban,
                $it->boxType?->name ?: '-',
                $std1,
                $std2,
                $std3,
                $currStock,
                $status,
            ];
        }

        return $this->excel->downloadSingleSheet(
            'DRC_MasterItem_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Master Item',
            'Daftar Master Item Aktif & Standar Stok Harian',
            $this->buildFilterSummary($filterParts),
            $columns,
            $rows,
            null,
            'Master Item'
        );
    }

    /**
     * 13. Export Bill of Materials (BOM) — .xlsx
     */
    public function boms(Request $request)
    {
        $boms = Bom::with(['process', 'outputItem', 'inputItem'])
            ->orderBy('bom_group')
            ->orderByDesc('is_trigger')
            ->orderBy('id')
            ->get();

        $q         = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');
        $processId = trim((string) $request->query('process_id', ''));
        $groupType = trim((string) $request->query('group_type', ''));

        $boms = $boms->filter(function ($b) use ($q, $processId, $groupType) {
            if ($processId !== '' && (string) $b->process_id !== $processId) {
                return false;
            }
            if ($groupType !== '' && $b->group_type !== $groupType) {
                return false;
            }
            if ($q !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $b->bom_group ?? '',
                    $b->process?->process_name ?? '',
                    $b->outputItem?->part_no ?? '',
                    $b->outputItem?->part_name ?? '',
                    $b->inputItem?->part_no ?? '',
                    $b->inputItem?->part_name ?? '',
                ]), 'UTF-8');
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }
            return true;
        })->values();

        $filterParts = [];
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }
        if ($processId !== '' && is_numeric($processId)) {
            $proc = Process::find((int) $processId);
            if ($proc) {
                $filterParts[] = 'Proses: ' . $proc->process_name;
            }
        }
        if ($groupType !== '') {
            $filterParts[] = 'Tipe BOM: ' . $groupType;
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'BOM Group', 'type' => 'center', 'width' => 16],
            ['label' => 'Tipe BOM', 'type' => 'center', 'width' => 14],
            ['label' => 'Proses', 'type' => 'text', 'width' => 18],
            ['label' => 'Output Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Output Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Output Tipe', 'type' => 'center', 'width' => 13],
            ['label' => 'Input Part No', 'type' => 'text', 'width' => 18],
            ['label' => 'Input Part Name', 'type' => 'text', 'width' => 28],
            ['label' => 'Peran Input', 'type' => 'center', 'width' => 13],
            ['label' => 'Qty Usage', 'type' => 'text', 'width' => 12],
            ['label' => 'UOM Input', 'type' => 'center', 'width' => 11],
        ];

        $rows = [];
        foreach ($boms as $idx => $b) {
            $rows[] = [
                $idx + 1,
                $b->bom_group ?: ('SG-' . $b->id),
                $b->group_type,
                $b->process?->process_name ?? '-',
                $b->outputItem?->part_no ?: '-',
                $b->outputItem?->part_name ?? '-',
                $b->outputItem?->type ?? '-',
                $b->inputItem?->part_no ?: '-',
                $b->inputItem?->part_name ?? '-',
                $b->is_trigger ? 'TRIGGER' : 'PENDAMPING',
                $b->formatted_qty_usage,
                $b->inputItem?->uom ?? '-',
            ];
        }

        return $this->excel->downloadSingleSheet(
            'DRC_BOM_' . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Bill of Materials',
            'Daftar Resep Bill of Materials (BOM)',
            $this->buildFilterSummary($filterParts),
            $columns,
            $rows,
            null,
            'Bill of Materials (BOM)'
        );
    }

    /**
     * 14. Export Kartu Mutasi per Item (dari Modal Informasi Item) — .xlsx (dengan Saldo Akhir)
     */
    public function itemHistory(Request $request, Item $item)
    {
        $item->load(['company', 'inventoryStock']);

        $q         = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');
        $startDate = $this->normalizeDateYmd((string) $request->query('start_date', ''));
        $endDate   = $this->normalizeDateYmd((string) $request->query('end_date', ''));
        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $startTime = $this->normalizeTimeHm((string) $request->query('start_time', ''));
        $endTime   = $this->normalizeTimeHm((string) $request->query('end_time', ''));

        // getStockMutationHistory() menghitung running_balance di atas histori utuh sebelum filter diterapkan
        $history = collect($item->getStockMutationHistory())
            ->filter(function (array $h) use ($q, $startDate, $endDate, $startTime, $endTime) {
                if ($q !== '') {
                    $hit = collect([
                        $h['type_label'] ?? '',
                        $h['reference'] ?? '',
                        $h['user_name'] ?? '',
                        $h['status'] ?? '',
                        $h['corrected_by'] ?? '',
                        $h['correction_notes'] ?? '',
                    ])->contains(fn ($v) => str_contains(mb_strtolower((string) $v, 'UTF-8'), $q));
                    if (!$hit) {
                        return false;
                    }
                }
                if ($startDate !== '' && ($h['date'] ?? '') < $startDate) {
                    return false;
                }
                if ($endDate !== '' && ($h['date'] ?? '') > $endDate) {
                    return false;
                }
                if (!$this->matchesTimeRange($h['time'] ?? '', $startTime, $endTime)) {
                    return false;
                }
                return true;
            })
            ->values();

        $filterParts = [
            'Item: ' . ($item->part_no ? $item->part_no . ' · ' : '') . $item->part_name,
            'Saldo Saat Ini: ' . floatval($item->inventoryStock->current_stock ?? 0) . ' ' . $item->uom,
        ];
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }
        if ($startDate !== '' || $endDate !== '') {
            $filterParts[] = 'Tanggal: ' . ($startDate ?: 'Awal') . ' s/d ' . ($endDate ?: 'Sekarang');
        }
        $timeLbl = $this->formatTimeRangeLabel($startTime, $endTime, 'Jam/Hr');
        if ($timeLbl !== null) {
            $filterParts[] = $timeLbl;
        }

        $columns = [
            ['label' => 'No', 'type' => 'center', 'width' => 6],
            ['label' => 'Tanggal', 'type' => 'center', 'width' => 13],
            ['label' => 'Jam', 'type' => 'center', 'width' => 9],
            ['label' => 'Jenis Transaksi', 'type' => 'text', 'width' => 26],
            ['label' => 'Referensi', 'type' => 'text', 'width' => 30],
            ['label' => 'Petugas', 'type' => 'text', 'width' => 18],
            ['label' => 'Mutasi (+/-)', 'type' => 'number', 'width' => 14],
            ['label' => 'Saldo Akhir', 'type' => 'number', 'width' => 14],
            ['label' => 'UOM', 'type' => 'center', 'width' => 9],
            ['label' => 'Status', 'type' => 'center', 'width' => 14],
            ['label' => 'Qty Awal', 'type' => 'number', 'width' => 12],
            ['label' => 'Dikoreksi Oleh', 'type' => 'text', 'width' => 18],
            ['label' => 'Waktu Koreksi', 'type' => 'center', 'width' => 18],
            ['label' => 'Alasan Koreksi', 'type' => 'text', 'width' => 26],
        ];

        $rows = [];
        foreach ($history as $idx => $h) {
            $rows[] = [
                $idx + 1,
                $h['date'] ?? '-',
                $h['time'] ?? '-',
                $h['type_label'] ?? '-',
                $h['reference'] ?? '-',
                $h['user_name'] ?? '-',
                (float) ($h['qty_change'] ?? 0),
                isset($h['running_balance']) ? (float) $h['running_balance'] : 0.0,
                $h['uom'] ?? $item->uom,
                $h['status'] ?? '-',
                $h['qty_original'] !== null ? (float) $h['qty_original'] : '-',
                $h['corrected_by'] ?? '-',
                $h['corrected_at_fmt'] ?? '-',
                $h['correction_notes'] ?? '-',
            ];
        }

        $totals = [
            '', 'TOTAL', $history->count() . ' Mutasi', '', '', 'Netto Mutasi Filter:',
            round((float) $history->sum('qty_change'), 2),
            '',
            $item->uom, '', '', '', '', '',
        ];

        $safeCode = preg_replace('/[^A-Za-z0-9\-_]+/', '_', $item->part_no ?: ('ITEM_' . $item->id));

        return $this->excel->downloadSingleSheet(
            "DRC_KartuMutasi_{$safeCode}_" . Carbon::now()->format('d-m-Y_Hi') . '.xlsx',
            'Kartu Mutasi',
            'Kartu Riwayat Mutasi Stock: ' . ($item->part_no ? $item->part_no . ' — ' : '') . $item->part_name,
            $this->buildFilterSummary($filterParts),
            $columns,
            $rows,
            $totals,
            'Informasi Item — Kartu Mutasi'
        );
    }

    // =========================================================================
    // HELPER FILTER KONSISTEN (KOMPATIBEL MYSQL & SQLITE)
    // =========================================================================

    private function resolveBomType(?string $bomGroup): string
    {
        $grp = (string) $bomGroup;
        if (str_starts_with($grp, 'CB-')) {
            return 'KOMBINASI';
        }
        if (str_starts_with($grp, 'MO-')) {
            return 'MULTI-OUTPUT';
        }
        if (str_starts_with($grp, 'MI-')) {
            return 'MULTI-INPUT';
        }
        return 'SINGLE';
    }

    private function applyQtyCheckFilter($query, Request $request): void
    {
        $status = strtoupper(trim((string) $request->query('qty_check', '')));
        if ($status === '') {
            return;
        }

        if ($status === 'DIKOREKSI') {
            $query->where('qty_check', 'DIKOREKSI');
        } elseif ($status === 'TERCATAT') {
            $query->where(function ($q) {
                $q->whereNull('qty_check')
                  ->orWhere('qty_check', '!=', 'DIKOREKSI');
            });
        } else {
            $query->where('qty_check', $status);
        }
    }

    private function applySqlDateRange($query, string $column, Request $request): void
    {
        $startDate = $this->normalizeDateYmd((string) $request->query('start_date', ''));
        $endDate   = $this->normalizeDateYmd((string) $request->query('end_date', ''));

        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        if ($startDate !== '') {
            $query->where($column, '>=', $startDate . ' 00:00:00');
        }
        if ($endDate !== '') {
            $query->where($column, '<=', $endDate . ' 23:59:59');
        }
    }

    private function applyTimeRangeFilter(Collection $records, string $column, Request $request): Collection
    {
        $startTime = $this->normalizeTimeHm((string) $request->query('start_time', ''));
        $endTime   = $this->normalizeTimeHm((string) $request->query('end_time', ''));

        if ($startTime === '' && $endTime === '') {
            return $records;
        }

        return $records->filter(function ($row) use ($column, $startTime, $endTime) {
            if (empty($row->{$column})) {
                return false;
            }
            $hm = Carbon::parse($row->{$column})->format('H:i');
            return $this->matchesTimeRange($hm, $startTime, $endTime);
        })->values();
    }

    private function applySimpleItemTxFilters(
        Collection $records,
        Request $request,
        bool $includeLot = false,
        bool $includeNotes = false,
        bool $includeReason = false
    ): Collection {
        $q         = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');
        $type      = trim((string) $request->query('type', ''));
        $companyId = trim((string) $request->query('company_id', ''));

        if ($q === '' && $type === '' && $companyId === '') {
            return $records;
        }

        return $records->filter(function ($r) use ($q, $type, $companyId, $includeLot, $includeNotes, $includeReason) {
            if ($type !== '' && ($r->item?->type ?? '') !== $type) {
                return false;
            }
            if ($companyId !== '' && (string) ($r->item?->company_id ?? '') !== $companyId) {
                return false;
            }
            if ($q !== '') {
                $parts = [
                    $r->item?->part_no ?? '',
                    $r->item?->part_name ?? '',
                    $r->item?->company?->company_code ?? '',
                    $r->item?->company?->company_name ?? '',
                    $r->user?->name ?? '',
                    $r->correction_notes ?? '',
                ];
                if ($includeLot) {
                    $parts[] = $r->lot_number ?? '';
                }
                if ($includeNotes) {
                    $parts[] = $r->notes ?? '';
                    $parts[] = $r->adjustment_type ?? '';
                }
                if ($includeReason) {
                    $parts[] = $r->problem_reason ?? '';
                }
                if (!str_contains(mb_strtolower(implode(' ', $parts), 'UTF-8'), $q)) {
                    return false;
                }
            }
            return true;
        })->values();
    }

    private function applyMaterialLotTxFilters(Collection $records, Request $request): Collection
    {
        $q       = mb_strtolower(trim((string) $request->query('q', '')), 'UTF-8');
        $bomType = strtoupper(trim((string) $request->query('bom_type', '')));

        if ($q === '' && $bomType === '') {
            return $records;
        }

        $needsBomLookup = $records->isNotEmpty() && (
            $q !== ''
            || ($bomType !== '' && $records->contains(fn ($r) => trim((string) ($r->bom_group ?? '')) === ''))
        );

        $allBoms = $needsBomLookup
            ? Bom::withTrashed()
                ->with('inputItem')
                ->orderByRaw('deleted_at IS NULL DESC')
                ->orderBy('id', 'asc')
                ->get()
            : null;

        return $records->filter(function ($r) use ($q, $bomType, $allBoms) {
            $meta = null;
            if ($allBoms !== null && $r->material_item_id && $r->target_item_id) {
                $meta = Bom::resolveMeta((int) $r->material_item_id, (int) $r->target_item_id, $allBoms, $r->bom_group);
            }

            $resolvedType = trim((string) ($r->bom_group ?? '')) !== ''
                ? $this->resolveBomType($r->bom_group)
                : ($meta['bom_type'] ?? 'SINGLE');

            if ($bomType !== '' && $resolvedType !== $bomType) {
                return false;
            }
            if ($q !== '') {
                $companionText = '';
                if ($meta !== null && $meta['companions']->isNotEmpty()) {
                    $companionText = $meta['companions']
                        ->map(fn ($cb) => trim(($cb->inputItem?->part_no ?? '') . ' ' . ($cb->inputItem?->part_name ?? '')))
                        ->filter()
                        ->implode(' ');
                }

                $haystack = mb_strtolower(implode(' ', [
                    $r->lot_number ?? '',
                    $r->return_batch ?? '',
                    $r->bom_group ?? '',
                    $resolvedType,
                    $r->materialItem?->part_no ?? '',
                    $r->materialItem?->part_name ?? '',
                    $companionText,
                    $r->targetItem?->part_no ?? '',
                    $r->targetItem?->part_name ?? '',
                    $r->user?->name ?? '',
                    $r->correction_notes ?? '',
                ]), 'UTF-8');
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }
            return true;
        })->values();
    }

    private function buildTxFilterSummary(Request $request, array $extra = []): string
    {
        $parts = [];
        if ($request->filled('q')) {
            $parts[] = 'Pencarian: "' . trim((string) $request->query('q')) . '"';
        }

        $startDate = $this->normalizeDateYmd((string) $request->query('start_date', ''));
        $endDate   = $this->normalizeDateYmd((string) $request->query('end_date', ''));
        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }
        if ($startDate !== '' || $endDate !== '') {
            $parts[] = 'Tanggal: ' . ($startDate ?: 'Awal') . ' s/d ' . ($endDate ?: 'Sekarang');
        }

        $timeLbl = $this->formatTimeRangeLabel(
            (string) $request->query('start_time', ''),
            (string) $request->query('end_time', ''),
            'Jam/Hr'
        );
        if ($timeLbl !== null) {
            $parts[] = $timeLbl;
        }

        if ($request->filled('type')) {
            $parts[] = 'Tipe Item: ' . $request->query('type');
        }
        if ($request->filled('company_id') && is_numeric($request->query('company_id'))) {
            $comp = Company::find((int) $request->query('company_id'));
            if ($comp) {
                $parts[] = 'Perusahaan: ' . $comp->company_code . ' — ' . $comp->company_name;
            }
        }
        if ($request->filled('qty_check')) {
            $parts[] = 'Status Check: ' . $request->query('qty_check');
        }

        return $this->buildFilterSummary(array_merge($parts, $extra));
    }

    private function buildFilterSummary(array $parts): string
    {
        $clean = array_values(array_filter(array_map('trim', $parts), fn ($v) => $v !== ''));
        return empty($clean) ? 'Semua Data (Tanpa Filter)' : implode('  ·  ', $clean);
    }
}