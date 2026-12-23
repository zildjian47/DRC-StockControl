<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class StockAdjustment extends Model
{
    use HasFactory;

    /**
     * Batas jeda maksimum (jam) untuk menggabungkan revisi STO berantai dalam satu sesi yang sama.
     */
    public const SESSION_CHAIN_HOURS = 24;

    protected $fillable = [
        'date_time',
        'item_id',
        'user_id',
        'qty_system',
        'qty_actual',
        'qty_diff',
        'adjustment_type',
        'notes',
    ];

    protected $casts = [
        'date_time'  => 'datetime',
        'qty_system' => 'decimal:2',
        'qty_actual' => 'decimal:2',
        'qty_diff'   => 'decimal:2',
    ];

    /**
     * Hitung persentase akurasi STO (0–100%) khusus kategori STOCK OPNAME.
     * Rumus: max(0, 1 - |Aktual - Sistem| / Sistem) * 100%.
     * Selisih plus (+) maupun minus (-) sama-sama dihitung penyimpangan.
     * Kasus Sistem = 0: Aktual = 0 => 100%, Aktual > 0 => 0%.
     * Kategori selain STOCK OPNAME mengembalikan null (tampil '-').
     */
    public static function calculateAccuracyPct(string $adjustmentType, float $qtySystem, float $qtyActual): ?float
    {
        if (strtoupper(trim($adjustmentType)) !== 'STOCK OPNAME') {
            return null;
        }

        $sys = round($qtySystem, 2);
        $act = round($qtyActual, 2);

        if (abs($sys) < 0.0001) {
            return abs($act) < 0.0001 ? 100.0 : 0.0;
        }

        $diff = abs($act - $sys);
        $acc  = max(0.0, (1.0 - ($diff / abs($sys))) * 100.0);

        return round($acc, 2);
    }

    public static function formatAccuracyPct(?float $pct): string
    {
        if ($pct === null) {
            return '-';
        }

        return rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '%';
    }

    /**
     * Sumber tunggal penyusunan Rekap Stock Adjustment / STO per Item (dikelompokkan per Perusahaan:
     * CUSTOMER -> INTERNAL -> SUPPLIER) untuk tampilan Web, Export Excel, dan Export PDF.
     *
     * - Anti-double: tiap item aktif tampil 1 baris berbasis transaksi terbaru pada periode filter.
     * - Revisi sesi yang sama (<= 24 jam & qty_actual sebelumnya == qty_system berikutnya, kategori sama):
     *   saldo sistem awal ditarik mundur ke sebelum STO pertama dalam sesi tersebut agar akurasi akurat.
     * - Item aktif tanpa transaksi pada periode filter tetap tampil sebagai BELUM STO / BELUM ADA
     *   dan tidak ikut membagi rata-rata akurasi STO.
     *
     * @param  Collection<int, Item>             $activeItems
     * @param  Collection<int, StockAdjustment>  $adjustments
     * @param  array{
     *     adjustment_type?: string,
     *     q?: string,
     *     accuracy_below?: ?float,
     *     sort?: string,
     *     sto_status?: string
     * }  $options
     * @return array{
     *     groups: array<int, array<string, mixed>>,
     *     totals: array<string, mixed>,
     *     is_sto_mode: bool
     * }
     */
    public static function buildItemRecap(
        Collection $activeItems,
        Collection $adjustments,
        array $options = []
    ): array {
        $filterAdjType = strtoupper(trim((string) ($options['adjustment_type'] ?? '')));
        $isStoMode     = $filterAdjType === 'STOCK OPNAME';
        $q             = mb_strtolower(trim((string) ($options['q'] ?? '')), 'UTF-8');
        $accBelow      = isset($options['accuracy_below']) && $options['accuracy_below'] !== null
            ? round((float) $options['accuracy_below'], 2)
            : null;
        $sort          = (string) ($options['sort'] ?? 'latest');
        if (!in_array($sort, ['latest', 'accuracy_asc', 'accuracy_desc'], true)) {
            $sort = 'latest';
        }
        $stoStatusFilter = strtolower(trim((string) ($options['sto_status'] ?? '')));

        $typeRank = static fn (string $t): int => match (strtoupper(trim($t))) {
            'CUSTOMER' => 1,
            'INTERNAL' => 2,
            'SUPPLIER' => 3,
            default    => 4,
        };

        // Kelompokkan transaksi per item (urut terbaru -> terlama berdasarkan date_time lalu id)
        $adjByItem = $adjustments
            ->groupBy('item_id')
            ->map(function (Collection $rows) {
                return $rows->sort(function (self $a, self $b): int {
                    $tA = $a->date_time ? Carbon::parse($a->date_time)->timestamp : 0;
                    $tB = $b->date_time ? Carbon::parse($b->date_time)->timestamp : 0;
                    if ($tB !== $tA) {
                        return $tB <=> $tA;
                    }
                    return ((int) $b->id) <=> ((int) $a->id);
                })->values();
            });

        $groupedRows = [];

        foreach ($activeItems as $item) {
            $compId   = (int) ($item->company_id ?? 0);
            $compCode = (string) ($item->company?->company_code ?? 'INTERNAL');
            $compName = (string) ($item->company?->company_name ?? 'PT. Dian Raya Cipta');
            $compType = strtoupper(trim((string) ($item->company?->type_company ?? 'INTERNAL')));
            if (!in_array($compType, ['CUSTOMER', 'INTERNAL', 'SUPPLIER'], true)) {
                $compType = 'INTERNAL';
            }

            $partNo   = $item->part_no ?: '-';
            $partName = (string) $item->part_name;
            $itemType = (string) $item->type;
            $uom      = (string) $item->uom;

            $itemAdjs = $adjByItem->get($item->id);
            $hasAdj   = $itemAdjs !== null && $itemAdjs->isNotEmpty();

            if ($hasAdj) {
                /** @var self $latest */
                $latest          = $itemAdjs->first();
                $effectiveType   = strtoupper(trim((string) $latest->adjustment_type));
                $effectiveSystem = round((float) $latest->qty_system, 2);
                $effectiveActual = round((float) $latest->qty_actual, 2);
                $sessionCount    = 1;
                $anchorDt        = Carbon::parse($latest->date_time);
                $maxChainSec     = self::SESSION_CHAIN_HOURS * 3600;

                for ($i = 1, $len = $itemAdjs->count(); $i < $len; $i++) {
                    /** @var self $prev */
                    $prev = $itemAdjs->get($i);
                    if (strtoupper(trim((string) $prev->adjustment_type)) !== $effectiveType) {
                        break;
                    }

                    $prevActual = round((float) $prev->qty_actual, 2);
                    if (abs($prevActual - $effectiveSystem) >= 0.005) {
                        break;
                    }

                    $prevDt = Carbon::parse($prev->date_time);
                    if (abs($anchorDt->diffInSeconds($prevDt, false)) > $maxChainSec) {
                        break;
                    }

                    $effectiveSystem = round((float) $prev->qty_system, 2);
                    $sessionCount++;
                }

                $effectiveDiff = round($effectiveActual - $effectiveSystem, 2);
                if (abs($effectiveDiff) < 0.0001) {
                    $effectiveDiff = 0.0;
                }

                $accPct   = self::calculateAccuracyPct($effectiveType, $effectiveSystem, $effectiveActual);
                $accLabel = self::formatAccuracyPct($accPct);

                $statusLabel = $effectiveType === 'STOCK OPNAME'
                    ? ('SUDAH STO' . ($sessionCount > 1 ? " ({$sessionCount}x)" : ''))
                    : ($effectiveType . ($sessionCount > 1 ? " ({$sessionCount}x)" : ''));

                $dt        = $anchorDt;
                $dateYmd   = $dt->format('Y-m-d');
                $timeHm    = $dt->format('H:i');
                $dateFmt   = $dt->format('d M Y');
                $dtExcel   = $dt->format('Y-m-d H:i');
                $userName  = (string) ($latest->user?->name ?? 'PPIC');
                $userRole  = (string) ($latest->user?->role_label ?? 'PPIC');
                $notes     = trim((string) ($latest->notes ?? '')) !== '' ? trim((string) $latest->notes) : '-';
                $periodCnt = $itemAdjs->count();
            } else {
                $effectiveType   = null;
                $effectiveSystem = round((float) ($item->inventoryStock?->current_stock ?? 0), 2);
                $effectiveActual = null;
                $effectiveDiff   = null;
                $accPct          = null;
                $accLabel        = '-';
                $sessionCount    = 0;
                $periodCnt       = 0;
                $statusLabel     = $isStoMode ? 'BELUM STO' : 'BELUM ADA';
                $dateYmd         = '';
                $timeHm          = '';
                $dateFmt         = '-';
                $dtExcel         = '-';
                $userName        = '-';
                $userRole        = '';
                $notes           = '-';
            }

            if ($stoStatusFilter === 'checked' && !$hasAdj) {
                continue;
            }
            if ($stoStatusFilter === 'unchecked' && $hasAdj) {
                continue;
            }

            if ($accBelow !== null) {
                if ($accPct === null || $accPct >= $accBelow) {
                    continue;
                }
            }

            if ($q !== '') {
                $hay = mb_strtolower(implode(' ', [
                    $partNo,
                    $partName,
                    $itemType,
                    $compCode,
                    $compName,
                    $compType,
                    $statusLabel,
                    $effectiveType ?? '',
                    $userName,
                    $notes,
                ]), 'UTF-8');

                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $groupKey = $compType . '|' . strtoupper($compCode) . '|' . $compId;
            if (!isset($groupedRows[$groupKey])) {
                $groupedRows[$groupKey] = [
                    'group_key'    => $groupKey,
                    'company_id'   => $compId,
                    'company_code' => $compCode,
                    'company_name' => $compName,
                    'company_type' => $compType,
                    'header_label' => "{$compType} — {$compCode} ({$compName})",
                    'rows'         => [],
                ];
            }

            $groupedRows[$groupKey]['rows'][] = [
                'item_id'         => (int) $item->id,
                'part_no'         => $partNo,
                'part_name'       => $partName,
                'item_type'       => $itemType,
                'uom'             => $uom,
                'company_code'    => $compCode,
                'company_name'    => $compName,
                'company_type'    => $compType,
                'has_adjustment'  => $hasAdj,
                'adjustment_type' => $effectiveType,
                'status_label'    => $statusLabel,
                'session_count'   => $sessionCount,
                'period_count'    => $periodCnt,
                'date_ymd'        => $dateYmd,
                'time_hm'         => $timeHm,
                'date_fmt'        => $dateFmt,
                'datetime_excel'  => $dtExcel,
                'qty_system'      => $effectiveSystem,
                'qty_actual'      => $effectiveActual,
                'qty_diff'        => $effectiveDiff,
                'accuracy_pct'    => $accPct,
                'accuracy_label'  => $accLabel,
                'user_name'       => $userName,
                'user_role'       => $userRole,
                'notes'           => $notes,
            ];
        }

        // Urutkan kelompok: CUSTOMER -> INTERNAL -> SUPPLIER, lalu abjad kode perusahaan
        $groupsList = array_values($groupedRows);
        usort($groupsList, static function (array $a, array $b) use ($typeRank): int {
            $rA = $typeRank($a['company_type']);
            $rB = $typeRank($b['company_type']);
            if ($rA !== $rB) {
                return $rA <=> $rB;
            }
            $cCmp = strcasecmp($a['company_code'], $b['company_code']);
            if ($cCmp !== 0) {
                return $cCmp;
            }
            return strcasecmp($a['company_name'], $b['company_name']);
        });

        $grandTotalItems = 0;
        $grandChecked    = 0;
        $grandUnchecked  = 0;
        $grandNetDiff    = 0.0;
        $grandStoCount   = 0;
        $grandStoSum     = 0.0;

        foreach ($groupsList as &$grp) {
            usort($grp['rows'], static function (array $a, array $b) use ($sort): int {
                if ($sort === 'accuracy_asc' || $sort === 'accuracy_desc') {
                    $accA = $a['accuracy_pct'];
                    $accB = $b['accuracy_pct'];
                    if ($accA === null && $accB !== null) {
                        return 1;
                    }
                    if ($accA !== null && $accB === null) {
                        return -1;
                    }
                    if ($accA !== null && $accB !== null && abs($accA - $accB) > 0.0001) {
                        return $sort === 'accuracy_asc' ? ($accA <=> $accB) : ($accB <=> $accA);
                    }
                }

                $nameCmp = strcasecmp($a['part_name'], $b['part_name']);
                if ($nameCmp !== 0) {
                    return $nameCmp;
                }
                return strcasecmp($a['part_no'], $b['part_no']);
            });

            $gTotal     = count($grp['rows']);
            $gChecked   = 0;
            $gUnchecked = 0;
            $gNetDiff   = 0.0;
            $gStoCount  = 0;
            $gStoSum    = 0.0;

            foreach ($grp['rows'] as $row) {
                if ($row['has_adjustment']) {
                    $gChecked++;
                    $gNetDiff = round($gNetDiff + (float) ($row['qty_diff'] ?? 0), 2);
                } else {
                    $gUnchecked++;
                }

                if ($row['accuracy_pct'] !== null) {
                    $gStoCount++;
                    $gStoSum += (float) $row['accuracy_pct'];
                }
            }

            $gAvgAcc = $gStoCount > 0 ? round($gStoSum / $gStoCount, 2) : null;

            $grp['subtotal'] = [
                'label'              => "SUBTOTAL {$grp['company_code']} ({$grp['company_type']})",
                'total_items'        => $gTotal,
                'checked_count'      => $gChecked,
                'unchecked_count'    => $gUnchecked,
                'summary_text'       => "{$gTotal} Item · Sudah: {$gChecked} · Belum: {$gUnchecked}",
                'net_diff'           => $gChecked > 0 ? $gNetDiff : null,
                'sto_count'          => $gStoCount,
                'avg_accuracy'       => $gAvgAcc,
                'avg_accuracy_label' => self::formatAccuracyPct($gAvgAcc),
            ];

            $grandTotalItems += $gTotal;
            $grandChecked    += $gChecked;
            $grandUnchecked  += $gUnchecked;
            $grandNetDiff     = round($grandNetDiff + $gNetDiff, 2);
            $grandStoCount   += $gStoCount;
            $grandStoSum     += $gStoSum;
        }
        unset($grp);

        $grandAvgAcc = $grandStoCount > 0 ? round($grandStoSum / $grandStoCount, 2) : null;

        return [
            'groups'      => $groupsList,
            'is_sto_mode' => $isStoMode,
            'totals'      => [
                'total_items'        => $grandTotalItems,
                'checked_count'      => $grandChecked,
                'unchecked_count'    => $grandUnchecked,
                'summary_text'       => "{$grandTotalItems} Item · Sudah: {$grandChecked} · Belum: {$grandUnchecked}",
                'net_diff'           => $grandChecked > 0 ? $grandNetDiff : null,
                'sto_count'          => $grandStoCount,
                'avg_accuracy'       => $grandAvgAcc,
                'avg_accuracy_label' => self::formatAccuracyPct($grandAvgAcc),
            ],
        ];
    }

    public function getAccuracyPctAttribute(): ?float
    {
        return self::calculateAccuracyPct(
            (string) $this->adjustment_type,
            (float) $this->qty_system,
            (float) $this->qty_actual
        );
    }

    public function getAccuracyLabelAttribute(): string
    {
        return self::formatAccuracyPct($this->accuracy_pct);
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id')->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}