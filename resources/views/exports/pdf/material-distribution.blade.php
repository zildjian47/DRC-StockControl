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
    </style>
</head>
<body>
    <div class="pdf-footer">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td>PT. Dian Raya Cipta · {{ $sourceLabel ?? 'Total Sebaran Material (Hilir BOM)' }}</td>
                <td style="text-align:right;"><span class="page-num"></span></td>
            </tr>
        </table>
    </div>

    <table class="header-tbl">
        <tr>
            <td>
                <div class="brand">PT. Dian Raya Cipta · DRC Stock Control</div>
                <div class="doc-title">{{ $title }}</div>
                <div class="meta-line">
                    Posisi keseluruhan material RM &amp; Komponen di dalam pabrik (Gudang Utuh + WIP Mesin + Terpasang di Komponen + Terpasang di FG).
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

    @php
        $is07   = ($snapshotMode ?? 'now') === '07';
        $fmtNum = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.');
    @endphp

    <table class="kpi-strip">
        <tr>
            <td>
                <div class="k-lbl">Material Tampil</div>
                <div class="k-val num">{{ $summary['count'] }} item</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-wh"></span>Gudang Utuh</div>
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

    <div class="sec-title">Grafik Sebaran Total Material (Batang Bertumpuk)</div>
    <table class="legend-tbl">
        <tr>
            <td><span class="sw sw-wh"></span><strong>Gudang Utuh</strong> (Stok Bebas)</td>
            <td><span class="sw sw-mach"></span><strong>WIP di Mesin</strong> (Lot Berjalan)</td>
            <td><span class="sw sw-komp"></span><strong>Terpasang di Komponen</strong></td>
            <td><span class="sw sw-fg"></span><strong>Terpasang di FG</strong></td>
            <td style="width:100%; text-align:right; color:#64748B;">Skala maksimum grafik: {{ $fmtNum($maxTotal) }}</td>
        </tr>
    </table>

    <table class="chart-tbl">
        <thead>
            <tr>
                <th style="width:24%;">Material / Komponen</th>
                <th style="width:44%;">Grafik Komposisi Sebaran di Pabrik</th>
                <th class="text-right" style="width:7%;">Gudang</th>
                <th class="text-right" style="width:6%;">Mesin</th>
                <th class="text-right" style="width:6%;">Komp</th>
                <th class="text-right" style="width:6%;">FG</th>
                <th class="text-right" style="width:7%;">Total</th>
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

                    $scale = max(1.0, (float) $maxTotal);
                    $pWh   = $wh > 0 ? max(0.8, round(($wh / $scale) * 100, 2)) : 0;
                    $pMach = $mach > 0 ? max(0.8, round(($mach / $scale) * 100, 2)) : 0;
                    $pKomp = $komp > 0 ? max(0.8, round(($komp / $scale) * 100, 2)) : 0;
                    $pFg   = $fg > 0 ? max(0.8, round(($fg / $scale) * 100, 2)) : 0;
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
                        <table class="bar-track">
                            <tr>
                                @if($pWh > 0)<td style="width:{{ $pWh }}%; background:#0B5CAD;"></td>@endif
                                @if($pMach > 0)<td style="width:{{ $pMach }}%; background:#F59E0B;"></td>@endif
                                @if($pKomp > 0)<td style="width:{{ $pKomp }}%; background:#64748B;"></td>@endif
                                @if($pFg > 0)<td style="width:{{ $pFg }}%; background:#0B7A6B;"></td>@endif
                                @if($pRest > 0)<td style="width:{{ $pRest }}%; background:transparent;"></td>@endif
                            </tr>
                        </table>
                    </td>
                    <td class="text-right num bold" style="color:#0B5CAD;">{{ $fmtNum($wh) }}</td>
                    <td class="text-right num" style="color:#B45309;">{{ $fmtNum($mach) }}</td>
                    <td class="text-right num" style="color:#475569;">{{ $fmtNum($komp) }}</td>
                    <td class="text-right num" style="color:#0B7A6B;">{{ $fmtNum($fg) }}</td>
                    <td class="text-right num bold">{{ $fmtNum($total) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="text-center muted" style="padding:14px;">
                        Tidak ada material RM atau Komponen yang cocok dengan filter.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if($items->isNotEmpty())
        <div class="sec-title">Rincian Jejak Hilir BOM per Material</div>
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
                            <th style="width:16%;">Lokasi</th>
                            <th style="width:16%;">Part No / Lot</th>
                            <th style="width:25%;">Nama Part / Tujuan</th>
                            <th style="width:19%;">Alur Proses</th>
                            <th class="text-center" style="width:7%;">Rasio</th>
                            <th class="text-right" style="width:8%;">Unit</th>
                            <th class="text-right" style="width:9%;">Setara ({{ $r['uom'] }})</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($trace as $tr)
                            @php
                                $nq = (float) ($is07 ? ($tr['node_qty_07'] ?? 0) : ($tr['node_qty_live'] ?? 0));
                                $cq = (float) ($is07 ? ($tr['contrib_07'] ?? 0) : ($tr['contrib_live'] ?? 0));
                            @endphp
                            <tr>
                                <td class="bold">{{ $tr['stage_label'] ?? '-' }}</td>
                                <td class="num">{{ $tr['part_no'] ?? '-' }}</td>
                                <td>{{ $tr['part_name'] ?? '-' }}</td>
                                <td class="muted">{{ $tr['process_path'] ?? '-' }}</td>
                                <td class="text-center num">{{ $tr['ratio_text'] ?? '1x' }}</td>
                                <td class="text-right num">{{ $fmtNum($nq) }} {{ $tr['item_uom'] ?? '' }}</td>
                                <td class="text-right num bold">{{ $fmtNum($cq) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    @endif
</body>
</html>