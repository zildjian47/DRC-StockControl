<?php

namespace App\Http\Controllers\Concerns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait ResolvesHistoryPeriod
{
    /**
     * Resolusi rentang waktu muat data halaman desktop transaksi agar tetap ringan saat data ribuan baris.
     * Default: 30 hari terakhir (30d). Mendukung 90d, all, serta custom start_date / end_date.
     *
     * @return array{
     *     period: string,
     *     start_date: string,
     *     end_date: string,
     *     loaded_from: ?string,
     *     from_dt: ?Carbon,
     *     to_dt: ?Carbon,
     *     label: string
     * }
     */
    protected function resolveHistoryPeriod(Request $request, string $default = '30d'): array
    {
        $startDate = trim((string) $request->query('start_date', ''));
        $endDate   = trim((string) $request->query('end_date', ''));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $startDate = '';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $endDate = '';
        }

        if ($startDate !== '' || $endDate !== '') {
            $fromDt = $startDate !== '' ? Carbon::parse($startDate)->startOfDay() : null;
            $toDt   = $endDate !== '' ? Carbon::parse($endDate)->endOfDay() : null;

            return [
                'period'      => 'custom',
                'start_date'  => $startDate,
                'end_date'    => $endDate,
                'loaded_from' => $startDate !== '' ? $startDate : null,
                'from_dt'     => $fromDt,
                'to_dt'       => $toDt,
                'label'       => 'Rentang Tanggal',
            ];
        }

        $period = strtolower(trim((string) $request->query('period', $default)));
        if (!in_array($period, ['30d', '90d', 'all'], true)) {
            $period = $default;
        }

        if ($period === 'all') {
            return [
                'period'      => 'all',
                'start_date'  => '',
                'end_date'    => '',
                'loaded_from' => null,
                'from_dt'     => null,
                'to_dt'       => null,
                'label'       => 'Semua Data',
            ];
        }

        $days   = $period === '90d' ? 90 : 30;
        $fromDt = Carbon::today()->subDays($days)->startOfDay();

        return [
            'period'      => $period,
            'start_date'  => '',
            'end_date'    => '',
            'loaded_from' => $fromDt->toDateString(),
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
}