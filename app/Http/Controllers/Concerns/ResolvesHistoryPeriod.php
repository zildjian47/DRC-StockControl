<?php

namespace App\Http\Controllers\Concerns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait ResolvesHistoryPeriod
{
    /**
     * Normalisasi dan validasi tanggal kalender nyata berformat YYYY-MM-DD (menggunakan checkdate).
     * Mengembalikan string kosong bila format salah atau tanggal tidak nyata (mis. 2026-02-31 / 2026-99-99).
     */
    protected function normalizeDateYmd(?string $raw): string
    {
        $val = trim((string) $raw);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $val, $m)) {
            return '';
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }

        return $val;
    }

    /**
     * Resolusi rentang waktu muat data halaman desktop transaksi agar tetap ringan saat data ribuan baris.
     * Default: 30 hari terakhir (30d). Mendukung month (Bulan Ini), 90d, all, serta custom start_date / end_date.
     *
     * @return array{
     *     period: string,
     *     start_date: string,
     *     end_date: string,
     *     loaded_from: ?string,
     *     loaded_to: ?string,
     *     from_dt: ?Carbon,
     *     to_dt: ?Carbon,
     *     label: string
     * }
     */
    protected function resolveHistoryPeriod(Request $request, string $default = '30d'): array
    {
        $startDate = $this->normalizeDateYmd((string) $request->query('start_date', ''));
        $endDate   = $this->normalizeDateYmd((string) $request->query('end_date', ''));

        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        if ($startDate !== '' || $endDate !== '') {
            $fromDt = $startDate !== '' ? Carbon::parse($startDate)->startOfDay() : null;
            $toDt   = $endDate !== '' ? Carbon::parse($endDate)->endOfDay() : null;

            return [
                'period'      => 'custom',
                'start_date'  => $startDate,
                'end_date'    => $endDate,
                'loaded_from' => $startDate !== '' ? $startDate : null,
                'loaded_to'   => $endDate !== '' ? $endDate : null,
                'from_dt'     => $fromDt,
                'to_dt'       => $toDt,
                'label'       => 'Rentang Tanggal',
            ];
        }

        $period = strtolower(trim((string) $request->query('period', $default)));
        if (!in_array($period, ['month', '30d', '90d', 'all'], true)) {
            $period = $default;
        }

        if ($period === 'all') {
            return [
                'period'      => 'all',
                'start_date'  => '',
                'end_date'    => '',
                'loaded_from' => null,
                'loaded_to'   => null,
                'from_dt'     => null,
                'to_dt'       => null,
                'label'       => 'Semua Data',
            ];
        }

        if ($period === 'month') {
            $fromDt = Carbon::today()->startOfMonth()->startOfDay();
            $toDt   = Carbon::today()->endOfMonth()->endOfDay();

            return [
                'period'      => 'month',
                'start_date'  => '',
                'end_date'    => '',
                'loaded_from' => $fromDt->toDateString(),
                'loaded_to'   => $toDt->toDateString(),
                'from_dt'     => $fromDt,
                'to_dt'       => $toDt,
                'label'       => 'Bulan Ini',
            ];
        }

        $days   = $period === '90d' ? 90 : 30;
        $fromDt = Carbon::today()->subDays($days)->startOfDay();

        return [
            'period'      => $period,
            'start_date'  => '',
            'end_date'    => '',
            'loaded_from' => $fromDt->toDateString(),
            'loaded_to'   => null,
            'from_dt'     => $fromDt,
            'to_dt'       => null,
            'label'       => $days . ' Hari Terakhir',
        ];
    }

    /**
     * Terapkan filter rentang waktu ke query transaksi berdasarkan kolom timestamp (baku: date_time).
     *
     * @param  array<string, mixed>  $periodMeta
     */
    protected function applyHistoryPeriodFilter(Builder $query, array $periodMeta, string $column = 'date_time'): Builder
    {
        if (!empty($periodMeta['from_dt'])) {
            $query->where($column, '>=', $periodMeta['from_dt']);
        }
        if (!empty($periodMeta['to_dt'])) {
            $query->where($column, '<=', $periodMeta['to_dt']);
        }

        return $query;
    }

    /**
     * Normalisasi string jam ke format HH:MM (24 jam), atau string kosong jika tidak valid.
     */
    protected function normalizeTimeHm(?string $raw): string
    {
        $val = trim((string) $raw);
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $val)) {
            return '';
        }

        return $val;
    }

    /**
     * Evaluasi filter jam harian / shift (Opsi A) pada level PHP/Collection.
     * Mendukung rentang normal (07:00–16:00) maupun shift malam lintas tengah malam (22:00–06:00).
     */
    protected function matchesTimeRange(?string $hm, string $startTime, string $endTime): bool
    {
        $s = $this->normalizeTimeHm($startTime);
        $e = $this->normalizeTimeHm($endTime);
        if ($s === '' && $e === '') {
            return true;
        }

        $t = trim((string) $hm);
        if ($t === '') {
            return false;
        }

        if ($s !== '' && $e !== '') {
            if ($s <= $e) {
                return $t >= $s && $t <= $e;
            }

            return $t >= $s || $t <= $e;
        }

        if ($s !== '' && $t < $s) {
            return false;
        }
        if ($e !== '' && $t > $e) {
            return false;
        }

        return true;
    }

    /**
     * Terapkan filter jam harian / shift (termasuk shift malam lintas tengah malam) ke query SQL.
     */
    protected function applyHistoryTimeFilter(Builder $query, Request $request, string $column = 'date_time'): Builder
    {
        $startTime = $this->normalizeTimeHm((string) $request->input('start_time', ''));
        $endTime   = $this->normalizeTimeHm((string) $request->input('end_time', ''));

        if ($startTime === '' && $endTime === '') {
            return $query;
        }

        if ($startTime !== '' && $endTime !== '') {
            $startFull = $startTime . ':00';
            $endFull   = $endTime . ':59';

            if ($startTime <= $endTime) {
                $query->whereTime($column, '>=', $startFull)
                      ->whereTime($column, '<=', $endFull);
            } else {
                $query->where(function (Builder $q) use ($column, $startFull, $endFull) {
                    $q->whereTime($column, '>=', $startFull)
                      ->orWhereTime($column, '<=', $endFull);
                });
            }

            return $query;
        }

        if ($startTime !== '') {
            $query->whereTime($column, '>=', $startTime . ':00');
        }
        if ($endTime !== '') {
            $query->whereTime($column, '<=', $endTime . ':59');
        }

        return $query;
    }

    /**
     * Label ringkas filter jam harian untuk metadata header Export Excel/PDF.
     */
    protected function formatTimeRangeLabel(string $startTime, string $endTime, string $prefix = 'Jam/Hr'): ?string
    {
        $s = $this->normalizeTimeHm($startTime);
        $e = $this->normalizeTimeHm($endTime);
        if ($s === '' && $e === '') {
            return null;
        }

        $range = ($s !== '' ? $s : '00:00') . '–' . ($e !== '' ? $e : '23:59');
        if ($s !== '' && $e !== '' && $s > $e) {
            return "{$prefix}: {$range} (Lintas Hari)";
        }

        return "{$prefix}: {$range}";
    }
}