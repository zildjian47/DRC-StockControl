<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesHistoryPeriod;
use App\Models\Company;
use App\Models\Item;
use App\Models\ProblemDelay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ProblemDelayController extends Controller
{
    use ResolvesHistoryPeriod;

    public const REASONS = [
        'MATERIAL',
        'PROSES',
        'QC',
        'DIES',
        'BOX/PALET',
        'PLANT 2',
    ];

    public function index(Request $request)
    {
        $companies     = Company::orderBy('company_code')->get();
        $items         = Item::with('company')->orderBy('part_name')->get();
        $historyPeriod = $this->resolveHistoryPeriod($request);

        $query = ProblemDelay::with(['company', 'item', 'user']);

        if (!empty($historyPeriod['from_dt'])) {
            $fromDateStr = $historyPeriod['from_dt']->toDateString();
            $fromDt      = $historyPeriod['from_dt'];
            $query->where(function ($q) use ($fromDateStr, $fromDt) {
                $q->where('incident_date', '>=', $fromDateStr)
                  ->orWhere(function ($sub) use ($fromDt) {
                      $sub->whereNull('incident_date')
                          ->where('date_time', '>=', $fromDt);
                  });
            });
        }

        if (!empty($historyPeriod['to_dt'])) {
            $toDateEnd = $historyPeriod['to_dt']->format('Y-m-d H:i:s');
            $toDt      = $historyPeriod['to_dt'];
            $query->where(function ($q) use ($toDateEnd, $toDt) {
                $q->where('incident_date', '<=', $toDateEnd)
                  ->orWhere(function ($sub) use ($toDt) {
                      $sub->whereNull('incident_date')
                          ->where('date_time', '<=', $toDt);
                  });
            });
        }

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('problem_reason', 'like', "%{$s}%")
                  ->orWhereHas('company', function ($cq) use ($s) {
                      $cq->where('company_code', 'like', "%{$s}%")
                         ->orWhere('company_name', 'like', "%{$s}%");
                  })
                  ->orWhereHas('item', function ($iq) use ($s) {
                      $iq->where('part_no', 'like', "%{$s}%")
                         ->orWhere('part_name', 'like', "%{$s}%");
                  });
            });
        }

        if ($request->filled('problem_reason')) {
            $query->where('problem_reason', $request->problem_reason);
        }

        $this->applyHistoryTimeFilter($query, $request, 'date_time');

        $delays  = $query->orderByDesc('incident_date')->orderByDesc('id')->get();
        $reasons = self::REASONS;

        return view('problem_delays.index', compact('delays', 'companies', 'items', 'reasons', 'historyPeriod'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'incident_date'  => 'required|date',
            'company_id'     => ['required', 'integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'item_id'        => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'problem_reason' => 'required|in:' . implode(',', self::REASONS),
        ], [
            'company_id.exists' => 'Perusahaan tidak ditemukan atau sudah dinonaktifkan.',
            'item_id.exists'    => 'Item tidak ditemukan atau sudah dinonaktifkan.',
        ]);

        $company = Company::findOrFail($request->company_id);
        $item    = Item::findOrFail($request->item_id);

        if ($company->type_company === 'CUSTOMER') {
            $allowedForCustomer = ((int) $item->company_id === (int) $company->id)
                || in_array($item->type, ['FG/KOMPONEN', 'TRANSIT'], true);

            if (!$allowedForCustomer) {
                return back()->withInput()->with('error', 'Item yang dipilih tidak sesuai untuk pelanggan (Customer) tersebut.');
            }
        } else {
            if ((int) $item->company_id !== (int) $company->id) {
                return back()->withInput()->with('error', 'Item yang dipilih tidak terdaftar pada perusahaan tersebut.');
            }
        }

        ProblemDelay::create([
            'date_time'      => now(),
            'incident_date'  => $request->incident_date,
            'company_id'     => $request->company_id,
            'item_id'        => $request->item_id,
            'user_id'        => Auth::id(),
            'problem_reason' => strtoupper(trim($request->problem_reason)),
        ]);

        return redirect()->route('problem_delays.index')
            ->with('success', "Log kendala pengiriman untuk {$item->part_name} berhasil dicatat.");
    }

    public function update(Request $request, ProblemDelay $problemDelay)
    {
        $request->validate([
            'incident_date'  => 'required|date',
            'company_id'     => ['required', 'integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'item_id'        => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'problem_reason' => 'required|in:' . implode(',', self::REASONS),
        ], [
            'company_id.exists' => 'Perusahaan tidak ditemukan atau sudah dinonaktifkan.',
            'item_id.exists'    => 'Item tidak ditemukan atau sudah dinonaktifkan.',
        ]);

        $company = Company::findOrFail($request->company_id);
        $item    = Item::findOrFail($request->item_id);

        if ($company->type_company === 'CUSTOMER') {
            $allowedForCustomer = ((int) $item->company_id === (int) $company->id)
                || in_array($item->type, ['FG/KOMPONEN', 'TRANSIT'], true);

            if (!$allowedForCustomer) {
                return back()->withInput()->with('error', 'Item yang dipilih tidak sesuai untuk pelanggan (Customer) tersebut.');
            }
        } else {
            if ((int) $item->company_id !== (int) $company->id) {
                return back()->withInput()->with('error', 'Item yang dipilih tidak terdaftar pada perusahaan tersebut.');
            }
        }

        $problemDelay->update([
            'incident_date'  => $request->incident_date,
            'company_id'     => $request->company_id,
            'item_id'        => $request->item_id,
            'problem_reason' => strtoupper(trim($request->problem_reason)),
        ]);

        return redirect()->route('problem_delays.index')
            ->with('success', "Log kendala pengiriman untuk {$item->part_name} berhasil diperbarui.");
    }

    public function destroy(ProblemDelay $problemDelay)
    {
        $partName = $problemDelay->item?->part_name ?? 'Item';
        $problemDelay->delete();

        return redirect()->route('problem_delays.index')
            ->with('success', "Log kendala pengiriman untuk {$partName} berhasil dihapus.");
    }
}