<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockAdjustment extends Model
{
    use HasFactory;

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