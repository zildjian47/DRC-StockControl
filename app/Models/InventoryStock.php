<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InventoryStock extends Model
{
    use HasFactory;

    protected $fillable = [
        'item_id',
        'current_stock',
        'status_stock',
    ];

    protected $casts = [
        'current_stock' => 'decimal:2',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id')->withTrashed();
    }

    /**
     * Ratio Stock (Hari) On-The-Fly = current_stock / std_day_1
     */
    public function getRatioStockAttribute(): float
    {
        $item = $this->item;
        if (!$item) {
            return 0.0;
        }
        $std1 = (float) $item->calculated_std_day_1;
        if ($std1 <= 0) {
            return 0.0;
        }
        return round(((float) $this->current_stock) / $std1, 2);
    }

    /**
     * Sumber tunggal klasifikasi 5 level status stok:
     * - current_stock <= 0                     -> EMPTY STOCK
     * - 0 < current_stock < std_day_1          -> VERY LOW
     * - std_day_1 <= current_stock < std_day_2 -> LOW STOCK
     * - std_day_2 <= current_stock <= std_day_3 -> NORMAL STOCK
     * - current_stock > std_day_3              -> OVERSTOCK
     */
    public static function classifyStatus(float $current, float $std1): string
    {
        if ($current <= 0) {
            return 'EMPTY STOCK';
        }

        if ($std1 <= 0) {
            return 'NORMAL STOCK';
        }

        $std2 = round($std1 * 2, 2);
        $std3 = round($std1 * 3, 2);

        if ($current < $std1) {
            return 'VERY LOW';
        }

        if ($current < $std2) {
            return 'LOW STOCK';
        }

        if ($current <= $std3) {
            return 'NORMAL STOCK';
        }

        return 'OVERSTOCK';
    }

    /**
     * Kalkulasi dinamis 5 level status stok untuk 1 baris InventoryStock.
     */
    public function calculateDynamicStatus(): string
    {
        $current = (float) $this->current_stock;

        if ($current <= 0) {
            return 'EMPTY STOCK';
        }

        $item = $this->item;
        if (!$item) {
            return 'NORMAL STOCK';
        }

        return self::classifyStatus($current, (float) $item->calculated_std_day_1);
    }

    /**
     * Perbarui dan simpan status_stock secara dinamis berdasarkan current_stock & BOM/PO terbaru.
     */
    public function updateDynamicStatus(): void
    {
        $newStatus = $this->calculateDynamicStatus();
        if ($this->status_stock !== $newStatus) {
            $this->status_stock = $newStatus;
            $this->save();
        }
    }

    /**
     * Segarkan status_stock seluruh item aktif dalam 1 kalkulasi Std Day 1 in-memory (0 N+1 BOM multi-level)
     * dan eksekusi bulk UPDATE per kelompok status (maksimal 5 query untuk baris yang berubah).
     */
    public static function refreshAllActiveStatuses(): void
    {
        $activeItems = Item::query()
            ->select(['id', 'type', 'qty_po', 'working_days', 'qty_kanban'])
            ->get();

        if ($activeItems->isEmpty()) {
            return;
        }

        $stdMap = Item::computeStdDay1Map($activeItems);

        $stocks = self::query()
            ->select(['id', 'item_id', 'current_stock', 'status_stock'])
            ->whereIn('item_id', $activeItems->pluck('id')->all())
            ->get();

        $idsByNewStatus = [];
        foreach ($stocks as $stock) {
            $std1      = (float) ($stdMap[$stock->item_id] ?? 0.0);
            $newStatus = self::classifyStatus((float) $stock->current_stock, $std1);

            if ($stock->status_stock !== $newStatus) {
                $idsByNewStatus[$newStatus][] = (int) $stock->id;
            }
        }

        if (empty($idsByNewStatus)) {
            return;
        }

        $now = now();
        foreach ($idsByNewStatus as $newStatus => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                self::whereIn('id', $chunk)->update([
                    'status_stock' => $newStatus,
                    'updated_at'   => $now,
                ]);
            }
        }
    }

    public function adjustStock(float $deltaQty): void
    {
        $newStock = max(0, (float) $this->current_stock + $deltaQty);
        $this->current_stock = round($newStock, 2);
        $this->status_stock  = $this->calculateDynamicStatus();
        $this->save();
    }
}