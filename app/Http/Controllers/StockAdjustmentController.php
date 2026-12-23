<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\StockAdjustment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class StockAdjustmentController extends Controller
{
    use ResolvesHistoryPeriod;

    public const TYPES = ['STOCK OPNAME', 'LOSS', 'SURPLUS', 'FOUND', 'REPAIR'];

    /**
     * Evaluasi ekspresi kalkulator (+, -, *, /) dengan dukungan hasil positif, nol, maupun negatif (untuk Qty Diff).
     * Tanda unary (+/-) hanya diizinkan di awal ekspresi atau tepat setelah '('; operator berurutan ilegal (mis. 10*-5) ditolak.
     */
    public static function parseSignedCalculatorValue($raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        $expr = trim(str_replace([',', 'x', 'X', ':'], ['.', '*', '*', '/'], (string) $raw));
        $expr = preg_replace('/\s+/', '', $expr);

        if ($expr === '' || !preg_match('/^[0-9.+\-*\/()]+$/', $expr)) {
            return null;
        }

        preg_match_all('/\d+(?:\.\d+)?|[+\-*\/()]/', $expr, $matches);
        $tokens = $matches[0] ?? [];
        if (empty($tokens) || implode('', $tokens) !== $expr) {
            return null;
        }

        $prec   = ['+' => 1, '-' => 1, '*' => 2, '/' => 2];
        $output = [];
        $ops    = [];

        foreach ($tokens as $idx => $t) {
            $prev = $idx > 0 ? $tokens[$idx - 1] : null;

            if (is_numeric($t)) {
                if ($prev === ')') {
                    return null;
                }
                $output[] = (float) $t;
            } elseif ($t === '(') {
                if ($prev !== null && (is_numeric($prev) || $prev === ')')) {
                    return null;
                }
                $ops[] = $t;
            } elseif ($t === ')') {
                if ($prev === null || $prev === '(' || isset($prec[$prev])) {
                    return null;
                }
                while (!empty($ops) && end($ops) !== '(') {
                    $output[] = array_pop($ops);
                }
                if (empty($ops)) {
                    return null;
                }
                array_pop($ops);
            } elseif (isset($prec[$t])) {
                // Tolak operator berurutan (misal 10*-5, 5++2, --5)
                if ($prev !== null && isset($prec[$prev])) {
                    return null;
                }

                $isStartOrAfterOpen = ($idx === 0 || $prev === '(');
                if ($isStartOrAfterOpen) {
                    if ($t === '+' || $t === '-') {
                        $output[] = 0.0;
                    } else {
                        return null;
                    }
                }

                while (!empty($ops) && end($ops) !== '(' && $prec[end($ops)] >= $prec[$t]) {
                    $output[] = array_pop($ops);
                }
                $ops[] = $t;
            }
        }

        while (!empty($ops)) {
            $op = array_pop($ops);
            if ($op === '(' || $op === ')') {
                return null;
            }
            $output[] = $op;
        }

        $stack = [];
        foreach ($output as $token) {
            if (is_float($token) || is_int($token)) {
                $stack[] = (float) $token;
            } else {
                if (count($stack) < 2) {
                    return null;
                }
                $b = array_pop($stack);
                $a = array_pop($stack);
                if ($token === '+') {
                    $stack[] = $a + $b;
                } elseif ($token === '-') {
                    $stack[] = $a - $b;
                } elseif ($token === '*') {
                    $stack[] = $a * $b;
                } elseif ($token === '/') {
                    if (abs($b) < 1e-12) {
                        return null;
                    }
                    $stack[] = $a / $b;
                }
            }
        }

        if (count($stack) !== 1 || !is_finite($stack[0])) {
            return null;
        }

        return round((float) $stack[0], 2);
    }

    public function index(Request $request)
    {
        $types = self::TYPES;

        if ($request->query('mode') === 'scanner') {
            $allScansData = StockAdjustment::with(['item.company', 'user'])
                ->orderBy('date_time', 'desc')
                ->orderBy('id', 'desc')
                ->limit(300)
                ->get()
                ->map(function ($s) {
                    $dt = Carbon::parse($s->date_time);
                    return [
                        'id'             => $s->id,
                        'date'           => $dt->format('Y-m-d'),
                        'time'           => $dt->format('H:i'),
                        'date_fmt'       => $dt->format('d M Y, H:i'),
                        'part_no'        => $s->item?->part_no ?: '-',
                        'part_name'      => $s->item?->part_name ?? '-',
                        'uom'            => $s->item?->uom ?? '',
                        'adj_type'       => $s->adjustment_type,
                        'qty_system'     => (float) $s->qty_system,
                        'qty_actual'     => (float) $s->qty_actual,
                        'qty_diff'       => (float) $s->qty_diff,
                        'accuracy_pct'   => $s->accuracy_pct,
                        'accuracy_label' => $s->accuracy_label,
                        'user_name'      => $s->user?->name ?? 'PPIC',
                    ];
                })->values();

            $ppicOptions = collect();
            if ($request->user()?->isPpic()) {
                $ppicOptions = Item::with(['company', 'inventoryStock'])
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

            return view('stock_adjustments.scanner', compact('allScansData', 'types', 'ppicOptions'));
        }

        $items         = Item::with(['company', 'inventoryStock'])->orderBy('part_name')->get();
        $historyPeriod = $this->resolveHistoryPeriod($request);
        $query         = StockAdjustment::with(['item.company', 'user']);

        $this->applyHistoryPeriodFilter($query, $historyPeriod);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('notes', 'like', "%{$s}%")
                  ->orWhere('adjustment_type', 'like', "%{$s}%")
                  ->orWhereHas('item', function ($iq) use ($s) {
                      $iq->where('part_no', 'like', "%{$s}%")
                         ->orWhere('part_name', 'like', "%{$s}%");
                  });
            });
        }

        if ($request->filled('adjustment_type')) {
            $query->where('adjustment_type', $request->adjustment_type);
        }

        $this->applyHistoryTimeFilter($query, $request, 'date_time');

        $adjustments = $query
            ->orderBy('date_time', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $initialView    = strtolower(trim((string) $request->query('view', 'history'))) === 'recap' ? 'recap' : 'history';
        $initialAdjType = trim((string) $request->query('adjustment_type', ''));
        if ($initialView === 'recap' && $initialAdjType === '' && !$request->query->has('adjustment_type')) {
            $initialAdjType = 'STOCK OPNAME';
        }

        return view('stock_adjustments.index', compact(
            'adjustments',
            'items',
            'types',
            'historyPeriod',
            'initialView',
            'initialAdjType'
        ));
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

        return response()->json([
            'ok'   => true,
            'item' => [
                'id'           => $item->id,
                'part_no'      => $item->part_no ? strtoupper(trim($item->part_no)) : '',
                'part_name'    => strtoupper(trim($item->part_name)),
                'type'         => $item->type,
                'uom'          => $item->uom,
                'company_code' => $item->company->company_code ?? 'INTERNAL',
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
            'item_id'             => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'adjustment_type'     => 'required|in:LOSS,SURPLUS,STOCK OPNAME,FOUND,REPAIR',
            'qty_actual'          => 'nullable|string',
            'qty_diff'            => 'nullable|string',
            'expected_qty_system' => 'nullable|numeric|min:0|max:' . Item::MAX_QTY,
            'input_mode'          => 'nullable|in:actual,diff',
            'notes'               => 'nullable|string|max:500',
        ], [
            'item_id.exists' => 'Item tidak ditemukan atau sudah dinonaktifkan.',
        ]);

        $item         = Item::findOrFail($request->item_id);
        $hasActual    = $request->filled('qty_actual');
        $hasDiff      = $request->filled('qty_diff');
        $parsedActual = $hasActual ? self::parseSignedCalculatorValue($request->qty_actual) : null;
        $parsedDiff   = $hasDiff ? self::parseSignedCalculatorValue($request->qty_diff) : null;
        $expectedSys  = $request->filled('expected_qty_system') ? round((float) $request->input('expected_qty_system'), 2) : null;
        $inputMode    = $request->input('input_mode', 'actual');
        $type         = $request->adjustment_type;
        $qtyDiff      = 0.0;
        $accuracyPct  = null;

        // Hitung Std Day 1 di luar kunci database agar durasi lockForUpdate() minimal
        $std1 = in_array($item->type, ['FG', 'TRANSIT'], true)
            ? (float) $item->calculated_std_day_1
            : (float) (Item::computeStdDay1Map()[$item->id] ?? 0.0);

        try {
            // Validasi tegas sesuai mode input agar ekspresi invalid tidak jatuh diam-diam ke kolom lain
            if ($inputMode === 'diff') {
                if ($hasDiff && $parsedDiff === null) {
                    throw new \RuntimeException('Format perhitungan Qty Diff tidak valid.');
                }
                if (!$hasDiff && $hasActual && $parsedActual === null) {
                    throw new \RuntimeException('Format perhitungan Qty Actual tidak valid.');
                }
            } else {
                if ($hasActual && $parsedActual === null) {
                    throw new \RuntimeException('Format perhitungan Qty Actual tidak valid.');
                }
                if (!$hasActual && $hasDiff && $parsedDiff === null) {
                    throw new \RuntimeException('Format perhitungan Qty Diff tidak valid.');
                }
            }

            DB::transaction(function () use ($item, $parsedActual, $parsedDiff, $expectedSys, $inputMode, $type, $request, $std1, &$qtyDiff, &$accuracyPct) {
                InventoryStock::firstOrCreate(
                    ['item_id' => $item->id],
                    ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                );
                $stock = InventoryStock::where('item_id', $item->id)->lockForUpdate()->first();

                $qtySystem = round((float) $stock->current_stock, 2);

                // Pengaman Lapis 1: tolak penimpaan jika saldo berubah karena ada transaksi masuk di tengah proses
                if ($expectedSys !== null && abs($qtySystem - $expectedSys) >= 0.01) {
                    throw new \RuntimeException(
                        "Saldo sistem {$item->part_name} sudah berubah dari " . floatval($expectedSys)
                        . ' menjadi ' . floatval($qtySystem) . " {$item->uom} karena ada transaksi lain yang masuk. Muat ulang / scan ulang item sebelum menyimpan."
                    );
                }

                if ($inputMode === 'diff' && $parsedDiff !== null) {
                    $qtyDiff   = $parsedDiff;
                    $qtyActual = round($qtySystem + $qtyDiff, 2);
                } elseif ($parsedActual !== null) {
                    $qtyActual = $parsedActual;
                    $qtyDiff   = round($qtyActual - $qtySystem, 2);
                } elseif ($parsedDiff !== null) {
                    $qtyDiff   = $parsedDiff;
                    $qtyActual = round($qtySystem + $qtyDiff, 2);
                } else {
                    throw new \RuntimeException('Format Qty tidak valid.');
                }

                if ($qtyActual < 0) {
                    throw new \RuntimeException('Qty Actual tidak boleh minus.');
                }
                if ($qtyActual > Item::MAX_QTY || abs($qtyDiff) > Item::MAX_QTY) {
                    throw new \RuntimeException('Nilai Qty Adjustment melebihi batas maksimal 99.999.999,99.');
                }

                if ($type === 'LOSS' && $qtyActual >= $qtySystem) {
                    throw new \RuntimeException('Kategori LOSS: Qty Actual harus lebih kecil dari Qty System (' . floatval($qtySystem) . ').');
                }

                if (in_array($type, ['SURPLUS', 'FOUND', 'REPAIR'], true) && $qtyActual <= $qtySystem) {
                    throw new \RuntimeException("Kategori {$type}: Qty Actual harus lebih besar dari Qty System (" . floatval($qtySystem) . ').');
                }

                // Khusus STOCK OPNAME, selisih 0 diizinkan tersimpan sebagai catatan cocok (akurasi 100%)
                if (abs($qtyDiff) < 0.0001) {
                    $qtyDiff = 0.0;
                }

                $accuracyPct = StockAdjustment::calculateAccuracyPct($type, $qtySystem, $qtyActual);

                StockAdjustment::create([
                    'date_time'       => now(),
                    'item_id'         => $item->id,
                    'user_id'         => Auth::id(),
                    'qty_system'      => $qtySystem,
                    'qty_actual'      => $qtyActual,
                    'qty_diff'        => $qtyDiff,
                    'adjustment_type' => $type,
                    'notes'           => $request->notes,
                ]);

                $nextStock            = round($qtyActual, 2);
                $stock->current_stock = $nextStock;
                $stock->status_stock  = InventoryStock::classifyStatus($nextStock, $std1);
                $stock->save();
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan Stock Adjustment.', [
                'user_id' => Auth::id(),
                'item_id' => $item->id,
                'error'   => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan Stock Adjustment. Silakan coba lagi.');
        }

        $sign   = $qtyDiff > 0 ? '+' : '';
        $accTxt = $accuracyPct !== null ? (' · Akurasi STO: ' . StockAdjustment::formatAccuracyPct($accuracyPct)) : '';
        $msg    = "Adjustment {$item->part_name} ({$sign}" . floatval($qtyDiff) . " {$item->uom}{$accTxt}) tersimpan.";

        if ($request->input('mode') === 'scanner') {
            return redirect()->route('stock_adjustments.index', ['mode' => 'scanner'])->with('success', $msg);
        }

        return redirect()->route('stock_adjustments.index')->with('success', $msg);
    }
}