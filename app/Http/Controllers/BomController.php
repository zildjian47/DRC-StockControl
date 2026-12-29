<?php

namespace App\Http\Controllers;

use App\Models\Bom;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\LotTracer;
use App\Models\MaterialOut;
use App\Models\MaterialReturn;
use App\Models\Process;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BomController extends Controller
{
    private const ALLOWED_INPUT_TYPES          = ['RM', 'KOMPONEN', 'FG/KOMPONEN'];
    private const ALLOWED_OUTPUT_TYPES         = ['FG', 'FG/KOMPONEN', 'KOMPONEN'];
    private const ALLOWED_INPUT_COMPANY_TYPES  = ['SUPPLIER', 'INTERNAL'];
    private const ALLOWED_OUTPUT_COMPANY_TYPES = ['INTERNAL', 'CUSTOMER'];

    public static function evaluateMath($expr): float
    {
        if (is_numeric($expr)) {
            $val = (float) $expr;
            return ($val > 0 && is_finite($val)) ? round($val, 8) : 0.0;
        }

        $parsed = Bom::parseCalculatorValue($expr);
        return ($parsed !== null && is_finite($parsed)) ? round($parsed, 8) : 0.0;
    }

    public function index()
    {
        $processes = Process::orderBy('process_name', 'asc')->get();

        // Target Output BOM wajib selaras dengan MaterialOut & Production (INTERNAL / CUSTOMER)
        $outputItems = Item::with('company')
            ->whereIn('type', self::ALLOWED_OUTPUT_TYPES)
            ->where(function ($q) {
                $q->whereNull('company_id')
                    ->orWhereHas('company', fn ($cq) => $cq->whereIn('type_company', self::ALLOWED_OUTPUT_COMPANY_TYPES));
            })
            ->orderBy('part_name', 'asc')
            ->get();

        // Material Input BOM wajib selaras dengan MaterialOut (SUPPLIER / INTERNAL)
        $inputItems = Item::with('company')
            ->whereIn('type', self::ALLOWED_INPUT_TYPES)
            ->where(function ($q) {
                $q->whereNull('company_id')
                    ->orWhereHas('company', fn ($cq) => $cq->whereIn('type_company', self::ALLOWED_INPUT_COMPANY_TYPES));
            })
            ->orderBy('part_name', 'asc')
            ->get();

        $boms = Bom::with(['process', 'outputItem.company', 'inputItem.company'])
            ->orderBy('process_id', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $groupedBoms    = $this->buildGroupedBoms($boms, true);
        $groups         = $groupedBoms;
        $bomChainGroups = $this->buildChainGroupsPayload($groupedBoms);

        $trashedGroupCount = Bom::onlyTrashed()
            ->select('bom_group', 'process_id', 'output_item_id')
            ->distinct()
            ->get()
            ->groupBy(fn ($b) => trim((string) ($b->bom_group ?? '')) !== ''
                ? trim((string) $b->bom_group)
                : ('LEGACY-' . $b->process_id . '-' . $b->output_item_id))
            ->count();

        return view('boms.index', compact(
            'boms',
            'groupedBoms',
            'groups',
            'bomChainGroups',
            'processes',
            'outputItems',
            'inputItems',
            'trashedGroupCount'
        ));
    }

    public function trashed()
    {
        $processes = Process::orderBy('process_name', 'asc')->get();

        $boms = Bom::onlyTrashed()
            ->with(['process', 'outputItem.company', 'inputItem.company'])
            ->orderBy('deleted_at', 'desc')
            ->orderBy('id', 'asc')
            ->get();

        $groupedBoms = $this->buildGroupedBoms($boms, false);

        return view('boms.trashed', compact('boms', 'groupedBoms', 'processes'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'process_id'        => 'required|exists:processes,id',
            'inputs'            => 'required|array|min:1',
            'inputs.*.item_id'  => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'outputs'           => 'required|array|min:1',
            'outputs.*.item_id' => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
        ], [
            'inputs.*.item_id.exists'  => 'Material Input tidak ditemukan atau sudah dinonaktifkan.',
            'outputs.*.item_id.exists' => 'Target Output tidak ditemukan atau sudah dinonaktifkan.',
        ]);

        $processId = (int) $request->process_id;

        // Pertahankan kunci asli $rawInputs agar tetap sinkron dengan trigger_index & outputs[*][usages][key]
        $rawInputs = collect($request->input('inputs', []))
            ->filter(fn ($i) => is_array($i) && !empty($i['item_id']));

        $rawOutputs = collect($request->input('outputs', []))
            ->filter(fn ($o) => is_array($o) && !empty($o['item_id']))
            ->values();

        if ($rawInputs->isEmpty() || $rawOutputs->isEmpty()) {
            return back()->withInput()->with('error', 'Minimal wajib memilih 1 Material Input dan 1 Target Output.');
        }

        $inputIds  = $rawInputs->pluck('item_id')->map(fn ($v) => (int) $v);
        $outputIds = $rawOutputs->pluck('item_id')->map(fn ($v) => (int) $v);

        if ($inputIds->unique()->count() !== $rawInputs->count()) {
            return back()->withInput()->with('error', 'Terdapat Material Input yang dipilih ganda dalam 1 resep.');
        }

        if ($outputIds->unique()->count() !== $rawOutputs->count()) {
            return back()->withInput()->with('error', 'Terdapat Target Output yang dipilih ganda dalam 1 resep.');
        }

        // Validasi keaktifan, tipe item, dan tipe perusahaan Input vs Output secara simetris dengan MaterialOut & Production
        $itemsById = Item::with('company')
            ->whereIn('id', $inputIds->merge($outputIds)->unique()->all())
            ->get()
            ->keyBy('id');

        foreach ($inputIds as $inId) {
            $inItem   = $itemsById->get($inId);
            $compType = $inItem?->company?->type_company ?? 'INTERNAL';

            if (!$inItem || !in_array($inItem->type, self::ALLOWED_INPUT_TYPES, true)) {
                $label = $inItem ? "{$inItem->part_name} ({$inItem->type})" : "ID #{$inId}";
                return back()->withInput()->with('error', "Item {$label} tidak dapat dijadikan Material Input (wajib RM, KOMPONEN, atau FG/KOMPONEN aktif).");
            }

            if (!in_array($compType, self::ALLOWED_INPUT_COMPANY_TYPES, true)) {
                return back()->withInput()->with('error', "Item {$inItem->part_name} ber-perusahaan {$compType} tidak dapat dijadikan Material Input (wajib SUPPLIER atau INTERNAL).");
            }
        }

        foreach ($outputIds as $outId) {
            $outItem  = $itemsById->get($outId);
            $compType = $outItem?->company?->type_company ?? 'INTERNAL';

            if (!$outItem || !in_array($outItem->type, self::ALLOWED_OUTPUT_TYPES, true)) {
                $label = $outItem ? "{$outItem->part_name} ({$outItem->type})" : "ID #{$outId}";
                return back()->withInput()->with('error', "Item {$label} tidak dapat dijadikan Target Output (wajib FG, FG/KOMPONEN, atau KOMPONEN aktif).");
            }

            if (!in_array($compType, self::ALLOWED_OUTPUT_COMPANY_TYPES, true)) {
                return back()->withInput()->with('error', "Item {$outItem->part_name} ({$outItem->type} · {$compType}) tidak dapat dijadikan Target Output BOM (wajib ber-perusahaan INTERNAL atau CUSTOMER).");
            }
        }

        $requestedTriggerKey = (string) $request->input('trigger_index', '');
        $validInputKeys      = $rawInputs->keys()->map(fn ($k) => (string) $k);
        if ($requestedTriggerKey === '' || !$validInputKeys->contains($requestedTriggerKey)) {
            $requestedTriggerKey = (string) $rawInputs->keys()->first();
        }

        $inCount  = $rawInputs->count();
        $outCount = $rawOutputs->count();

        if ($inCount === 1 && $outCount === 1) {
            $prefix = 'SG';
        } elseif ($inCount > 1 && $outCount === 1) {
            $prefix = 'MI';
        } elseif ($inCount === 1 && $outCount > 1) {
            $prefix = 'MO';
        } else {
            $prefix = 'CB';
        }

        $bomGroup     = $this->generateUniqueBomGroup($prefix, $processId);
        $now          = now();
        $rowsToInsert = [];

        if ($outCount === 1) {
            $outItemId  = (int) $rawOutputs[0]['item_id'];
            $out0Usages = $rawOutputs[0]['usages'] ?? [];

            foreach ($rawInputs as $idx => $inData) {
                $inItemId = (int) $inData['item_id'];
                if ($inItemId === $outItemId) {
                    return back()->withInput()->with('error', 'Material Input dan Target Output tidak boleh item yang sama.');
                }

                // Utamakan input rasio standar di sisi kanan (outputs[0][usages][idx]); fallback ke inputs[idx][qty_usage]
                $rawExpr = (is_array($out0Usages) && array_key_exists($idx, $out0Usages) && trim((string) $out0Usages[$idx]) !== '')
                    ? $out0Usages[$idx]
                    : ($inData['qty_usage'] ?? 0);

                $qtyVal = self::evaluateMath($rawExpr);
                if ($qtyVal <= 0 || $qtyVal > Item::MAX_QTY) {
                    return back()->withInput()->with('error', 'Qty Usage pada setiap Material Input wajib valid (> 0 dan maksimal 99.999.999,99).');
                }

                $rowsToInsert[] = [
                    'bom_group'         => $bomGroup,
                    'process_id'        => $processId,
                    'output_item_id'    => $outItemId,
                    'input_item_id'     => $inItemId,
                    'qty_usage'         => $qtyVal,
                    'qty_usage_display' => Bom::formatDisplayInput($rawExpr, $qtyVal),
                    'is_trigger'        => ((string) $idx === $requestedTriggerKey),
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ];
            }
        } else {
            foreach ($rawOutputs as $outData) {
                $outItemId = (int) $outData['item_id'];
                $usagesMap = $outData['usages'] ?? [];

                foreach ($rawInputs as $iIdx => $inData) {
                    $inItemId = (int) $inData['item_id'];
                    if ($inItemId === $outItemId) {
                        return back()->withInput()->with('error', 'Material Input dan Target Output tidak boleh item yang sama.');
                    }

                    $isTrigger = ((string) $iIdx === $requestedTriggerKey);
                    $rawExpr   = (is_array($usagesMap) && array_key_exists($iIdx, $usagesMap))
                        ? $usagesMap[$iIdx]
                        : ($inData['qty_usage'] ?? 0);

                    $rawTrimmed = trim((string) $rawExpr);
                    $isZeroText = $rawTrimmed === '' || (is_numeric(str_replace(',', '.', $rawTrimmed)) && (float) str_replace(',', '.', $rawTrimmed) == 0.0);
                    $qtyVal     = $isZeroText ? 0.0 : self::evaluateMath($rawExpr);

                    if ($isTrigger && ($qtyVal <= 0 || $qtyVal > Item::MAX_QTY)) {
                        return back()->withInput()->with('error', 'Qty Usage untuk Material Trigger wajib valid (> 0 dan maksimal 99.999.999,99) pada setiap Target Output.');
                    }

                    if (!$isTrigger && !$isZeroText && $qtyVal <= 0) {
                        return back()->withInput()->with('error', 'Format Qty Usage pada Material Pendamping tidak valid.');
                    }

                    if ($qtyVal > Item::MAX_QTY) {
                        return back()->withInput()->with('error', 'Qty Usage pada Material Pendamping melebihi batas maksimal 99.999.999,99.');
                    }

                    if ($qtyVal > 0) {
                        $rowsToInsert[] = [
                            'bom_group'         => $bomGroup,
                            'process_id'        => $processId,
                            'output_item_id'    => $outItemId,
                            'input_item_id'     => $inItemId,
                            'qty_usage'         => $qtyVal,
                            'qty_usage_display' => Bom::formatDisplayInput($rawExpr, $qtyVal),
                            'is_trigger'        => $isTrigger,
                            'created_at'        => $now,
                            'updated_at'        => $now,
                        ];
                    }
                }
            }
        }

        if (empty($rowsToInsert)) {
            return back()->withInput()->with('error', 'Minimal wajib terdapat 1 pasangan Material Input dan Target Output dengan Qty Usage lebih dari 0.');
        }

        try {
            DB::transaction(function () use ($rowsToInsert) {
                // Guardrail Opsi 1: tolak duplikat pasangan (Material Input, Target Output) pada BOM aktif
                $conflictMsg = $this->findActivePairConflictMessage($rowsToInsert, true);
                if ($conflictMsg !== null) {
                    throw new \RuntimeException(
                        "Pasangan Material Input → Target Output berikut sudah terdaftar pada resep BOM aktif: {$conflictMsg}. Nonaktifkan resep BOM lama terlebih dahulu jika ingin mengganti pola resep."
                    );
                }

                if ($this->hasCircularDependency($rowsToInsert)) {
                    throw new \RuntimeException('Resep BOM ditolak karena membentuk siklus melingkar (Circular BOM) antar item.');
                }

                Bom::insert($rowsToInsert);
                InventoryStock::refreshAllActiveStatuses();
            }, 3);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan resep BOM.', [
                'user_id'   => Auth::id(),
                'bom_group' => $bomGroup,
                'error'     => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan resep BOM. Silakan coba lagi.');
        }

        return redirect()->route('boms.index')->with('success', "Resep BOM ({$bomGroup}) berhasil disimpan.");
    }

    public function destroy(Bom $bom)
    {
        $bomGroup   = trim((string) ($bom->bom_group ?? ''));
        $groupLabel = $this->formatGroupLabel($bom);
        $isUsed     = false;

        try {
            DB::transaction(function () use ($bom, $bomGroup, &$isUsed) {
                $groupRows = $this->scopeBomGroup(Bom::query(), $bom)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($groupRows->isEmpty()) {
                    throw new \RuntimeException('Kelompok resep BOM aktif tidak ditemukan.');
                }

                $isUsed = false;

                if ($bomGroup !== '') {
                    $isUsed = LotTracer::where('bom_group', $bom->bom_group)->exists()
                        || MaterialOut::where('bom_group', $bom->bom_group)->exists()
                        || MaterialReturn::where('bom_group', $bom->bom_group)->exists();
                }

                // Fallback hanya memeriksa transaksi legacy (bom_group NULL/kosong) agar histori BOM arsip lain tidak terbawa ke BOM baru
                if (!$isUsed) {
                    foreach ($groupRows->where('is_trigger', true) as $row) {
                        $usedByLegacy = LotTracer::where('process_id', $row->process_id)
                            ->where('material_item_id', $row->input_item_id)
                            ->where('target_item_id', $row->output_item_id)
                            ->where(fn ($q) => $q->whereNull('bom_group')->orWhere('bom_group', ''))
                            ->exists()
                            || MaterialOut::where('material_item_id', $row->input_item_id)
                                ->where('target_item_id', $row->output_item_id)
                                ->where(fn ($q) => $q->whereNull('bom_group')->orWhere('bom_group', ''))
                                ->exists()
                            || MaterialReturn::where('material_item_id', $row->input_item_id)
                                ->where('target_item_id', $row->output_item_id)
                                ->where(fn ($q) => $q->whereNull('bom_group')->orWhere('bom_group', ''))
                                ->exists();

                        if ($usedByLegacy) {
                            $isUsed = true;
                            break;
                        }
                    }
                }

                $query = $this->scopeBomGroup(Bom::query(), $bom);

                if ($isUsed) {
                    $query->delete();
                } else {
                    $query->forceDelete();
                }

                InventoryStock::refreshAllActiveStatuses();
            }, 3);
        } catch (\RuntimeException $e) {
            return redirect()->route('boms.index')->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal menghapus/menonaktifkan resep BOM.', [
                'user_id'   => Auth::id(),
                'bom_group' => $groupLabel,
                'error'     => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat memproses resep BOM. Silakan coba lagi.');
        }

        if ($isUsed) {
            return redirect()->route('boms.index')
                ->with('success', "Kelompok resep BOM ({$groupLabel}) dinonaktifkan dan dipindahkan ke arsip BOM Nonaktif. Histori & Lot lama tetap terjaga.");
        }

        return redirect()->route('boms.index')
            ->with('success', "Kelompok resep BOM ({$groupLabel}) berhasil dihapus permanen.");
    }

    public function restore(int $id)
    {
        $bom        = Bom::onlyTrashed()->findOrFail($id);
        $groupLabel = $this->formatGroupLabel($bom);

        try {
            DB::transaction(function () use ($bom, $groupLabel) {
                $lockedTrashed = $this->scopeBomGroup(Bom::onlyTrashed()->with(['inputItem', 'outputItem']), $bom)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($lockedTrashed->isEmpty()) {
                    throw new \RuntimeException('Kelompok resep BOM arsip tidak ditemukan.');
                }

                // Guardrail 1: Seluruh item Input & Output pada resep BOM wajib aktif
                $inactiveLabels = [];
                foreach ($lockedTrashed as $row) {
                    if (!$row->inputItem || $row->inputItem->trashed()) {
                        $inactiveLabels[$row->input_item_id] = $row->inputItem?->part_name ?? ('Item #' . $row->input_item_id);
                    }
                    if (!$row->outputItem || $row->outputItem->trashed()) {
                        $inactiveLabels[$row->output_item_id] = $row->outputItem?->part_name ?? ('Item #' . $row->output_item_id);
                    }
                }

                if (!empty($inactiveLabels)) {
                    $listText = implode(', ', array_values($inactiveLabels));
                    throw new \RuntimeException(
                        "Resep BOM ({$groupLabel}) belum dapat diaktifkan kembali karena item berikut masih berstatus nonaktif: {$listText}."
                    );
                }

                $candidateRows = $lockedTrashed->map(fn ($r) => [
                    'input_item_id'  => (int) $r->input_item_id,
                    'output_item_id' => (int) $r->output_item_id,
                ])->all();

                // Guardrail 2 (Opsi 1): Cegah duplikat pasangan (Material Input, Target Output) dengan BOM aktif lain
                $conflictMsg = $this->findActivePairConflictMessage($candidateRows, true);
                if ($conflictMsg !== null) {
                    throw new \RuntimeException(
                        "Resep BOM ({$groupLabel}) belum dapat diaktifkan kembali karena pasangan Material Input → Target Output berikut sudah aktif pada resep BOM lain: {$conflictMsg}."
                    );
                }

                // Guardrail 3: Pastikan pengaktifan kembali tidak membentuk siklus melingkar (Circular BOM) dengan BOM aktif
                if ($this->hasCircularDependency($candidateRows)) {
                    throw new \RuntimeException(
                        "Resep BOM ({$groupLabel}) tidak dapat diaktifkan kembali karena membentuk siklus melingkar (Circular BOM) dengan resep BOM aktif saat ini."
                    );
                }

                $this->scopeBomGroup(Bom::onlyTrashed(), $bom)->restore();
                InventoryStock::refreshAllActiveStatuses();
            }, 3);
        } catch (\RuntimeException $e) {
            return redirect()->route('boms.trashed')->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Gagal mengaktifkan kembali resep BOM.', [
                'user_id'   => Auth::id(),
                'bom_group' => $groupLabel,
                'error'     => $e->getMessage(),
            ]);

            return redirect()->route('boms.trashed')
                ->with('error', 'Terjadi kesalahan sistem saat mengaktifkan kembali resep BOM. Silakan coba lagi.');
        }

        return redirect()->route('boms.trashed')
            ->with('success', "Kelompok resep BOM ({$groupLabel}) berhasil diaktifkan kembali.");
    }

    /**
     * Hasilkan kode bom_group unik terhadap seluruh data BOM (aktif maupun arsip).
     */
    private function generateUniqueBomGroup(string $prefix, int $processId): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $prefix . '-' . $processId . '-' . strtoupper(Str::random(5));
            if (!Bom::withTrashed()->where('bom_group', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix . '-' . $processId . '-' . strtoupper(Str::random(8));
    }

    /**
     * Batasi query ke satu kelompok BOM yang tepat (mencegah BOM legacy ber-bom_group NULL/kosong
     * ikut menyentuh resep BOM baru yang memiliki bom_group pada proses dan output yang sama).
     */
    private function scopeBomGroup($query, Bom $bom)
    {
        $bomGroup = trim((string) ($bom->bom_group ?? ''));
        if ($bomGroup !== '') {
            return $query->where('bom_group', $bom->bom_group);
        }

        return $query->where('process_id', $bom->process_id)
            ->where('output_item_id', $bom->output_item_id)
            ->where(function ($q) {
                $q->whereNull('bom_group')->orWhere('bom_group', '');
            });
    }

    private function formatGroupLabel(Bom $bom): string
    {
        $bomGroup = trim((string) ($bom->bom_group ?? ''));
        return $bomGroup !== ''
            ? $bomGroup
            : ('LEGACY-' . $bom->process_id . '-' . $bom->output_item_id);
    }

    /**
     * Guardrail Opsi 1: cari pasangan (input_item_id, output_item_id) yang sudah aktif di BOM lain.
     *
     * @param  array<int, array<string, mixed>>  $candidateRows
     */
    private function findActivePairConflictMessage(array $candidateRows, bool $forUpdate = false): ?string
    {
        $pairMap = [];
        $inIds   = [];
        $outIds  = [];

        foreach ($candidateRows as $row) {
            $inId  = (int) ($row['input_item_id'] ?? 0);
            $outId = (int) ($row['output_item_id'] ?? 0);
            if ($inId <= 0 || $outId <= 0) {
                continue;
            }
            $pairMap[$inId . '|' . $outId] = true;
            $inIds[$inId]                  = true;
            $outIds[$outId]                = true;
        }

        if (empty($pairMap)) {
            return null;
        }

        $query = Bom::with(['inputItem', 'outputItem', 'process'])
            ->whereIn('input_item_id', array_keys($inIds))
            ->whereIn('output_item_id', array_keys($outIds))
            ->orderBy('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $conflicts = [];
        foreach ($query->get() as $existing) {
            $key = ((int) $existing->input_item_id) . '|' . ((int) $existing->output_item_id);
            if (!isset($pairMap[$key]) || isset($conflicts[$key])) {
                continue;
            }

            $inName   = $existing->inputItem?->part_name ?? ('Item #' . $existing->input_item_id);
            $outName  = $existing->outputItem?->part_name ?? ('Item #' . $existing->output_item_id);
            $grpLabel = $this->formatGroupLabel($existing);
            $procName = $existing->process?->process_name ?? '-';

            $conflicts[$key] = "{$inName} → {$outName} ({$grpLabel} · {$procName})";
        }

        return empty($conflicts) ? null : implode(', ', array_values($conflicts));
    }

    /**
     * Susun payload ringan seluruh kelompok BOM aktif untuk modal Detail Rantai BOM multi-tahap.
     *
     * @param  Collection<int, array<string, mixed>>  $groupedBoms
     * @return array<int, array<string, mixed>>
     */
    private function buildChainGroupsPayload(Collection $groupedBoms): array
    {
        return $groupedBoms->map(function (array $g): array {
            $inputs = collect($g['inputs'] ?? [])->map(function (array $inRow): array {
                $it = $inRow['item'] ?? null;
                return [
                    'item_id'      => (int) ($it?->id ?? 0),
                    'part_no'      => $it?->part_no ?: '-',
                    'part_name'    => $it?->part_name ?? '-',
                    'type'         => $it?->type ?? 'RM',
                    'uom'          => $it?->uom ?? '',
                    'company_code' => $it?->company?->company_code ?? 'INTERNAL',
                    'is_trigger'   => (bool) ($inRow['is_trigger'] ?? false),
                ];
            })->values()->all();

            $outputs = collect($g['outputs'] ?? [])->map(function (array $outRow): array {
                $it = $outRow['item'] ?? null;
                return [
                    'item_id'      => (int) ($it?->id ?? 0),
                    'part_no'      => $it?->part_no ?: '-',
                    'part_name'    => $it?->part_name ?? '-',
                    'type'         => $it?->type ?? 'FG',
                    'uom'          => $it?->uom ?? 'PCS',
                    'company_code' => $it?->company?->company_code ?? 'INTERNAL',
                ];
            })->values()->all();

            $edges = collect($g['rows'] ?? [])->map(fn ($r) => [
                'input_item_id'     => (int) $r->input_item_id,
                'output_item_id'    => (int) $r->output_item_id,
                'is_trigger'        => (bool) $r->is_trigger,
                'qty_usage_display' => $r->formatted_qty_usage,
                'input_uom'         => $r->inputItem?->uom ?? '',
                'output_uom'        => $r->outputItem?->uom ?? 'PCS',
            ])->values()->all();

            return [
                'group_key'    => (string) $g['group_key'],
                'bom_type'     => (string) $g['bom_type'],
                'process_id'   => (int) $g['process_id'],
                'process_name' => (string) $g['process_name'],
                'inputs'       => $inputs,
                'outputs'      => $outputs,
                'edges'        => $edges,
            ];
        })->values()->all();
    }

    /**
     * Kelompokkan koleksi baris BOM berdasarkan bom_group beserta metadata pemakaian transaksi.
     */
    private function buildGroupedBoms(Collection $boms, bool $includeUsageStats): Collection
    {
        $lotCountByGroup       = [];
        $activeLotCountByGroup = [];
        $moCountByGroup        = [];
        $mrCountByGroup        = [];
        $legacyLotPairs        = [];
        $legacyMoPairs         = [];
        $legacyMrPairs         = [];

        $groupedRaw = $boms->groupBy(function ($b) {
            return trim((string) ($b->bom_group ?? '')) !== ''
                ? trim((string) $b->bom_group)
                : ('LEGACY-' . $b->process_id . '-' . $b->output_item_id);
        });

        if ($includeUsageStats && $boms->isNotEmpty()) {
            $bomGroups = $boms->pluck('bom_group')
                ->map(fn ($v) => trim((string) ($v ?? '')))
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (!empty($bomGroups)) {
                // Agregasi langsung di SQL agar tidak menarik seluruh baris lot_tracers ke memori PHP
                $lotStats = LotTracer::whereIn('bom_group', $bomGroups)
                    ->selectRaw("bom_group, COUNT(DISTINCT lot_number) as total_lots, COUNT(DISTINCT CASE WHEN status_lot = 'ON PROGRESS' THEN lot_number END) as active_lots")
                    ->groupBy('bom_group')
                    ->get();

                foreach ($lotStats as $stat) {
                    $bg                         = (string) $stat->bom_group;
                    $lotCountByGroup[$bg]       = (int) $stat->total_lots;
                    $activeLotCountByGroup[$bg] = (int) $stat->active_lots;
                }

                $moCountByGroup = MaterialOut::whereIn('bom_group', $bomGroups)
                    ->select('bom_group', DB::raw('COUNT(DISTINCT lot_number) as cnt'))
                    ->groupBy('bom_group')
                    ->pluck('cnt', 'bom_group')
                    ->all();

                $mrCountByGroup = MaterialReturn::whereIn('bom_group', $bomGroups)
                    ->select('bom_group', DB::raw('COUNT(*) as cnt'))
                    ->groupBy('bom_group')
                    ->pluck('cnt', 'bom_group')
                    ->all();
            }

            // Fallback hanya untuk transaksi legacy (bom_group NULL/kosong) agar histori BOM arsip lain tidak terbawa ke BOM baru
            $unresolvedMatIds = [];
            $unresolvedTgtIds = [];

            foreach ($groupedRaw as $rows) {
                $first        = $rows->first();
                $rawBg        = trim((string) ($first->bom_group ?? ''));
                $foundByGroup = $rawBg !== '' && (
                    ((int) ($lotCountByGroup[$rawBg] ?? 0)) > 0
                    || ((int) ($moCountByGroup[$rawBg] ?? 0)) > 0
                    || ((int) ($mrCountByGroup[$rawBg] ?? 0)) > 0
                );

                if (!$foundByGroup) {
                    foreach ($rows->where('is_trigger', true) as $row) {
                        $unresolvedMatIds[(int) $row->input_item_id]  = true;
                        $unresolvedTgtIds[(int) $row->output_item_id] = true;
                    }
                }
            }

            if (!empty($unresolvedMatIds) && !empty($unresolvedTgtIds)) {
                $matIds = array_keys($unresolvedMatIds);
                $tgtIds = array_keys($unresolvedTgtIds);

                foreach (
                    LotTracer::whereIn('material_item_id', $matIds)
                        ->whereIn('target_item_id', $tgtIds)
                        ->where(fn ($q) => $q->whereNull('bom_group')->orWhere('bom_group', ''))
                        ->select('process_id', 'material_item_id', 'target_item_id', 'lot_number', 'status_lot')
                        ->distinct()
                        ->get() as $lt
                ) {
                    $k = $lt->process_id . '|' . $lt->material_item_id . '|' . $lt->target_item_id;
                    $legacyLotPairs[$k][$lt->lot_number] = $lt->status_lot;
                }

                foreach (
                    MaterialOut::whereIn('material_item_id', $matIds)
                        ->whereIn('target_item_id', $tgtIds)
                        ->where(fn ($q) => $q->whereNull('bom_group')->orWhere('bom_group', ''))
                        ->select('material_item_id', 'target_item_id')
                        ->distinct()
                        ->get() as $mo
                ) {
                    $legacyMoPairs[$mo->material_item_id . '|' . $mo->target_item_id] = true;
                }

                foreach (
                    MaterialReturn::whereIn('material_item_id', $matIds)
                        ->whereIn('target_item_id', $tgtIds)
                        ->where(fn ($q) => $q->whereNull('bom_group')->orWhere('bom_group', ''))
                        ->select('material_item_id', 'target_item_id')
                        ->distinct()
                        ->get() as $mr
                ) {
                    $legacyMrPairs[$mr->material_item_id . '|' . $mr->target_item_id] = true;
                }
            }
        }

        return $groupedRaw->map(function ($rows, $groupKey) use (
            $includeUsageStats,
            $lotCountByGroup,
            $activeLotCountByGroup,
            $moCountByGroup,
            $mrCountByGroup,
            $legacyLotPairs,
            $legacyMoPairs,
            $legacyMrPairs
        ) {
            $first = $rows->first();
            $uIn   = $rows->pluck('input_item_id')->unique()->count();
            $uOut  = $rows->pluck('output_item_id')->unique()->count();

            if (str_starts_with($groupKey, 'CB-') || ($uIn > 1 && $uOut > 1)) {
                $bomType = 'KOMBINASI';
            } elseif (str_starts_with($groupKey, 'MO-') || ($uIn === 1 && $uOut > 1)) {
                $bomType = 'MULTI-OUTPUT';
            } elseif (str_starts_with($groupKey, 'MI-') || ($uIn > 1 && $uOut === 1)) {
                $bomType = 'MULTI-INPUT';
            } else {
                $bomType = 'SINGLE';
            }

            $inputsSummary = $rows->groupBy('input_item_id')->map(function ($inRows) {
                $f = $inRows->first();
                return [
                    'item'       => $f->inputItem,
                    'is_trigger' => (bool) $inRows->contains('is_trigger', true),
                    'usages'     => $inRows->map(fn ($r) => [
                        'output_part_no'    => $r->outputItem?->part_no ?: '-',
                        'output_part_name'  => $r->outputItem?->part_name ?? '-',
                        'output_uom'        => $r->outputItem?->uom ?? 'PCS',
                        'qty_usage'         => (float) $r->qty_usage,
                        'qty_usage_display' => $r->formatted_qty_usage,
                    ])->values(),
                ];
            })->sortByDesc('is_trigger')->values();

            $outputsSummary = $rows->groupBy('output_item_id')->map(function ($outRows) {
                $f = $outRows->first();
                return [
                    'item'   => $f->outputItem,
                    'inputs' => $outRows->map(fn ($r) => [
                        'input_part_no'     => $r->inputItem?->part_no ?: '-',
                        'input_part_name'   => $r->inputItem?->part_name ?? '-',
                        'input_uom'         => $r->inputItem?->uom ?? '',
                        'is_trigger'        => (bool) $r->is_trigger,
                        'qty_usage'         => (float) $r->qty_usage,
                        'qty_usage_display' => $r->formatted_qty_usage,
                    ])->sortByDesc('is_trigger')->values(),
                ];
            })->values();

            $lotCount       = 0;
            $activeLotCount = 0;
            $hasHistory     = false;

            if ($includeUsageStats) {
                $rawBg = trim((string) ($first->bom_group ?? ''));
                if ($rawBg !== '') {
                    $lotCount       = (int) ($lotCountByGroup[$rawBg] ?? 0);
                    $activeLotCount = (int) ($activeLotCountByGroup[$rawBg] ?? 0);
                    $hasHistory     = $lotCount > 0
                        || ((int) ($moCountByGroup[$rawBg] ?? 0)) > 0
                        || ((int) ($mrCountByGroup[$rawBg] ?? 0)) > 0;
                }

                if (!$hasHistory) {
                    $fallbackLots = [];
                    foreach ($rows->where('is_trigger', true) as $row) {
                        $ltKey = $row->process_id . '|' . $row->input_item_id . '|' . $row->output_item_id;
                        $mtKey = $row->input_item_id . '|' . $row->output_item_id;

                        if (!empty($legacyLotPairs[$ltKey])) {
                            foreach ($legacyLotPairs[$ltKey] as $ln => $st) {
                                $fallbackLots[$ln] = $st;
                            }
                            $hasHistory = true;
                        }
                        if (!empty($legacyMoPairs[$mtKey]) || !empty($legacyMrPairs[$mtKey])) {
                            $hasHistory = true;
                        }
                    }

                    if (!empty($fallbackLots)) {
                        $lotCount       = max($lotCount, count($fallbackLots));
                        $activeLotCount = max($activeLotCount, count(array_filter($fallbackLots, fn ($st) => $st === 'ON PROGRESS')));
                    }
                }
            }

            $inactiveItems = [];
            foreach ($rows as $row) {
                if (!$row->inputItem || $row->inputItem->trashed()) {
                    $inactiveItems[$row->input_item_id] = $row->inputItem?->part_name ?? ('Item #' . $row->input_item_id);
                }
                if (!$row->outputItem || $row->outputItem->trashed()) {
                    $inactiveItems[$row->output_item_id] = $row->outputItem?->part_name ?? ('Item #' . $row->output_item_id);
                }
            }

            $searchStr = strtolower(
                $groupKey . ' ' .
                $bomType . ' ' .
                ($first->process?->process_name ?? '') . ' ' .
                $rows->map(fn ($r) => ($r->inputItem?->part_no ?? '') . ' ' . ($r->inputItem?->part_name ?? '') . ' ' . ($r->outputItem?->part_no ?? '') . ' ' . ($r->outputItem?->part_name ?? ''))->implode(' ')
            );

            return [
                'group_key'        => $groupKey,
                'bom_type'         => $bomType,
                'first_id'         => $first->id,
                'process_id'       => $first->process_id,
                'process_name'     => $first->process?->process_name ?? '-',
                'rows'             => $rows,
                'inputs'           => $inputsSummary,
                'outputs'          => $outputsSummary,
                'has_history'      => $hasHistory,
                'lot_count'        => $lotCount,
                'active_lot_count' => $activeLotCount,
                'deleted_at'       => $first->deleted_at,
                'inactive_items'   => array_values($inactiveItems),
                'search_index'     => $searchStr,
            ];
        })->values();
    }

    /**
     * Deteksi apakah penambahan / pengaktifan kembali baris BOM membentuk siklus melingkar (Circular BOM)
     * terhadap daftar BOM aktif (deleted_at IS NULL).
     *
     * @param  array<int, array<string, mixed>>  $candidateRows
     */
    private function hasCircularDependency(array $candidateRows): bool
    {
        $adj = [];

        foreach (Bom::select('input_item_id', 'output_item_id')->get() as $edge) {
            $adj[(int) $edge->input_item_id][] = (int) $edge->output_item_id;
        }

        foreach ($candidateRows as $row) {
            $adj[(int) $row['input_item_id']][] = (int) $row['output_item_id'];
        }

        foreach ($candidateRows as $row) {
            $inId  = (int) $row['input_item_id'];
            $outId = (int) $row['output_item_id'];

            $visited = [];
            $queue   = [$outId];

            while (!empty($queue)) {
                $curr = array_shift($queue);
                if ($curr === $inId) {
                    return true;
                }
                if (isset($visited[$curr])) {
                    continue;
                }
                $visited[$curr] = true;

                foreach ($adj[$curr] ?? [] as $next) {
                    if (!isset($visited[$next])) {
                        $queue[] = $next;
                    }
                }
            }
        }

        return false;
    }
}