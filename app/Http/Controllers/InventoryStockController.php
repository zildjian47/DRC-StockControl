<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Item;
use Illuminate\Http\Request;

class InventoryStockController extends Controller
{
    public const TYPES         = ['RM', 'FG', 'FG/KOMPONEN', 'KOMPONEN', 'TRANSIT'];
    public const STATUSES      = ['EMPTY STOCK', 'VERY LOW', 'LOW STOCK', 'NORMAL STOCK', 'OVERSTOCK'];
    public const COMPANY_TYPES = ['SUPPLIER', 'INTERNAL', 'CUSTOMER'];

    public function index(Request $request)
    {
        $missingItemIds = Item::whereDoesntHave('inventoryStock')->pluck('id')->all();
        if (!empty($missingItemIds)) {
            $now = now();
            foreach (array_chunk($missingItemIds, 500) as $chunk) {
                $rows = array_map(fn ($itemId) => [
                    'item_id'       => (int) $itemId,
                    'current_stock' => 0,
                    'status_stock'  => 'EMPTY STOCK',
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ], $chunk);

                InventoryStock::insertOrIgnore($rows);
            }
        }

        // Eksplisit whereNull('deleted_at') karena relasi InventoryStock::item() memakai withTrashed()
        $allStocks = InventoryStock::with(['item.company'])
            ->whereHas('item', fn ($q) => $q->whereNull('deleted_at'))
            ->get();

        // Hitung Std Day 1 seluruh item aktif in-memory menggunakan koleksi yang sudah dimuat (0 query ulang items)
        $activeItems = $allStocks->pluck('item')->filter()->values();
        $stdMap      = Item::computeStdDay1Map($activeItems);

        $idsByNewStatus = [];
        foreach ($allStocks as $st) {
            $itm = $st->item;
            if (!$itm || $itm->trashed()) {
                continue;
            }

            $std1 = (float) ($stdMap[$itm->id] ?? 0.0);
            $itm->setCachedStdDay1($std1);

            $newStatus = InventoryStock::classifyStatus((float) $st->current_stock, $std1);
            if ($st->status_stock !== $newStatus) {
                $st->status_stock            = $newStatus;
                $idsByNewStatus[$newStatus][] = (int) $st->id;
            }
        }

        if (!empty($idsByNewStatus)) {
            $now = now();
            foreach ($idsByNewStatus as $newStatus => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    InventoryStock::whereIn('id', $chunk)->update([
                        'status_stock' => $newStatus,
                        'updated_at'   => $now,
                    ]);
                }
            }
        }

        $filtered = $allStocks->filter(function ($st) use ($request) {
            $item = $st->item;
            if (!$item || $item->trashed()) {
                return false;
            }

            if ($request->filled('type') && $item->type !== $request->type) {
                return false;
            }

            if ($request->filled('type_company')) {
                $compType = $item->company->type_company ?? 'INTERNAL';
                if ($compType !== $request->type_company) {
                    return false;
                }
            }

            if ($request->filled('status_stock') && $st->status_stock !== $request->status_stock) {
                return false;
            }

            if ($request->filled('search')) {
                $s         = strtolower(trim($request->search));
                $matchNo   = str_contains(strtolower((string) $item->part_no), $s);
                $matchName = str_contains(strtolower((string) $item->part_name), $s);
                if (!$matchNo && !$matchName) {
                    return false;
                }
            }

            return true;
        })->sortBy(fn ($st) => $st->item?->part_name ?? '')->values();

        $stocks       = $filtered;
        $types        = self::TYPES;
        $statuses     = self::STATUSES;
        $companyTypes = self::COMPANY_TYPES;

        return view('inventory_stocks.index', compact('stocks', 'types', 'statuses', 'companyTypes'));
    }
}