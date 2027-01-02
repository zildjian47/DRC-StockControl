<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\Production;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ProductionController extends Controller
{
    use ResolvesHistoryPeriod;

    public function index(Request $request)
    {
        if ($request->query('mode') === 'scanner') {
            $allScansData = Production::with(['item.company', 'user'])
                ->orderBy('date_time', 'desc')
                ->orderBy('id', 'desc')
                ->limit(300)
                ->get()
                ->map(function ($s) {
                    $dt = Carbon::parse($s->date_time);
                    return [
                        'id'         => $s->id,
                        'date'       => $dt->format('Y-m-d'),
                        'time'       => $dt->format('H:i'),
                        'date_fmt'   => $dt->format('d M Y, H:i'),
                        'lot_number' => $s->lot_number,
                        'part_no'    => $s->item?->part_no ?: '-',
                        'part_name'  => $s->item?->part_name ?? '-',
                        'uom'        => $s->item?->uom ?? 'PCS',
                        'qty'        => (float) $s->qty,
                        'user_name'  => $s->user?->name ?? 'Operator',
                    ];
                })->values();

            $ppicOptions = collect();
            if ($request->user()?->isPpic()) {
                $wipByTarget = LotTracer::where('status_lot', 'ON PROGRESS')
                    ->where('qty_wip', '>', 0)
                    ->select('target_item_id', DB::raw('COUNT(*) as lot_cnt'), DB::raw('SUM(qty_wip) as sum_wip'))
                    ->groupBy('target_item_id')
                    ->get()
                    ->keyBy('target_item_id');

                if ($wipByTarget->isNotEmpty()) {
                    $ppicOptions = Item::with('company')
                        ->whereIn('id', $wipByTarget->keys()->all())
                        ->whereIn('type', ['FG', 'FG/KOMPONEN', 'KOMPONEN'])
                        ->whereHas('company', fn ($q) => $q->whereIn('type_company', ['INTERNAL', 'CUSTOMER']))
                        ->orderBy('part_name', 'asc')
                        ->get()
                        ->map(function (Item $it) use ($wipByTarget) {
                            $meta   = $wipByTarget->get($it->id);
                            $cnt    = (int) ($meta->lot_cnt ?? 0);
                            $wip    = floatval($meta->sum_wip ?? 0);
                            $prefix = $it->part_no ? ($it->part_no . ' — ') : '';
                            return [
                                'code'  => 'ITEM:' . $it->id,
                                'label' => "{$prefix}{$it->part_name} [{$it->type} · {$cnt} Lot · WIP: {$wip} {$it->uom}]",
                            ];
                        })->values();
                }
            }

            return view('productions.scanner', compact('allScansData', 'ppicOptions'));
        }

        $historyPeriod = $this->resolveHistoryPeriod($request);

        $productionsQuery = Production::with(['item.company', 'user', 'correctedBy']);
        $this->applyHistoryPeriodFilter($productionsQuery, $historyPeriod);

        $productions = $productionsQuery
            ->orderBy('date_time', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $stockMap = InventoryStock::whereIn('item_id', $productions->pluck('item_id')->unique())
            ->pluck('current_stock', 'item_id');

        $lotMap = LotTracer::whereIn('lot_number', $productions->pluck('lot_number')->unique())
            ->get()
            ->keyBy(fn ($l) => $l->lot_number . '|' . $l->target_item_id);

        return view('productions.index', compact('productions', 'stockMap', 'lotMap', 'historyPeriod'));
    }

    public function lookup(Request $request)
    {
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

        $compType = $item->company ? $item->company->type_company : 'INTERNAL';
        if (!in_array($item->type, ['FG', 'FG/KOMPONEN', 'KOMPONEN'], true) || !in_array($compType, ['INTERNAL', 'CUSTOMER'], true)) {
            return response()->json([
                'ok'      => false,
                'message' => "{$item->part_name} tidak sesuai untuk Production.",
            ]);
        }

        $lots = LotTracer::with(['process', 'targetItem'])
            ->where('target_item_id', $item->id)
            ->where('status_lot', 'ON PROGRESS')
            ->where('qty_wip', '>', 0)
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn ($lt) => [
                'id'             => $lt->id,
                'lot_number'     => $lt->lot_number,
                'target_item_id' => $lt->target_item_id,
                'process_name'   => $lt->process?->process_name ?? '-',
                'target_est'     => (float) $lt->target_qty_estimasi,
                'actual_prod'    => (float) $lt->actual_qty_prod,
                'qty_wip'        => (float) $lt->qty_wip,
                'uom'            => $lt->targetItem?->uom ?? $item->uom ?? 'PCS',
            ])->values();

        if ($lots->isEmpty()) {
            return response()->json([
                'ok'      => false,
                'message' => "Tidak ada Lot aktif dengan sisa WIP untuk {$item->part_name}.",
            ]);
        }

        return response()->json([
            'ok'   => true,
            'item' => [
                'id'           => $item->id,
                'part_no'      => $item->part_no ? strtoupper(trim($item->part_no)) : '',
                'part_name'    => strtoupper(trim($item->part_name)),
                'type'         => $item->type,
                'uom'          => $item->uom,
                'company_type' => $compType,
                'stock'        => $item->inventoryStock ? (float) $item->inventoryStock->current_stock : 0.0,
            ],
            'lots' => $lots,
        ]);
    }

    public function store(Request $request)
    {
        if (!$request->filled('item_id') && $request->filled('scanned_code')) {
            $found = Item::findActiveByScanCode((string) $request->scanned_code);
            if ($found) {
                $request->merge(['item_id' => $found->id]);
            }
        }

        $request->merge([
            'lot_number' => strtoupper(trim((string) $request->lot_number)),
        ]);

        $request->validate([
            'item_id'    => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'lot_number' => ['required', 'string', 'regex:' . LotTracer::LOT_REGEX],
            'qty'        => 'required',
        ], [
            'item_id.exists'   => 'Item tidak ditemukan atau sudah dinonaktifkan.',
            'lot_number.regex' => LotTracer::LOT_FORMAT_ERROR,
        ]);

        $qtyProd = round(BomController::evaluateMath($request->qty), 2);
        if ($qtyProd <= 0) {
            return back()->withInput()->with('error', 'Qty harus lebih dari 0.');
        }
        if ($qtyProd > Item::MAX_QTY) {
            return back()->withInput()->with('error', 'Qty melebihi batas maksimal 99.999.999,99.');
        }

        $item = Item::with('company')->findOrFail($request->item_id);

        if (!in_array($item->type, ['FG', 'KOMPONEN', 'FG/KOMPONEN'], true)) {
            return back()->withInput()->with('error', 'Item tidak sesuai untuk Production (wajib FG, KOMPONEN, atau FG/KOMPONEN).');
        }

        $compType = $item->company ? $item->company->type_company : 'INTERNAL';
        if (!in_array($compType, ['INTERNAL', 'CUSTOMER'], true)) {
            return back()->withInput()->with('error', 'Perusahaan item ini wajib bertipe INTERNAL atau CUSTOMER.');
        }

        $lotNumber = $request->lot_number;

        // Hitung Std Day 1 di luar kunci database agar durasi lockForUpdate() minimal
        $std1 = $item->type === 'FG'
            ? (float) $item->calculated_std_day_1
            : (float) (Item::computeStdDay1Map()[$item->id] ?? 0.0);

        try {
            DB::transaction(function () use ($item, $lotNumber, $qtyProd, $std1) {
                $lot = LotTracer::where('lot_number', $lotNumber)
                    ->where('target_item_id', $item->id)
                    ->lockForUpdate()
                    ->first();

                if (!$lot) {
                    throw new \RuntimeException("Lot {$lotNumber} untuk {$item->part_name} tidak ditemukan.");
                }

                if ($lot->status_lot !== 'ON PROGRESS') {
                    throw new \RuntimeException("Lot {$lotNumber} sudah berstatus FINISH.");
                }

                if ($qtyProd > (float) $lot->qty_wip + 0.0001) {
                    throw new \RuntimeException('Qty melebihi sisa WIP (tersedia ' . floatval($lot->qty_wip) . " {$item->uom}).");
                }

                $newActualProd = round((float) $lot->actual_qty_prod + $qtyProd, 2);
                if ($newActualProd > Item::MAX_QTY) {
                    throw new \RuntimeException("Akumulasi hasil produksi Lot {$lotNumber} melebihi batas maksimal 99.999.999,99.");
                }

                InventoryStock::firstOrCreate(
                    ['item_id' => $item->id],
                    ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                );
                $stock     = InventoryStock::where('item_id', $item->id)->lockForUpdate()->first();
                $nextStock = round((float) $stock->current_stock + $qtyProd, 2);

                if ($nextStock > Item::MAX_QTY) {
                    throw new \RuntimeException("Total stok {$item->part_name} melebihi batas maksimal 99.999.999,99.");
                }

                Production::create([
                    'date_time'  => now(),
                    'item_id'    => $item->id,
                    'user_id'    => Auth::id(),
                    'lot_number' => $lotNumber,
                    'qty'        => $qtyProd,
                    'qty_check'  => 'TERCATAT',
                ]);

                $lot->actual_qty_prod = $newActualProd;
                $lot->qty_wip         = round(max(0, (float) $lot->target_qty_estimasi - $newActualProd), 2);
                $lot->save();

                $stock->current_stock = $nextStock;
                $stock->status_stock  = InventoryStock::classifyStatus($nextStock, $std1);
                $stock->save();
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan transaksi Production.', [
                'user_id'    => Auth::id(),
                'item_id'    => $item->id,
                'lot_number' => $lotNumber,
                'error'      => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan Production. Silakan coba lagi.');
        }

        $msg = "Production Lot {$lotNumber} (+" . floatval($qtyProd) . " {$item->uom}) tersimpan.";

        if ($request->input('mode') === 'scanner') {
            return redirect()->route('productions.index', ['mode' => 'scanner'])->with('success', $msg);
        }

        return redirect()->route('productions.index')->with('success', $msg);
    }

    public function verifyBatch(Request $request)
    {
        $items = $request->input('items', []);
        if (is_array($items)) {
            ksort($items, SORT_NUMERIC);
        } else {
            $items = [];
        }
        $processed = 0;
        $stdMap    = !empty($items) ? Item::computeStdDay1Map() : [];

        try {
            DB::transaction(function () use ($items, $stdMap, &$processed) {
                foreach ($items as $id => $data) {
                    $rawActual = $data['actual_qty'] ?? null;
                    $newQty    = StockAdjustmentController::parseSignedCalculatorValue($rawActual);
                    if ($newQty === null || $newQty <= 0) {
                        throw new \RuntimeException('Format Qty koreksi tidak valid (wajib > 0).');
                    }
                    if ($newQty > Item::MAX_QTY) {
                        throw new \RuntimeException('Qty koreksi melebihi batas maksimal 99.999.999,99.');
                    }

                    $notesRaw = trim((string) ($data['correction_notes'] ?? ''));
                    $notes    = $notesRaw !== '' ? mb_substr($notesRaw, 0, 500) : null;

                    $prod = Production::with('item')->lockForUpdate()->find($id);
                    if (!$prod) {
                        throw new \RuntimeException('Data transaksi Production tidak ditemukan.');
                    }

                    $lot = LotTracer::where('lot_number', $prod->lot_number)
                        ->where('target_item_id', $prod->item_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$lot) {
                        throw new \RuntimeException("Data Lot Tracer untuk Lot {$prod->lot_number} tidak ditemukan.");
                    }

                    if ($lot->status_lot === 'FINISH') {
                        throw new \RuntimeException("Lot {$lot->lot_number} sudah berstatus FINISH sehingga tidak dapat dikoreksi.");
                    }

                    $oldQty   = (float) $prod->qty;
                    $diff     = round($newQty - $oldQty, 2);
                    $partName = $prod->item?->part_name ?? 'Item';

                    // PPIC diizinkan melakukan override over-yield (actual_qty_prod > target_qty_estimasi, mis. coil lebih panjang);
                    // sisa WIP otomatis dikunci ke 0 saat penyimpanan di bawah.
                    $newActualLot = round((float) $lot->actual_qty_prod + $diff, 2);
                    if ($newActualLot < (float) $lot->qty_ng) {
                        throw new \RuntimeException('Qty koreksi tidak boleh lebih kecil dari Qty NG (' . floatval($lot->qty_ng) . ').');
                    }
                    if ($newActualLot > Item::MAX_QTY) {
                        throw new \RuntimeException("Akumulasi hasil produksi Lot {$lot->lot_number} melebihi batas maksimal 99.999.999,99.");
                    }

                    InventoryStock::firstOrCreate(
                        ['item_id' => $prod->item_id],
                        ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                    );
                    $stock     = InventoryStock::where('item_id', $prod->item_id)->lockForUpdate()->first();
                    $nextStock = round((float) $stock->current_stock + $diff, 2);

                    if ($nextStock < 0) {
                        throw new \RuntimeException("Stok {$partName} tidak boleh minus akibat koreksi.");
                    }
                    if ($nextStock > Item::MAX_QTY) {
                        throw new \RuntimeException("Stok {$partName} melebihi batas maksimal 99.999.999,99.");
                    }

                    $stock->current_stock = $nextStock;
                    $stock->status_stock  = array_key_exists($prod->item_id, $stdMap)
                        ? InventoryStock::classifyStatus($nextStock, (float) $stdMap[$prod->item_id])
                        : $stock->calculateDynamicStatus();
                    $stock->save();

                    if ($prod->qty_original === null) {
                        $prod->qty_original = $oldQty;
                    }
                    $prod->qty              = $newQty;
                    $prod->qty_check        = 'DIKOREKSI';
                    $prod->corrected_by     = Auth::id();
                    $prod->corrected_at     = now();
                    $prod->correction_notes = $notes;
                    $prod->save();

                    $lot->actual_qty_prod = $newActualLot;
                    $lot->qty_wip         = round(max(0, (float) $lot->target_qty_estimasi - $newActualLot), 2);
                    $lot->save();

                    $processed++;
                }
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan koreksi Production.', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat menyimpan koreksi Production. Silakan coba lagi.');
        }

        if ($processed === 0) {
            return back()->with('error', 'Tidak ada koreksi yang disimpan.');
        }

        return redirect()->route('productions.index')
            ->with('success', 'Koreksi Production tersimpan.');
    }
}