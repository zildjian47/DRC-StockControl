<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Bom extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Cache indeks pencarian O(1) yang otomatis dilepas oleh GC saat objek Collection selesai dipakai.
     *
     * @var \WeakMap<Collection, array<string, mixed>>|null
     */
    private static ?\WeakMap $lookupIndexCache = null;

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
     * Bangun peta indeks O(1) sekali jalan untuk sebuah koleksi BOM (mempertahankan urutan prioritas
     * BOM aktif sebelum arsip sebagaimana urutan asli koleksi).
     *
     * @param  Collection<int, Bom>  $allBoms
     * @return array{
     *     count: int,
     *     by_group: array<string, array<int, Bom>>,
     *     by_proc_out: array<string, array<int, Bom>>,
     *     by_group_in_out: array<string, array{trigger: ?Bom, any: ?Bom}>,
     *     by_proc_in_out: array<string, array{trigger: ?Bom, any: ?Bom}>,
     *     by_in_out: array<string, array{trigger: ?Bom, any: ?Bom}>
     * }
     */
    public static function buildLookupIndex(Collection $allBoms): array
    {
        if (self::$lookupIndexCache === null) {
            self::$lookupIndexCache = new \WeakMap();
        }

        $count = $allBoms->count();
        if (isset(self::$lookupIndexCache[$allBoms]) && self::$lookupIndexCache[$allBoms]['count'] === $count) {
            return self::$lookupIndexCache[$allBoms];
        }

        $byGroup      = [];
        $byProcOut    = [];
        $byGroupInOut = [];
        $byProcInOut  = [];
        $byInOut      = [];

        foreach ($allBoms as $bom) {
            $grp       = (string) ($bom->bom_group ?? '');
            $procId    = (int) $bom->process_id;
            $inId      = (int) $bom->input_item_id;
            $outId     = (int) $bom->output_item_id;
            $isTrigger = (bool) $bom->is_trigger;

            if ($grp !== '') {
                $byGroup[$grp][] = $bom;

                $kGrp = $grp . '|' . $inId . '|' . $outId;
                if (!isset($byGroupInOut[$kGrp])) {
                    $byGroupInOut[$kGrp] = ['trigger' => null, 'any' => $bom];
                }
                if ($isTrigger && $byGroupInOut[$kGrp]['trigger'] === null) {
                    $byGroupInOut[$kGrp]['trigger'] = $bom;
                }
            }

            $kProcOut = $procId . '|' . $outId;
            $byProcOut[$kProcOut][] = $bom;

            $kProc = $procId . '|' . $inId . '|' . $outId;
            if (!isset($byProcInOut[$kProc])) {
                $byProcInOut[$kProc] = ['trigger' => null, 'any' => $bom];
            }
            if ($isTrigger && $byProcInOut[$kProc]['trigger'] === null) {
                $byProcInOut[$kProc]['trigger'] = $bom;
            }

            $kIo = $inId . '|' . $outId;
            if (!isset($byInOut[$kIo])) {
                $byInOut[$kIo] = ['trigger' => null, 'any' => $bom];
            }
            if ($isTrigger && $byInOut[$kIo]['trigger'] === null) {
                $byInOut[$kIo]['trigger'] = $bom;
            }
        }

        $index = [
            'count'           => $count,
            'by_group'        => $byGroup,
            'by_proc_out'     => $byProcOut,
            'by_group_in_out' => $byGroupInOut,
            'by_proc_in_out'  => $byProcInOut,
            'by_in_out'       => $byInOut,
        ];

        self::$lookupIndexCache[$allBoms] = $index;

        return $index;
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
        $index          = self::buildLookupIndex($allBoms);
        $bomGroupClean  = trim((string) ($bomGroup ?? ''));
        $triggerBom     = null;
        $matchedByGroup = false;

        if ($bomGroupClean !== '') {
            $kGrp       = $bomGroupClean . '|' . $materialItemId . '|' . $targetItemId;
            $entry      = $index['by_group_in_out'][$kGrp] ?? null;
            $triggerBom = $entry ? ($entry['trigger'] ?? $entry['any']) : null;
            if ($triggerBom !== null) {
                $matchedByGroup = true;
            }
        }

        if (!$triggerBom) {
            $kIo        = $materialItemId . '|' . $targetItemId;
            $entry      = $index['by_in_out'][$kIo] ?? null;
            $triggerBom = $entry ? ($entry['trigger'] ?? $entry['any']) : null;
        }

        if (!$triggerBom) {
            return [
                'bom_type'   => 'SINGLE',
                'bom_group'  => $bomGroupClean !== '' ? $bomGroupClean : null,
                'qty_usage'  => 1.0,
                'companions' => collect(),
            ];
        }

        $groupKey = $matchedByGroup ? $bomGroupClean : trim((string) ($triggerBom->bom_group ?? ''));
        if ($groupKey !== '') {
            $groupRows = $index['by_group'][$groupKey] ?? [];
        } else {
            $candidates = $index['by_proc_out'][(int) $triggerBom->process_id . '|' . (int) $triggerBom->output_item_id] ?? [];
            $groupRows  = array_values(array_filter(
                $candidates,
                fn (self $r) => trim((string) ($r->bom_group ?? '')) === ''
            ));
        }

        $inSet      = [];
        $outSet     = [];
        $companions = [];

        foreach ($groupRows as $row) {
            $inSet[(int) $row->input_item_id]   = true;
            $outSet[(int) $row->output_item_id] = true;

            if ((int) $row->output_item_id === $targetItemId && !(bool) $row->is_trigger) {
                $companions[] = $row;
            }
        }

        $uIn  = count($inSet);
        $uOut = count($outSet);

        if (($groupKey !== '' && str_starts_with($groupKey, 'CB-')) || ($uIn > 1 && $uOut > 1)) {
            $bomType = 'KOMBINASI';
        } elseif (($groupKey !== '' && str_starts_with($groupKey, 'MO-')) || ($uIn === 1 && $uOut > 1)) {
            $bomType = 'MULTI-OUTPUT';
        } elseif (($groupKey !== '' && str_starts_with($groupKey, 'MI-')) || ($uIn > 1 && $uOut === 1)) {
            $bomType = 'MULTI-INPUT';
        } else {
            $bomType = 'SINGLE';
        }

        return [
            'bom_type'   => $bomType,
            'bom_group'  => $groupKey !== '' ? $groupKey : null,
            'qty_usage'  => (float) $triggerBom->qty_usage,
            'companions' => collect($companions),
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