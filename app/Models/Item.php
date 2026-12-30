<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Item extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Batas maksimum nilai kolom decimal(10, 2) pada MySQL.
     */
    public const MAX_QTY = 99999999.99;

    protected ?float $cachedStdDay1     = null;
    protected ?bool $preloadedHasHistory = null;

    protected $fillable = [
        'part_no',
        'part_name',
        'image_path',
        'box_type_id',
        'type',
        'uom',
        'company_id',
        'qty_po',
        'working_days',
        'qty_kanban',
        'std_day_1_po_wd',
        'std_day_1',
    ];

    protected $casts = [
        'qty_po'          => 'decimal:2',
        'working_days'    => 'integer',
        'qty_kanban'      => 'decimal:2',
        'std_day_1_po_wd' => 'decimal:2',
        'std_day_1'       => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $item) {
            $item->cachedStdDay1 = null;
        });
    }

    public function setCachedStdDay1(float $value): self
    {
        $this->cachedStdDay1 = round($value, 2);

        return $this;
    }

    public function setPreloadedHasHistory(bool $hasHistory): self
    {
        $this->preloadedHasHistory = $hasHistory;

        return $this;
    }

    /**
     * Hitung peta Std Day 1 seluruh item aktif secara in-memory (0 N+1 untuk BOM bertingkat berapa pun levelnya).
     *
     * @param  Collection<int, Item>|null  $activeItems
     * @param  Collection<int, Bom>|null   $activeBoms
     * @return array<int, float>
     */
    public static function computeStdDay1Map(?Collection $activeItems = null, ?Collection $activeBoms = null): array
    {
        $items = $activeItems ?? self::query()
            ->select(['id', 'type', 'qty_po', 'working_days', 'qty_kanban'])
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $boms = $activeBoms ?? Bom::query()
            ->select(['id', 'bom_group', 'output_item_id', 'input_item_id', 'qty_usage', 'is_trigger'])
            ->get();

        $itemsById     = $items->keyBy('id');
        $bomsByInputId = $boms->groupBy('input_item_id');
        $memo          = [];

        $resolve = function (int $itemId, array $visited) use (&$resolve, &$memo, $itemsById, $bomsByInputId): array {
            if (isset($memo[$itemId])) {
                return [$memo[$itemId], false];
            }
            if (in_array($itemId, $visited, true)) {
                return [0.0, true];
            }

            $item = $itemsById->get($itemId);
            if (!$item) {
                return [0.0, false];
            }

            $visited[] = $itemId;

            $poStd1 = 0.0;
            if (in_array($item->type, ['FG', 'TRANSIT', 'FG/KOMPONEN'], true)) {
                $calc   = self::calculatePoKanbanStd((float) $item->qty_po, (int) $item->working_days, (float) $item->qty_kanban);
                $poStd1 = $calc['std_day_1'];
            }

            if (in_array($item->type, ['FG', 'TRANSIT'], true)) {
                $val           = round($poStd1, 2);
                $memo[$itemId] = $val;
                return [$val, false];
            }

            $bomRows = $bomsByInputId->get($itemId);
            if (!$bomRows || $bomRows->isEmpty()) {
                $val           = round($poStd1, 2);
                $memo[$itemId] = $val;
                return [$val, false];
            }

            $bomStd1   = 0.0;
            $sharedMax = [];
            $hitCycle  = false;

            foreach ($bomRows as $bom) {
                $outId = (int) $bom->output_item_id;
                if (!$itemsById->has($outId)) {
                    continue;
                }

                [$outStd1, $childCycle] = $resolve($outId, $visited);
                if ($childCycle) {
                    $hitCycle = true;
                }

                $req = $outStd1 * (float) $bom->qty_usage;
                $grp = (string) $bom->bom_group;

                if ($bom->is_trigger && ($grp !== '' && (str_starts_with($grp, 'MO-') || str_starts_with($grp, 'CB-')))) {
                    if (!isset($sharedMax[$grp]) || $req > $sharedMax[$grp]) {
                        $sharedMax[$grp] = $req;
                    }
                } else {
                    $bomStd1 += $req;
                }
            }

            foreach ($sharedMax as $maxVal) {
                $bomStd1 += $maxVal;
            }

            $val = $item->type === 'FG/KOMPONEN'
                ? round($poStd1 + $bomStd1, 2)
                : round($bomStd1, 2);

            if (!$hitCycle) {
                $memo[$itemId] = $val;
            }

            return [$val, $hitCycle];
        };

        $result = [];
        foreach ($items as $it) {
            [$val]           = $resolve((int) $it->id, []);
            $result[$it->id] = $val;
        }

        return $result;
    }

    /**
     * URL relatif foto visual part di disk public (kebal ganti domain / Cloudflare Tunnel).
     */
    public function getImageUrlAttribute(): ?string
    {
        if (empty($this->image_path)) {
            return null;
        }

        return '/storage/' . ltrim((string) $this->image_path, '/');
    }

    /**
     * Pencarian item AKTIF (anti-bypass SoftDeletes) dari hasil scan QR maupun dropdown/kode manual.
     * Mendukung:
     * 1. URL QR Rak permanen (/item-card/{id}) — kebal ganti domain/tunnel
     * 2. Kode pendek ITEM:{id} / ITEM-{id}
     * 3. Part No atau Part Name (case-insensitive, ramah indeks B-Tree pada MySQL/MariaDB)
     */
    public static function findActiveByScanCode(string $rawCode, array $with = []): ?self
    {
        $trimmed = trim($rawCode);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#/item-card/(\d+)(?:[/?\#]|$)#i', $trimmed, $matches)) {
            $query = self::query();
            if (!empty($with)) {
                $query->with($with);
            }
            return $query->find((int) $matches[1]);
        }

        if (preg_match('/^ITEM[:\-](\d+)$/i', $trimmed, $matches)) {
            $query = self::query();
            if (!empty($with)) {
                $query->with($with);
            }
            return $query->find((int) $matches[1]);
        }

        $upper  = mb_strtoupper($trimmed, 'UTF-8');
        $query  = self::query();
        $driver = $query->getConnection()->getDriverName();

        if (!empty($with)) {
            $query->with($with);
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $query
                ->where(function ($q) use ($upper) {
                    $q->where('part_no', $upper)
                      ->orWhere('part_name', $upper);
                })
                ->first();
        }

        return $query
            ->where(function ($q) use ($upper) {
                $q->whereRaw('UPPER(part_no) = ?', [$upper])
                  ->orWhereRaw('UPPER(part_name) = ?', [$upper]);
            })
            ->first();
    }

    public function company()
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function boxType()
    {
        return $this->belongsTo(BoxType::class, 'box_type_id');
    }

    public function inventoryStock()
    {
        return $this->hasOne(InventoryStock::class);
    }

    public function bomsAsOutput()
    {
        return $this->hasMany(Bom::class, 'output_item_id');
    }

    public function bomsAsInput()
    {
        return $this->hasMany(Bom::class, 'input_item_id');
    }

    public function inbounds()
    {
        return $this->hasMany(Inbound::class);
    }

    public function materialOutsAsMaterial()
    {
        return $this->hasMany(MaterialOut::class, 'material_item_id');
    }

    public function materialOutsAsTarget()
    {
        return $this->hasMany(MaterialOut::class, 'target_item_id');
    }

    public function materialReturnsAsMaterial()
    {
        return $this->hasMany(MaterialReturn::class, 'material_item_id');
    }

    public function materialReturnsAsTarget()
    {
        return $this->hasMany(MaterialReturn::class, 'target_item_id');
    }

    public function productions()
    {
        return $this->hasMany(Production::class);
    }

    public function productionNgs()
    {
        return $this->hasMany(ProductionNg::class);
    }

    public function deliveries()
    {
        return $this->hasMany(Delivery::class);
    }

    public function returnToSuppliers()
    {
        return $this->hasMany(ReturnToSupplier::class);
    }

    public function stockAdjustments()
    {
        return $this->hasMany(StockAdjustment::class);
    }

    public function problemDelays()
    {
        return $this->hasMany(ProblemDelay::class);
    }

    public function lotTracersAsMaterial()
    {
        return $this->hasMany(LotTracer::class, 'material_item_id');
    }

    public function lotTracersAsTarget()
    {
        return $this->hasMany(LotTracer::class, 'target_item_id');
    }

    public static function allowedCompanyTypesForItemType(string $itemType): array
    {
        return match (strtoupper(trim($itemType))) {
            'RM'          => ['SUPPLIER'],
            'KOMPONEN'    => ['SUPPLIER', 'INTERNAL'],
            'FG/KOMPONEN' => ['INTERNAL'],
            'TRANSIT'     => ['SUPPLIER'],
            'FG'          => ['CUSTOMER'],
            default       => ['SUPPLIER', 'INTERNAL', 'CUSTOMER'],
        };
    }

    public function hasTransactionHistory(): bool
    {
        if ($this->preloadedHasHistory !== null) {
            return $this->preloadedHasHistory;
        }

        $countAttrs = [
            'inbounds_count',
            'material_outs_as_material_count',
            'material_outs_as_target_count',
            'material_returns_as_material_count',
            'material_returns_as_target_count',
            'productions_count',
            'production_ngs_count',
            'deliveries_count',
            'return_to_suppliers_count',
            'stock_adjustments_count',
            'problem_delays_count',
            'lot_tracers_as_material_count',
            'lot_tracers_as_target_count',
            'boms_as_output_count',
            'boms_as_input_count',
        ];

        $allLoaded = true;
        $total     = 0;
        foreach ($countAttrs as $attr) {
            if (!array_key_exists($attr, $this->attributes)) {
                $allLoaded = false;
                break;
            }
            $total += (int) $this->attributes[$attr];
        }

        if ($allLoaded) {
            if ($total > 0) {
                return true;
            }

            if (array_key_exists('boms_as_output_all_count', $this->attributes) && array_key_exists('boms_as_input_all_count', $this->attributes)) {
                return ((int) $this->attributes['boms_as_output_all_count'] + (int) $this->attributes['boms_as_input_all_count']) > 0;
            }

            return $this->bomsAsOutput()->withTrashed()->exists()
                || $this->bomsAsInput()->withTrashed()->exists();
        }

        return $this->inbounds()->exists()
            || $this->materialOutsAsMaterial()->exists()
            || $this->materialOutsAsTarget()->exists()
            || $this->materialReturnsAsMaterial()->exists()
            || $this->materialReturnsAsTarget()->exists()
            || $this->productions()->exists()
            || $this->productionNgs()->exists()
            || $this->deliveries()->exists()
            || $this->returnToSuppliers()->exists()
            || $this->stockAdjustments()->exists()
            || $this->problemDelays()->exists()
            || $this->lotTracersAsMaterial()->exists()
            || $this->lotTracersAsTarget()->exists()
            || $this->bomsAsOutput()->withTrashed()->exists()
            || $this->bomsAsInput()->withTrashed()->exists();
    }

    public static function calculatePoKanbanStd(float $qtyPo, int $workingDays, float $qtyKanban): array
    {
        $poWd = ($workingDays > 0 && $qtyPo > 0) ? round($qtyPo / $workingDays, 2) : 0.0;
        if ($poWd <= 0) {
            return ['std_day_1_po_wd' => 0.0, 'std_day_1' => 0.0];
        }

        // Pembulatan 6 desimal sebelum ceil() mencegah artefak IEEE-754 pada kanban desimal
        $std1 = $qtyKanban > 0
            ? ceil(round($poWd / $qtyKanban, 6)) * $qtyKanban
            : ceil(round($poWd, 6));

        return [
            'std_day_1_po_wd' => round($poWd, 2),
            'std_day_1'       => round($std1, 2),
        ];
    }

    public function getCalculatedStdDay1Attribute(): float
    {
        if ($this->cachedStdDay1 !== null) {
            return $this->cachedStdDay1;
        }
        return $this->cachedStdDay1 = $this->computeStdDay1Recursive([]);
    }

    public function computeStdDay1Recursive(array $visited = []): float
    {
        if (in_array($this->id, $visited, true)) {
            return 0.0;
        }
        $visited[] = $this->id;

        $poStd1 = 0.0;
        if (in_array($this->type, ['FG', 'TRANSIT', 'FG/KOMPONEN'], true)) {
            $calc   = self::calculatePoKanbanStd((float) $this->qty_po, (int) $this->working_days, (float) $this->qty_kanban);
            $poStd1 = $calc['std_day_1'];
        }

        if (in_array($this->type, ['FG', 'TRANSIT'], true)) {
            return round($poStd1, 2);
        }

        // Hanya BOM aktif (deleted_at IS NULL) yang dipakai menghitung Std Day 1
        $bomRows = $this->relationLoaded('bomsAsInput')
            ? $this->bomsAsInput
            : $this->bomsAsInput()->with('outputItem')->get();

        if ($bomRows->isEmpty()) {
            return round($poStd1, 2);
        }

        $bomStd1   = 0.0;
        $sharedMax = [];

        foreach ($bomRows as $bom) {
            $outItem = $bom->outputItem;
            if (!$outItem || $outItem->trashed()) {
                continue;
            }

            $outStd1 = $outItem->computeStdDay1Recursive($visited);
            $req     = $outStd1 * (float) $bom->qty_usage;
            $grp     = (string) $bom->bom_group;

            if ($bom->is_trigger && ($grp !== '' && (str_starts_with($grp, 'MO-') || str_starts_with($grp, 'CB-')))) {
                if (!isset($sharedMax[$grp]) || $req > $sharedMax[$grp]) {
                    $sharedMax[$grp] = $req;
                }
            } else {
                $bomStd1 += $req;
            }
        }

        foreach ($sharedMax as $maxVal) {
            $bomStd1 += $maxVal;
        }

        if ($this->type === 'FG/KOMPONEN') {
            return round($poStd1 + $bomStd1, 2);
        }

        return round($bomStd1, 2);
    }

    public function getStdDay2Attribute(): float
    {
        return round($this->calculated_std_day_1 * 2, 2);
    }

    public function getStdDay3Attribute(): float
    {
        return round($this->calculated_std_day_1 * 3, 2);
    }

    /**
     * Hitung sisa material RM yang sedang berada di mesin (Lot ON PROGRESS),
     * baik sebagai Material Trigger maupun Komponen Pendamping, selaras dengan StockSnapshotService.
     */
    public function computeRmMaterialInMachine(?Collection $allBoms = null): float
    {
        $total = 0.0;

        $bomsPool = $allBoms ?? Bom::withTrashed()
            ->with('inputItem')
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();

        $triggerLots = LotTracer::where('status_lot', 'ON PROGRESS')
            ->where('material_item_id', $this->id)
            ->get();

        if ($triggerLots->isNotEmpty()) {
            LotTracer::preloadForCollection($triggerLots, $bomsPool);
            foreach ($triggerLots->groupBy('lot_number') as $rows) {
                $first = $rows->first();
                if ($first) {
                    $total = round($total + (float) $first->material_saat_ini, 2);
                }
            }
        }

        $companionOutputIds = $bomsPool
            ->filter(fn ($b) => (int) $b->input_item_id === (int) $this->id && !(bool) $b->is_trigger)
            ->pluck('output_item_id')
            ->unique()
            ->values()
            ->all();

        if (!empty($companionOutputIds)) {
            $compLots = LotTracer::where('status_lot', 'ON PROGRESS')
                ->whereIn('target_item_id', $companionOutputIds)
                ->get();

            if ($compLots->isNotEmpty()) {
                LotTracer::preloadForCollection($compLots, $bomsPool);
                foreach ($compLots->groupBy('lot_number') as $rows) {
                    $first = $rows->first();
                    if (!$first) {
                        continue;
                    }
                    foreach ($first->companion_items as $ci) {
                        if ((int) ($ci['input_item_id'] ?? 0) === (int) $this->id) {
                            $total = round($total + (float) ($ci['qty_saat_ini'] ?? 0), 2);
                        }
                    }
                }
            }
        }

        return round($total, 2);
    }

    public function getStockMutationHistory(): array
    {
        $events = [];

        $extractAudit = function ($record): array {
            return [
                'qty_original'     => $record->qty_original !== null ? (float) $record->qty_original : null,
                'corrected_by'     => $record->correctedBy->name ?? null,
                'corrected_at_fmt' => $record->corrected_at ? Carbon::parse($record->corrected_at)->format('d M Y, H:i') : null,
                'correction_notes' => $record->correction_notes ?: null,
            ];
        };

        // 1. Inbound (+)
        foreach ($this->inbounds()->with(['user', 'correctedBy'])->get() as $inb) {
            $dt = Carbon::parse($inb->date_time);
            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 1,
                '_sort_id'     => (int) $inb->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Inbound',
                'reference'    => 'Supplier: ' . ($this->company->company_code ?? '-'),
                'user_name'    => $inb->user->name ?? 'Operator',
                'qty_change'   => +(float) $inb->qty,
                'uom'          => $this->uom,
                'status'       => $inb->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($inb));
        }

        // 2. Material Out Trigger (-) — dikelompokkan per Lot agar Multi-Output tampil 1 baris sesuai pemotongan stok fisik
        foreach ($this->materialOutsAsMaterial()->with(['targetItem', 'user', 'correctedBy'])->get()->groupBy('lot_number') as $lotNo => $moRows) {
            $first       = $moRows->first();
            $dt          = Carbon::parse($first->date_time);
            $targets     = $moRows->map(fn ($r) => $r->targetItem->part_name ?? '-')->unique()->values()->implode(', ');
            $isCorrected = $moRows->contains('qty_check', 'DIKOREKSI');
            $auditRow    = $moRows->first(fn ($r) => $r->qty_check === 'DIKOREKSI') ?? $first;

            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 2,
                '_sort_id'     => (int) $first->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Material Out (Trigger)',
                'reference'    => 'Lot: ' . $lotNo . ' — ' . $targets,
                'user_name'    => $first->user->name ?? 'Operator',
                'qty_change'   => -(float) $first->qty,
                'uom'          => $this->uom,
                'status'       => $isCorrected ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($auditRow));
        }

        // 3. Material Return Trigger (+) — dikelompokkan per return_batch (fallback lot_number|date_time untuk data lama)
        foreach (
            $this->materialReturnsAsMaterial()
                ->with(['targetItem', 'user', 'correctedBy'])
                ->get()
                ->groupBy(fn ($r) => !empty($r->return_batch) ? $r->return_batch : ('LEGACY-' . $r->lot_number . '|' . $r->date_time)) as $mrRows
        ) {
            $first       = $mrRows->first();
            $lotNo       = $first->lot_number;
            $dt          = Carbon::parse($first->date_time);
            $targets     = $mrRows->map(fn ($r) => $r->targetItem->part_name ?? '-')->unique()->values()->implode(', ');
            $isCorrected = $mrRows->contains('qty_check', 'DIKOREKSI');
            $auditRow    = $mrRows->first(fn ($r) => $r->qty_check === 'DIKOREKSI') ?? $first;

            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 6,
                '_sort_id'     => (int) $first->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Material Return (Trigger)',
                'reference'    => 'Lot: ' . $lotNo . ' — ' . $targets,
                'user_name'    => $first->user->name ?? 'Operator',
                'qty_change'   => +(float) $first->qty,
                'uom'          => $this->uom,
                'status'       => $isCorrected ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($auditRow));
        }

        // 4. Material Out & Return Pendamping — batch preload bebas N+1 (maks 3 query berapapun jumlah BOM)
        $companionBoms = Bom::withTrashed()
            ->with('outputItem')
            ->where('input_item_id', $this->id)
            ->where('is_trigger', false)
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderBy('id', 'asc')
            ->get();

        if ($companionBoms->isNotEmpty()) {
            $outputIds = $companionBoms->pluck('output_item_id')->unique()->values()->all();

            $triggerPool = Bom::withTrashed()
                ->whereIn('output_item_id', $outputIds)
                ->where('is_trigger', true)
                ->orderByRaw('deleted_at IS NULL DESC')
                ->orderBy('id', 'asc')
                ->get();

            $triggerByGroupProcOut  = [];
            $triggerByLegacyProcOut = [];

            foreach ($triggerPool as $tb) {
                $kProcOut = (int) $tb->process_id . '|' . (int) $tb->output_item_id;
                $tbGrp    = trim((string) ($tb->bom_group ?? ''));
                if ($tbGrp !== '') {
                    $kGrp = $tbGrp . '|' . $kProcOut;
                    if (!isset($triggerByGroupProcOut[$kGrp])) {
                        $triggerByGroupProcOut[$kGrp] = $tb;
                    }
                } elseif (!isset($triggerByLegacyProcOut[$kProcOut])) {
                    $triggerByLegacyProcOut[$kProcOut] = $tb;
                }
            }

            $validPairs  = [];
            $trigMatIds  = [];
            $trigTgtIds  = [];

            foreach ($companionBoms as $cb) {
                $kProcOut   = (int) $cb->process_id . '|' . (int) $cb->output_item_id;
                $cbGrp      = trim((string) ($cb->bom_group ?? ''));
                $triggerBom = $cbGrp !== ''
                    ? ($triggerByGroupProcOut[$cbGrp . '|' . $kProcOut] ?? null)
                    : ($triggerByLegacyProcOut[$kProcOut] ?? null);

                if (!$triggerBom || (float) $triggerBom->qty_usage <= 0) {
                    continue;
                }

                $validPairs[] = [$cb, $triggerBom];
                $trigMatIds[(int) $triggerBom->input_item_id] = true;
                $trigTgtIds[(int) $cb->output_item_id]        = true;
            }

            if (!empty($validPairs)) {
                $matIdList = array_keys($trigMatIds);
                $tgtIdList = array_keys($trigTgtIds);

                $relatedMosByPair = MaterialOut::with(['user', 'correctedBy'])
                    ->whereIn('material_item_id', $matIdList)
                    ->whereIn('target_item_id', $tgtIdList)
                    ->get()
                    ->groupBy(fn ($m) => (int) $m->material_item_id . '|' . (int) $m->target_item_id);

                $relatedMrsByPair = MaterialReturn::with(['user', 'correctedBy'])
                    ->whereIn('material_item_id', $matIdList)
                    ->whereIn('target_item_id', $tgtIdList)
                    ->get()
                    ->groupBy(fn ($m) => (int) $m->material_item_id . '|' . (int) $m->target_item_id);

                $compMoByLot    = [];
                $compMrByBatch  = [];
                $processedMoIds = [];
                $processedMrIds = [];

                foreach ($validPairs as [$cb, $triggerBom]) {
                    $pairKey = (int) $triggerBom->input_item_id . '|' . (int) $cb->output_item_id;
                    $cbGroup = trim((string) ($cb->bom_group ?? ''));

                    $relatedMos = $relatedMosByPair->get($pairKey, collect());
                    foreach ($relatedMos as $mo) {
                        $moGroup = trim((string) ($mo->bom_group ?? ''));
                        if ($cbGroup !== '' && $moGroup !== '' && $moGroup !== $cbGroup) {
                            continue;
                        }
                        if ($cbGroup === '' && $moGroup !== '') {
                            continue;
                        }
                        if (isset($processedMoIds[$mo->id])) {
                            continue;
                        }
                        $processedMoIds[$mo->id] = true;

                        $estOut = (float) $mo->qty / (float) $triggerBom->qty_usage;
                        if (abs($estOut - round($estOut)) < 0.001) {
                            $estOut = round($estOut);
                        } else {
                            $estOut = round($estOut, 2);
                        }
                        $deducted = round($estOut * (float) $cb->qty_usage, 2);
                        if ($deducted <= 0) {
                            continue;
                        }
                        $lotKey      = $mo->lot_number;
                        $tgtName     = $cb->outputItem->part_name ?? '-';
                        $isCorrected = $mo->qty_check === 'DIKOREKSI';

                        $origComp = null;
                        if ($mo->qty_original !== null) {
                            $estOrig = (float) $mo->qty_original / (float) $triggerBom->qty_usage;
                            if (abs($estOrig - round($estOrig)) < 0.001) {
                                $estOrig = round($estOrig);
                            } else {
                                $estOrig = round($estOrig, 2);
                            }
                            $origComp = round($estOrig * (float) $cb->qty_usage, 2);
                        }

                        if (!isset($compMoByLot[$lotKey])) {
                            $dt = Carbon::parse($mo->date_time);
                            $compMoByLot[$lotKey] = [
                                'timestamp'        => $dt->timestamp,
                                '_sort_prio'       => 3,
                                '_sort_id'         => (int) $mo->id,
                                'date'             => $dt->format('Y-m-d'),
                                'time'             => $dt->format('H:i'),
                                'datetime_fmt'     => $dt->format('d M Y, H:i'),
                                'type_label'       => 'Material Out (Pendamping)',
                                'targets'          => [$tgtName],
                                'user_name'        => $mo->user->name ?? 'Operator',
                                'qty_change'       => -$deducted,
                                'uom'              => $this->uom,
                                'status'           => $isCorrected ? 'DIKOREKSI' : 'TERCATAT',
                                'qty_original'     => $origComp,
                                'corrected_by'     => $mo->correctedBy->name ?? null,
                                'corrected_at_fmt' => $mo->corrected_at ? Carbon::parse($mo->corrected_at)->format('d M Y, H:i') : null,
                                'correction_notes' => $mo->correction_notes ?: null,
                            ];
                        } else {
                            $compMoByLot[$lotKey]['qty_change'] = round($compMoByLot[$lotKey]['qty_change'] - $deducted, 2);
                            if ($origComp !== null) {
                                $compMoByLot[$lotKey]['qty_original'] = round((float) ($compMoByLot[$lotKey]['qty_original'] ?? 0) + $origComp, 2);
                            }
                            if (!in_array($tgtName, $compMoByLot[$lotKey]['targets'], true)) {
                                $compMoByLot[$lotKey]['targets'][] = $tgtName;
                            }
                            if ($isCorrected) {
                                $compMoByLot[$lotKey]['status']           = 'DIKOREKSI';
                                $compMoByLot[$lotKey]['corrected_by']     = $mo->correctedBy->name ?? $compMoByLot[$lotKey]['corrected_by'];
                                $compMoByLot[$lotKey]['corrected_at_fmt'] = $mo->corrected_at
                                    ? Carbon::parse($mo->corrected_at)->format('d M Y, H:i')
                                    : $compMoByLot[$lotKey]['corrected_at_fmt'];
                                $compMoByLot[$lotKey]['correction_notes'] = $mo->correction_notes ?: $compMoByLot[$lotKey]['correction_notes'];
                            }
                        }
                    }

                    $relatedMrs = $relatedMrsByPair->get($pairKey, collect());
                    foreach ($relatedMrs as $mr) {
                        $mrGroup = trim((string) ($mr->bom_group ?? ''));
                        if ($cbGroup !== '' && $mrGroup !== '' && $mrGroup !== $cbGroup) {
                            continue;
                        }
                        if ($cbGroup === '' && $mrGroup !== '') {
                            continue;
                        }
                        if (isset($processedMrIds[$mr->id])) {
                            continue;
                        }
                        $processedMrIds[$mr->id] = true;

                        $estRet = (float) $mr->qty / (float) $triggerBom->qty_usage;
                        if (abs($estRet - round($estRet)) < 0.001) {
                            $estRet = round($estRet);
                        } else {
                            $estRet = round($estRet, 2);
                        }
                        $restored = round($estRet * (float) $cb->qty_usage, 2);
                        if ($restored <= 0) {
                            continue;
                        }
                        $batchKey    = !empty($mr->return_batch) ? $mr->return_batch : ('LEGACY-' . $mr->lot_number . '|' . $mr->date_time);
                        $tgtName     = $cb->outputItem->part_name ?? '-';
                        $isCorrected = $mr->qty_check === 'DIKOREKSI';

                        $origComp = null;
                        if ($mr->qty_original !== null) {
                            $estOrig = (float) $mr->qty_original / (float) $triggerBom->qty_usage;
                            if (abs($estOrig - round($estOrig)) < 0.001) {
                                $estOrig = round($estOrig);
                            } else {
                                $estOrig = round($estOrig, 2);
                            }
                            $origComp = round($estOrig * (float) $cb->qty_usage, 2);
                        }

                        if (!isset($compMrByBatch[$batchKey])) {
                            $dt = Carbon::parse($mr->date_time);
                            $compMrByBatch[$batchKey] = [
                                'timestamp'        => $dt->timestamp,
                                '_sort_prio'       => 7,
                                '_sort_id'         => (int) $mr->id,
                                'date'             => $dt->format('Y-m-d'),
                                'time'             => $dt->format('H:i'),
                                'datetime_fmt'     => $dt->format('d M Y, H:i'),
                                'type_label'       => 'Material Return (Pendamping)',
                                'lot_number'       => $mr->lot_number,
                                'targets'          => [$tgtName],
                                'user_name'        => $mr->user->name ?? 'Operator',
                                'qty_change'       => +$restored,
                                'uom'              => $this->uom,
                                'status'           => $isCorrected ? 'DIKOREKSI' : 'TERCATAT',
                                'qty_original'     => $origComp,
                                'corrected_by'     => $mr->correctedBy->name ?? null,
                                'corrected_at_fmt' => $mr->corrected_at ? Carbon::parse($mr->corrected_at)->format('d M Y, H:i') : null,
                                'correction_notes' => $mr->correction_notes ?: null,
                            ];
                        } else {
                            $compMrByBatch[$batchKey]['qty_change'] = round($compMrByBatch[$batchKey]['qty_change'] + $restored, 2);
                            if ($origComp !== null) {
                                $compMrByBatch[$batchKey]['qty_original'] = round((float) ($compMrByBatch[$batchKey]['qty_original'] ?? 0) + $origComp, 2);
                            }
                            if (!in_array($tgtName, $compMrByBatch[$batchKey]['targets'], true)) {
                                $compMrByBatch[$batchKey]['targets'][] = $tgtName;
                            }
                            if ($isCorrected) {
                                $compMrByBatch[$batchKey]['status']           = 'DIKOREKSI';
                                $compMrByBatch[$batchKey]['corrected_by']     = $mr->correctedBy->name ?? $compMrByBatch[$batchKey]['corrected_by'];
                                $compMrByBatch[$batchKey]['corrected_at_fmt'] = $mr->corrected_at
                                    ? Carbon::parse($mr->corrected_at)->format('d M Y, H:i')
                                    : $compMrByBatch[$batchKey]['corrected_at_fmt'];
                                $compMrByBatch[$batchKey]['correction_notes'] = $mr->correction_notes ?: $compMrByBatch[$batchKey]['correction_notes'];
                            }
                        }
                    }
                }

                foreach ($compMoByLot as $lotKey => $ev) {
                    $ev['reference'] = 'Lot: ' . $lotKey . ' — ' . implode(', ', $ev['targets']);
                    unset($ev['targets']);
                    $events[] = $ev;
                }
                foreach ($compMrByBatch as $ev) {
                    $ev['reference'] = 'Lot: ' . $ev['lot_number'] . ' — ' . implode(', ', $ev['targets']);
                    unset($ev['targets'], $ev['lot_number']);
                    $events[] = $ev;
                }
            }
        }

        // 5. Production (+)
        foreach ($this->productions()->with(['user', 'correctedBy'])->get() as $prod) {
            $dt = Carbon::parse($prod->date_time);
            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 4,
                '_sort_id'     => (int) $prod->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Production',
                'reference'    => 'Lot: ' . $prod->lot_number,
                'user_name'    => $prod->user->name ?? 'Operator',
                'qty_change'   => +(float) $prod->qty,
                'uom'          => $this->uom,
                'status'       => $prod->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($prod));
        }

        // 6. Production NG (-)
        foreach ($this->productionNgs()->with(['user', 'correctedBy'])->get() as $ng) {
            $dt = Carbon::parse($ng->date_time);
            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 5,
                '_sort_id'     => (int) $ng->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Production NG',
                'reference'    => 'Lot: ' . $ng->lot_number . ' (' . $ng->problem_reason . ')',
                'user_name'    => $ng->user->name ?? 'QC',
                'qty_change'   => -(float) $ng->qty_ng,
                'uom'          => $this->uom,
                'status'       => $ng->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($ng));
        }

        // 7. Delivery (-)
        foreach ($this->deliveries()->with(['user', 'correctedBy'])->get() as $del) {
            $dt = Carbon::parse($del->date_time);
            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 8,
                '_sort_id'     => (int) $del->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Delivery',
                'reference'    => 'Customer: ' . ($this->company->company_code ?? '-'),
                'user_name'    => $del->user->name ?? 'Operator',
                'qty_change'   => -(float) $del->qty,
                'uom'          => $this->uom,
                'status'       => $del->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($del));
        }

        // 8. Return to Supplier (-)
        foreach ($this->returnToSuppliers()->with(['user', 'correctedBy'])->get() as $ret) {
            $dt = Carbon::parse($ret->date_time);
            $events[] = array_merge([
                'timestamp'    => $dt->timestamp,
                '_sort_prio'   => 9,
                '_sort_id'     => (int) $ret->id,
                'date'         => $dt->format('Y-m-d'),
                'time'         => $dt->format('H:i'),
                'datetime_fmt' => $dt->format('d M Y, H:i'),
                'type_label'   => 'Return to Supplier',
                'reference'    => 'Supplier: ' . ($this->company->company_code ?? '-'),
                'user_name'    => $ret->user->name ?? 'Operator',
                'qty_change'   => -(float) $ret->qty,
                'uom'          => $this->uom,
                'status'       => $ret->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
            ], $extractAudit($ret));
        }

        // 9. Stock Adjustment (+/-)
        foreach ($this->stockAdjustments()->with('user')->get() as $adj) {
            $dt = Carbon::parse($adj->date_time);
            $events[] = [
                'timestamp'        => $dt->timestamp,
                '_sort_prio'       => 10,
                '_sort_id'         => (int) $adj->id,
                'date'             => $dt->format('Y-m-d'),
                'time'             => $dt->format('H:i'),
                'datetime_fmt'     => $dt->format('d M Y, H:i'),
                'type_label'       => 'Adjustment (' . $adj->adjustment_type . ')',
                'reference'        => $adj->notes ?: '-',
                'user_name'        => $adj->user->name ?? 'PPIC',
                'qty_change'       => (float) $adj->qty_diff,
                'uom'              => $this->uom,
                'status'           => $adj->adjustment_type,
                'qty_original'     => null,
                'corrected_by'     => null,
                'corrected_at_fmt' => null,
                'correction_notes' => null,
            ];
        }

        // Urutkan terbaru -> terlama (dengan tie-breaker urutan alur & ID bila terjadi pada detik yang sama)
        usort($events, function (array $a, array $b): int {
            if ($b['timestamp'] !== $a['timestamp']) {
                return $b['timestamp'] <=> $a['timestamp'];
            }
            if (($b['_sort_prio'] ?? 0) !== ($a['_sort_prio'] ?? 0)) {
                return ($b['_sort_prio'] ?? 0) <=> ($a['_sort_prio'] ?? 0);
            }
            return ($b['_sort_id'] ?? 0) <=> ($a['_sort_id'] ?? 0);
        });

        // Hitung Saldo Akhir (Running Balance) mundur dari current_stock pada seluruh histori utuh (sebelum filter)
        $stockRow       = $this->relationLoaded('inventoryStock') ? $this->inventoryStock : $this->inventoryStock()->first();
        $runningBalance = $stockRow ? round((float) $stockRow->current_stock, 2) : 0.0;

        foreach ($events as &$ev) {
            $ev['running_balance'] = abs($runningBalance) < 0.0001 ? 0.0 : round($runningBalance, 2);
            $runningBalance        = round($runningBalance - (float) ($ev['qty_change'] ?? 0), 2);
            unset($ev['_sort_prio'], $ev['_sort_id']);
        }
        unset($ev);

        return array_values($events);
    }

    public function buildMaterialInfoPayload(?Collection $allBoms = null): array
    {
        $this->loadMissing([
            'company',
            'boxType',
            'inventoryStock',
            'bomsAsOutput.inputItem.inventoryStock',
            'bomsAsOutput.process',
            'bomsAsInput.outputItem.inventoryStock',
            'bomsAsInput.process',
        ]);

        $activeBomsPool = $allBoms !== null
            ? $allBoms->filter(fn (Bom $b) => !$b->trashed())->values()
            : null;

        $stdMap       = self::computeStdDay1Map(null, $activeBomsPool);
        $stock        = $this->inventoryStock;
        $currentStock = $stock ? (float) $stock->current_stock : 0.0;
        $std1         = (float) ($stdMap[$this->id] ?? $this->calculated_std_day_1);
        $this->setCachedStdDay1($std1);
        $ratio        = $std1 > 0 ? round($currentStock / $std1, 2) : 0.0;
        $status       = InventoryStock::classifyStatus($currentStock, $std1);
        $wipQty       = $this->type === 'RM'
            ? $this->computeRmMaterialInMachine($allBoms)
            : round((float) $this->lotTracersAsTarget()->where('status_lot', 'ON PROGRESS')->sum('qty_wip'), 2);

        $inputs = $this->bomsAsOutput
            ->filter(fn ($b) => $b->inputItem && !$b->inputItem->trashed())
            ->map(function ($b) use ($stdMap) {
                $inItem  = $b->inputItem;
                $inStock = $inItem->inventoryStock ? (float) $inItem->inventoryStock->current_stock : 0.0;
                $inStd1  = (float) ($stdMap[$inItem->id] ?? 0.0);
                $inRatio = $inStd1 > 0 ? round($inStock / $inStd1, 2) : 0.0;
                $inStat  = InventoryStock::classifyStatus($inStock, $inStd1);

                return [
                    'bom_group'     => $b->bom_group ?: ('SG-' . $b->id),
                    'group_type'    => $b->group_type,
                    'process'       => $b->process->process_name ?? '-',
                    'part_no'       => $inItem->part_no ?: '-',
                    'part_name'     => $inItem->part_name,
                    'type'          => $inItem->type,
                    'uom'           => $inItem->uom,
                    'qty_usage'     => $b->formatted_qty_usage,
                    'is_trigger'    => (bool) $b->is_trigger,
                    'current_stock' => $inStock,
                    'ratio_stock'   => $inRatio,
                    'status_stock'  => $inStat,
                ];
            })->values()->all();

        $outputs = $this->bomsAsInput
            ->filter(fn ($b) => $b->outputItem && !$b->outputItem->trashed())
            ->map(function ($b) use ($stdMap) {
                $outItem  = $b->outputItem;
                $outStock = $outItem->inventoryStock ? (float) $outItem->inventoryStock->current_stock : 0.0;
                $outStd1  = (float) ($stdMap[$outItem->id] ?? 0.0);
                $outRatio = $outStd1 > 0 ? round($outStock / $outStd1, 2) : 0.0;
                $outStat  = InventoryStock::classifyStatus($outStock, $outStd1);

                return [
                    'bom_group'     => $b->bom_group ?: ('SG-' . $b->id),
                    'group_type'    => $b->group_type,
                    'process'       => $b->process->process_name ?? '-',
                    'part_no'       => $outItem->part_no ?: '-',
                    'part_name'     => $outItem->part_name,
                    'type'          => $outItem->type,
                    'uom'           => $outItem->uom,
                    'qty_usage'     => $b->formatted_qty_usage,
                    'is_trigger'    => (bool) $b->is_trigger,
                    'current_stock' => $outStock,
                    'ratio_stock'   => $outRatio,
                    'status_stock'  => $outStat,
                ];
            })->values()->all();

        return [
            'id'            => $this->id,
            'part_no'       => $this->part_no ?: '-',
            'part_name'     => $this->part_name,
            'image_url'     => $this->image_url,
            'box_type_id'   => $this->box_type_id ? (int) $this->box_type_id : null,
            'box_type'      => $this->boxType?->name,
            'type'          => $this->type,
            'uom'           => $this->uom,
            'company'       => $this->company ? ($this->company->company_code . ' — ' . $this->company->company_name) : 'INTERNAL',
            'company_type'  => $this->company ? $this->company->type_company : 'INTERNAL',
            'current_stock' => $currentStock,
            'wip_qty'       => $wipQty,
            'std_day_1'     => $std1,
            'std_day_2'     => round($std1 * 2, 2),
            'std_day_3'     => round($std1 * 3, 2),
            'ratio_stock'   => $ratio,
            'status_stock'  => $status,
            'inputs'        => $inputs,
            'outputs'       => $outputs,
            'history'       => $this->getStockMutationHistory(),
        ];
    }

    public function getMaterialInfoPayloadAttribute(): array
    {
        return $this->buildMaterialInfoPayload();
    }
}