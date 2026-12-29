<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
use App\Models\Bom;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\MaterialOut;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class MaterialOutController extends Controller
{
    use ResolvesHistoryPeriod;

    private const MONTH_NAMES = [
        1  => 'Januari',
        2  => 'Februari',
        3  => 'Maret',
        4  => 'April',
        5  => 'Mei',
        6  => 'Juni',
        7  => 'Juli',
        8  => 'Agustus',
        9  => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /**
     * Metadata periode Lot berjalan berbasis waktu server (YY + huruf bulan A-L).
     *
     * @return array{year: string, year_full: string, month_num: int, month_code: string, month_name: string, period: string}
     */
    private function currentLotPeriodMeta(): array
    {
        $now       = now();
        $year      = $now->format('y');
        $monthNum  = (int) $now->month;
        $monthCode = chr(64 + $monthNum);

        return [
            'year'       => $year,
            'year_full'  => $now->format('Y'),
            'month_num'  => $monthNum,
            'month_code' => $monthCode,
            'month_name' => self::MONTH_NAMES[$monthNum] ?? $now->format('F'),
            'period'     => $year . $monthCode,
        ];
    }

    public function index(Request $request)
    {
        if ($request->query('mode') === 'scanner') {
            $allScansData = MaterialOut::with(['materialItem', 'targetItem', 'user'])
                ->orderBy('date_time', 'desc')
                ->orderBy('id', 'desc')
                ->limit(500)
                ->get()
                ->groupBy('lot_number')
                ->map(function ($rows, $lotNo) {
                    $s       = $rows->first();
                    $dt      = Carbon::parse($s->date_time);
                    $targets = $rows->map(function ($r) {
                        $no = $r->targetItem?->part_no ?? '';
                        $nm = $r->targetItem?->part_name ?? '-';
                        return $no ? "{$no} — {$nm}" : $nm;
                    })->unique()->values()->implode(', ');

                    return [
                        'id'         => $s->id,
                        'date'       => $dt->format('Y-m-d'),
                        'time'       => $dt->format('H:i'),
                        'date_fmt'   => $dt->format('d M Y, H:i'),
                        'lot_number' => $lotNo,
                        'mat_no'     => $s->materialItem?->part_no ?: '-',
                        'mat_name'   => $s->materialItem?->part_name ?? '-',
                        'mat_uom'    => $s->materialItem?->uom ?? '',
                        'targets'    => $targets,
                        'qty'        => (float) $s->qty,
                        'user_name'  => $s->user?->name ?? 'Operator',
                    ];
                })->values();

            $ppicOptions = collect();
            if ($request->user()?->isPpic()) {
                // Khusus material trigger pada BOM aktif yang memiliki minimal 1 Target Output aktif & stok > 0
                $triggerInputIds = Bom::with('outputItem')
                    ->where('is_trigger', true)
                    ->get()
                    ->filter(fn (Bom $b) => $b->outputItem && !$b->outputItem->trashed())
                    ->pluck('input_item_id')
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($triggerInputIds)) {
                    $ppicOptions = Item::with(['company', 'inventoryStock'])
                        ->whereIn('id', $triggerInputIds)
                        ->whereIn('type', ['RM', 'KOMPONEN', 'FG/KOMPONEN'])
                        ->whereHas('company', fn ($q) => $q->whereIn('type_company', ['SUPPLIER', 'INTERNAL']))
                        ->whereHas('inventoryStock', fn ($q) => $q->where('current_stock', '>', 0))
                        ->orderBy('part_name', 'asc')
                        ->get()
                        ->map(function (Item $it) {
                            $stock  = $it->inventoryStock ? floatval($it->inventoryStock->current_stock) : 0;
                            $comp   = $it->company?->company_code ?? 'INTERNAL';
                            $prefix = $it->part_no ? ($it->part_no . ' — ') : '';
                            return [
                                'code'  => 'ITEM:' . $it->id,
                                'label' => "{$prefix}{$it->part_name} [{$it->type} · {$comp} · Stok: {$stock} {$it->uom}]",
                            ];
                        })->values();
                }
            }

            $lotPeriodMeta = $this->currentLotPeriodMeta();

            return view('material_outs.scanner', compact('allScansData', 'ppicOptions', 'lotPeriodMeta'));
        }

        $historyPeriod = $this->resolveHistoryPeriod($request);

        $materialOutsQuery = MaterialOut::with(['materialItem.company', 'targetItem.company', 'user', 'correctedBy']);
        $this->applyHistoryPeriodFilter($materialOutsQuery, $historyPeriod);

        $materialOuts = $materialOutsQuery
            ->orderBy('date_time', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        // Gunakan withTrashed() agar riwayat & komponen pendamping dari BOM arsip tetap terbaca utuh
        $allBoms = $materialOuts->isNotEmpty()
            ? Bom::withTrashed()
                ->with(['process', 'inputItem.inventoryStock', 'outputItem'])
                ->orderByRaw('deleted_at IS NULL DESC')
                ->orderBy('id', 'asc')
                ->get()
            : collect();

        foreach ($materialOuts as $row) {
            $meta          = Bom::resolveMeta((int) $row->material_item_id, (int) $row->target_item_id, $allBoms, $row->bom_group);
            $row->bom_type = $meta['bom_type'];
            $rawEst        = $meta['qty_usage'] > 0 ? ((float) $row->qty / $meta['qty_usage']) : 0;
            $estOut        = abs($rawEst - round($rawEst)) < 0.001 ? round($rawEst) : round($rawEst, 2);

            $compList = [];
            foreach ($meta['companions'] as $comp) {
                $cQty = round($estOut * (float) $comp->qty_usage, 2);
                if ($cQty > 0 && $comp->inputItem) {
                    $compList[] = [
                        'part_no'   => $comp->inputItem->part_no ?: '-',
                        'part_name' => $comp->inputItem->part_name,
                        'uom'       => $comp->inputItem->uom,
                        'qty'       => $cQty,
                    ];
                }
            }
            $row->companion_list = $compList;
        }

        $stockMap = $materialOuts->isNotEmpty()
            ? InventoryStock::whereIn('item_id', $materialOuts->pluck('material_item_id')->unique())
                ->pluck('current_stock', 'item_id')
            : collect();

        $lotRowsByKey = $materialOuts->isNotEmpty()
            ? LotTracer::whereIn('lot_number', $materialOuts->pluck('lot_number')->unique())
                ->get()
                ->groupBy(fn ($l) => $l->lot_number . '|' . $l->material_item_id)
            : collect();

        $minRequiredMap = [];
        $lotFinishMap   = [];
        foreach ($lotRowsByKey as $k => $lRows) {
            $maxMinReq = 0.0;
            foreach ($lRows as $lt) {
                $metaLt = Bom::resolveMeta((int) $lt->material_item_id, (int) $lt->target_item_id, $allBoms, $lt->bom_group);
                $minReq = round((float) $lt->qty_material_return + ((float) $lt->actual_qty_prod * $metaLt['qty_usage']), 2);
                if ($minReq > $maxMinReq) {
                    $maxMinReq = $minReq;
                }
            }
            $minRequiredMap[$k] = $maxMinReq;
            $lotFinishMap[$k]   = $lRows->contains('status_lot', 'FINISH');
        }

        $groupedOuts = $materialOuts->groupBy('lot_number')->map(function ($rows, $lotNo) use ($lotFinishMap) {
            $first   = $rows->first();
            $bomType = $first->bom_type ?: 'SINGLE';

            $companionsMerged = [];
            foreach ($rows as $r) {
                foreach ($r->companion_list as $c) {
                    $k = $c['part_no'] . '|' . $c['part_name'];
                    if (!isset($companionsMerged[$k])) {
                        $companionsMerged[$k] = $c;
                    } else {
                        $companionsMerged[$k]['qty'] = round($companionsMerged[$k]['qty'] + $c['qty'], 2);
                    }
                }
            }

            $outputs = $rows->map(fn ($r) => [
                'id'        => $r->id,
                'part_no'   => $r->targetItem?->part_no ?: '-',
                'part_name' => $r->targetItem?->part_name ?? '-',
                'type'      => $r->targetItem?->type ?? '-',
                'uom'       => $r->targetItem?->uom ?? 'PCS',
            ])->values();

            $searchStr = strtolower(
                $lotNo . ' ' .
                $bomType . ' ' .
                ($first->user?->name ?? 'Operator') . ' ' .
                ($first->materialItem?->part_no ?? '') . ' ' .
                ($first->materialItem?->part_name ?? '') . ' ' .
                collect($companionsMerged)->pluck('part_name')->implode(' ') . ' ' .
                $outputs->pluck('part_no')->implode(' ') . ' ' .
                $outputs->pluck('part_name')->implode(' ')
            );

            $isCorrected = $rows->contains('qty_check', 'DIKOREKSI');
            $auditRow    = $rows->first(fn ($r) => $r->qty_check === 'DIKOREKSI') ?? $first;
            $lotKey      = $lotNo . '|' . $first->material_item_id;

            return [
                'lot_number'        => $lotNo,
                'bom_type'          => $bomType,
                'first'             => $first,
                'rows'              => $rows,
                'qty_trigger'       => (float) $first->qty,
                'companions'        => array_values($companionsMerged),
                'outputs'           => $outputs,
                'status_label'      => $isCorrected ? 'DIKOREKSI' : 'TERCATAT',
                'lot_is_finish'     => (bool) ($lotFinishMap[$lotKey] ?? false),
                'qty_original'      => $auditRow->qty_original !== null ? floatval($auditRow->qty_original) : null,
                'corrected_by_name' => $auditRow->correctedBy?->name ?? null,
                'corrected_at_fmt'  => $auditRow->corrected_at ? Carbon::parse($auditRow->corrected_at)->format('d M Y, H:i') : null,
                'correction_notes'  => $auditRow->correction_notes ?: null,
                'search_index'      => $searchStr,
                'date_only'         => Carbon::parse($first->date_time)->format('Y-m-d'),
                'time_only'         => Carbon::parse($first->date_time)->format('H:i'),
            ];
        })->values();

        $groups = $groupedOuts;

        return view('material_outs.index', compact(
            'materialOuts',
            'groupedOuts',
            'groups',
            'stockMap',
            'minRequiredMap',
            'lotFinishMap',
            'historyPeriod'
        ));
    }

    public function lookup(Request $request)
    {
        $step    = (int) $request->query('step', 1);
        $rawCode = trim((string) $request->query('code', ''));

        if ($rawCode === '') {
            return response()->json([
                'ok'      => false,
                'message' => 'Kode QR / Part wajib diisi.',
            ]);
        }

        $item = Item::findActiveByScanCode($rawCode, ['company', 'inventoryStock']);

        if (!$item) {
            return response()->json([
                'ok'      => false,
                'message' => "Kode \"{$rawCode}\" tidak ditemukan.",
            ]);
        }

        $formatItem = fn (Item $it) => [
            'id'           => $it->id,
            'part_no'      => $it->part_no ? strtoupper(trim($it->part_no)) : '',
            'part_name'    => strtoupper(trim($it->part_name)),
            'type'         => $it->type,
            'uom'          => $it->uom,
            'company_code' => $it->company->company_code ?? 'INTERNAL',
            'company_type' => $it->company->type_company ?? 'INTERNAL',
            'stock'        => $it->inventoryStock ? (float) $it->inventoryStock->current_stock : 0.0,
        ];

        $compType = $item->company->type_company ?? 'INTERNAL';

        if ($step === 1) {
            if (!in_array($item->type, ['RM', 'KOMPONEN', 'FG/KOMPONEN'], true) || !in_array($compType, ['SUPPLIER', 'INTERNAL'], true)) {
                return response()->json([
                    'ok'      => false,
                    'message' => "{$item->part_name} tidak sesuai sebagai Material Input.",
                ]);
            }

            // Hanya BOM aktif (deleted_at IS NULL) yang diizinkan untuk transaksi Material Out baru
            $activeTriggers = Bom::with(['outputItem.company', 'process'])
                ->where('input_item_id', $item->id)
                ->where('is_trigger', true)
                ->get();

            if ($activeTriggers->isEmpty()) {
                return response()->json([
                    'ok'      => false,
                    'message' => "{$item->part_name} belum terdaftar sebagai Trigger di BOM.",
                ]);
            }

            $stock = $item->inventoryStock ? (float) $item->inventoryStock->current_stock : 0.0;
            if ($stock <= 0) {
                return response()->json([
                    'ok'      => false,
                    'message' => "Stok {$item->part_name} kosong (0 {$item->uom}).",
                ]);
            }

            // Daftar Target Output aktif pada BOM untuk Searchable Dropdown Langkah 2 (PPIC & Staff)
            $step2Options = $activeTriggers
                ->groupBy('output_item_id')
                ->map(function ($rows) {
                    $outIt = $rows->first()?->outputItem;
                    if (!$outIt || $outIt->trashed()) {
                        return null;
                    }
                    $outCompType = $outIt->company?->type_company ?? 'INTERNAL';
                    if (!in_array($outIt->type, ['FG', 'KOMPONEN', 'FG/KOMPONEN'], true) || !in_array($outCompType, ['INTERNAL', 'CUSTOMER'], true)) {
                        return null;
                    }
                    $procNames = $rows->map(fn ($b) => $b->process?->process_name)
                        ->filter()
                        ->unique()
                        ->implode(', ');
                    $prefix   = $outIt->part_no ? ($outIt->part_no . ' — ') : '';
                    $procPart = $procNames !== '' ? " · {$procNames}" : '';

                    return [
                        'sort_name' => mb_strtoupper((string) $outIt->part_name, 'UTF-8'),
                        'code'      => 'ITEM:' . $outIt->id,
                        'label'     => "{$prefix}{$outIt->part_name} [{$outIt->type}{$procPart}]",
                    ];
                })
                ->filter()
                ->sortBy('sort_name')
                ->map(fn ($r) => ['code' => $r['code'], 'label' => $r['label']])
                ->values()
                ->all();

            if (empty($step2Options)) {
                return response()->json([
                    'ok'      => false,
                    'message' => "{$item->part_name} tidak memiliki Target Output aktif pada resep BOM.",
                ]);
            }

            return response()->json([
                'ok'            => true,
                'item'          => $formatItem($item),
                'step2_options' => $step2Options,
            ]);
        }

        // STEP 2: Validasi Target Output & muat grup BOM aktif + stok pendamping + existing lots bulan berjalan
        $materialItem = Item::with(['company', 'inventoryStock'])->find((int) $request->query('material_item_id', 0));
        if (!$materialItem) {
            return response()->json([
                'ok'      => false,
                'message' => 'Material Input tidak ditemukan. Silakan ulangi dari Langkah 1.',
            ]);
        }

        if (!in_array($item->type, ['FG', 'KOMPONEN', 'FG/KOMPONEN'], true) || !in_array($compType, ['INTERNAL', 'CUSTOMER'], true)) {
            return response()->json([
                'ok'      => false,
                'message' => "{$item->part_name} tidak sesuai sebagai Target Output.",
            ]);
        }

        $matchedTriggers = Bom::with('process')
            ->where('input_item_id', $materialItem->id)
            ->where('output_item_id', $item->id)
            ->where('is_trigger', true)
            ->get();

        if ($matchedTriggers->isEmpty()) {
            return response()->json([
                'ok'      => false,
                'message' => "Pasangan {$materialItem->part_name} → {$item->part_name} tidak ada di BOM.",
            ]);
        }

        $candidateGroups = [];
        $inactiveItems   = [];

        foreach ($matchedTriggers as $mt) {
            $groupKey   = trim((string) ($mt->bom_group ?? ''));
            $displayKey = $groupKey !== '' ? $groupKey : ('LEGACY-' . $mt->process_id . '-' . $mt->output_item_id);

            if ($groupKey !== '' && (str_starts_with($groupKey, 'MO-') || str_starts_with($groupKey, 'CB-'))) {
                $triggerBomsInGroup = Bom::with(['outputItem', 'process'])
                    ->where('bom_group', $mt->bom_group)
                    ->where('input_item_id', $materialItem->id)
                    ->where('is_trigger', true)
                    ->get();
            } else {
                $mt->loadMissing(['outputItem', 'process']);
                $triggerBomsInGroup = collect([$mt]);
            }

            $triggersPayload   = [];
            $companionsPayload = [];
            $groupHasInactive  = false;

            foreach ($triggerBomsInGroup as $tBom) {
                $outIt = $tBom->outputItem;
                if (!$outIt || $outIt->trashed()) {
                    $groupHasInactive = true;
                    $inactiveItems[$tBom->output_item_id] = $outIt?->part_name ?? ('Item #' . $tBom->output_item_id);
                    continue;
                }

                $triggersPayload[] = [
                    'output_item_id'    => $tBom->output_item_id,
                    'part_no'           => $outIt->part_no ? strtoupper(trim($outIt->part_no)) : '-',
                    'part_name'         => strtoupper(trim($outIt->part_name)),
                    'uom'               => $outIt->uom ?? 'PCS',
                    'qty_usage'         => (float) $tBom->qty_usage,
                    'qty_usage_display' => $tBom->formatted_qty_usage,
                ];

                $compQuery = Bom::with(['inputItem.inventoryStock'])
                    ->where('process_id', $tBom->process_id)
                    ->where('output_item_id', $tBom->output_item_id)
                    ->where('is_trigger', false);

                $tBomGroup = trim((string) ($tBom->bom_group ?? ''));
                if ($tBomGroup !== '') {
                    $compQuery->where('bom_group', $tBom->bom_group);
                } else {
                    $compQuery->where(function ($q) {
                        $q->whereNull('bom_group')->orWhere('bom_group', '');
                    });
                }

                foreach ($compQuery->get() as $cBom) {
                    $cIt = $cBom->inputItem;
                    if (!$cIt || $cIt->trashed()) {
                        $groupHasInactive = true;
                        $inactiveItems[$cBom->input_item_id] = $cIt?->part_name ?? ('Item #' . $cBom->input_item_id);
                        continue;
                    }

                    $companionsPayload[] = [
                        'output_item_id' => $cBom->output_item_id,
                        'input_item_id'  => $cIt->id,
                        'part_no'        => $cIt->part_no ? strtoupper(trim($cIt->part_no)) : '-',
                        'part_name'      => strtoupper(trim($cIt->part_name)),
                        'uom'            => $cIt->uom ?? '',
                        'stock'          => $cIt->inventoryStock ? (float) $cIt->inventoryStock->current_stock : 0.0,
                        'qty_usage'      => (float) $cBom->qty_usage,
                    ];
                }
            }

            if ($groupHasInactive || empty($triggersPayload)) {
                continue;
            }

            $outputsLabel = collect($triggersPayload)
                ->map(fn ($o) => $o['part_no'] !== '-' ? $o['part_no'] : $o['part_name'])
                ->implode(' + ');

            $candidateGroups[] = [
                'bom_group'     => $displayKey,
                'bom_group_raw' => $groupKey,
                'group_type'    => $mt->group_type,
                'process_name'  => $mt->process?->process_name ?? '-',
                'process_code'  => strtoupper(trim((string) ($mt->process?->process_code ?? ''))),
                'outputs_label' => $outputsLabel,
                'triggers'      => $triggersPayload,
                'companions'    => $companionsPayload,
            ];
        }

        if (empty($candidateGroups)) {
            $inactiveList = implode(', ', array_values($inactiveItems));
            return response()->json([
                'ok'      => false,
                'message' => $inactiveList !== ''
                    ? "Resep BOM untuk {$materialItem->part_name} → {$item->part_name} tidak dapat digunakan karena terdapat item nonaktif: {$inactiveList}."
                    : "Pasangan {$materialItem->part_name} → {$item->part_name} tidak memiliki resep BOM aktif yang valid.",
            ]);
        }

        // Cukup kirim Lot periode berjalan (prefix YY + bulan A-L) karena Lot baru dikunci pada periode server
        $periodMeta   = $this->currentLotPeriodMeta();
        $existingLots = LotTracer::where('lot_number', 'like', $periodMeta['period'] . '%')
            ->distinct()
            ->pluck('lot_number')
            ->values()
            ->all();

        return response()->json([
            'ok'               => true,
            'material_item'    => $formatItem($materialItem),
            'item'             => $formatItem($item),
            'candidate_groups' => $candidateGroups,
            'existing_lots'    => $existingLots,
            'lot_period_meta'  => $periodMeta,
        ]);
    }

    public function store(Request $request)
    {
        $request->merge([
            'lot_number' => strtoupper(trim((string) $request->lot_number)),
        ]);

        $request->validate([
            'material_item_id' => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'target_item_id'   => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'lot_number'       => ['required', 'string', 'regex:' . LotTracer::LOT_REGEX],
            'qty'              => 'required',
            'bom_group'        => 'nullable|string',
        ], [
            'material_item_id.exists' => 'Material Input tidak ditemukan atau sudah dinonaktifkan.',
            'target_item_id.exists'   => 'Target Output tidak ditemukan atau sudah dinonaktifkan.',
            'lot_number.regex'        => LotTracer::LOT_FORMAT_ERROR,
        ]);

        $qtyOut = round(BomController::evaluateMath($request->qty), 2);
        if ($qtyOut <= 0) {
            return back()->withInput()->with('error', 'Qty harus lebih dari 0.');
        }
        if ($qtyOut > Item::MAX_QTY) {
            return back()->withInput()->with('error', 'Qty melebihi batas maksimal 99.999.999,99.');
        }

        $materialItem = Item::with('company')->findOrFail($request->material_item_id);
        $targetItem   = Item::with('company')->findOrFail($request->target_item_id);

        $matCompanyType = $materialItem->company->type_company ?? '';
        if (!in_array($materialItem->type, ['RM', 'KOMPONEN', 'FG/KOMPONEN'], true) || !in_array($matCompanyType, ['SUPPLIER', 'INTERNAL'], true)) {
            return back()->withInput()->with('error', 'Material Input wajib RM, KOMPONEN, atau FG/KOMPONEN (SUPPLIER/INTERNAL).');
        }

        $tgtCompanyType = $targetItem->company->type_company ?? '';
        if (!in_array($targetItem->type, ['FG', 'KOMPONEN', 'FG/KOMPONEN'], true) || !in_array($tgtCompanyType, ['INTERNAL', 'CUSTOMER'], true)) {
            return back()->withInput()->with('error', 'Target Output wajib FG, KOMPONEN, atau FG/KOMPONEN (INTERNAL/CUSTOMER).');
        }

        // Hanya BOM aktif yang boleh dipakai untuk transaksi Material Out baru
        $bomQuery = Bom::with(['outputItem', 'process'])
            ->where('input_item_id', $materialItem->id)
            ->where('output_item_id', $targetItem->id)
            ->where('is_trigger', true);

        if ($request->filled('bom_group')) {
            $bomQuery->where('bom_group', $request->bom_group);
        }

        $triggerBom = $bomQuery->first();
        if (!$triggerBom) {
            return back()->withInput()->with('error', 'Pasangan Material & Target Output tidak terdaftar sebagai Trigger di BOM.');
        }

        $procName     = $triggerBom->process?->process_name ?? 'Proses';
        $expectedCode = strtoupper(trim((string) ($triggerBom->process?->process_code ?? '')));
        if ($expectedCode === '' || !preg_match('/^[A-Z]$/', $expectedCode)) {
            return back()->withInput()->with('error', "Proses {$procName} belum memiliki Kode Proses (1 huruf). Atur terlebih dahulu di menu Manufacture Process.");
        }

        $periodMeta        = $this->currentLotPeriodMeta();
        $expectedYear      = $periodMeta['year'];
        $expectedMonthCode = $periodMeta['month_code'];
        $sampleLot         = $expectedYear . $expectedMonthCode . $expectedCode . '0001';

        $lotYear      = substr($request->lot_number, 0, 2);
        $lotMonthCode = substr($request->lot_number, 2, 1);
        $lotProcCode  = substr($request->lot_number, 3, 1);

        if ($lotYear !== $expectedYear) {
            return back()->withInput()->with('error', "Tahun pada Nomor Lot ({$lotYear}) tidak sesuai dengan tahun berjalan ({$periodMeta['year_full']}, wajib {$expectedYear}, contoh: {$sampleLot}).");
        }

        if ($lotMonthCode !== $expectedMonthCode) {
            return back()->withInput()->with('error', "Bulan pada Nomor Lot ({$lotMonthCode}) tidak sesuai dengan bulan berjalan ({$periodMeta['month_name']}, wajib huruf {$expectedMonthCode}, contoh: {$sampleLot}).");
        }

        if ($lotProcCode !== $expectedCode) {
            return back()->withInput()->with('error', "Kode proses pada Nomor Lot ({$lotProcCode}) tidak sesuai dengan proses {$procName} (wajib huruf {$expectedCode}, contoh: {$sampleLot}).");
        }

        $groupKey = trim((string) ($triggerBom->bom_group ?? ''));
        if ($groupKey !== '' && (str_starts_with($groupKey, 'MO-') || str_starts_with($groupKey, 'CB-'))) {
            $triggerBomsInGroup = Bom::with('outputItem')
                ->where('bom_group', $triggerBom->bom_group)
                ->where('input_item_id', $materialItem->id)
                ->where('is_trigger', true)
                ->get();
        } else {
            $triggerBomsInGroup = collect([$triggerBom]);
        }

        $companionDeductions = [];
        foreach ($triggerBomsInGroup as $tBom) {
            if (!$tBom->outputItem || $tBom->outputItem->trashed()) {
                $outName = $tBom->outputItem?->part_name ?? ('Item #' . $tBom->output_item_id);
                return back()->withInput()->with('error', "Target Output {$outName} pada grup BOM ini sudah dinonaktifkan. Perbarui resep BOM terlebih dahulu.");
            }

            $rawEst       = (float) $tBom->qty_usage > 0 ? ($qtyOut / (float) $tBom->qty_usage) : 0;
            $estTargetQty = abs($rawEst - round($rawEst)) < 0.001 ? round($rawEst) : round($rawEst, 2);

            if ($estTargetQty > Item::MAX_QTY) {
                return back()->withInput()->with('error', 'Target estimasi hasil produksi melebihi batas maksimal 99.999.999,99.');
            }

            $compQuery = Bom::with('inputItem')
                ->where('process_id', $tBom->process_id)
                ->where('output_item_id', $tBom->output_item_id)
                ->where('is_trigger', false);

            $tBomGroup = trim((string) ($tBom->bom_group ?? ''));
            if ($tBomGroup !== '') {
                $compQuery->where('bom_group', $tBom->bom_group);
            } else {
                $compQuery->where(function ($q) {
                    $q->whereNull('bom_group')->orWhere('bom_group', '');
                });
            }

            foreach ($compQuery->get() as $compBom) {
                if (!$compBom->inputItem || $compBom->inputItem->trashed()) {
                    $cName = $compBom->inputItem?->part_name ?? ('Item #' . $compBom->input_item_id);
                    return back()->withInput()->with('error', "Komponen pendamping {$cName} pada resep BOM ini sudah dinonaktifkan. Perbarui resep BOM terlebih dahulu.");
                }

                $needed = round($estTargetQty * (float) $compBom->qty_usage, 2);
                if ($needed > 0) {
                    $cId = (int) $compBom->input_item_id;
                    if (!isset($companionDeductions[$cId])) {
                        $companionDeductions[$cId] = [
                            'item'   => $compBom->inputItem,
                            'needed' => 0.0,
                        ];
                    }
                    $companionDeductions[$cId]['needed'] = round($companionDeductions[$cId]['needed'] + $needed, 2);
                }
            }
        }

        // Hitung Std Day 1 di luar kunci database agar durasi lockForUpdate() minimal
        $stdMap = Item::computeStdDay1Map();

        try {
            DB::transaction(function () use ($request, $materialItem, $triggerBomsInGroup, $triggerBom, $groupKey, $qtyOut, $companionDeductions, $stdMap) {
                if (LotTracer::where('lot_number', $request->lot_number)->lockForUpdate()->exists()) {
                    throw new \RuntimeException("Nomor Lot {$request->lot_number} sudah terdaftar.");
                }

                // Urutkan ID item sebelum lockForUpdate() untuk mencegah potensi deadlock multi-transaksi
                $lockItemIds = array_values(array_unique(array_merge(
                    [(int) $materialItem->id],
                    array_map('intval', array_keys($companionDeductions))
                )));
                sort($lockItemIds, SORT_NUMERIC);

                $lockedStocks = [];
                foreach ($lockItemIds as $itemId) {
                    InventoryStock::firstOrCreate(
                        ['item_id' => $itemId],
                        ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                    );
                    $lockedStocks[$itemId] = InventoryStock::where('item_id', $itemId)->lockForUpdate()->first();
                }

                $matStock = $lockedStocks[(int) $materialItem->id];
                if (round((float) $matStock->current_stock - $qtyOut, 2) < 0) {
                    throw new \RuntimeException('Stok kurang. Tersedia: ' . floatval($matStock->current_stock) . " {$materialItem->uom}.");
                }

                foreach ($companionDeductions as $cId => $cData) {
                    $cStock = $lockedStocks[(int) $cId];
                    if (round((float) $cStock->current_stock - $cData['needed'], 2) < 0) {
                        $cName = $cData['item']?->part_name ?? 'Komponen';
                        $cUom  = $cData['item']?->uom ?? '';
                        throw new \RuntimeException("Stok pendamping {$cName} kurang (butuh " . floatval($cData['needed']) . ', tersedia ' . floatval($cStock->current_stock) . " {$cUom}).");
                    }
                }

                $nextMatStock            = round((float) $matStock->current_stock - $qtyOut, 2);
                $matStock->current_stock = $nextMatStock;
                $matStock->status_stock  = array_key_exists((int) $materialItem->id, $stdMap)
                    ? InventoryStock::classifyStatus($nextMatStock, (float) $stdMap[(int) $materialItem->id])
                    : $matStock->calculateDynamicStatus();
                $matStock->save();

                foreach ($companionDeductions as $cId => $cData) {
                    $cStock                = $lockedStocks[(int) $cId];
                    $nextCompStock         = round((float) $cStock->current_stock - $cData['needed'], 2);
                    $cStock->current_stock = $nextCompStock;
                    $cStock->status_stock  = array_key_exists((int) $cId, $stdMap)
                        ? InventoryStock::classifyStatus($nextCompStock, (float) $stdMap[(int) $cId])
                        : $cStock->calculateDynamicStatus();
                    $cStock->save();
                }

                foreach ($triggerBomsInGroup as $tBom) {
                    $tBomGrp    = trim((string) ($tBom->bom_group ?? ''));
                    $savedGroup = $tBomGrp !== '' ? $tBom->bom_group : ($groupKey !== '' ? $triggerBom->bom_group : null);

                    MaterialOut::create([
                        'date_time'        => now(),
                        'user_id'          => Auth::id(),
                        'material_item_id' => $materialItem->id,
                        'target_item_id'   => $tBom->output_item_id,
                        'lot_number'       => $request->lot_number,
                        'bom_group'        => $savedGroup,
                        'qty'              => $qtyOut,
                        'qty_check'        => 'TERCATAT',
                    ]);

                    $rawEst = (float) $tBom->qty_usage > 0 ? ($qtyOut / (float) $tBom->qty_usage) : 0;
                    $estQty = abs($rawEst - round($rawEst)) < 0.001 ? round($rawEst) : round($rawEst, 2);

                    LotTracer::create([
                        'lot_number'          => $request->lot_number,
                        'bom_group'           => $savedGroup,
                        'process_id'          => $tBom->process_id,
                        'material_item_id'    => $materialItem->id,
                        'target_item_id'      => $tBom->output_item_id,
                        'qty_material_out'    => $qtyOut,
                        'qty_material_return' => 0,
                        'target_qty_estimasi' => $estQty,
                        'actual_qty_prod'     => 0,
                        'qty_ng'              => 0,
                        'qty_wip'             => $estQty,
                        'status_lot'          => 'ON PROGRESS',
                    ]);
                }
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan transaksi Material Out.', [
                'user_id'          => Auth::id(),
                'material_item_id' => $materialItem->id,
                'target_item_id'   => $targetItem->id,
                'lot_number'       => $request->lot_number,
                'error'            => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan Material Out. Silakan coba lagi.');
        }

        $redirectParams = $request->input('mode') === 'scanner' ? ['mode' => 'scanner'] : [];
        return redirect()->route('material_outs.index', $redirectParams)
            ->with('success', "Material Out Lot {$request->lot_number} (-" . floatval($qtyOut) . " {$materialItem->uom}) tersimpan.");
    }

    public function verifyBatch(Request $request)
    {
        $items = $request->input('items', []);
        if (!is_array($items) || empty($items)) {
            return back()->with('error', 'Tidak ada koreksi yang disimpan.');
        }
        ksort($items, SORT_NUMERIC);

        // Gunakan withTrashed() agar koreksi pada Lot berjalan yang BOM-nya telah diarsipkan tetap konsisten
        $allBoms = Bom::withTrashed()
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();
        $stdMap    = Item::computeStdDay1Map();
        $processed = 0;

        try {
            DB::transaction(function () use ($items, $allBoms, $stdMap, &$processed) {
                foreach ($items as $id => $data) {
                    $newQty = StockAdjustmentController::parseSignedCalculatorValue($data['actual_qty'] ?? null);
                    if ($newQty === null || $newQty <= 0) {
                        throw new \RuntimeException('Format Qty koreksi tidak valid (wajib > 0).');
                    }
                    if ($newQty > Item::MAX_QTY) {
                        throw new \RuntimeException('Qty koreksi melebihi batas maksimal 99.999.999,99.');
                    }

                    $notesRaw = trim((string) ($data['correction_notes'] ?? ''));
                    $notes    = $notesRaw !== '' ? mb_substr($notesRaw, 0, 500) : null;

                    $matOut = MaterialOut::lockForUpdate()->find($id);
                    if (!$matOut) {
                        throw new \RuntimeException('Data transaksi Material Out tidak ditemukan.');
                    }

                    $lotRows = LotTracer::where('lot_number', $matOut->lot_number)
                        ->where('material_item_id', $matOut->material_item_id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    if ($lotRows->contains('status_lot', 'FINISH')) {
                        throw new \RuntimeException("Lot {$matOut->lot_number} sudah berstatus FINISH sehingga Material Out tidak dapat dikoreksi.");
                    }

                    $oldQty      = (float) $matOut->qty;
                    $diffTrigger = round($newQty - $oldQty, 2);

                    $siblingOuts = MaterialOut::where('lot_number', $matOut->lot_number)
                        ->where('material_item_id', $matOut->material_item_id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    if ($diffTrigger != 0) {
                        if ($diffTrigger < 0) {
                            foreach ($lotRows as $lt) {
                                $metaLt      = Bom::resolveMeta((int) $lt->material_item_id, (int) $lt->target_item_id, $allBoms, $lt->bom_group);
                                $minRequired = round((float) $lt->qty_material_return + ((float) $lt->actual_qty_prod * $metaLt['qty_usage']), 2);
                                if ($newQty < $minRequired - 0.0001) {
                                    throw new \RuntimeException('Qty koreksi tidak boleh lebih kecil dari total material yang sudah diretur dan terpakai produksi (minimal ' . floatval($minRequired) . ').');
                                }
                            }
                        }

                        // Hitung total selisih setiap komponen pendamping lintas sibling (selaras pembulatan dengan store)
                        $companionDiffs = [];
                        $siblingMetas   = [];

                        foreach ($siblingOuts as $sib) {
                            $meta                   = Bom::resolveMeta((int) $sib->material_item_id, (int) $sib->target_item_id, $allBoms, $sib->bom_group);
                            $siblingMetas[$sib->id] = $meta;

                            $rawOldEst = $meta['qty_usage'] > 0 ? ($oldQty / $meta['qty_usage']) : 0;
                            $oldEst    = abs($rawOldEst - round($rawOldEst)) < 0.001 ? round($rawOldEst) : round($rawOldEst, 2);
                            $rawNewEst = $meta['qty_usage'] > 0 ? ($newQty / $meta['qty_usage']) : 0;
                            $newEst    = abs($rawNewEst - round($rawNewEst)) < 0.001 ? round($rawNewEst) : round($rawNewEst, 2);

                            if ($newEst > Item::MAX_QTY) {
                                throw new \RuntimeException('Target estimasi hasil produksi hasil koreksi melebihi batas maksimal 99.999.999,99.');
                            }

                            foreach ($meta['companions'] as $compBom) {
                                $oldComp  = round($oldEst * (float) $compBom->qty_usage, 2);
                                $newComp  = round($newEst * (float) $compBom->qty_usage, 2);
                                $diffComp = round($newComp - $oldComp, 2);
                                if ($diffComp != 0) {
                                    $cId                  = (int) $compBom->input_item_id;
                                    $companionDiffs[$cId] = round(($companionDiffs[$cId] ?? 0.0) + $diffComp, 2);
                                }
                            }
                        }

                        // Urutkan seluruh item_id sebelum lockForUpdate() untuk mencegah deadlock
                        $lockItemIds = array_values(array_unique(array_merge(
                            [(int) $matOut->material_item_id],
                            array_map('intval', array_keys($companionDiffs))
                        )));
                        sort($lockItemIds, SORT_NUMERIC);

                        $lockedStocks = [];
                        foreach ($lockItemIds as $itemId) {
                            InventoryStock::firstOrCreate(
                                ['item_id' => $itemId],
                                ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                            );
                            $lockedStocks[$itemId] = InventoryStock::where('item_id', $itemId)->lockForUpdate()->first();
                        }

                        $matStock     = $lockedStocks[(int) $matOut->material_item_id];
                        $nextMatStock = round((float) $matStock->current_stock - $diffTrigger, 2);
                        if ($diffTrigger > 0 && $nextMatStock < 0) {
                            throw new \RuntimeException('Stok Material Trigger tidak cukup untuk koreksi.');
                        }
                        if ($nextMatStock > Item::MAX_QTY) {
                            throw new \RuntimeException('Stok Material Trigger melebihi batas maksimal 99.999.999,99.');
                        }

                        foreach ($companionDiffs as $cId => $diffComp) {
                            if ($diffComp == 0) {
                                continue;
                            }
                            $cStock        = $lockedStocks[(int) $cId];
                            $nextCompStock = round((float) $cStock->current_stock - $diffComp, 2);
                            if ($diffComp > 0 && $nextCompStock < 0) {
                                throw new \RuntimeException('Stok komponen pendamping tidak cukup untuk koreksi.');
                            }
                            if ($nextCompStock > Item::MAX_QTY) {
                                throw new \RuntimeException('Stok komponen pendamping melebihi batas maksimal 99.999.999,99.');
                            }
                        }

                        $matStock->current_stock = $nextMatStock;
                        $matStock->status_stock  = array_key_exists((int) $matOut->material_item_id, $stdMap)
                            ? InventoryStock::classifyStatus($nextMatStock, (float) $stdMap[(int) $matOut->material_item_id])
                            : $matStock->calculateDynamicStatus();
                        $matStock->save();

                        foreach ($companionDiffs as $cId => $diffComp) {
                            if ($diffComp == 0) {
                                continue;
                            }
                            $cStock                = $lockedStocks[(int) $cId];
                            $nextCompStock         = round((float) $cStock->current_stock - $diffComp, 2);
                            $cStock->current_stock = $nextCompStock;
                            $cStock->status_stock  = array_key_exists((int) $cId, $stdMap)
                                ? InventoryStock::classifyStatus($nextCompStock, (float) $stdMap[(int) $cId])
                                : $cStock->calculateDynamicStatus();
                            $cStock->save();
                        }

                        foreach ($siblingOuts as $sib) {
                            $meta = $siblingMetas[$sib->id];

                            $updatePayload = [
                                'qty'              => $newQty,
                                'qty_check'        => 'DIKOREKSI',
                                'corrected_by'     => Auth::id(),
                                'corrected_at'     => now(),
                                'correction_notes' => $notes,
                            ];
                            if ($sib->qty_original === null) {
                                $updatePayload['qty_original'] = (float) $sib->qty;
                            }
                            $sib->update($updatePayload);

                            $lot = $lotRows->firstWhere('target_item_id', $sib->target_item_id);
                            if ($lot) {
                                $netMat    = max(0, $newQty - (float) $lot->qty_material_return);
                                $rawEst    = $meta['qty_usage'] > 0 ? ($netMat / $meta['qty_usage']) : 0;
                                $estTarget = abs($rawEst - round($rawEst)) < 0.001 ? round($rawEst) : round($rawEst, 2);
                                $wip       = $lot->status_lot === 'FINISH' ? 0 : round(max(0, $estTarget - (float) $lot->actual_qty_prod), 2);

                                $lot->update([
                                    'qty_material_out'    => $newQty,
                                    'target_qty_estimasi' => $estTarget,
                                    'qty_wip'             => $wip,
                                ]);
                            }
                        }
                    } else {
                        foreach ($siblingOuts as $sib) {
                            $updatePayload = [
                                'qty_check'        => 'DIKOREKSI',
                                'corrected_by'     => Auth::id(),
                                'corrected_at'     => now(),
                                'correction_notes' => $notes,
                            ];
                            if ($sib->qty_original === null) {
                                $updatePayload['qty_original'] = (float) $sib->qty;
                            }
                            $sib->update($updatePayload);
                        }
                    }

                    $processed++;
                }
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan koreksi Material Out.', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat menyimpan koreksi Material Out. Silakan coba lagi.');
        }

        if ($processed === 0) {
            return back()->with('error', 'Tidak ada koreksi yang disimpan.');
        }

        return redirect()->route('material_outs.index')->with('success', 'Koreksi Material Out tersimpan.');
    }
}