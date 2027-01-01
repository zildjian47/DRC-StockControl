<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Delivery;
use App\Models\Inbound;
use App\Models\MaterialOut;
use App\Models\MaterialReturn;
use App\Models\Production;
use App\Models\ProductionNg;
use App\Models\ReturnToSupplier;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ActivityRecapService
{
    public const DEFAULT_MODULE            = 'production';
    public const AVAILABLE_YEARS_CACHE_KEY = 'drc_activity_recap_available_years';

    public const MONTH_NAMES_SHORT = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    public const MONTH_NAMES_FULL = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public const DAY_NAMES_SHORT = [
        0 => 'Min',
        1 => 'Sen',
        2 => 'Sel',
        3 => 'Rab',
        4 => 'Kam',
        5 => 'Jum',
        6 => 'Sab',
    ];

    /**
     * Daftar definisi 7 modul transaksi scan yang tersedia di Tab Rekap Aktivitas.
     *
     * @return array<string, array{
     *     key: string,
     *     label: string,
     *     short_label: string,
     *     table: string,
     *     model: class-string,
     *     qty_col: string,
     *     has_lot: bool,
     *     is_material_lot: bool,
     *     has_reason: bool,
     *     extra_col_label: string|null,
     *     company_types: array<int, string>
     * }>
     */
    public function moduleDefinitions(): array
    {
        return [
            'production' => [
                'key'             => 'production',
                'label'           => 'Production',
                'short_label'     => 'Production',
                'table'           => 'productions',
                'model'           => Production::class,
                'qty_col'         => 'qty',
                'has_lot'         => true,
                'is_material_lot' => false,
                'has_reason'      => false,
                'extra_col_label' => null,
                'company_types'   => ['CUSTOMER', 'INTERNAL'],
            ],
            'delivery' => [
                'key'             => 'delivery',
                'label'           => 'Delivery',
                'short_label'     => 'Delivery',
                'table'           => 'deliveries',
                'model'           => Delivery::class,
                'qty_col'         => 'qty',
                'has_lot'         => false,
                'is_material_lot' => false,
                'has_reason'      => false,
                'extra_col_label' => null,
                'company_types'   => ['CUSTOMER', 'INTERNAL', 'SUPPLIER'],
            ],
            'inbound' => [
                'key'             => 'inbound',
                'label'           => 'Inbound (GR Material)',
                'short_label'     => 'Inbound',
                'table'           => 'inbounds',
                'model'           => Inbound::class,
                'qty_col'         => 'qty',
                'has_lot'         => false,
                'is_material_lot' => false,
                'has_reason'      => false,
                'extra_col_label' => null,
                'company_types'   => ['SUPPLIER', 'INTERNAL'],
            ],
            'material_out' => [
                'key'             => 'material_out',
                'label'           => 'Material Out',
                'short_label'     => 'Material Out',
                'table'           => 'material_outs',
                'model'           => MaterialOut::class,
                'qty_col'         => 'qty',
                'has_lot'         => true,
                'is_material_lot' => true,
                'has_reason'      => false,
                'extra_col_label' => 'Target Produksi',
                'company_types'   => ['SUPPLIER', 'INTERNAL', 'CUSTOMER'],
            ],
            'production_ng' => [
                'key'             => 'production_ng',
                'label'           => 'Form NG',
                'short_label'     => 'Form NG',
                'table'           => 'production_ngs',
                'model'           => ProductionNg::class,
                'qty_col'         => 'qty_ng',
                'has_lot'         => true,
                'is_material_lot' => false,
                'has_reason'      => true,
                'extra_col_label' => 'Penyebab NG',
                'company_types'   => ['CUSTOMER', 'INTERNAL'],
            ],
            'material_return' => [
                'key'             => 'material_return',
                'label'           => 'Material Return',
                'short_label'     => 'Material Return',
                'table'           => 'material_returns',
                'model'           => MaterialReturn::class,
                'qty_col'         => 'qty',
                'has_lot'         => true,
                'is_material_lot' => true,
                'has_reason'      => false,
                'extra_col_label' => 'Target Produksi',
                'company_types'   => ['SUPPLIER', 'INTERNAL', 'CUSTOMER'],
            ],
            'return_to_supplier' => [
                'key'             => 'return_to_supplier',
                'label'           => 'Return to Supplier',
                'short_label'     => 'Return to Supplier',
                'table'           => 'return_to_suppliers',
                'model'           => ReturnToSupplier::class,
                'qty_col'         => 'qty',
                'has_lot'         => false,
                'is_material_lot' => false,
                'has_reason'      => false,
                'extra_col_label' => null,
                'company_types'   => ['SUPPLIER', 'INTERNAL'],
            ],
        ];
    }

    /**
     * Daftar ringkas modul untuk dropdown UI.
     *
     * @return array<int, array{key: string, label: string, has_lot: bool, extra_col_label: string|null, company_types: array<int, string>}>
     */
    public function moduleOptions(): array
    {
        return array_values(array_map(
            fn (array $m) => [
                'key'             => $m['key'],
                'label'           => $m['label'],
                'has_lot'         => $m['has_lot'],
                'extra_col_label' => $m['extra_col_label'],
                'company_types'   => $m['company_types'],
            ],
            $this->moduleDefinitions()
        ));
    }

    /**
     * Ambil daftar tahun yang tersedia di seluruh 7 tabel transaksi (minimal berisi tahun berjalan).
     * Di-cache ringan selama 10 menit di luar pengujian otomatis untuk menghemat 7 query per request.
     *
     * @return array<int, int>
     */
    public function availableYears(?string $moduleKey = null): array
    {
        $defs     = $this->moduleDefinitions();
        $validKey = ($moduleKey !== null && isset($defs[$moduleKey])) ? $moduleKey : 'all';

        $compute = function () use ($defs, $validKey): array {
            $currentYear = (int) Carbon::now()->format('Y');
            $minYear     = $currentYear;
            $maxYear     = $currentYear;

            $tables = $validKey !== 'all'
                ? [$defs[$validKey]['table']]
                : array_column($defs, 'table');

            foreach ($tables as $table) {
                $bounds = DB::table($table)
                    ->selectRaw('MIN(date_time) as min_dt, MAX(date_time) as max_dt')
                    ->first();

                if ($bounds && !empty($bounds->min_dt)) {
                    $yMin = (int) Carbon::parse($bounds->min_dt)->format('Y');
                    if ($yMin >= 2000 && $yMin < $minYear) {
                        $minYear = $yMin;
                    }
                }
                if ($bounds && !empty($bounds->max_dt)) {
                    $yMax = (int) Carbon::parse($bounds->max_dt)->format('Y');
                    if ($yMax <= 2100 && $yMax > $maxYear) {
                        $maxYear = $yMax;
                    }
                }
            }

            $years = [];
            for ($y = $maxYear; $y >= $minYear; $y--) {
                $years[] = $y;
            }

            return $years;
        };

        if (app()->runningUnitTests()) {
            return $compute();
        }

        return Cache::remember(
            self::AVAILABLE_YEARS_CACHE_KEY . ':' . $validKey,
            600,
            $compute
        );
    }

    /**
     * Bangun payload rekap aktivitas lengkap (Tahun -> Bulan -> Minggu -> Hari -> Detail Scan)
     * untuk kebutuhan AJAX Dashboard maupun Export Excel 3-Sheet.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function build(array $params, bool $forExport = false): array
    {
        $defs      = $this->moduleDefinitions();
        $moduleKey = strtolower(trim((string) ($params['module'] ?? self::DEFAULT_MODULE)));
        if (!isset($defs[$moduleKey])) {
            $moduleKey = self::DEFAULT_MODULE;
        }
        $def = $defs[$moduleKey];

        $currentYear = (int) Carbon::now()->format('Y');
        $yearRaw     = $params['year'] ?? $currentYear;
        $year        = is_numeric($yearRaw) ? (int) $yearRaw : $currentYear;
        if ($year < 2000 || $year > 2100) {
            $year = $currentYear;
        }

        $companyIdRaw = trim((string) ($params['company_id'] ?? ''));
        $companyId    = ($companyIdRaw !== '' && is_numeric($companyIdRaw)) ? (int) $companyIdRaw : null;
        $companyObj   = $companyId ? Company::find($companyId) : null;
        if (!$companyObj) {
            $companyId = null;
        }

        $q            = trim((string) ($params['q'] ?? ''));
        $requestedUom = strtoupper(trim((string) ($params['uom'] ?? '')));

        $date = $this->normalizeDateInYear((string) ($params['date'] ?? ''), $year);

        $monthRaw = $params['month'] ?? null;
        $month    = (is_numeric($monthRaw) && (int) $monthRaw >= 1 && (int) $monthRaw <= 12)
            ? (int) $monthRaw
            : null;

        if ($date !== null) {
            $dateMonth = (int) substr($date, 5, 2);
            if ($month === null) {
                $month = $dateMonth;
            } elseif ($month !== $dateMonth) {
                $date = null;
            }
        }

        $weekRaw = strtolower(trim((string) ($params['week'] ?? '')));
        $week    = null;
        if ($weekRaw === 'all') {
            $week = 'all';
        } elseif (is_numeric($weekRaw) && (int) $weekRaw >= 1 && (int) $weekRaw <= 5) {
            $week = (int) $weekRaw;
        }

        if ($month !== null && $week !== null && $week !== 'all') {
            $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
            if ($week === 5 && $daysInMonth <= 28) {
                $week = 4;
            }
        }

        $detailOnly = !$forExport && !empty($params['detail_only']) && $date !== null;

        if ($detailOnly) {
            $dayRows = $this->fetchNormalizedRows($def, $year, $companyId, $q, $date);
            if ($requestedUom !== '') {
                $dayRows = $dayRows->filter(fn (array $r) => $r['uom'] === $requestedUom)->values();
            }

            return [
                'date'       => $date,
                'date_label' => $this->formatFullDate($date),
                'scans'      => $this->formatDetailScans($dayRows),
                'summary'    => $this->summarizeBucket($dayRows),
            ];
        }

        // Ambil seluruh transaksi terfilter pada tahun terpilih (sebelum filter UOM agar daftar UOM selalu akurat)
        $allYearRows = $this->fetchNormalizedRows($def, $year, $companyId, $q, null);

        $availableUoms = $allYearRows
            ->pluck('uom')
            ->filter(fn ($u) => $u !== '' && $u !== '-')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $activeUom = ($requestedUom !== '' && in_array($requestedUom, $availableUoms, true))
            ? $requestedUom
            : '';

        $rows = $activeUom !== ''
            ? $allYearRows->filter(fn (array $r) => $r['uom'] === $activeUom)->values()
            : $allYearRows;

        $isMixedUom = $activeUom === '' && count($availableUoms) > 1;
        $metricMode = $isMixedUom ? 'scans' : 'qty';
        $metricUnit = $isMixedUom
            ? 'Scan'
            : ($activeUom !== '' ? $activeUom : ($availableUoms[0] ?? ''));

        $yearSummary = $this->summarizeBucket($rows);

        // Tingkat 1: Rekap 12 Bulan (Januari - Desember)
        $rowsByMonth      = $rows->groupBy('month');
        $months           = [];
        $activeMonthCount = 0;

        for ($m = 1; $m <= 12; $m++) {
            /** @var Collection<int, array<string, mixed>> $mRows */
            $mRows = $rowsByMonth->get($m, collect());
            $sum   = $this->summarizeBucket($mRows);

            if ($sum['scans'] > 0) {
                $activeMonthCount++;
            }

            $months[] = [
                'month'            => $m,
                'month_key'        => sprintf('%04d-%02d', $year, $m),
                'short'            => self::MONTH_NAMES_SHORT[$m],
                'full'             => self::MONTH_NAMES_FULL[$m],
                'scans'            => $sum['scans'],
                'qty'              => $metricMode === 'qty' ? $sum['qty'] : null,
                'plot_val'         => $metricMode === 'qty' ? $sum['qty'] : $sum['scans'],
                'unique_parts'     => $sum['unique_parts'],
                'uom_totals'       => $sum['uom_totals'],
                'uom_summary_text' => $sum['uom_summary_text'],
            ];
        }

        $yearSummary['active_months'] = $activeMonthCount;

        // Tingkat 2 & 3: Rekap Mingguan (blok tanggal tetap) & Harian untuk bulan terpilih
        $weeks = [];
        $days  = [];

        if ($month !== null) {
            /** @var Collection<int, array<string, mixed>> $monthRows */
            $monthRows      = $rowsByMonth->get($month, collect());
            [$weeks, $days] = $this->buildWeeksAndDaysForMonth($year, $month, $monthRows, $metricMode);
        }

        // Tingkat 4: Detail Data Scan (untuk tanggal terpilih di UI)
        $detailScans     = [];
        $detailDateLabel = null;
        $detailSummary   = null;

        if ($date !== null) {
            $dateRows        = $rows->filter(fn (array $r) => $r['date'] === $date)->values();
            $detailScans     = $this->formatDetailScans($dateRows);
            $detailDateLabel = $this->formatFullDate($date);
            $detailSummary   = $this->summarizeBucket($dateRows);
        }

        $years = $this->availableYears();
        if (!in_array($year, $years, true)) {
            $years[] = $year;
            rsort($years);
        }

        $filterParts = [
            'Modul: ' . $def['label'],
            'Tahun: ' . $year,
        ];
        if ($companyObj) {
            $filterParts[] = 'Perusahaan: ' . $companyObj->company_code . ' — ' . $companyObj->company_name;
        }
        if ($q !== '') {
            $filterParts[] = 'Pencarian: "' . $q . '"';
        }
        if ($activeUom !== '') {
            $filterParts[] = 'Satuan: ' . $activeUom;
        } elseif ($isMixedUom) {
            $filterParts[] = 'Satuan: Semua (' . implode(', ', $availableUoms) . ')';
        }
        if ($month !== null) {
            $monthText = self::MONTH_NAMES_FULL[$month] . ' ' . $year;
            if ($date !== null) {
                $filterParts[] = 'Fokus Tanggal: ' . $this->formatFullDate($date);
            } elseif (is_int($week)) {
                $wBounds       = $this->weekBounds($year, $month, $week);
                $filterParts[] = 'Fokus: ' . $monthText . ' (Minggu ' . $week . ', Tgl ' . $wBounds['start'] . '-' . $wBounds['end'] . ')';
            } else {
                $filterParts[] = 'Fokus Bulan: ' . $monthText;
            }
        }

        $payload = [
            'meta' => [
                'module'          => $moduleKey,
                'module_label'    => $def['label'],
                'short_label'     => $def['short_label'],
                'has_lot'         => $def['has_lot'],
                'extra_col_label' => $def['extra_col_label'],
                'year'            => $year,
                'month'           => $month,
                'month_label'     => $month !== null ? (self::MONTH_NAMES_FULL[$month] . ' ' . $year) : null,
                'week'            => $week,
                'date'            => $date,
                'date_label'      => $detailDateLabel,
                'company_id'      => $companyId,
                'q'               => $q,
                'available_years' => $years,
                'available_uoms'  => $availableUoms,
                'active_uom'      => $activeUom,
                'is_mixed_uom'    => $isMixedUom,
                'metric_mode'     => $metricMode,
                'metric_unit'     => $metricUnit,
                'filter_summary'  => implode('  ·  ', $filterParts),
            ],
            'year_summary'   => $yearSummary,
            'months'         => $months,
            'weeks'          => $weeks,
            'days'           => $days,
            'detail_scans'   => $detailScans,
            'detail_summary' => $detailSummary,
        ];

        // Khusus Export Excel 3-Sheet: sertakan baris harian lintas tahun (jika belum pilih bulan)
        // dan koleksi detail scan sesuai level drill-down terdalam
        if ($forExport) {
            if ($month !== null) {
                $exportDailyRows = array_values(array_filter($days, fn (array $d) => $d['scans'] > 0));
            } else {
                $exportDailyRows = $this->buildActiveDaysForYear($year, $rows, $metricMode);
            }

            if ($date !== null) {
                $exportScopeRows  = $rows->filter(fn (array $r) => $r['date'] === $date)->values();
                $exportScopeLabel = 'Tanggal ' . $this->formatFullDate($date);
            } elseif ($month !== null && is_int($week)) {
                $wBounds          = $this->weekBounds($year, $month, $week);
                $exportScopeRows  = $rows->filter(fn (array $r) => $r['month'] === $month && $r['week'] === $week)->values();
                $exportScopeLabel = self::MONTH_NAMES_FULL[$month] . " {$year} (Minggu {$week}, Tgl {$wBounds['start']}-{$wBounds['end']})";
            } elseif ($month !== null) {
                $exportScopeRows  = $rows->filter(fn (array $r) => $r['month'] === $month)->values();
                $exportScopeLabel = 'Bulan ' . self::MONTH_NAMES_FULL[$month] . ' ' . $year;
            } else {
                $exportScopeRows  = $rows;
                $exportScopeLabel = 'Sepanjang Tahun ' . $year;
            }

            $payload['export_daily_rows']  = $exportDailyRows;
            $payload['export_detail_rows'] = $this->formatDetailScans($exportScopeRows);
            $payload['export_detail_sum']  = $this->summarizeBucket($exportScopeRows);
            $payload['export_scope_label'] = $exportScopeLabel;
        }

        return $payload;
    }

    /**
     * Ambil & normalisasi baris transaksi untuk modul dan tahun (atau 1 tanggal) tertentu
     * menggunakan Query Builder ringan (bebas hidrasi model Eloquent penuh, tetap mencakup item arsip).
     * Material Out & Material Return otomatis dideduplikasi per Lot / Batch agar Multi-Output tidak dihitung ganda.
     *
     * @param  array<string, mixed>  $def
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchNormalizedRows(
        array $def,
        int $year,
        ?int $companyId,
        string $q,
        ?string $onlyDate
    ): Collection {
        $table   = $def['table'];
        $startDt = $onlyDate !== null ? ($onlyDate . ' 00:00:00') : sprintf('%04d-01-01 00:00:00', $year);
        $endDt   = $onlyDate !== null ? ($onlyDate . ' 23:59:59') : sprintf('%04d-12-31 23:59:59', $year);
        $qLower  = mb_strtolower(trim($q), 'UTF-8');

        if (!empty($def['is_material_lot'])) {
            $isReturn = $def['key'] === 'material_return';

            $selects = [
                "{$table}.id",
                "{$table}.date_time",
                "{$table}.material_item_id",
                "{$table}.target_item_id",
                "{$table}.lot_number",
                "{$table}.qty",
                "{$table}.qty_check",
                "{$table}.qty_original",
                "{$table}.correction_notes",
                'mi.part_no as mat_part_no',
                'mi.part_name as mat_part_name',
                'mi.type as mat_type',
                'mi.uom as mat_uom',
                'mi.company_id as mat_company_id',
                'mc.company_code as mat_company_code',
                'mc.company_name as mat_company_name',
                'ti.part_no as tgt_part_no',
                'ti.part_name as tgt_part_name',
                'ti.company_id as tgt_company_id',
                'u.name as user_name',
            ];
            if ($isReturn) {
                $selects[] = "{$table}.return_batch";
            }

            $raw = DB::table($table)
                ->leftJoin('items as mi', 'mi.id', '=', "{$table}.material_item_id")
                ->leftJoin('companies as mc', 'mc.id', '=', 'mi.company_id')
                ->leftJoin('items as ti', 'ti.id', '=', "{$table}.target_item_id")
                ->leftJoin('users as u', 'u.id', '=', "{$table}.user_id")
                ->whereBetween("{$table}.date_time", [$startDt, $endDt])
                ->orderByDesc("{$table}.date_time")
                ->orderByDesc("{$table}.id")
                ->select($selects)
                ->get();

            $grouped = $raw->groupBy(function ($r) use ($isReturn) {
                if ($isReturn) {
                    return !empty($r->return_batch)
                        ? ('BATCH:' . $r->return_batch)
                        : ('LEGACY:' . $r->lot_number . '|' . $r->date_time);
                }

                return !empty($r->lot_number)
                    ? ('LOT:' . $r->lot_number)
                    : ('ROW:' . $r->id);
            });

            $normalized = collect();

            foreach ($grouped as $grp) {
                $orderedGrp = $grp->sortBy('id')->values();
                $first      = $orderedGrp->first();
                $dt         = Carbon::parse($first->date_time);
                $dayNum     = (int) $dt->format('j');
                $uom        = strtoupper(trim((string) ($first->mat_uom ?? 'PCS')));
                if ($uom === '') {
                    $uom = 'PCS';
                }

                $targetNames      = [];
                $targetPartNos    = [];
                $targetCompanyIds = [];

                foreach ($orderedGrp as $row) {
                    if ($row->target_item_id !== null && ($row->tgt_part_name !== null || $row->tgt_part_no !== null)) {
                        $tLabel = ($row->tgt_part_name !== null && $row->tgt_part_name !== '')
                            ? (string) $row->tgt_part_name
                            : (($row->tgt_part_no !== null && $row->tgt_part_no !== '') ? (string) $row->tgt_part_no : '-');

                        if (!in_array($tLabel, $targetNames, true)) {
                            $targetNames[] = $tLabel;
                        }
                        if (!empty($row->tgt_part_no) && !in_array($row->tgt_part_no, $targetPartNos, true)) {
                            $targetPartNos[] = $row->tgt_part_no;
                        }
                        if ($row->tgt_company_id) {
                            $targetCompanyIds[] = (int) $row->tgt_company_id;
                        }
                    }
                }

                $matCompanyId = $first->mat_company_id ? (int) $first->mat_company_id : null;

                if ($companyId !== null) {
                    $matchCompany = ($matCompanyId === $companyId)
                        || in_array($companyId, $targetCompanyIds, true);
                    if (!$matchCompany) {
                        continue;
                    }
                }

                $targetSummary = !empty($targetNames) ? implode(' + ', $targetNames) : '-';

                if ($qLower !== '') {
                    $haystack = mb_strtolower(implode(' ', [
                        $first->mat_part_no ?? '',
                        $first->mat_part_name ?? '',
                        $first->mat_company_code ?? '',
                        $first->mat_company_name ?? '',
                        $first->lot_number ?? '',
                        $isReturn ? ($first->return_batch ?? '') : '',
                        implode(' ', $targetPartNos),
                        $targetSummary,
                        $first->user_name ?? '',
                    ]), 'UTF-8');

                    if (!str_contains($haystack, $qLower)) {
                        continue;
                    }
                }

                $normalized->push([
                    'id'               => (int) $first->id,
                    'date_time'        => $dt,
                    'date'             => $dt->format('Y-m-d'),
                    'time'             => $dt->format('H:i'),
                    'month'            => (int) $dt->format('n'),
                    'day'              => $dayNum,
                    'week'             => min(5, (int) ceil($dayNum / 7)),
                    'item_id'          => (int) ($first->material_item_id ?? 0),
                    'part_no'          => ($first->mat_part_no !== null && $first->mat_part_no !== '') ? (string) $first->mat_part_no : '-',
                    'part_name'        => ($first->mat_part_name !== null && $first->mat_part_name !== '') ? (string) $first->mat_part_name : '-',
                    'item_type'        => ($first->mat_type !== null && $first->mat_type !== '') ? (string) $first->mat_type : '-',
                    'uom'              => $uom,
                    'company_id'       => $matCompanyId,
                    'company_code'     => ($first->mat_company_code !== null && $first->mat_company_code !== '') ? (string) $first->mat_company_code : 'INTERNAL',
                    'company_name'     => ($first->mat_company_name !== null && $first->mat_company_name !== '') ? (string) $first->mat_company_name : '-',
                    'lot_number'       => !empty($first->lot_number) ? (string) $first->lot_number : '-',
                    'extra_info'       => $targetSummary,
                    'qty'              => round((float) $first->qty, 2),
                    'user_name'        => ($first->user_name !== null && $first->user_name !== '') ? (string) $first->user_name : '-',
                    'qty_check'        => $first->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                    'qty_original'     => $first->qty_original !== null ? round((float) $first->qty_original, 2) : null,
                    'correction_notes' => (string) ($first->correction_notes ?? ''),
                ]);
            }

            return $normalized;
        }

        // 5 Modul standar (1 baris = 1 item transaksi)
        $qtyCol    = $def['qty_col'];
        $hasLot    = !empty($def['has_lot']);
        $hasReason = !empty($def['has_reason']);

        $selects = [
            "{$table}.id",
            "{$table}.date_time",
            "{$table}.item_id",
            "{$table}.{$qtyCol} as qty_val",
            "{$table}.qty_check",
            "{$table}.qty_original",
            "{$table}.correction_notes",
            'i.part_no as item_part_no',
            'i.part_name as item_part_name',
            'i.type as item_type',
            'i.uom as item_uom',
            'i.company_id as item_company_id',
            'c.company_code',
            'c.company_name',
            'u.name as user_name',
        ];
        if ($hasLot) {
            $selects[] = "{$table}.lot_number";
        }
        if ($hasReason) {
            $selects[] = "{$table}.problem_reason";
        }

        $query = DB::table($table)
            ->leftJoin('items as i', 'i.id', '=', "{$table}.item_id")
            ->leftJoin('companies as c', 'c.id', '=', 'i.company_id')
            ->leftJoin('users as u', 'u.id', '=', "{$table}.user_id")
            ->whereBetween("{$table}.date_time", [$startDt, $endDt])
            ->orderByDesc("{$table}.date_time")
            ->orderByDesc("{$table}.id")
            ->select($selects);

        if ($companyId !== null) {
            $query->where('i.company_id', $companyId);
        }

        $raw        = $query->get();
        $normalized = collect();

        foreach ($raw as $r) {
            if ($qLower !== '') {
                $hayParts = [
                    $r->item_part_no ?? '',
                    $r->item_part_name ?? '',
                    $r->company_code ?? '',
                    $r->company_name ?? '',
                    $r->user_name ?? '',
                ];
                if ($hasLot) {
                    $hayParts[] = (string) ($r->lot_number ?? '');
                }
                if ($hasReason) {
                    $hayParts[] = (string) ($r->problem_reason ?? '');
                }

                if (!str_contains(mb_strtolower(implode(' ', $hayParts), 'UTF-8'), $qLower)) {
                    continue;
                }
            }

            $dt     = Carbon::parse($r->date_time);
            $dayNum = (int) $dt->format('j');
            $uom    = strtoupper(trim((string) ($r->item_uom ?? 'PCS')));
            if ($uom === '') {
                $uom = 'PCS';
            }

            $normalized->push([
                'id'               => (int) $r->id,
                'date_time'        => $dt,
                'date'             => $dt->format('Y-m-d'),
                'time'             => $dt->format('H:i'),
                'month'            => (int) $dt->format('n'),
                'day'              => $dayNum,
                'week'             => min(5, (int) ceil($dayNum / 7)),
                'item_id'          => (int) ($r->item_id ?? 0),
                'part_no'          => ($r->item_part_no !== null && $r->item_part_no !== '') ? (string) $r->item_part_no : '-',
                'part_name'        => ($r->item_part_name !== null && $r->item_part_name !== '') ? (string) $r->item_part_name : '-',
                'item_type'        => ($r->item_type !== null && $r->item_type !== '') ? (string) $r->item_type : '-',
                'uom'              => $uom,
                'company_id'       => $r->item_company_id ? (int) $r->item_company_id : null,
                'company_code'     => ($r->company_code !== null && $r->company_code !== '') ? (string) $r->company_code : 'INTERNAL',
                'company_name'     => ($r->company_name !== null && $r->company_name !== '') ? (string) $r->company_name : '-',
                'lot_number'       => $hasLot ? (!empty($r->lot_number) ? (string) $r->lot_number : '-') : '-',
                'extra_info'       => $hasReason ? (!empty($r->problem_reason) ? (string) $r->problem_reason : '-') : '-',
                'qty'              => round((float) ($r->qty_val ?? 0), 2),
                'user_name'        => ($r->user_name !== null && $r->user_name !== '') ? (string) $r->user_name : '-',
                'qty_check'        => $r->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT',
                'qty_original'     => $r->qty_original !== null ? round((float) $r->qty_original, 2) : null,
                'correction_notes' => (string) ($r->correction_notes ?? ''),
            ]);
        }

        return $normalized;
    }

    /**
     * Bangun rekap mingguan (blok tanggal tetap) dan rekap harian untuk 1 bulan penuh.
     *
     * @param  Collection<int, array<string, mixed>>  $monthRows
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function buildWeeksAndDaysForMonth(int $year, int $month, Collection $monthRows, string $metricMode): array
    {
        $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
        $weekCount   = $daysInMonth > 28 ? 5 : 4;
        $rowsByWeek  = $monthRows->groupBy('week');
        $rowsByDay   = $monthRows->groupBy('day');
        $mShort      = self::MONTH_NAMES_SHORT[$month];
        $mFull       = self::MONTH_NAMES_FULL[$month];

        $weeks = [];
        for ($w = 1; $w <= $weekCount; $w++) {
            $bounds = $this->weekBounds($year, $month, $w);
            /** @var Collection<int, array<string, mixed>> $wRows */
            $wRows = $rowsByWeek->get($w, collect());
            $sum   = $this->summarizeBucket($wRows);

            $rangeLabel = $bounds['start'] === $bounds['end']
                ? ($bounds['start'] . ' ' . $mShort)
                : ($bounds['start'] . '-' . $bounds['end'] . ' ' . $mShort);

            $weeks[] = [
                'week'             => $w,
                'label'            => 'Minggu ' . $w,
                'short'            => 'M' . $w,
                'range_label'      => $rangeLabel,
                'start_day'        => $bounds['start'],
                'end_day'          => $bounds['end'],
                'scans'            => $sum['scans'],
                'qty'              => $metricMode === 'qty' ? $sum['qty'] : null,
                'plot_val'         => $metricMode === 'qty' ? $sum['qty'] : $sum['scans'],
                'unique_parts'     => $sum['unique_parts'],
                'uom_totals'       => $sum['uom_totals'],
                'uom_summary_text' => $sum['uom_summary_text'],
            ];
        }

        $days = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dt      = Carbon::create($year, $month, $d);
            $dateStr = $dt->format('Y-m-d');
            $wNum    = min(5, (int) ceil($d / 7));
            /** @var Collection<int, array<string, mixed>> $dRows */
            $dRows = $rowsByDay->get($d, collect());
            $sum   = $this->summarizeBucket($dRows);

            $days[] = [
                'date'             => $dateStr,
                'date_label'       => sprintf('%d %s %04d', $d, $mFull, $year),
                'month'            => $month,
                'month_label'      => $mFull,
                'week'             => $wNum,
                'week_label'       => 'Minggu ' . $wNum,
                'day'              => $d,
                'day_short'        => self::DAY_NAMES_SHORT[$dt->dayOfWeek] ?? '',
                'label'            => $d . ' ' . $mShort,
                'scans'            => $sum['scans'],
                'qty'              => $metricMode === 'qty' ? $sum['qty'] : null,
                'plot_val'         => $metricMode === 'qty' ? $sum['qty'] : $sum['scans'],
                'unique_parts'     => $sum['unique_parts'],
                'uom_totals'       => $sum['uom_totals'],
                'uom_summary_text' => $sum['uom_summary_text'],
            ];
        }

        return [$weeks, $days];
    }

    /**
     * Rekap semua tanggal yang memiliki transaksi sepanjang tahun (untuk Sheet 2 Export saat belum pilih bulan).
     *
     * @param  Collection<int, array<string, mixed>>  $yearRows
     * @return array<int, array<string, mixed>>
     */
    private function buildActiveDaysForYear(int $year, Collection $yearRows, string $metricMode): array
    {
        $byDate = $yearRows->groupBy('date')->sortKeys();
        $result = [];

        foreach ($byDate as $dateStr => $dRows) {
            $dt   = Carbon::parse($dateStr);
            $mNum = (int) $dt->format('n');
            $dNum = (int) $dt->format('j');
            $wNum = min(5, (int) ceil($dNum / 7));
            $sum  = $this->summarizeBucket($dRows);

            $result[] = [
                'date'             => $dateStr,
                'date_label'       => sprintf('%d %s %04d', $dNum, self::MONTH_NAMES_FULL[$mNum], $year),
                'month'            => $mNum,
                'month_label'      => self::MONTH_NAMES_FULL[$mNum],
                'week'             => $wNum,
                'week_label'       => 'Minggu ' . $wNum,
                'day'              => $dNum,
                'day_short'        => self::DAY_NAMES_SHORT[$dt->dayOfWeek] ?? '',
                'label'            => $dNum . ' ' . self::MONTH_NAMES_SHORT[$mNum],
                'scans'            => $sum['scans'],
                'qty'              => $metricMode === 'qty' ? $sum['qty'] : null,
                'plot_val'         => $metricMode === 'qty' ? $sum['qty'] : $sum['scans'],
                'unique_parts'     => $sum['unique_parts'],
                'uom_totals'       => $sum['uom_totals'],
                'uom_summary_text' => $sum['uom_summary_text'],
            ];
        }

        return $result;
    }

    /**
     * Hitung ringkasan bucket (jumlah scan, part unik, total qty, dan pecahan per UOM).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{
     *     scans: int,
     *     qty: float,
     *     unique_parts: int,
     *     uom_totals: array<int, array{uom: string, qty: float, formatted: string}>,
     *     uom_summary_text: string
     * }
     */
    private function summarizeBucket(Collection $rows): array
    {
        $scans       = $rows->count();
        $qtyTotal    = round((float) $rows->sum('qty'), 2);
        $uniqueParts = $rows->pluck('item_id')->filter(fn ($id) => (int) $id > 0)->unique()->count();

        $byUom = [];
        foreach ($rows as $r) {
            $u = $r['uom'] ?: 'PCS';
            if (!isset($byUom[$u])) {
                $byUom[$u] = 0.0;
            }
            $byUom[$u] = round($byUom[$u] + (float) $r['qty'], 2);
        }
        ksort($byUom);

        $uomTotals = [];
        $textParts = [];
        foreach ($byUom as $u => $val) {
            $fmt         = $this->formatQty($val) . ' ' . $u;
            $uomTotals[] = [
                'uom'       => $u,
                'qty'       => $val,
                'formatted' => $fmt,
            ];
            $textParts[] = $fmt;
        }

        return [
            'scans'            => $scans,
            'qty'              => $qtyTotal,
            'unique_parts'     => $uniqueParts,
            'uom_totals'       => $uomTotals,
            'uom_summary_text' => !empty($textParts) ? implode(' | ', $textParts) : '-',
        ];
    }

    /**
     * Format daftar detail transaksi scan untuk JSON UI & Sheet 3 Export.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatDetailScans(Collection $rows): array
    {
        return $rows->map(fn (array $r) => [
            'id'               => $r['id'],
            'date'             => $r['date'],
            'time'             => $r['time'],
            'item_id'          => $r['item_id'],
            'part_no'          => $r['part_no'],
            'part_name'        => $r['part_name'],
            'item_type'        => $r['item_type'],
            'uom'              => $r['uom'],
            'company_code'     => $r['company_code'],
            'company_name'     => $r['company_name'],
            'lot_number'       => $r['lot_number'],
            'extra_info'       => $r['extra_info'],
            'qty'              => $r['qty'],
            'qty_formatted'    => $this->formatQty($r['qty']),
            'user_name'        => $r['user_name'],
            'qty_check'        => $r['qty_check'],
            'qty_original'     => $r['qty_original'],
            'correction_notes' => $r['correction_notes'],
        ])->values()->all();
    }

    /**
     * Rentang tanggal (1..31) untuk minggu ke-1..5 (blok tanggal tetap).
     *
     * @return array{start: int, end: int}
     */
    private function weekBounds(int $year, int $month, int $week): array
    {
        $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
        $start       = (($week - 1) * 7) + 1;
        $end         = $week >= 5 ? $daysInMonth : min($daysInMonth, $week * 7);

        return ['start' => $start, 'end' => $end];
    }

    private function normalizeDateInYear(string $raw, int $year): ?string
    {
        $trimmed = trim($raw);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m)) {
            return null;
        }
        $y  = (int) $m[1];
        $mo = (int) $m[2];
        $d  = (int) $m[3];

        if ($y !== $year || !checkdate($mo, $d, $y)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    private function formatFullDate(string $dateYmd): string
    {
        $dt   = Carbon::parse($dateYmd);
        $day  = self::DAY_NAMES_SHORT[$dt->dayOfWeek] ?? '';
        $mNum = (int) $dt->format('n');

        return trim($day . ', ' . (int) $dt->format('j') . ' ' . (self::MONTH_NAMES_FULL[$mNum] ?? '') . ' ' . $dt->format('Y'));
    }

    private function formatQty(float $val): string
    {
        if (abs($val - round($val)) < 0.0001) {
            return number_format($val, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($val, 2, ',', '.'), '0'), ',');
    }
}