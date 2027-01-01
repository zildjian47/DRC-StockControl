<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Inbound;
use App\Models\ProblemDelay;
use App\Models\Production;
use App\Services\ActivityRecapService;
use App\Services\StockSnapshotService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class DashboardController extends Controller
{
    public function __construct(
        private readonly StockSnapshotService $snapshot,
        private readonly ActivityRecapService $activityRecap
    ) {
    }

    public function index()
    {
        $today      = Carbon::today();
        $todayStr   = $today->toDateString();
        $todayStart = $today->copy()->startOfDay();
        $todayEnd   = $today->copy()->endOfDay();

        $outputToday  = Production::whereBetween('date_time', [$todayStart, $todayEnd])->sum('qty');
        $inboundToday = Inbound::whereBetween('date_time', [$todayStart, $todayEnd])->count();

        // Ramah indeks incident_date (fallback rentang date_time hari ini bila data lama null)
        $delayCount = ProblemDelay::where(function ($q) use ($todayStr, $todayStart, $todayEnd) {
            $q->where('incident_date', $todayStr)
                ->orWhere(function ($sub) use ($todayStart, $todayEnd) {
                    $sub->whereNull('incident_date')
                        ->whereBetween('date_time', [$todayStart, $todayEnd]);
                });
        })->count();

        $outByDay = Production::selectRaw('DATE(date_time) as d, SUM(qty) as q')
            ->where('date_time', '>=', $today->copy()->subDays(6)->startOfDay())
            ->groupBy('d')
            ->pluck('q', 'd');

        // Sumber tunggal snapshot Stock Saat Ini, Stock 07:00, WIP Live & 07:00, Potensi Max, & Lot Aktif
        $built               = $this->snapshot->buildAll();
        $dashboardItems      = $built['items'];
        $sharedMaterialsList = $built['shared_materials_list'];
        $runningLots         = (int) ($built['running_lots_count'] ?? 0);
        $activeLots          = $built['active_lots_top8'] ?? collect();

        // Hitung KPI & ringkasan "Perlu tindakan" (Live) serta ringkasan WA 07:00 (status_07)
        $totalStock      = round((float) $dashboardItems->sum('current_stock'), 2);
        $veryLowItems    = $dashboardItems->filter(fn (array $r) => in_array($r['status_stock'] ?? '', ['EMPTY STOCK', 'VERY LOW'], true))->count();
        $lowStockItems   = $dashboardItems->filter(fn (array $r) => ($r['status_stock'] ?? '') === 'LOW STOCK')->count();
        $veryLowItems07  = $dashboardItems->filter(fn (array $r) => in_array($r['status_07'] ?? '', ['EMPTY STOCK', 'VERY LOW'], true))->count();
        $lowStockItems07 = $dashboardItems->filter(fn (array $r) => ($r['status_07'] ?? '') === 'LOW STOCK')->count();

        $allCompaniesList = Company::orderByRaw("CASE type_company WHEN 'CUSTOMER' THEN 1 WHEN 'INTERNAL' THEN 2 ELSE 3 END")
            ->orderBy('company_code')
            ->get()
            ->map(fn ($c) => [
                'id'   => $c->id,
                'code' => $c->company_code,
                'name' => $c->company_name,
                'type' => $c->type_company,
            ])->values();

        $defaultFgCustomer     = $allCompaniesList->firstWhere('type', 'CUSTOMER');
        $defaultStockCompanyId = $defaultFgCustomer ? (string) $defaultFgCustomer['id'] : '';

        $monthNamesShort = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];
        $monthNamesFull = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $allDelays = ProblemDelay::with(['company', 'item'])
            ->orderByDesc('incident_date')
            ->orderByDesc('date_time')
            ->get()
            ->map(function ($d) use ($monthNamesShort, $monthNamesFull) {
                $dt   = $d->incident_date ? Carbon::parse($d->incident_date) : Carbon::parse($d->date_time);
                $mNum = (int) $dt->format('n');
                $yr   = (int) $dt->format('Y');

                return [
                    'id'             => $d->id,
                    'year'           => (string) $yr,
                    'month_num'      => $mNum,
                    'month_key'      => $dt->format('Y-m'),
                    'month_short'    => ($monthNamesShort[$mNum] ?? $dt->format('M')) . ' ' . substr((string) $yr, -2),
                    'month_label'    => ($monthNamesFull[$mNum] ?? $dt->format('M')) . ' ' . $yr,
                    'company_id'     => $d->company_id,
                    'company_code'   => $d->company?->company_code ?? '-',
                    'company_name'   => $d->company?->company_name ?? '-',
                    'company_type'   => $d->company?->type_company ?? 'CUSTOMER',
                    'item_id'        => $d->item_id,
                    'part_no'        => $d->item?->part_no ?: '-',
                    'part_name'      => $d->item?->part_name ?? '-',
                    'item_type'      => $d->item?->type ?? 'FG',
                    'problem_reason' => $d->problem_reason,
                ];
            })->values();

        $delayYears = $allDelays->pluck('year')->unique()->sortDesc()->values()->all();
        if (empty($delayYears)) {
            $delayYears = [(string) date('Y')];
        }
        $delayReasonsList = ProblemDelayController::REASONS;

        $activityModules = $this->activityRecap->moduleOptions();
        $activityYears   = $this->activityRecap->availableYears();

        return view('dashboard', compact(
            'outputToday',
            'totalStock',
            'inboundToday',
            'delayCount',
            'activeLots',
            'outByDay',
            'runningLots',
            'lowStockItems',
            'veryLowItems',
            'lowStockItems07',
            'veryLowItems07',
            'sharedMaterialsList',
            'dashboardItems',
            'allCompaniesList',
            'defaultStockCompanyId',
            'allDelays',
            'delayYears',
            'delayReasonsList',
            'activityModules',
            'activityYears'
        ));
    }

    /**
     * Endpoint AJAX on-demand Tab Rekap Aktivitas (Tahun -> Bulan -> Minggu -> Hari -> Detail Scan).
     */
    public function activityRecap(Request $request): JsonResponse
    {
        try {
            $data = $this->activityRecap->build($request->query(), false);

            return response()->json([
                'ok'   => true,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::error('Gagal memuat data Rekap Aktivitas Dashboard.', [
                'user_id' => Auth::id(),
                'module'  => $request->query('module'),
                'year'    => $request->query('year'),
                'error'   => $e->getMessage(),
            ]);

            return response()->json([
                'ok'      => false,
                'message' => 'Terjadi kesalahan sistem saat memuat data rekap aktivitas. Silakan coba lagi.',
            ], 500);
        }
    }
}