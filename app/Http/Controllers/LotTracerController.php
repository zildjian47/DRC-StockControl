<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
use App\Models\Bom;
use App\Models\LotTracer;
use App\Models\Process;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LotTracerController extends Controller
{
    use ResolvesHistoryPeriod;

    public function index(Request $request)
    {
        $processes     = Process::orderBy('process_name', 'asc')->get();
        $historyPeriod = $this->resolveHistoryPeriod($request);

        // Sertakan BOM arsip (withTrashed) dengan prioritas BOM aktif agar Lot lama & komponen pendamping tetap akurat
        $allBoms = Bom::withTrashed()
            ->with('inputItem')
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();

        $bomsIndex = Bom::buildLookupIndex($allBoms);

        $lotQuery = LotTracer::with(['process', 'materialItem.company', 'targetItem.company', 'finishedBy']);

        // Selalu muat 100% Lot ON PROGRESS (agar WIP, Overdue > 30 hari, & Modal Tutup Massal tetap utuh);
        // batasi hanya Lot FINISH sesuai periode terpilih (30d / 90d / custom)
        if ($historyPeriod['period'] !== 'all') {
            $fromDt = $historyPeriod['from_dt'];
            $toDt   = $historyPeriod['to_dt'];

            $lotQuery->where(function ($q) use ($historyPeriod, $fromDt, $toDt) {
                $q->where('status_lot', 'ON PROGRESS')
                  ->orWhere(function ($finQ) use ($historyPeriod, $fromDt, $toDt) {
                      $finQ->where('status_lot', 'FINISH');

                      if ($historyPeriod['period'] === 'custom') {
                          if ($fromDt) {
                              $finQ->where('created_at', '>=', $fromDt);
                          }
                          if ($toDt) {
                              $finQ->where('created_at', '<=', $toDt);
                          }
                      } elseif ($fromDt) {
                          $finQ->where(function ($dtQ) use ($fromDt) {
                              $dtQ->where('finished_at', '>=', $fromDt)
                                  ->orWhere('created_at', '>=', $fromDt);
                          });
                      }
                  });
            });
        }

        $lotTracers = $lotQuery
            ->orderByRaw("CASE WHEN status_lot = 'ON PROGRESS' THEN 0 ELSE 1 END")
            ->orderBy('id', 'desc')
            ->get();

        // Preload sibling langsung dari koleksi $lotTracers (siblingsIncluded = true, tanpa query ulang tabel lot_tracers)
        LotTracer::preloadForCollection($lotTracers, $allBoms, true);

        $groupedLots = $lotTracers->groupBy('lot_number')->map(function ($rows, $lotNo) use ($allBoms, $bomsIndex) {
            $first     = $rows->first();
            $groupKey  = trim((string) ($first->bom_group ?? ''));
            $groupBoms = [];

            if ($groupKey !== '' && !empty($bomsIndex['by_group'][$groupKey])) {
                $groupBoms = $bomsIndex['by_group'][$groupKey];
            } else {
                $triggerBom = $first->resolveTriggerBom($allBoms);
                $groupKey   = trim((string) ($triggerBom?->bom_group ?? ''));
                if ($groupKey !== '') {
                    $groupBoms = $bomsIndex['by_group'][$groupKey] ?? [];
                } elseif ($triggerBom) {
                    $candidates = $bomsIndex['by_proc_out'][(int) $triggerBom->process_id . '|' . (int) $triggerBom->output_item_id] ?? [];
                    $groupBoms  = array_values(array_filter(
                        $candidates,
                        fn (Bom $b) => trim((string) ($b->bom_group ?? '')) === ''
                    ));
                }
            }

            $inSet  = [];
            $outSet = [];
            foreach ($groupBoms as $gb) {
                $inSet[(int) $gb->input_item_id]   = true;
                $outSet[(int) $gb->output_item_id] = true;
            }
            $uIn  = count($inSet);
            $uOut = count($outSet);

            if (($groupKey && str_starts_with($groupKey, 'CB-')) || ($uIn > 1 && $uOut > 1)) {
                $bomType = 'KOMBINASI';
            } elseif (($groupKey && str_starts_with($groupKey, 'MO-')) || ($uIn === 1 && $uOut > 1) || $rows->count() > 1) {
                $bomType = 'MULTI-OUTPUT';
            } elseif (($groupKey && str_starts_with($groupKey, 'MI-')) || ($uIn > 1 && $uOut === 1)) {
                $bomType = 'MULTI-INPUT';
            } else {
                $bomType = 'SINGLE';
            }

            $meta            = LotTracer::classifyGroup($rows);
            $lotStatus       = $meta['status_lot'];
            $rawRemaining    = $first->computeRawRemainingMaterial();
            $materialSaatIni = $lotStatus === 'FINISH' ? 0.0 : $rawRemaining;
            $topEndCoil      = ($first->is_coil && $lotStatus === 'FINISH') ? $rawRemaining : null;
            $companionsList  = $first->companion_items;

            $first->bom_type          = $bomType;
            $first->companion_details = $companionsList;

            $searchStr = strtolower(
                $lotNo . ' ' .
                $bomType . ' ' .
                ($first->process?->process_name ?? '') . ' ' .
                ($first->materialItem?->part_no ?? '') . ' ' .
                ($first->materialItem?->part_name ?? '') . ' ' .
                collect($companionsList)->pluck('part_name')->implode(' ') . ' ' .
                $rows->map(fn ($r) => ($r->targetItem?->part_no ?? '') . ' ' . ($r->targetItem?->part_name ?? ''))->implode(' ') . ' ' .
                ($meta['finished_by_name'] !== '-' ? $meta['finished_by_name'] : '')
            );

            return [
                'lot_number'        => $lotNo,
                'bom_type'          => $bomType,
                'first'             => $first,
                'rows'              => $rows,
                'process_id'        => $first->process_id,
                'process_name'      => $first->process?->process_name ?? '-',
                'status_lot'        => $lotStatus,
                'created_date'      => $meta['created_date'],
                'created_fmt'       => $meta['created_fmt'],
                'finished_fmt'      => $meta['finished_fmt'],
                'finished_by_name'  => $meta['finished_by_name'],
                'age_days'          => $meta['age_days'],
                'is_overdue'        => $meta['is_overdue'],
                'wip_category'      => $meta['wip_category'],
                'is_ready_to_close' => $meta['is_ready_to_close'],
                'total_wip'         => $meta['total_wip'],
                'total_actual_prod' => $meta['total_actual_prod'],
                'material_saat_ini' => $materialSaatIni,
                'top_end_coil'      => $topEndCoil,
                'search_index'      => $searchStr,
            ];
        })->values();

        // Data ringkas untuk Modal Tutup Massal (Pilihan B)
        $overdueReadyCount     = $groupedLots->filter(fn ($g) => $g['is_overdue'] && $g['is_ready_to_close'])->count();
        $allReadyCount         = $groupedLots->filter(fn ($g) => $g['is_ready_to_close'])->count();
        $overdueUnstartedCount = $groupedLots->filter(fn ($g) => $g['is_overdue'] && $g['wip_category'] === 'wip_zero_prod')->count();

        $overdueWipLots = $groupedLots
            ->filter(fn ($g) => $g['is_overdue'] && $g['wip_category'] === 'wip_progress')
            ->map(function ($g) {
                $first      = $g['first'];
                $matItem    = $first->materialItem;
                $targetList = $g['rows']->map(function ($r) {
                    $pn   = $r->targetItem?->part_no ?: '';
                    $name = $r->targetItem?->part_name ?? '-';
                    $uom  = $r->targetItem?->uom ?? 'PCS';
                    return trim(($pn !== '' ? $pn . ' · ' : '') . $name . ' (WIP: ' . floatval($r->qty_wip) . ' ' . $uom . ')');
                })->implode('; ');

                return [
                    'lot_number'        => $g['lot_number'],
                    'process_name'      => $g['process_name'],
                    'created_fmt'       => $g['created_fmt'],
                    'age_days'          => (int) $g['age_days'],
                    'mat_name'          => $matItem?->part_name ?? '-',
                    'mat_uom'           => $matItem?->uom ?? '',
                    'material_saat_ini' => floatval($g['material_saat_ini']),
                    'is_coil'           => (bool) $first->is_coil,
                    'total_wip'         => floatval($g['total_wip']),
                    'out_uom'           => $g['rows']->first()?->targetItem?->uom ?? 'PCS',
                    'targets_summary'   => $targetList,
                ];
            })
            ->values();

        $bulkModalData = [
            'overdue_days'            => LotTracer::OVERDUE_DAYS,
            'overdue_ready_count'     => $overdueReadyCount,
            'all_ready_count'         => $allReadyCount,
            'overdue_unstarted_count' => $overdueUnstartedCount,
            'overdue_wip_lots'        => $overdueWipLots,
        ];

        $groups = $groupedLots;

        return view('lot_tracers.index', compact(
            'lotTracers',
            'groupedLots',
            'groups',
            'processes',
            'bulkModalData',
            'historyPeriod'
        ));
    }

    public function finish(LotTracer $lotTracer)
    {
        $now    = now();
        $userId = Auth::id();

        try {
            DB::transaction(function () use ($lotTracer, $now, $userId) {
                $lockedRows = LotTracer::where('lot_number', $lotTracer->lot_number)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($lockedRows as $row) {
                    $row->qty_wip = 0;
                    if ($row->status_lot !== 'FINISH' || $row->finished_at === null) {
                        $row->finished_at = $now;
                    }
                    if ($row->status_lot !== 'FINISH' || $row->finished_by === null) {
                        $row->finished_by = $userId;
                    }
                    $row->status_lot = 'FINISH';
                    $row->save();
                }
            }, 3);
        } catch (\Throwable $e) {
            Log::error('Gagal menutup Lot Tracer.', [
                'user_id'    => $userId,
                'lot_number' => $lotTracer->lot_number,
                'error'      => $e->getMessage(),
            ]);

            return back()->with('error', "Terjadi kesalahan sistem saat menutup Lot {$lotTracer->lot_number}. Silakan coba lagi.");
        }

        return redirect()->route('lot_tracers.index')
            ->with('success', "Lot {$lotTracer->lot_number} berhasil ditutup (FINISH).");
    }

    public function bulkFinish(Request $request)
    {
        $request->validate([
            'mode'          => 'required|in:ready,overdue_wip',
            'scope'         => 'nullable|in:overdue_ready,all_ready',
            'lot_numbers'   => 'nullable|array',
            'lot_numbers.*' => 'string|max:32',
        ]);

        $mode         = (string) $request->input('mode');
        $scope        = (string) $request->input('scope', 'overdue_ready');
        $selectedLots = collect($request->input('lot_numbers', []))
            ->map(fn ($v) => strtoupper(trim((string) $v)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($mode === 'overdue_wip' && empty($selectedLots)) {
            return back()->with('error', 'Pilih minimal 1 Lot Overdue pada daftar centang terlebih dahulu.');
        }

        $now          = now();
        $userId       = Auth::id();
        $closedLots   = [];
        $blockedCount = 0;

        try {
            DB::transaction(function () use ($mode, $scope, $selectedLots, $now, $userId, &$closedLots, &$blockedCount) {
                $query = LotTracer::where('status_lot', 'ON PROGRESS')
                    ->orderBy('id')
                    ->lockForUpdate();

                if ($mode === 'overdue_wip') {
                    $query->whereIn('lot_number', $selectedLots);
                }

                $grouped = $query->get()->groupBy('lot_number');

                foreach ($grouped as $lotNo => $rows) {
                    $meta = LotTracer::classifyGroup($rows);

                    if ($mode === 'ready') {
                        // Hanya izinkan Lot ON PROGRESS dengan WIP = 0
                        if (!$meta['is_ready_to_close']) {
                            continue;
                        }
                        if ($scope === 'overdue_ready' && !$meta['is_overdue']) {
                            continue;
                        }
                    } else {
                        // Mode checklist Overdue Masih Ada WIP: wajib Overdue > 30 hari & sudah ada produksi (> 0%)
                        // Lot Belum Produksi (0%) diblokir keras agar wajib dicek manual
                        if (!$meta['is_overdue'] || $meta['wip_category'] !== 'wip_progress') {
                            $blockedCount++;
                            continue;
                        }
                    }

                    foreach ($rows as $row) {
                        $row->qty_wip     = 0;
                        $row->status_lot  = 'FINISH';
                        $row->finished_at = $now;
                        $row->finished_by = $userId;
                        $row->save();
                    }

                    $closedLots[] = $lotNo;
                }
            }, 3);
        } catch (\Throwable $e) {
            Log::error('Gagal menutup massal Lot Tracer.', [
                'user_id' => $userId,
                'mode'    => $mode,
                'scope'   => $scope,
                'error'   => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat menjalankan Tutup Massal Lot. Silakan coba lagi.');
        }

        $closedCount = count($closedLots);
        if ($closedCount === 0) {
            if ($mode === 'overdue_wip' && $blockedCount > 0) {
                return back()->with('error', 'Tidak ada Lot yang ditutup. Lot yang belum memiliki hasil produksi (0%) atau belum overdue (> ' . LotTracer::OVERDUE_DAYS . ' hari) tidak diizinkan melalui tutup massal.');
            }

            return back()->with('error', 'Tidak ada Lot yang memenuhi kriteria tutup massal.');
        }

        $msg = $mode === 'ready'
            ? ($scope === 'overdue_ready'
                ? "{$closedCount} Lot Overdue (> " . LotTracer::OVERDUE_DAYS . " hari) dengan WIP = 0 berhasil ditutup (FINISH)."
                : "{$closedCount} Lot Siap Tutup (WIP = 0) berhasil ditutup (FINISH).")
            : "{$closedCount} Lot Overdue ber-WIP terpilih berhasil ditutup (FINISH).";

        if ($blockedCount > 0) {
            $msg .= " ({$blockedCount} Lot dilewati karena tidak memenuhi syarat tutup massal.)";
        }

        return redirect()->route('lot_tracers.index')->with('success', $msg);
    }
}