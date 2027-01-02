<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} · DRC Stock Control</title>
    @include('exports.pdf._styles')
    <style>
        .kpi-strip {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .kpi-strip td {
            border: 1px solid #CBD5E1;
            background: #F8FAFC;
            padding: 6px 8px;
            vertical-align: top;
            width: 16.66%;
        }
        .kpi-strip .k-lbl {
            font-size: 6.8pt;
            font-weight: 700;
            text-transform: uppercase;
            color: #475569;
            margin-bottom: 2px;
        }
        .kpi-strip .k-val {
            font-size: 11.5pt;
            font-weight: 700;
            color: #0F1E33;
        }
        .legend-tbl {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .legend-tbl td {
            font-size: 7.5pt;
            color: #334155;
            padding: 2px 10px 2px 0;
            white-space: nowrap;
        }
        .sw {
            display: inline-block;
            width: 8px;
            height: 8px;
            vertical-align: middle;
            margin-right: 4px;
            border-radius: 1px;
        }
        .sw-wh   { background: #0B5CAD; }
        .sw-mach { background: #F59E0B; }
        .sw-komp { background: #64748B; }
        .sw-fg   { background: #0B7A6B; }
        .chart-tbl {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        .chart-tbl th {
            background: #0F1E33;
            color: #FFFFFF;
            font-size: 7.2pt;
            font-weight: 700;
            text-transform: uppercase;
            padding: 5px 6px;
            border: 1px solid #0F1E33;
            text-align: left;
        }
        .chart-tbl td {
            border: 1px solid #CBD5E1;
            padding: 5px 6px;
            vertical-align: middle;
            font-size: 7.5pt;
        }
        .bar-track {
            width: 100%;
            height: 14px;
            background: #F1F5F9;
            border: 1px solid #E2E8F0;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .bar-track td {
            border: 0;
            padding: 0;
            height: 14px;
        }
        .sub-num {
            font-size: 6.5pt;
            color: #64748B;
            font-weight: 400;
        }
        .trace-box {
            margin-top: 8px;
            page-break-inside: avoid;
        }
        .trace-head {
            background: #EFF6FF;
            border: 1px solid #BFDBFE;
            padding: 4px 8px;
            font-size: 7.8pt;
            font-weight: 700;
            color: #0F1E33;
            margin-bottom: 0;
        }
        .lot-subrow td {
            background: #FFFBEB;
            color: #475569;
            font-size: 7pt;
        }
        .trace-total td {
            background: #F1F5F9;
            font-weight: 700;
            color: #0F1E33;
            border-top: 1.5px solid #94A3B8;
        }
    </style>
</head>
<body>
    <div class="pdf-footer">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td>PT. Dian Raya Cipta · {{ $sourceLabel ?? 'Total Sebaran Material' }}</td>
                <td style="text-align:right;"><span class="page-num"></span></td>
            </tr>
        </table>
    </div>

    @php
        $is07   = ($snapshotMode ?? 'now') === '07';
        $isDays = ($scaleMode ?? 'qty') === 'days';
        $scale  = max(0.01, (float) ($maxScaleVal ?? $maxTotal ?? 1));
        $fmtNum = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.');
        $toDays = fn (float $val, float $std1): ?float => $std1 > 0 ? round($val / $std1, 2) : null;
    @endphp

    <table class="header-tbl">
        <tr>
            <td>
                <div class="brand">PT. Dian Raya Cipta · DRC Stock Control</div>
                <div class="doc-title">{{ $title }}</div>
                <div class="meta-line">
                    Posisi keseluruhan material RM &amp; Komponen di dalam pabrik (Gudang Asal + WIP di Mesin + Terpasang di Komponen + Terpasang di FG · Skala {{ $isDays ? 'Hari Ketahanan (Hr)' : 'Qty' }}).
                </div>
            </td>
            <td class="meta-right">
                <div><strong>Dicetak:</strong> {{ $exportedAt }}</div>
                <div><strong>Oleh:</strong> {{ $exportedBy }}</div>
                <div><strong>Total Material:</strong> {{ $summary['count'] }} item</div>
            </td>
        </tr>
    </table>

    <div class="filter-box">
        <div><strong>Sumber Fitur:</strong> {{ $sourceLabel ?? 'Total Sebaran Material' }}</div>
        <div><strong>Filter Aktif:</strong> {{ $filterSummary }}</div>
    </div>

    <table class="kpi-strip">
        <tr>
            <td>
                <div class="k-lbl">Material Tampil</div>
                <div class="k-val num">{{ $summary['count'] }} item</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-wh"></span>Gudang Asal</div>
                <div class="k-val num" style="color:#0B5CAD;">{{ $fmtNum($summary['warehouse']) }}</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-mach"></span>WIP di Mesin</div>
                <div class="k-val num" style="color:#B45309;">{{ $fmtNum($summary['machine']) }}</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-komp"></span>Di Komponen</div>
                <div class="k-val num" style="color:#475569;">{{ $fmtNum($summary['komponen']) }}</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-fg"></span>Di Produk FG</div>
                <div class="k-val num" style="color:#0B7A6B;">{{ $fmtNum($summary['fg']) }}</div>
            </td>
            <td style="background:#EFF6FF;">
                <div class="k-lbl">Total di Pabrik</div>
                <div class="k-val num">{{ $fmtNum($summary['total']) }}</div>
            </td>
        </tr>
    </table>

    <div class="sec-title">Grafik Total Sebaran Material (Batang Bertumpuk{{ $isDays ? ' · Skala Hari' : '' }})</div>
    <table class="legend-tbl">
        <tr>
            <td><span class="sw sw-wh"></span><strong>Gudang Asal</strong></td>
            <td><span class="sw sw-mach"></span><strong>WIP di Mesin</strong></td>
            <td><span class="sw sw-komp"></span><strong>Terpasang di Komponen</strong></td>
            <td><span class="sw sw-fg"></span><strong>Terpasang di FG</strong></td>
            <td style="width:100%; text-align:right; color:#64748B;">
                Skala maksimum grafik: {{ $fmtNum($scale) }}{{ $isDays ? ' Hr' : '' }}
            </td>
        </tr>
    </table>

    <table class="chart-tbl">
        <thead>
            <tr>
                <th style="width:22%;">Material / Komponen</th>
                <th style="width:38%;">Grafik Komposisi Sebaran di Pabrik</th>
                <th class="text-right" style="width:7%;">Gudang</th>
                <th class="text-right" style="width:7%;">Target 2 Hr</th>
                <th class="text-right" style="width:6%;">Mesin</th>
                <th class="text-right" style="width:6%;">Komp</th>
                <th class="text-right" style="width:6%;">FG</th>
                <th class="text-right" style="width:8%;">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse($items as $r)
                @php
                    $ds    = $r['downstream'] ?? [];
                    $wh    = (float) ($is07 ? ($ds['warehouse_07'] ?? 0) : ($ds['warehouse_live'] ?? 0));
                    $mach  = (float) ($is07 ? ($ds['machine_07'] ?? 0) : ($ds['machine_live'] ?? 0));
                    $komp  = (float) ($is07 ? ($ds['komponen_07'] ?? 0) : ($ds['komponen_live'] ?? 0));
                    $fg    = (float) ($is07 ? ($ds['fg_07'] ?? 0) : ($ds['fg_live'] ?? 0));
                    $total = (float) ($is07 ? ($ds['total_07'] ?? 0) : ($ds['total_live'] ?? 0));
                    $std1  = (float) ($r['std_day_1'] ?? 0);
                    $std2  = (float) ($r['std_day_2'] ?? 0);

                    $vWh   = $isDays ? ($toDays($wh, $std1) ?? 0.0) : $wh;
                    $vMach = $isDays ? ($toDays($mach, $std1) ?? 0.0) : $mach;
                    $vKomp = $isDays ? ($toDays($komp, $std1) ?? 0.0) : $komp;
                    $vFg   = $isDays ? ($toDays($fg, $std1) ?? 0.0) : $fg;
                    $vTot  = $isDays ? round($vWh + $vMach + $vKomp + $vFg, 2) : $total;

                    $pWh   = $vWh > 0 ? max(0.8, round(($vWh / $scale) * 100, 2)) : 0;
                    $pMach = $vMach > 0 ? max(0.8, round(($vMach / $scale) * 100, 2)) : 0;
                    $pKomp = $vKomp > 0 ? max(0.8, round(($vKomp / $scale) * 100, 2)) : 0;
                    $pFg   = $vFg > 0 ? max(0.8, round(($vFg / $scale) * 100, 2)) : 0;
                    $sumP  = $pWh + $pMach + $pKomp + $pFg;
                    if ($sumP > 100) {
                        $factor = 100 / $sumP;
                        $pWh    = round($pWh * $factor, 2);
                        $pMach  = round($pMach * $factor, 2);
                        $pKomp  = round($pKomp * $factor, 2);
                        $pFg    = round($pFg * $factor, 2);
                        $sumP   = $pWh + $pMach + $pKomp + $pFg;
                    }
                    $pRest = max(0, round(100 - $sumP, 2));
                @endphp
                <tr>
                    <td>
                        <div class="bold" style="color:#0F1E33;">{{ $r['part_name'] }}</div>
                        <div class="muted" style="font-size:6.8pt;">
                            {{ $r['part_no'] !== '-' ? ($r['part_no'] . ' · ') : '' }}{{ $r['type'] }} · {{ $r['company_code'] }} ({{ $r['uom'] }})
                        </div>
                    </td>
                    <td>
                        @if($isDays && $std1 <= 0)
                            <span class="muted" style="font-size:6.8pt;">Tanpa target harian (skala Hari tidak tersedia)</span>
                        @else
                            <table class="bar-track">
                                <tr>
                                    @if($pWh > 0)<td style="width:{{ $pWh }}%; background:#0B5CAD;"></td>@endif
                                    @if($pMach > 0)<td style="width:{{ $pMach }}%; background:#F59E0B;"></td>@endif
                                    @if($pKomp > 0)<td style="width:{{ $pKomp }}%; background:#64748B;"></td>@endif
                                    @if($pFg > 0)<td style="width:{{ $pFg }}%; background:#0B7A6B;"></td>@endif
                                    @if($pRest > 0)<td style="width:{{ $pRest }}%; background:transparent;"></td>@endif
                                </tr>
                            </table>
                        @endif
                    </td>
                    <td class="text-right num bold" style="color:#0B5CAD;">
                        @if($isDays)
                            {{ $std1 > 0 ? ($fmtNum($vWh) . ' Hr') : '-' }}
                            <div class="sub-num">{{ $fmtNum($wh) }}</div>
                        @else
                            {{ $fmtNum($wh) }}
                        @endif
                    </td>
                    <td class="text-right num muted">
                        @if($std2 > 0)
                            {{ $isDays ? '2 Hr' : $fmtNum($std2) }}
                            @if($isDays)<div class="sub-num">{{ $fmtNum($std2) }}</div>@endif
                        @else
                            -
                        @endif
                    </td>
                    <td class="text-right num" style="color:#B45309;">
                        @if($isDays)
                            {{ $std1 > 0 ? ($fmtNum($vMach) . ' Hr') : '-' }}
                            <div class="sub-num">{{ $fmtNum($mach) }}</div>
                        @else
                            {{ $fmtNum($mach) }}
                        @endif
                    </td>
                    <td class="text-right num" style="color:#475569;">
                        @if($isDays)
                            {{ $std1 > 0 ? ($fmtNum($vKomp) . ' Hr') : '-' }}
                            <div class="sub-num">{{ $fmtNum($komp) }}</div>
                        @else
                            {{ $fmtNum($komp) }}
                        @endif
                    </td>
                    <td class="text-right num" style="color:#0B7A6B;">
                        @if($isDays)
                            {{ $std1 > 0 ? ($fmtNum($vFg) . ' Hr') : '-' }}
                            <div class="sub-num">{{ $fmtNum($fg) }}</div>
                        @else
                            {{ $fmtNum($fg) }}
                        @endif
                    </td>
                    <td class="text-right num bold">
                        @if($isDays)
                            {{ $std1 > 0 ? ($fmtNum($vTot) . ' Hr') : '-' }}
                            <div class="sub-num">{{ $fmtNum($total) }}</div>
                        @else
                            {{ $fmtNum($total) }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="text-center muted" style="padding:14px;">
                        Tidak ada material RM atau Komponen yang cocok dengan filter.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if($items->isNotEmpty())
        <div class="sec-title">Rincian Rantai BOM per Material</div>
        @foreach($items as $r)
            @php
                $ds    = $r['downstream'] ?? [];
                $trace = $ds['trace'] ?? [];
                $total = (float) ($is07 ? ($ds['total_07'] ?? 0) : ($ds['total_live'] ?? 0));
            @endphp
            <div class="trace-box">
                <div class="trace-head">
                    {{ $r['part_no'] !== '-' ? ($r['part_no'] . ' — ') : '' }}{{ $r['part_name'] }}
                    ({{ $r['type'] }} · {{ $r['company_code'] }}) — Total di Pabrik: {{ $fmtNum($total) }} {{ $r['uom'] }}
                </div>
                <table class="data-tbl" style="margin-bottom:6px;">
                    <thead>
                        <tr>
                            <th style="width:18%;">Lokasi</th>
                            <th style="width:15%;">Part No / Lot</th>
                            <th style="width:31%;">Part / Alur Proses</th>
                            <th class="text-right" style="width:12%;">Qty Part</th>
                            <th class="text-center" style="width:11%;">Rasio</th>
                            <th class="text-right" style="width:13%;">Jumlah</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($trace as $tr)
                            @php
                                $isWipGroup = !empty($tr['is_wip_group']);
                                $nq         = $is07 ? ($tr['node_qty_07'] ?? null) : ($tr['node_qty_live'] ?? null);
                                $cq         = (float) ($is07 ? ($tr['contrib_07'] ?? 0) : ($tr['contrib_live'] ?? 0));
                                $activeLots = [];
                                if ($isWipGroup && !empty($tr['lots'])) {
                                    foreach ($tr['lots'] as $lot) {
                                        $lcq = (float) ($is07 ? ($lot['contrib_07'] ?? 0) : ($lot['contrib_live'] ?? 0));
                                        if ($lcq > 0) {
                                            $activeLots[] = $lot;
                                        }
                                    }
                                }
                                if ($isWipGroup && ($cq <= 0 || empty($activeLots))) {
                                    continue;
                                }
                                $partNoDisplay = $isWipGroup ? (count($activeLots) . ' LOT') : ($tr['part_no'] ?? '-');
                            @endphp
                            <tr>
                                <td class="bold">{{ $tr['stage_label'] ?? '-' }}</td>
                                <td class="num">{{ $partNoDisplay }}</td>
                                <td>
                                    <div class="bold" style="color:#0F1E33;">{{ $tr['part_name'] ?? '-' }}</div>
                                    <div class="muted" style="font-size:6.8pt;">{{ $tr['process_path'] ?? '-' }}</div>
                                </td>
                                <td class="text-right num">
                                    {{ $nq !== null ? ($fmtNum($nq) . ' ' . ($tr['item_uom'] ?? '')) : '-' }}
                                </td>
                                <td class="text-center num">{{ $tr['ratio_text'] ?? ('1 ' . $r['uom']) }}</td>
                                <td class="text-right num bold">{{ $fmtNum($cq) }} {{ $r['uom'] }}</td>
                            </tr>
                            @if($isWipGroup && !empty($activeLots))
                                @foreach($activeLots as $lot)
                                    @php
                                        $lnq = (float) ($is07 ? ($lot['node_qty_07'] ?? 0) : ($lot['node_qty_live'] ?? 0));
                                        $lcq = (float) ($is07 ? ($lot['contrib_07'] ?? 0) : ($lot['contrib_live'] ?? 0));
                                    @endphp
                                    <tr class="lot-subrow">
                                        <td style="padding-left:14px;">Rincian Lot</td>
                                        <td class="num bold">LOT {{ $lot['lot_number'] ?? '-' }}</td>
                                        <td>{{ $lot['part_name'] ?? '-' }} ({{ $lot['role'] ?? 'Trigger' }})</td>
                                        <td class="text-right num">{{ $fmtNum($lnq) }} {{ $lot['item_uom'] ?? '' }}</td>
                                        <td class="text-center num">{{ $lot['ratio_text'] ?? '' }}</td>
                                        <td class="text-right num">{{ $fmtNum($lcq) }} {{ $r['uom'] }}</td>
                                    </tr>
                                @endforeach
                            @endif
                        @endforeach
                        <tr class="trace-total">
                            <td colspan="5" class="text-right">TOTAL SEBARAN DI PABRIK</td>
                            <td class="text-right num">{{ $fmtNum($total) }} {{ $r['uom'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        @endforeach
    @endif
</body>
</html>