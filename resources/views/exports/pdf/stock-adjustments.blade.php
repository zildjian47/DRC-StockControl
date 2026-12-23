<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} · DRC Stock Control</title>
    @include('exports.pdf._styles')
    <style>
        table.data-tbl tr.grp-row td {
            background: #DBEAFE !important;
            color: #0F1E33;
            font-weight: bold;
            font-size: 7.8pt;
            border-top: 1px solid #94A3B8;
            border-bottom: 1px solid #94A3B8;
            padding: 4.5px 6px;
        }
        table.data-tbl tr.sub-row td {
            background: #F1F5F9 !important;
            color: #0F1E33;
            font-weight: bold;
            border-top: 1px solid #94A3B8;
            border-bottom: 1px solid #94A3B8;
        }
    </style>
</head>
<body>
    @php
        $isRecap = ($viewMode ?? 'history') === 'recap' && is_array($recap ?? null);
        $fmtNum  = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.');
    @endphp

    <div class="pdf-footer">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td>PT. Dian Raya Cipta · {{ $sourceLabel ?? 'Berita Acara Penyesuaian Stock' }}</td>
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
                    @if($isRecap)
                        Rekap daftar item aktif dikelompokkan per perusahaan (CUSTOMER, INTERNAL, SUPPLIER) berbasis transaksi terbaru pada periode laporan.
                    @else
                        Dokumen resmi pencatatan penyesuaian saldo stok fisik gudang (Stock Opname / Loss / Surplus / Found / Repair).
                    @endif
                </div>
            </td>
            <td class="meta-right">
                <div><strong>Dicetak:</strong> {{ $exportedAt }}</div>
                <div><strong>Oleh:</strong> {{ $exportedBy }}</div>
                @if($isRecap)
                    <div><strong>Ringkasan Item:</strong> {{ $recap['totals']['summary_text'] ?? '0 Item' }}</div>
                @else
                    <div><strong>Jumlah Transaksi:</strong> {{ $records->count() }} data</div>
                @endif
                @if(($stoCount ?? 0) > 0)
                    <div><strong>Rata-rata Akurasi STO:</strong> {{ $avgStoAccuracyLabel ?? '-' }} ({{ $stoCount }} {{ $isRecap ? 'item STO' : 'data STO' }})</div>
                @endif
            </td>
        </tr>
    </table>

    <div class="filter-box">
        <div><strong>Sumber Fitur:</strong> {{ $sourceLabel ?? 'Stock Adjustment' }}</div>
        <div><strong>Filter Aktif:</strong> {{ $filterSummary }}</div>
    </div>

    @if($isRecap)
        @php
            $recapGroups = $recap['groups'] ?? [];
            $gt          = $recap['totals'] ?? [];
            $isStoMode   = (bool) ($recap['is_sto_mode'] ?? false);
            $seqNo       = 1;
        @endphp

        <div class="sec-title">{{ $isStoMode ? 'Daftar Rekap Stock Opname per Perusahaan' : 'Daftar Rekap Stock Adjustment per Perusahaan' }}</div>
        <table class="data-tbl">
            <thead>
                <tr>
                    <th class="text-center" style="width:3%;">No</th>
                    <th style="width:10%;">Part No</th>
                    <th style="width:17%;">Part Name</th>
                    <th class="text-center" style="width:7%;">Tipe</th>
                    <th class="text-center" style="width:5%;">UOM</th>
                    <th class="text-center" style="width:10%;">{{ $isStoMode ? 'Status STO' : 'Status' }}</th>
                    <th class="text-center" style="width:9%;">Tgl &amp; Jam</th>
                    <th class="text-right" style="width:6.5%;">Sistem</th>
                    <th class="text-right" style="width:6.5%;">Aktual</th>
                    <th class="text-right" style="width:6.5%;">Selisih</th>
                    <th class="text-right" style="width:6.5%;">Akurasi</th>
                    <th style="width:13%;">Petugas &amp; Catatan</th>
                </tr>
            </thead>
            <tbody>
                @forelse($recapGroups as $grp)
                    <tr class="grp-row">
                        <td colspan="12">{{ $grp['header_label'] }}</td>
                    </tr>

                    @foreach($grp['rows'] as $row)
                        @php
                            $hasAdj = (bool) ($row['has_adjustment'] ?? false);
                            $diff   = $row['qty_diff'];
                            $stCls  = !$hasAdj
                                ? 'b-neu'
                                : match ($row['adjustment_type']) {
                                    'STOCK OPNAME'               => 'b-info',
                                    'LOSS'                       => 'b-crit',
                                    'SURPLUS', 'FOUND', 'REPAIR' => 'b-good',
                                    default                      => 'b-neu',
                                };
                        @endphp
                        <tr>
                            <td class="text-center num">{{ $seqNo++ }}</td>
                            <td class="num bold">{{ $row['part_no'] }}</td>
                            <td>{{ $row['part_name'] }}</td>
                            <td class="text-center">{{ $row['item_type'] }}</td>
                            <td class="text-center">{{ $row['uom'] }}</td>
                            <td class="text-center"><span class="badge {{ $stCls }}">{{ $row['status_label'] }}</span></td>
                            <td class="text-center num">{{ $row['datetime_excel'] }}</td>
                            <td class="text-right num">{{ $fmtNum($row['qty_system']) }}</td>
                            <td class="text-right num {{ $hasAdj ? 'bold' : 'muted' }}">
                                {{ $row['qty_actual'] !== null ? $fmtNum($row['qty_actual']) : '-' }}
                            </td>
                            <td class="text-right num {{ $hasAdj ? 'bold' : 'muted' }}"
                                style="color: {{ !$hasAdj ? '#64748B' : ($diff > 0 ? '#166534' : ($diff < 0 ? '#991B1B' : '#334155')) }};">
                                @if($diff !== null)
                                    {{ $diff > 0 ? '+' : '' }}{{ $fmtNum($diff) }}
                                @else
                                    -
                                @endif
                            </td>
                            <td class="text-right num {{ $row['accuracy_pct'] !== null ? 'bold' : 'muted' }}">
                                {{ $row['accuracy_label'] }}
                            </td>
                            <td>
                                @if($hasAdj)
                                    <div class="bold" style="font-size:7.2pt;">{{ $row['user_name'] }}</div>
                                    <div class="muted" style="font-size:7pt;">{{ $row['notes'] }}</div>
                                @else
                                    <span class="muted">-</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach

                    @php
                        $sub     = $grp['subtotal'];
                        $subDiff = $sub['net_diff'];
                    @endphp
                    <tr class="sub-row">
                        <td colspan="2">{{ $sub['label'] }}</td>
                        <td colspan="7">{{ $sub['summary_text'] }}</td>
                        <td class="text-right num"
                            style="color: {{ $subDiff === null ? '#64748B' : ($subDiff > 0 ? '#166534' : ($subDiff < 0 ? '#991B1B' : '#0F1E33')) }};">
                            @if($subDiff !== null)
                                {{ $subDiff > 0 ? '+' : '' }}{{ $fmtNum($subDiff) }}
                            @else
                                -
                            @endif
                        </td>
                        <td class="text-right num">{{ $sub['avg_accuracy_label'] }}</td>
                        <td></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="12" class="text-center muted" style="padding:14px;">
                            Tidak ada item aktif yang cocok dengan filter yang dipilih.
                        </td>
                    </tr>
                @endforelse

                @if(!empty($recapGroups))
                    @php $gtDiff = $gt['net_diff'] ?? null; @endphp
                    <tr class="total-row">
                        <td colspan="2">GRAND TOTAL</td>
                        <td colspan="7">{{ $gt['summary_text'] ?? '' }}</td>
                        <td class="text-right num"
                            style="color: {{ $gtDiff === null ? '#64748B' : ($gtDiff > 0 ? '#166534' : ($gtDiff < 0 ? '#991B1B' : '#0F1E33')) }};">
                            @if($gtDiff !== null)
                                {{ $gtDiff > 0 ? '+' : '' }}{{ $fmtNum($gtDiff) }}
                            @else
                                -
                            @endif
                        </td>
                        <td class="text-right num">{{ $gt['avg_accuracy_label'] ?? '-' }}</td>
                        <td></td>
                    </tr>
                @endif
            </tbody>
        </table>
    @else
        @if($byType->isNotEmpty())
            <div class="sec-title">Ringkasan per Kategori Penyesuaian</div>
            <table class="data-tbl" style="width:55%;">
                <thead>
                    <tr>
                        <th style="width:45%;">Kategori</th>
                        <th class="text-right" style="width:25%;">Jumlah Data</th>
                        <th class="text-right" style="width:30%;">Netto Selisih (+/-)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($byType as $row)
                        <tr>
                            <td class="bold">{{ $row['type'] }}</td>
                            <td class="text-right num">{{ $row['count'] }}</td>
                            <td class="text-right num bold" style="color: {{ $row['net_diff'] >= 0 ? '#166534' : '#991B1B' }};">
                                {{ $row['net_diff'] > 0 ? '+' : '' }}{{ $fmtNum($row['net_diff']) }}
                            </td>
                        </tr>
                    @endforeach
                    <tr class="total-row">
                        <td>TOTAL</td>
                        <td class="text-right num">{{ $records->count() }}</td>
                        <td class="text-right num">{{ $netDiffTotal > 0 ? '+' : '' }}{{ $fmtNum($netDiffTotal) }}</td>
                    </tr>
                </tbody>
            </table>
        @endif

        <div class="sec-title">Rincian Penyesuaian Stock</div>
        <table class="data-tbl">
            <thead>
                <tr>
                    <th class="text-center" style="width:3%;">No</th>
                    <th class="text-center" style="width:10%;">Tanggal &amp; Jam</th>
                    <th class="text-center" style="width:10%;">Kategori</th>
                    <th style="width:11%;">Part No</th>
                    <th style="width:18%;">Part Name</th>
                    <th class="text-right" style="width:7%;">Sistem</th>
                    <th class="text-right" style="width:7%;">Aktual</th>
                    <th class="text-right" style="width:7%;">Selisih</th>
                    <th class="text-center" style="width:5%;">UOM</th>
                    <th class="text-right" style="width:7%;">Akurasi</th>
                    <th style="width:15%;">Catatan &amp; Petugas</th>
                </tr>
            </thead>
            <tbody>
                @forelse($records as $idx => $r)
                    @php
                        $diff = (float) $r->qty_diff;
                        $catCls = match ($r->adjustment_type) {
                            'LOSS'                       => 'b-crit',
                            'SURPLUS', 'FOUND', 'REPAIR' => 'b-good',
                            'STOCK OPNAME'               => 'b-info',
                            default                      => 'b-neu',
                        };
                    @endphp
                    <tr>
                        <td class="text-center num">{{ $idx + 1 }}</td>
                        <td class="text-center num">{{ \Carbon\Carbon::parse($r->date_time)->format('Y-m-d H:i') }}</td>
                        <td class="text-center"><span class="badge {{ $catCls }}">{{ $r->adjustment_type }}</span></td>
                        <td class="num bold">{{ $r->item?->part_no ?: '-' }}</td>
                        <td>{{ $r->item?->part_name ?? '-' }}</td>
                        <td class="text-right num">{{ $fmtNum($r->qty_system) }}</td>
                        <td class="text-right num bold">{{ $fmtNum($r->qty_actual) }}</td>
                        <td class="text-right num bold" style="color: {{ $diff > 0 ? '#166534' : ($diff < 0 ? '#991B1B' : '#334155') }};">
                            {{ $diff > 0 ? '+' : '' }}{{ $fmtNum($diff) }}
                        </td>
                        <td class="text-center">{{ $r->item?->uom ?? '-' }}</td>
                        <td class="text-right num {{ $r->accuracy_pct !== null ? 'bold' : 'muted' }}">
                            {{ $r->accuracy_label }}
                        </td>
                        <td>
                            <div>{{ $r->notes ?: '-' }}</div>
                            <div class="muted" style="font-size:7pt;">PPIC: {{ $r->user?->name ?? '-' }}</div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="text-center muted" style="padding:14px;">
                            Tidak ada data penyesuaian stok untuk filter yang dipilih.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @endif

    {{-- BLOK TANDA TANGAN BERITA ACARA --}}
    <table class="sign-tbl">
        <tr>
            <td>
                <div>Dibuat Oleh (PPIC),</div>
                <div class="sign-space"></div>
                <div class="sign-line"></div>
                <div class="bold">{{ $exportedBy }}</div>
            </td>
            <td>
                <div>Diperiksa Oleh (Leader / Gudang),</div>
                <div class="sign-space"></div>
                <div class="sign-line"></div>
                <div class="muted">( ...................................... )</div>
            </td>
            <td>
                <div>Disetujui Oleh (Manager),</div>
                <div class="sign-space"></div>
                <div class="sign-line"></div>
                <div class="muted">( ...................................... )</div>
            </td>
        </tr>
    </table>
</body>
</html>