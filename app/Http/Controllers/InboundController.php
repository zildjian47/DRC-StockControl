<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
use App\Models\Inbound;
use App\Models\InventoryStock;
use App\Models\Item;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class InboundController extends Controller
{
    use ResolvesHistoryPeriod;

    public function index(Request $request)
    {
        if ($request->query('mode') === 'scanner') {
            $allScansData = Inbound::with(['item.company', 'user'])
                ->orderBy('date_time', 'desc')
                ->orderBy('id', 'desc')
                ->limit(300)
                ->get()
                ->map(function ($s) {
                    $dt = Carbon::parse($s->date_time);
                    return [
                        'id'        => $s->id,
                        'date'      => $dt->format('Y-m-d'),
                        'time'      => $dt->format('H:i'),
                        'date_fmt'  => $dt->format('d M Y, H:i'),
                        'part_no'   => $s->item?->part_no ?: '-',
                        'part_name' => $s->item?->part_name ?? '-',
                        'uom'       => $s->item?->uom ?? '',
                        'supplier'  => $s->item?->company?->company_code ?? '-',
                        'qty'       => (float) $s->qty,
                        'user_name' => $s->user?->name ?? 'Operator',
                    ];
                })->values();

            $ppicOptions = collect();
            if ($request->user()?->isPpic()) {
                $ppicOptions = Item::with(['company', 'inventoryStock'])
                    ->whereIn('type', ['RM', 'KOMPONEN', 'TRANSIT'])
                    ->whereHas('company', fn ($q) => $q->where('type_company', 'SUPPLIER'))
                    ->orderBy('part_name', 'asc')
                    ->get()
                    ->map(function (Item $it) {
                        $stock  = $it->inventoryStock ? floatval($it->inventoryStock->current_stock) : 0;
                        $comp   = $it->company?->company_code ?? '-';
                        $prefix = $it->part_no ? ($it->part_no . ' — ') : '';
                        return [
                            'code'  => 'ITEM:' . $it->id,
                            'label' => "{$prefix}{$it->part_name} [{$it->type} · {$comp} · Stok: {$stock} {$it->uom}]",
                        ];
                    })->values();
            }

            return view('inbounds.scanner', compact('allScansData', 'ppicOptions'));
        }

        $historyPeriod = $this->resolveHistoryPeriod($request);

        $inboundsQuery = Inbound::with(['item.company', 'user', 'correctedBy']);
        $this->applyHistoryPeriodFilter($inboundsQuery, $historyPeriod);

        $inbounds = $inboundsQuery
            ->orderBy('date_time', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $stockMap = InventoryStock::whereIn('item_id', $inbounds->pluck('item_id')->unique())
            ->pluck('current_stock', 'item_id');

        return view('inbounds.index', compact('inbounds', 'stockMap', 'historyPeriod'));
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
        if (!in_array($item->type, ['RM', 'KOMPONEN', 'TRANSIT'], true) || $compType !== 'SUPPLIER') {
            return response()->json([
                'ok'      => false,
                'message' => "{$item->part_name} tidak sesuai untuk Inbound (wajib RM, KOMPONEN, atau TRANSIT dari SUPPLIER).",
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
                'company_code' => $item->company->company_code ?? '-',
                'company_type' => $compType,
                'stock'        => $item->inventoryStock ? (float) $item->inventoryStock->current_stock : 0.0,
            ],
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

        $request->validate([
            'item_id' => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'qty'     => 'required',
        ], [
            'item_id.exists' => 'Item tidak ditemukan atau sudah dinonaktifkan.',
        ]);

        $qty = round(BomController::evaluateMath($request->qty), 2);
        if ($qty <= 0) {
            return back()->withInput()->with('error', 'Qty harus lebih dari 0.');
        }
        if ($qty > Item::MAX_QTY) {
            return back()->withInput()->with('error', 'Qty melebihi batas maksimal 99.999.999,99.');
        }

        $item = Item::with('company')->findOrFail($request->item_id);

        if (!in_array($item->type, ['RM', 'KOMPONEN', 'TRANSIT'], true)) {
            return back()->with('error', 'Item tidak sesuai untuk Inbound (wajib RM, KOMPONEN, atau TRANSIT).');
        }

        if (!$item->company || $item->company->type_company !== 'SUPPLIER') {
            return back()->with('error', 'Perusahaan item ini wajib bertipe SUPPLIER.');
        }

        // Hitung Std Day 1 di luar kunci database agar durasi lockForUpdate() minimal
        $std1 = $item->type === 'TRANSIT'
            ? (float) $item->calculated_std_day_1
            : (float) (Item::computeStdDay1Map()[$item->id] ?? 0.0);

        try {
            DB::transaction(function () use ($item, $qty, $std1) {
                InventoryStock::firstOrCreate(
                    ['item_id' => $item->id],
                    ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                );
                $stock     = InventoryStock::where('item_id', $item->id)->lockForUpdate()->first();
                $nextStock = round((float) $stock->current_stock + $qty, 2);

                if ($nextStock > Item::MAX_QTY) {
                    throw new \RuntimeException("Total stok {$item->part_name} melebihi batas maksimal 99.999.999,99.");
                }

                Inbound::create([
                    'date_time' => now(),
                    'item_id'   => $item->id,
                    'user_id'   => Auth::id(),
                    'qty'       => $qty,
                    'qty_check' => 'TERCATAT',
                ]);

                $stock->current_stock = $nextStock;
                $stock->status_stock  = InventoryStock::classifyStatus($nextStock, $std1);
                $stock->save();
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan transaksi Inbound.', [
                'user_id' => Auth::id(),
                'item_id' => $item->id,
                'error'   => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan Inbound. Silakan coba lagi.');
        }

        $msg = "Inbound {$item->part_name} (+" . floatval($qty) . " {$item->uom}) tersimpan.";

        if ($request->input('mode') === 'scanner') {
            return redirect()->route('inbounds.index', ['mode' => 'scanner'])->with('success', $msg);
        }

        return redirect()->route('inbounds.index')->with('success', $msg);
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

                    $inbound = Inbound::with('item')->lockForUpdate()->find($id);
                    if (!$inbound) {
                        throw new \RuntimeException('Data transaksi Inbound tidak ditemukan.');
                    }

                    $oldQty   = (float) $inbound->qty;
                    $diff     = round($newQty - $oldQty, 2);
                    $partName = $inbound->item?->part_name ?? 'Item';

                    InventoryStock::firstOrCreate(
                        ['item_id' => $inbound->item_id],
                        ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                    );
                    $stock     = InventoryStock::where('item_id', $inbound->item_id)->lockForUpdate()->first();
                    $nextStock = round((float) $stock->current_stock + $diff, 2);

                    if ($nextStock < 0) {
                        throw new \RuntimeException("Stok {$partName} tidak boleh minus akibat koreksi.");
                    }
                    if ($nextStock > Item::MAX_QTY) {
                        throw new \RuntimeException("Stok {$partName} melebihi batas maksimal 99.999.999,99.");
                    }

                    $stock->current_stock = $nextStock;
                    $stock->status_stock  = array_key_exists($inbound->item_id, $stdMap)
                        ? InventoryStock::classifyStatus($nextStock, (float) $stdMap[$inbound->item_id])
                        : $stock->calculateDynamicStatus();
                    $stock->save();

                    if ($inbound->qty_original === null) {
                        $inbound->qty_original = $oldQty;
                    }
                    $inbound->qty              = $newQty;
                    $inbound->qty_check        = 'DIKOREKSI';
                    $inbound->corrected_by     = Auth::id();
                    $inbound->corrected_at     = now();
                    $inbound->correction_notes = $notes;
                    $inbound->save();

                    $processed++;
                }
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan koreksi Inbound.', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat menyimpan koreksi Inbound. Silakan coba lagi.');
        }

        if ($processed === 0) {
            return back()->with('error', 'Tidak ada koreksi yang disimpan.');
        }

        return redirect()->route('inbounds.index')
            ->with('success', 'Koreksi Inbound tersimpan.');
    }
}