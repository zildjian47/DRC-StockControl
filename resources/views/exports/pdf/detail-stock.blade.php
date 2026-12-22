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
            font-size: 7.4pt;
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
        .sw-mat   { background: #94A3B8; }
        .sw-short { background: #E11D48; }
        .sw-wip   { background: #F59E0B; }
        .sw-fg    { background: #0B5CAD; }
        .sw-tgt {
            display: inline-block;
            width: 10px;
            height: 0;
            border-top: 2px solid #0F1E33;
            vertical-align: middle;
            margin-right: 4px;
        }
        .chart-tbl {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        .chart-tbl th {
            background: #0F1E33;
            color: #FFFFFF;
            font-size: 7.1pt;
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
            font-size: 7.4pt;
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
        .grp-bars {
            width: 100%;
            border-collapse: collapse;
        }
        .grp-bars td {
            border: 0;
            padding: 1.5px 0;
            vertical-align: middle;
            font-size: 6.7pt;
        }
        .grp-bar-lbl {
            width: 30%;
            color: #475569;
            padding-right: 5px;
            white-space: nowrap;
            overflow: hidden;
        }
        .grp-bar-cell {
            width: 52%;
        }
        .grp-bar-val {
            width: 18%;
            text-align: right;
            padding-left: 5px;
            white-space: nowrap;
            font-weight: 700;
            color: #334155;
        }
        .mini-track {
            position: relative;
            width: 100%;
            height: 9px;
            background: #F1F5F9;
            border: 1px solid #E2E8F0;
        }
        .mini-fill {
            height: 9px;
        }
        .mini-tgt {
            position: absolute;
            top: -2px;
            bottom: -2px;
            width: 1.5px;
            background: #0F1E33;
        }
        .bdg {
            display: inline-block;
            padding: 1.5px 5px;
            font-size: 6.5pt;
            font-weight: 700;
            border-radius: 2px;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .bdg-good { background: #ECFDF5; color: #047857; border-color: #A7F3D0; }
        .bdg-crit { background: #FFF1F2; color: #BE123C; border-color: #FECDD3; }
        .bdg-neu  { background: #F1F5F9; color: #475569; border-color: #CBD5E1; }
        .bdg-info { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
        .trace-box {
            margin-top: 8px;
            page-break-inside: avoid;
        }
        .trace-head {
            background: #EFF6FF;
            border: 1px solid #BFDBFE;
            padding: 4px 8px;
            font-size: 7.7pt;
            font-weight: 700;
            color: #0F1E33;
            margin-bottom: 0;
        }
        .sub-num {
            font-size: 6.5pt;
            color: #64748B;
            font-weight: 400;
        }
    </style>
</head>
<body>
    <div class="pdf-footer">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td>PT. Dian Raya Cipta · {{ $sourceLabel ?? 'Detail Stock (Kesiapan Produk)' }}</td>
                <td style="text-align:right;"><span class="page-num"></span></td>
            </tr>
        </table>
    </div>

    @php
        $is07      = ($snapshotMode ?? 'now') === '07';
        $isDays    = ($scaleMode ?? 'qty') === 'days';
        $isStacked = ($chartView ?? 'grouped') === 'stacked';
        $scale     = max(0.01, (float) ($maxScaleVal ?? 1));
        $fmtNum    = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.');
        $toDays    = fn (float $val, float $std1): ?float => $std1 > 0 ? round($val / $std1, 2) : null;
    @endphp

    <table class="header-tbl">
        <tr>
            <td>
                <div class="brand">PT. Dian Raya Cipta · DRC Stock Control</div>
                <div class="doc-title">{{ $title }}</div>
                <div class="meta-line">
                    Kesiapan produk terhadap Target 2 Hari ({{ $isStacked ? 'Mode Potensi: Stock FG + WIP + Konversi Material' : 'Mode Per Item: Material Pembentuk, WIP, dan Stock FG' }} · Skala {{ $isDays ? 'Hari Ketahanan (Hr)' : 'Qty' }}).
                </div>
            </td>
            <td class="meta-right">
                <div><strong>Dicetak:</strong> {{ $exportedAt }}</div>
                <div><strong>Oleh:</strong> {{ $exportedBy }}</div>
                <div><strong>Total Produk:</strong> {{ $summary['count'] }} item</div>
            </td>
        </tr>
    </table>

    <div class="filter-box">
        <div><strong>Sumber Fitur:</strong> {{ $sourceLabel ?? 'Detail Stock (Kesiapan Produk)' }}</div>
        <div><strong>Filter Aktif:</strong> {{ $filterSummary }}</div>
    </div>

    <table class="kpi-strip">
        <tr>
            <td>
                <div class="k-lbl">Produk Tampil</div>
                <div class="k-val num">{{ $summary['count'] }} item</div>
            </td>
            <td>
                <div class="k-lbl">Kurang Target</div>
                <div class="k-val num" style="color:{{ ($summary['short_count'] ?? 0) > 0 ? '#BE123C' : '#047857' }};">{{ $summary['short_count'] ?? 0 }} item</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-fg"></span>Total Stock FG</div>
                <div class="k-val num" style="color:#0B5CAD;">{{ $fmtNum($summary['stock_fg']) }}</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-wip"></span>Total WIP</div>
                <div class="k-val num" style="color:#B45309;">{{ $fmtNum($summary['wip']) }}</div>
            </td>
            <td>
                <div class="k-lbl"><span class="sw sw-mat"></span>Potensi Material</div>
                <div class="k-val num" style="color:#475569;">{{ $fmtNum($summary['pot_max']) }}</div>
            </td>
            <td style="background:#EFF6FF;">
                <div class="k-lbl">Total Potensi</div>
                <div class="k-val num">{{ $fmtNum($summary['total_pipeline']) }}</div>
            </td>
        </tr>
    </table>

    <div class="sec-title">
        Grafik Detail Stock — {{ $isStacked ? 'Potensi Siap Kirim (Batang Bertumpuk)' : 'Per Item (Material, WIP, & Stock FG)' }}
    </div>
    <table class="legend-tbl">
        <tr>
            <td><span class="sw sw-mat"></span><strong>Material</strong></td>
            @if(!$isStacked)
                <td><span class="sw sw-short"></span><strong>Material Kurang</strong></td>
            @endif
            <td><span class="sw sw-wip"></span><strong>WIP</strong></td>
            <td><span class="sw sw-fg"></span><strong>Stock FG</strong></td>
            @if(!$isStacked)
                <td><span class="sw-tgt"></span><strong>Target 2 Hari</strong></td>
            @endif
            <td style="width:100%; text-align:right; color:#64748B;">
                Skala maksimum grafik: {{ $fmtNum($scale) }}{{ $isDays ? ' Hr' : '' }}
            </td>
        </tr>
    </table>

    @if($isStacked)
        <table class="chart-tbl">
            <thead>
                <tr>
                    <th style="width:23%;">Produk</th>
                    <th style="width:35%;">Grafik Potensi (Stock FG + WIP + Material)</th>
                    <th class="text-right" style="width:7%;">Stock FG</th>
                    <th class="text-right" style="width:6%;">WIP</th>
                    <th class="text-right" style="width:7%;">Material</th>
                    <th class="text-right" style="width:7%;">Potensi</th>
                    <th class="text-right" style="width:7%;">Target 2 Hr</th>
                    <th class="text-center" style="width:8%;">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $r)
                    @php
                        $fg   = (float) ($is07 ? ($r['stock_07'] ?? 0) : ($r['current_stock'] ?? 0));
                        $wip  = (float) ($is07 ? ($r['wip_07'] ?? $r['wip_active'] ?? 0) : ($r['wip_active'] ?? 0));
                        $pot  = (float) ($is07 ? ($r['pot_max_07'] ?? $r['pot_max'] ?? 0) : ($r['pot_max'] ?? 0));
                        $pipe = round($fg + $wip + $pot, 2);
                        $std1 = (float) ($r['std_day_1'] ?? 0);
                        $std2 = (float) ($r['std_day_2'] ?? 0);
                        $gap  = $std2 > 0 ? round($fg - $std2, 2) : 0.0;

                        $vFg  = $isDays ? ($toDays($fg, $std1) ?? 0.0) : $fg;
                        $vWip = $isDays ? ($toDays($wip, $std1) ?? 0.0) : $wip;
                        $vPot = $isDays ? ($toDays($pot, $std1) ?? 0.0) : $pot;
                        $vTot = round($vFg + $vWip + $vPot, 2);

                        $pFg  = $vFg > 0 ? max(0.8, round(($vFg / $scale) * 100, 2)) : 0;
                        $pWip = $vWip > 0 ? max(0.8, round(($vWip / $scale) * 100, 2)) : 0;
                        $pPot = $vPot > 0 ? max(0.8, round(($vPot / $scale) * 100, 2)) : 0;
                        $sumP = $pFg + $pWip + $pPot;
                        if ($sumP > 100) {
                            $factor = 100 / $sumP;
                            $pFg    = round($pFg * $factor, 2);
                            $pWip   = round($pWip * $factor, 2);
                            $pPot   = round($pPot * $factor, 2);
                            $sumP   = $pFg + $pWip + $pPot;
                        }
                        $pRest = max(0, round(100 - $sumP, 2));
                    @endphp
                    <tr>
                        <td>
                            <div class="bold" style="color:#0F1E33;">{{ $r['part_name'] }}</div>
                            <div class="muted" style="font-size:6.7pt;">
                                {{ $r['part_no'] !== '-' ? ($r['part_no'] . ' · ') : '' }}{{ $r['type'] }} · {{ $r['company_code'] }} ({{ $r['uom'] }})
                            </div>
                        </td>
                        <td>
                            @if($isDays && $std1 <= 0)
                                <span class="muted" style="font-size:6.8pt;">Tanpa target harian (skala Hari tidak tersedia)</span>
                            @else
                                <table class="bar-track">
                                    <tr>
                                        @if($pFg > 0)<td style="width:{{ $pFg }}%; background:#0B5CAD;"></td>@endif
                                        @if($pWip > 0)<td style="width:{{ $pWip }}%; background:#F59E0B;"></td>@endif
                                        @if($pPot > 0)<td style="width:{{ $pPot }}%; background:#94A3B8;"></td>@endif
                                        @if($pRest > 0)<td style="width:{{ $pRest }}%; background:transparent;"></td>@endif
                                    </tr>
                                </table>
                            @endif
                        </td>
                        <td class="text-right num bold" style="color:#0B5CAD;">
                            @if($isDays)
                                {{ $std1 > 0 ? ($fmtNum($vFg) . ' Hr') : '-' }}
                                <div class="sub-num">{{ $fmtNum($fg) }}</div>
                            @else
                                {{ $fmtNum($fg) }}
                            @endif
                        </td>
                        <td class="text-right num" style="color:#B45309;">
                            @if($isDays)
                                {{ $std1 > 0 ? ($fmtNum($vWip) . ' Hr') : '-' }}
                                <div class="sub-num">{{ $fmtNum($wip) }}</div>
                            @else
                                {{ $fmtNum($wip) }}
                            @endif
                        </td>
                        <td class="text-right num" style="color:#475569;">
                            @if($isDays)
                                {{ $std1 > 0 ? ($fmtNum($vPot) . ' Hr') : '-' }}
                                <div class="sub-num">{{ $fmtNum($pot) }}</div>
                            @else
                                {{ $fmtNum($pot) }}
                            @endif
                        </td>
                        <td class="text-right num bold">
                            @if($isDays)
                                {{ $std1 > 0 ? ($fmtNum($vTot) . ' Hr') : '-' }}
                                <div class="sub-num">{{ $fmtNum($pipe) }}</div>
                            @else
                                {{ $fmtNum($pipe) }}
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
                        <td class="text-center">
                            @if($std2 <= 0)
                                <span class="bdg bdg-neu">TANPA TARGET</span>
                            @elseif($gap < 0)
                                <span class="bdg bdg-crit">KURANG {{ $fmtNum(abs($gap)) }}</span>
                            @else
                                <span class="bdg bdg-good">CUKUP</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center muted" style="padding:14px;">
                            Tidak ada produk yang cocok dengan filter.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @else
        <table class="chart-tbl">
            <thead>
                <tr>
                    <th style="width:22%;">Produk</th>
                    <th style="width:44%;">Grafik Per Item (Material, WIP, Stock FG vs Target 2 Hr)</th>
                    <th class="text-right" style="width:7%;">Stock FG</th>
                    <th class="text-right" style="width:6%;">WIP</th>
                    <th class="text-right" style="width:7%;">Potensi</th>
                    <th class="text-right" style="width:6%;">Target 2 Hr</th>
                    <th class="text-center" style="width:8%;">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $r)
                    @php
                        $fg   = (float) ($is07 ? ($r['stock_07'] ?? 0) : ($r['current_stock'] ?? 0));
                        $wip  = (float) ($is07 ? ($r['wip_07'] ?? $r['wip_active'] ?? 0) : ($r['wip_active'] ?? 0));
                        $pot  = (float) ($is07 ? ($r['pot_max_07'] ?? $r['pot_max'] ?? 0) : ($r['pot_max'] ?? 0));
                        $pipe = round($fg + $wip + $pot, 2);
                        $std1 = (float) ($r['std_day_1'] ?? 0);
                        $std2 = (float) ($r['std_day_2'] ?? 0);
                        $gap  = $std2 > 0 ? round($fg - $std2, 2) : 0.0;

                        $fgPlot  = $isDays ? ($toDays($fg, $std1) ?? 0.0) : $fg;
                        $fgTgt   = $isDays ? ($std2 > 0 ? 2.0 : 0.0) : $std2;
                        $fgPct   = $fgPlot > 0 ? min(100, max(1.2, round(($fgPlot / $scale) * 100, 2))) : 0;
                        $fgTPct  = $fgTgt > 0 ? min(99, max(1, round(($fgTgt / $scale) * 100, 2))) : 0;

                        $wipPlot = $isDays ? ($toDays($wip, $std1) ?? 0.0) : $wip;
                        $wipPct  = $wipPlot > 0 ? min(100, max(1.2, round(($wipPlot / $scale) * 100, 2))) : 0;

                        $matRows = $r['materials_detail'] ?? [];
                    @endphp
                    <tr>
                        <td>
                            <div class="bold" style="color:#0F1E33;">{{ $r['part_name'] }}</div>
                            <div class="muted" style="font-size:6.7pt;">
                                {{ $r['part_no'] !== '-' ? ($r['part_no'] . ' · ') : '' }}{{ $r['type'] }} · {{ $r['company_code'] }} ({{ $r['uom'] }})
                            </div>
                        </td>
                        <td>
                            <table class="grp-bars">
                                @foreach($matRows as $md)
                                    @php
                                        $mStock = (float) ($is07 ? ($md['stock_07'] ?? $md['stock'] ?? 0) : ($md['stock'] ?? 0));
                                        $mStd1  = (float) ($md['std_day_1'] ?? 0);
                                        $mStd2  = (float) ($md['std_day_2'] ?? 0);
                                        $mShort = $mStd2 > 0 && round($mStock - $mStd2, 2) < 0;
                                        $mPlot  = $isDays ? ($toDays($mStock, $mStd1) ?? 0.0) : $mStock;
                                        $mTgt   = $isDays ? ($mStd2 > 0 ? 2.0 : 0.0) : $mStd2;
                                        $mPct   = $mPlot > 0 ? min(100, max(1.2, round(($mPlot / $scale) * 100, 2))) : 0;
                                        $mTPct  = $mTgt > 0 ? min(99, max(1, round(($mTgt / $scale) * 100, 2))) : 0;
                                    @endphp
                                    <tr>
                                        <td class="grp-bar-lbl" style="color:{{ $mShort ? '#BE123C' : '#475569' }};">
                                            {{ \Illuminate\Support\Str::limit($md['part_name'] ?? 'Material', 20) }}
                                        </td>
                                        <td class="grp-bar-cell">
                                            <div class="mini-track">
                                                @if($mPct > 0)
                                                    <div class="mini-fill" style="width:{{ $mPct }}%; background:{{ $mShort ? '#E11D48' : '#94A3B8' }};"></div>
                                                @endif
                                                @if($mTPct > 0)
                                                    <div class="mini-tgt" style="left:{{ $mTPct }}%;"></div>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="grp-bar-val num" style="color:{{ $mShort ? '#BE123C' : '#475569' }};">
                                            @if($isDays)
                                                {{ $mStd1 > 0 ? ($fmtNum($mPlot) . ' Hr') : '-' }}
                                            @else
                                                {{ $fmtNum($mStock) }} {{ $md['uom'] ?? '' }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                <tr>
                                    <td class="grp-bar-lbl" style="color:#B45309;">WIP</td>
                                    <td class="grp-bar-cell">
                                        <div class="mini-track">
                                            @if($wipPct > 0)
                                                <div class="mini-fill" style="width:{{ $wipPct }}%; background:#F59E0B;"></div>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="grp-bar-val num" style="color:#B45309;">
                                        @if($isDays)
                                            {{ $std1 > 0 ? ($fmtNum($wipPlot) . ' Hr') : '-' }}
                                        @else
                                            {{ $fmtNum($wip) }} {{ $r['uom'] }}
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td class="grp-bar-lbl bold" style="color:#0B5CAD;">Stock FG</td>
                                    <td class="grp-bar-cell">
                                        <div class="mini-track">
                                            @if($fgPct > 0)
                                                <div class="mini-fill" style="width:{{ $fgPct }}%; background:#0B5CAD;"></div>
                                            @endif
                                            @if($fgTPct > 0)
                                                <div class="mini-tgt" style="left:{{ $fgTPct }}%;"></div>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="grp-bar-val num" style="color:#0B5CAD;">
                                        @if($isDays)
                                            {{ $std1 > 0 ? ($fmtNum($fgPlot) . ' Hr') : '-' }}
                                        @else
                                            {{ $fmtNum($fg) }} {{ $r['uom'] }}
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                        <td class="text-right num bold" style="color:#0B5CAD;">
                            {{ $fmtNum($fg) }}
                            @if($std1 > 0)<div class="sub-num">{{ $fmtNum($toDays($fg, $std1)) }} Hr</div>@endif
                        </td>
                        <td class="text-right num" style="color:#B45309;">
                            {{ $fmtNum($wip) }}
                            @if($std1 > 0)<div class="sub-num">{{ $fmtNum($toDays($wip, $std1)) }} Hr</div>@endif
                        </td>
                        <td class="text-right num bold">
                            {{ $fmtNum($pipe) }}
                            @if($std1 > 0)<div class="sub-num">{{ $fmtNum($toDays($pipe, $std1)) }} Hr</div>@endif
                        </td>
                        <td class="text-right num muted">
                            @if($std2 > 0)
                                {{ $fmtNum($std2) }}
                                <div class="sub-num">2 Hr</div>
                            @else
                                -
                            @endif
                        </td>
                        <td class="text-center">
                            @if($std2 <= 0)
                                <span class="bdg bdg-neu">TANPA TARGET</span>
                            @elseif($gap < 0)
                                <span class="bdg bdg-crit">KURANG {{ $fmtNum(abs($gap)) }}</span>
                            @else
                                <span class="bdg bdg-good">CUKUP</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center muted" style="padding:14px;">
                            Tidak ada produk yang cocok dengan filter.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @endif

    @php
        $itemsWithMat = $items->filter(fn ($r) => !empty($r['materials_detail']))->values();
    @endphp
    @if($itemsWithMat->isNotEmpty())
        <div class="sec-title">Rincian Material Pembentuk Langsung per Produk</div>
        @foreach($itemsWithMat as $r)
            @php
                $fg   = (float) ($is07 ? ($r['stock_07'] ?? 0) : ($r['current_stock'] ?? 0));
                $wip  = (float) ($is07 ? ($r['wip_07'] ?? $r['wip_active'] ?? 0) : ($r['wip_active'] ?? 0));
                $pot  = (float) ($is07 ? ($r['pot_max_07'] ?? $r['pot_max'] ?? 0) : ($r['pot_max'] ?? 0));
                $pipe = round($fg + $wip + $pot, 2);
            @endphp
            <div class="trace-box">
                <div class="trace-head">
                    {{ $r['part_no'] !== '-' ? ($r['part_no'] . ' — ') : '' }}{{ $r['part_name'] }}
                    ({{ $r['type'] }} · {{ $r['company_code'] }}) — Stock FG: {{ $fmtNum($fg) }} · WIP: {{ $fmtNum($wip) }} · Potensi Total: {{ $fmtNum($pipe) }} {{ $r['uom'] }}
                </div>
                <table class="data-tbl" style="margin-bottom:6px;">
                    <thead>
                        <tr>
                            <th style="width:34%;">Material Pembentuk</th>
                            <th class="text-center" style="width:14%;">Tipe / Peran</th>
                            <th class="text-center" style="width:10%;">Rasio BOM</th>
                            <th class="text-right" style="width:14%;">Stock Real</th>
                            <th class="text-right" style="width:14%;">Target 2 Hr</th>
                            <th class="text-center" style="width:14%;">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($r['materials_detail'] as $md)
                            @php
                                $mStock = (float) ($is07 ? ($md['stock_07'] ?? $md['stock'] ?? 0) : ($md['stock'] ?? 0));
                                $mStd1  = (float) ($md['std_day_1'] ?? 0);
                                $mStd2  = (float) ($md['std_day_2'] ?? 0);
                                $mGap   = $mStd2 > 0 ? round($mStock - $mStd2, 2) : 0.0;
                                $mDays  = $toDays($mStock, $mStd1);
                            @endphp
                            <tr>
                                <td>
                                    <span class="bold" style="color:#0F1E33;">{{ $md['part_name'] ?? '-' }}</span>
                                    @if(!empty($md['part_no']))
                                        <span class="muted"> ({{ $md['part_no'] }})</span>
                                    @endif
                                    @if(!empty($md['is_shared']))
                                        <span class="bdg bdg-info" style="margin-left:4px;">SHARED</span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    {{ $md['type'] ?? '-' }} · {{ !empty($md['is_trigger']) ? 'TRIGGER' : 'PENDAMPING' }}
                                </td>
                                <td class="text-center num">{{ $md['usage'] ?? '1' }} {{ $md['uom'] ?? '' }}</td>
                                <td class="text-right num bold" style="color:{{ $mGap < 0 ? '#BE123C' : '#0F1E33' }};">
                                    {{ $fmtNum($mStock) }} {{ $md['uom'] ?? '' }}
                                    @if($mDays !== null)<div class="sub-num">{{ $fmtNum($mDays) }} Hr</div>@endif
                                </td>
                                <td class="text-right num muted">
                                    @if($mStd2 > 0)
                                        {{ $fmtNum($mStd2) }} {{ $md['uom'] ?? '' }}
                                        <div class="sub-num">2 Hr</div>
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if($mStd2 <= 0)
                                        <span class="muted">-</span>
                                    @elseif($mGap < 0)
                                        <span class="bdg bdg-crit">KURANG {{ $fmtNum(abs($mGap)) }}</span>
                                    @elseif($mGap > 0)
                                        <span class="bdg bdg-good">LEBIH +{{ $fmtNum($mGap) }}</span>
                                    @else
                                        <span class="bdg bdg-neu">PAS</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    @endif
</body>
</html>