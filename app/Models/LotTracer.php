<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class LotTracer extends Model
{
    use HasFactory;

    public const LOT_REGEX        = '/^[0-9]{2}[A-L][A-Z][0-9]{4}$/';
    public const LOT_FORMAT_ERROR = 'Format Lot wajib 8 karakter: 2 angka tahun + 1 huruf bulan (A–L) + 1 huruf kode proses + 4 angka urut (contoh: 26AS0001).';
    public const OVERDUE_DAYS     = 30;

    protected ?Collection $preloadedSiblings = null;
    protected ?Collection $preloadedBoms     = null;

    protected $fillable = [
        'lot_number',
        'bom_group',
        'process_id',
        'material_item_id',
        'target_item_id',
        'qty_material_out',
        'qty_material_return',
        'target_qty_estimasi',
        'actual_qty_prod',
        'qty_ng',
        'qty_wip',
        'status_lot',
        'finished_at',
        'finished_by',
    ];

    protected $casts = [
        'qty_material_out'    => 'decimal:2',
        'qty_material_return' => 'decimal:2',
        'target_qty_estimasi' => 'decimal:2',
        'actual_qty_prod'     => 'decimal:2',
        'qty_ng'              => 'decimal:2',
        'qty_wip'             => 'decimal:2',
        'finished_at'         => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $lot) {
            $lot->preloadedSiblings = null;
            $lot->preloadedBoms     = null;
        });
    }

    /**
     * Hitung durasi lot (hari kalender):
     * - Saat ON PROGRESS: jarak dari tanggal dibuat sampai hari ini.
     * - Saat FINISH: jarak dari tanggal dibuat sampai finished_at (null bila data lama belum punya finished_at).
     */
    public static function calculateAgeDays($createdAt, $finishedAt, string $statusLot): ?int
    {
        if (!$createdAt) {
            return null;
        }

        $start = Carbon::parse($createdAt)->startOfDay();

        if ($statusLot === 'FINISH') {
            if (!$finishedAt) {
                return null;
            }
            $end = Carbon::parse($finishedAt)->startOfDay();
        } else {
            $end = now()->startOfDay();
        }

        return max(0, (int) round($start->diffInDays($end, false)));
    }

    /**
     * Klasifikasi seragam tingkat kelompok Lot (mendukung Multi-Output / Kombinasi)
     * untuk LotTracerController, Modal Tutup Massal, dan ExportController.
     *
     * @param  Collection<int, LotTracer>  $rows
     * @return array{
     *     status_lot: string,
     *     created_at: ?Carbon,
     *     created_date: string,
     *     created_fmt: string,
     *     finished_at: ?Carbon,
     *     finished_fmt: string,
     *     finished_by_name: string,
     *     age_days: ?int,
     *     is_overdue: bool,
     *     total_wip: float,
     *     total_actual_prod: float,
     *     wip_category: string,
     *     is_ready_to_close: bool
     * }
     */
    public static function classifyGroup(Collection $rows): array
    {
        $statusLot = $rows->contains('status_lot', 'ON PROGRESS') ? 'ON PROGRESS' : 'FINISH';

        $createdRaw = $rows->pluck('created_at')->filter()->sort()->first();
        $createdAt  = $createdRaw ? Carbon::parse($createdRaw) : null;

        $finishedRow = $statusLot === 'FINISH'
            ? $rows->filter(fn ($r) => $r->finished_at !== null || $r->finished_by !== null)
                ->sortByDesc('finished_at')
                ->first()
            : null;

        $finishedAt = ($finishedRow && $finishedRow->finished_at)
            ? Carbon::parse($finishedRow->finished_at)
            : null;

        $finishedByName = ($finishedRow && $finishedRow->relationLoaded('finishedBy') && $finishedRow->finishedBy)
            ? (string) $finishedRow->finishedBy->name
            : '-';

        $ageDays         = self::calculateAgeDays($createdAt, $finishedAt, $statusLot);
        $isOverdue       = $statusLot === 'ON PROGRESS' && $ageDays !== null && $ageDays > self::OVERDUE_DAYS;
        $totalWip        = round((float) $rows->sum('qty_wip'), 2);
        $totalActualProd = round((float) $rows->sum('actual_qty_prod'), 2);

        if ($statusLot === 'FINISH') {
            $wipCategory = 'finish';
        } elseif ($totalWip <= 0.0001) {
            $wipCategory = 'ready_zero';
        } elseif ($totalActualProd > 0.0001) {
            $wipCategory = 'wip_progress';
        } else {
            $wipCategory = 'wip_zero_prod';
        }

        return [
            'status_lot'        => $statusLot,
            'created_at'        => $createdAt,
            'created_date'      => $createdAt ? $createdAt->format('Y-m-d') : '',
            'created_fmt'       => $createdAt ? $createdAt->format('d M Y, H:i') : '-',
            'finished_at'       => $finishedAt,
            'finished_fmt'      => $finishedAt ? $finishedAt->format('d M Y, H:i') : '-',
            'finished_by_name'  => $finishedByName,
            'age_days'          => $ageDays,
            'is_overdue'        => $isOverdue,
            'total_wip'         => $totalWip,
            'total_actual_prod' => $totalActualProd,
            'wip_category'      => $wipCategory,
            'is_ready_to_close' => $wipCategory === 'ready_zero',
        ];
    }

    /**
     * Pasang konteks preload (siblings & daftar BOM termasuk arsip) agar pemanggilan accessor pada loop
     * (misal Export Lot Tracer / Kartu Info Item) bebas N+1 query.
     */
    public function setPreloadedContext(Collection $siblings, Collection $allBoms): self
    {
        $this->preloadedSiblings = $siblings;
        $this->preloadedBoms     = $allBoms;

        return $this;
    }

    /**
     * Preload seluruh sibling Lot & resep BOM (prioritas BOM aktif sebelum arsip).
     * Bila $siblingsIncluded = true, sibling langsung dikelompokkan dari $lots tanpa query ulang ke DB.
     */
    public static function preloadForCollection(
        Collection $lots,
        ?Collection $allBoms = null,
        bool $siblingsIncluded = false
    ): void {
        if ($lots->isEmpty()) {
            return;
        }

        if ($siblingsIncluded) {
            $siblingsByLot = $lots->groupBy('lot_number');
        } else {
            $lotNumbers    = $lots->pluck('lot_number')->filter()->unique()->values()->all();
            $siblingsByLot = self::whereIn('lot_number', $lotNumbers)
                ->get()
                ->groupBy('lot_number');
        }

        $bomsPool = $allBoms ?? Bom::withTrashed()
            ->with('inputItem')
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();

        // Panaskan indeks O(1) sekali saja untuk seluruh loop
        Bom::buildLookupIndex($bomsPool);

        foreach ($lots as $lot) {
            if ($lot instanceof self) {
                $lot->setPreloadedContext(
                    $siblingsByLot->get($lot->lot_number, collect([$lot])),
                    $bomsPool
                );
            }
        }
    }

    public function process()
    {
        return $this->belongsTo(Process::class);
    }

    public function materialItem()
    {
        return $this->belongsTo(Item::class, 'material_item_id')->withTrashed();
    }

    public function targetItem()
    {
        return $this->belongsTo(Item::class, 'target_item_id')->withTrashed();
    }

    public function finishedBy()
    {
        return $this->belongsTo(User::class, 'finished_by');
    }

    public function getActFgAttribute(): float
    {
        return round(max(0, (float) $this->actual_qty_prod - (float) $this->qty_ng), 2);
    }

    public function resolveTriggerBom(?Collection $bomsPool = null): ?Bom
    {
        $pool = $bomsPool ?? $this->preloadedBoms;

        if ($pool !== null) {
            $index = Bom::buildLookupIndex($pool);
            $inId  = (int) $this->material_item_id;
            $outId = (int) $this->target_item_id;

            if (!empty($this->bom_group)) {
                $kGrp    = (string) $this->bom_group . '|' . $inId . '|' . $outId;
                $byGroup = $index['by_group_in_out'][$kGrp]['trigger'] ?? null;
                if ($byGroup) {
                    return $byGroup;
                }
            }

            $kProc  = (int) $this->process_id . '|' . $inId . '|' . $outId;
            $byProc = $index['by_proc_in_out'][$kProc]['trigger'] ?? null;
            if ($byProc) {
                return $byProc;
            }

            return $index['by_in_out'][$inId . '|' . $outId]['trigger'] ?? null;
        }

        if (!empty($this->bom_group)) {
            $byGroup = Bom::withTrashed()
                ->where('bom_group', $this->bom_group)
                ->where('output_item_id', $this->target_item_id)
                ->where('input_item_id', $this->material_item_id)
                ->where('is_trigger', true)
                ->orderByRaw('deleted_at IS NULL DESC')
                ->orderBy('id', 'asc')
                ->first();
            if ($byGroup) {
                return $byGroup;
            }
        }

        return Bom::withTrashed()
            ->where('process_id', $this->process_id)
            ->where('output_item_id', $this->target_item_id)
            ->where('input_item_id', $this->material_item_id)
            ->where('is_trigger', true)
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->first()
            ?: Bom::withTrashed()
                ->where('output_item_id', $this->target_item_id)
                ->where('input_item_id', $this->material_item_id)
                ->where('is_trigger', true)
                ->orderByRaw('deleted_at IS NULL DESC')
                ->orderBy('id', 'asc')
                ->first();
    }

    /**
     * Identifikasi apakah material utama Lot ini adalah COIL:
     * Wajib memenuhi 3 syarat sekaligus: type === 'RM' + uom === 'KG' + part_name mengandung 'COIL'.
     */
    public function getIsCoilAttribute(): bool
    {
        $mat = $this->materialItem;
        if (!$mat) {
            return false;
        }

        return strtoupper(trim((string) $mat->type)) === 'RM'
            && strtoupper(trim((string) $mat->uom)) === 'KG'
            && str_contains(strtoupper((string) $mat->part_name), 'COIL');
    }

    /**
     * Hitung sisa material fisik Trigger (sebelum ditutup FINISH).
     */
    public function computeRawRemainingMaterial(): float
    {
        $siblings        = $this->preloadedSiblings ?? self::where('lot_number', $this->lot_number)->get();
        $bomsPool        = $this->preloadedBoms;
        $maxUsedMaterial = 0.0;

        foreach ($siblings as $row) {
            $tb    = $row->resolveTriggerBom($bomsPool);
            $usage = ($tb && (float) $tb->qty_usage > 0) ? (float) $tb->qty_usage : 1.0;
            $used  = (float) $row->actual_qty_prod * $usage;
            if ($used > $maxUsedMaterial) {
                $maxUsedMaterial = $used;
            }
        }

        $netAvailable = (float) $this->qty_material_out - (float) $this->qty_material_return - $maxUsedMaterial;
        return round(max(0, $netAvailable), 2);
    }

    /**
     * Material Saat Ini (Trigger):
     * Jika Lot sudah FINISH, sisa material di mesin = 0 (untuk Coil berpindah ke Top/End Coil).
     */
    public function getMaterialSaatIniAttribute(): float
    {
        if ($this->status_lot === 'FINISH') {
            return 0.0;
        }
        return $this->computeRawRemainingMaterial();
    }

    /**
     * Nilai Top / End Coil (On-The-Fly):
     * Hanya bernilai angka (KG) apabila material memenuhi syarat COIL (RM + KG + COIL) DAN status_lot === 'FINISH'.
     * Jika bukan Coil atau masih ON PROGRESS, mengembalikan null (ditampilkan '-' di tabel).
     */
    public function getTopEndCoilAttribute(): ?float
    {
        if (!$this->is_coil || $this->status_lot !== 'FINISH') {
            return null;
        }
        return $this->computeRawRemainingMaterial();
    }

    /**
     * Rincian Komponen Pendamping (is_trigger = false) beserta:
     * - qty_out (Total keluar awal)
     * - qty_saat_ini (Sisa fisik pendamping di mesin saat ini setelah dikurangi retur & aktual produksi lintas shift)
     * - qty_return (Total diretur ke gudang)
     */
    public function getCompanionItemsAttribute(): array
    {
        $siblings   = $this->preloadedSiblings ?? self::where('lot_number', $this->lot_number)->get();
        $bomsPool   = $this->preloadedBoms;
        $bomsIndex  = $bomsPool !== null ? Bom::buildLookupIndex($bomsPool) : null;
        $companions = [];

        foreach ($siblings as $row) {
            $tb = $row->resolveTriggerBom($bomsPool);
            if (!$tb || (float) $tb->qty_usage <= 0) {
                continue;
            }

            $rowGrp   = trim((string) ($row->bom_group ?? ''));
            $tbGrp    = trim((string) ($tb->bom_group ?? ''));
            $groupKey = ($rowGrp !== '' && $rowGrp === $tbGrp) ? $rowGrp : $tbGrp;

            if ($bomsIndex !== null) {
                $candidates = $groupKey !== ''
                    ? ($bomsIndex['by_group'][$groupKey] ?? [])
                    : ($bomsIndex['by_proc_out'][(int) $row->process_id . '|' . (int) $row->target_item_id] ?? []);

                $compBoms = [];
                foreach ($candidates as $b) {
                    if (
                        (int) $b->process_id === (int) $row->process_id
                        && (int) $b->output_item_id === (int) $row->target_item_id
                        && !(bool) $b->is_trigger
                        && ($groupKey !== '' || trim((string) ($b->bom_group ?? '')) === '')
                    ) {
                        $compBoms[] = $b;
                    }
                }
            } else {
                $compQuery = Bom::withTrashed()
                    ->with('inputItem')
                    ->where('process_id', $row->process_id)
                    ->where('output_item_id', $row->target_item_id)
                    ->where('is_trigger', false);

                if ($groupKey !== '') {
                    $compQuery->where('bom_group', $groupKey);
                } else {
                    $compQuery->where(function ($q) {
                        $q->whereNull('bom_group')->orWhere('bom_group', '');
                    });
                }

                $compBoms = $compQuery
                    ->orderByRaw('deleted_at IS NULL DESC')
                    ->orderBy('id', 'asc')
                    ->get();
            }

            $estInit = (float) $row->qty_material_out / (float) $tb->qty_usage;
            if (abs($estInit - round($estInit)) < 0.001) {
                $estInit = round($estInit);
            } else {
                $estInit = round($estInit, 2);
            }

            $estRet = (float) $row->qty_material_return / (float) $tb->qty_usage;
            if (abs($estRet - round($estRet)) < 0.001) {
                $estRet = round($estRet);
            } else {
                $estRet = round($estRet, 2);
            }

            $estNet  = max(0, $estInit - $estRet);
            $actProd = (float) $row->actual_qty_prod;

            foreach ($compBoms as $cb) {
                $cid       = $cb->input_item_id;
                $usageComp = (float) $cb->qty_usage;

                if (!isset($companions[$cid])) {
                    $companions[$cid] = [
                        'input_item_id' => $cid,
                        'part_no'       => $cb->inputItem?->part_no ?: '-',
                        'part_name'     => $cb->inputItem?->part_name ?? '-',
                        'type'          => $cb->inputItem?->type ?? 'RM',
                        'uom'           => $cb->inputItem?->uom ?? 'PCS',
                        'qty_out'       => 0.0,
                        'qty_return'    => 0.0,
                        'qty_net'       => 0.0,
                        'qty_used_prod' => 0.0,
                        'qty_saat_ini'  => 0.0,
                    ];
                }

                $outVal  = round($estInit * $usageComp, 2);
                $retVal  = round($estRet * $usageComp, 2);
                $netVal  = round($estNet * $usageComp, 2);
                $usedVal = round($actProd * $usageComp, 2);
                $currVal = $row->status_lot === 'FINISH' ? 0.0 : round(max(0, $netVal - $usedVal), 2);

                $companions[$cid]['qty_out']       = round($companions[$cid]['qty_out'] + $outVal, 2);
                $companions[$cid]['qty_return']    = round($companions[$cid]['qty_return'] + $retVal, 2);
                $companions[$cid]['qty_net']       = round($companions[$cid]['qty_net'] + $netVal, 2);
                $companions[$cid]['qty_used_prod'] = round($companions[$cid]['qty_used_prod'] + $usedVal, 2);
                $companions[$cid]['qty_saat_ini']  = round($companions[$cid]['qty_saat_ini'] + $currVal, 2);
            }
        }

        return array_values($companions);
    }

    public function recalculateLotMetrics(): void
    {
        $bom         = $this->resolveTriggerBom();
        $netMaterial = max(0, (float) $this->qty_material_out - (float) $this->qty_material_return);

        if ($bom && (float) $bom->qty_usage > 0) {
            $rawEst     = $netMaterial / (float) $bom->qty_usage;
            $nearestInt = round($rawEst);
            $this->target_qty_estimasi = abs($rawEst - $nearestInt) < 0.001
                ? $nearestInt
                : round($rawEst, 2);
        }

        if ($this->status_lot === 'FINISH') {
            $this->qty_wip = 0;
        } else {
            $this->qty_wip = round(max(0, (float) $this->target_qty_estimasi - (float) $this->actual_qty_prod), 2);
        }

        $this->save();
    }
}