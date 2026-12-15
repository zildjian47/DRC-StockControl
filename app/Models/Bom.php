<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Bom extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'bom_group',
        'process_id',
        'output_item_id',
        'input_item_id',
        'qty_usage',
        'qty_usage_display',
        'is_trigger',
    ];

    protected $casts = [
        'qty_usage'  => 'decimal:8',
        'is_trigger' => 'boolean',
    ];

    public function process()
    {
        return $this->belongsTo(Process::class);
    }

    public function outputItem()
    {
        return $this->belongsTo(Item::class, 'output_item_id')->withTrashed();
    }

    public function inputItem()
    {
        return $this->belongsTo(Item::class, 'input_item_id')->withTrashed();
    }

    /**
     * Sumber tunggal resolusi metadata kelompok BOM (trigger, group, bom_type, qty_usage, & komponen pendamping)
     * untuk MaterialOutController dan MaterialReturnController.
     *
     * @param  Collection<int, Bom>  $allBoms
     * @return array{bom_type: string, bom_group: ?string, qty_usage: float, companions: Collection<int, Bom>}
     */
    public static function resolveMeta(
        int $materialItemId,
        int $targetItemId,
        Collection $allBoms,
        ?string $bomGroup = null
    ): array {
        $triggerBom = null;

        if (!empty($bomGroup)) {
            $triggerBom = $allBoms->first(function ($b) use ($materialItemId, $targetItemId, $bomGroup) {
                return (string) $b->bom_group === $bomGroup
                    && (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId
                    && (bool) $b->is_trigger === true;
            }) ?? $allBoms->first(function ($b) use ($materialItemId, $targetItemId, $bomGroup) {
                return (string) $b->bom_group === $bomGroup
                    && (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId;
            });
        }

        if (!$triggerBom) {
            $triggerBom = $allBoms->first(function ($b) use ($materialItemId, $targetItemId) {
                return (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId
                    && (bool) $b->is_trigger === true;
            }) ?? $allBoms->first(function ($b) use ($materialItemId, $targetItemId) {
                return (int) $b->input_item_id === $materialItemId
                    && (int) $b->output_item_id === $targetItemId;
            });
        }

        if (!$triggerBom) {
            return [
                'bom_type'   => 'SINGLE',
                'bom_group'  => $bomGroup,
                'qty_usage'  => 1.0,
                'companions' => collect(),
            ];
        }

        $groupKey = $bomGroup ?: $triggerBom->bom_group;
        if (!empty($groupKey)) {
            $groupRows = $allBoms->where('bom_group', $groupKey);
        } else {
            $groupRows = $allBoms->where('process_id', $triggerBom->process_id)
                ->where('output_item_id', $triggerBom->output_item_id);
        }

        $uIn  = $groupRows->pluck('input_item_id')->unique()->count();
        $uOut = $groupRows->pluck('output_item_id')->unique()->count();

        if (($groupKey && str_starts_with($groupKey, 'CB-')) || ($uIn > 1 && $uOut > 1)) {
            $bomType = 'KOMBINASI';
        } elseif (($groupKey && str_starts_with($groupKey, 'MO-')) || ($uIn === 1 && $uOut > 1)) {
            $bomType = 'MULTI-OUTPUT';
        } elseif (($groupKey && str_starts_with($groupKey, 'MI-')) || ($uIn > 1 && $uOut === 1)) {
            $bomType = 'MULTI-INPUT';
        } else {
            $bomType = 'SINGLE';
        }

        $companions = $groupRows->where('output_item_id', $targetItemId)
            ->where('is_trigger', false)
            ->values();

        return [
            'bom_type'   => $bomType,
            'bom_group'  => $groupKey,
            'qty_usage'  => (float) $triggerBom->qty_usage,
            'companions' => $companions,
        ];
    }

    public static function parseCalculatorValue($raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        $expr = trim(str_replace([',', 'x', 'X', ':'], ['.', '*', '*', '/'], (string) $raw));
        $expr = preg_replace('/\s+/', '', $expr);

        if ($expr === '' || !preg_match('/^[0-9.+\-*\/()]+$/', $expr)) {
            return null;
        }

        // Tolak operator berurutan, kurung kosong, perkalian implisit, atau posisi operator ilegal
        if (
            preg_match('/[+\-*\/]{2,}/', $expr)
            || preg_match('/\(\)/', $expr)
            || preg_match('/\d\(|\)\d|\)\(/', $expr)
            || preg_match('/^[*\/]|[+\-*\/]$/', $expr)
            || preg_match('/\([*\/]|[+\-*\/]\)/', $expr)
        ) {
            return null;
        }

        preg_match_all('/\d+(?:\.\d+)?|[+\-*\/()]/', $expr, $matches);
        $tokens = $matches[0] ?? [];
        if (empty($tokens) || implode('', $tokens) !== $expr) {
            return null;
        }

        $prec = ['+' => 1, '-' => 1, '*' => 2, '/' => 2];
        $output = [];
        $ops = [];

        foreach ($tokens as $idx => $t) {
            if (is_numeric($t)) {
                $output[] = (float) $t;
            } elseif ($t === '(') {
                $ops[] = $t;
            } elseif ($t === ')') {
                while (!empty($ops) && end($ops) !== '(') {
                    $output[] = array_pop($ops);
                }
                if (empty($ops)) {
                    return null;
                }
                array_pop($ops);
            } elseif (isset($prec[$t])) {
                if (($t === '-' || $t === '+') && ($idx === 0 || $tokens[$idx - 1] === '(')) {
                    $output[] = 0.0;
                }
                while (!empty($ops) && end($ops) !== '(' && $prec[end($ops)] >= $prec[$t]) {
                    $output[] = array_pop($ops);
                }
                $ops[] = $t;
            }
        }

        while (!empty($ops)) {
            $op = array_pop($ops);
            if ($op === '(' || $op === ')') {
                return null;
            }
            $output[] = $op;
        }

        $stack = [];
        foreach ($output as $token) {
            if (is_float($token) || is_int($token)) {
                $stack[] = (float) $token;
            } else {
                if (count($stack) < 2) {
                    return null;
                }
                $b = array_pop($stack);
                $a = array_pop($stack);
                if ($token === '+') {
                    $stack[] = $a + $b;
                } elseif ($token === '-') {
                    $stack[] = $a - $b;
                } elseif ($token === '*') {
                    $stack[] = $a * $b;
                } elseif ($token === '/') {
                    if (abs($b) < 1e-12) {
                        return null;
                    }
                    $stack[] = $a / $b;
                }
            }
        }

        if (count($stack) !== 1) {
            return null;
        }

        $res = (float) $stack[0];
        return (is_finite($res) && $res > 0) ? round($res, 8) : null;
    }

    public static function formatDisplayInput($raw, float $numericVal): string
    {
        if ($numericVal <= 0) {
            return '0';
        }

        $cleanDec = rtrim(rtrim(number_format($numericVal, 8, '.', ''), '0'), '.');
        if ($cleanDec === '' || $cleanDec === '-0') {
            $cleanDec = '0';
        }

        $expr = str_replace([',', ':'], ['.', '/'], trim((string) $raw));
        $expr = preg_replace('/\s+/', '', $expr);

        if (preg_match('/^(\d+)\/(\d+)$/', $expr, $m)) {
            $num = (int) $m[1];
            $den = (int) $m[2];
            if ($num > 0 && $den > 0) {
                if ($num % $den === 0) {
                    return (string) intdiv($num, $den);
                }
                return "{$num}/{$den}";
            }
        }

        return $cleanDec;
    }

    public function getFormattedQtyUsageAttribute(): string
    {
        if (!empty($this->qty_usage_display)) {
            return (string) $this->qty_usage_display;
        }

        $val = (float) $this->qty_usage;
        if ($val <= 0) {
            return '0';
        }

        $cleanDec = rtrim(rtrim(number_format($val, 8, '.', ''), '0'), '.');
        return ($cleanDec === '' || $cleanDec === '-0') ? '0' : $cleanDec;
    }

    public function getGroupTypeAttribute(): string
    {
        $grp = (string) $this->bom_group;
        if (str_starts_with($grp, 'CB-')) {
            return 'KOMBINASI';
        }
        if (str_starts_with($grp, 'MO-')) {
            return 'MULTI-OUTPUT';
        }
        if (str_starts_with($grp, 'MI-')) {
            return 'MULTI-INPUT';
        }
        return 'SINGLE';
    }
}