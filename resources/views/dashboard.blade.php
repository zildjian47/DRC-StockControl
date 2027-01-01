<x-app-layout>
    @php
        $veryLow07Count = isset($veryLowItems07)
            ? (int) $veryLowItems07
            : $dashboardItems->filter(fn (array $r) => in_array($r['status_07'] ?? '', ['EMPTY STOCK', 'VERY LOW'], true))->count();
        $low07Count = isset($lowStockItems07)
            ? (int) $lowStockItems07
            : $dashboardItems->filter(fn (array $r) => ($r['status_07'] ?? '') === 'LOW STOCK')->count();

        $waSummaryMeta = [
            'date_label'     => \Carbon\Carbon::now()->translatedFormat('l, d F Y'),
            'very_low_count' => $veryLow07Count,
            'low_count'      => $low07Count,
            'running_lots'   => (int) $runningLots,
            'delay_count'    => (int) $delayCount,
        ];
    @endphp

    <x-slot name="header">
        <x-page-header title="Dashboard Produksi"
                       subtitle="{{ $waSummaryMeta['date_label'] }}">
            <x-slot name="actions">
                <span class="btn-group"
                      x-data="{ waCopied: false, waTimer: null }"
                      @wa-summary-copied.window="waCopied = true; clearTimeout(waTimer); waTimer = setTimeout(() => waCopied = false, 2500)">
                    <button type="button"
                            class="btn"
                            :class="waCopied ? 'btn-primary' : ''"
                            @click="$dispatch('copy-wa-summary')"
                            title="Salin ringkasan Stock 07:00 siap tempel ke WhatsApp">
                        <x-icon name="copy" x-show="!waCopied" />
                        <x-icon name="check" x-show="waCopied" x-cloak />
                        <span x-text="waCopied ? 'Tersalin' : 'Salin WA 07:00'"></span>
                    </button>
                    <a href="{{ route('exports.stock', ['format' => 'xlsx', 'snapshot_mode' => '07', 'source' => 'dashboard_stock_07']) }}"
                       class="btn"
                       title="Export seluruh posisi Stock 07:00 ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Excel 07:00</span>
                    </a>
                    <a href="{{ route('exports.stock', ['format' => 'pdf', 'snapshot_mode' => '07', 'source' => 'dashboard_stock_07']) }}"
                       class="btn"
                       title="Export seluruh posisi Stock 07:00 ke PDF">
                        <x-icon name="file-text" />
                        <span>PDF 07:00</span>
                    </a>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    {{-- 1. KPI UTAMA --}}
    <div class="kpis kpis-4">
        <div class="kpi">
            <div class="kpi-l">Output Hari Ini</div>
            <div class="kpi-v">{{ number_format($outputToday, 0, ',', '.') }}<small>unit</small></div>
            <div class="kpi-s">Hasil scan produksi hari ini</div>
        </div>
        <div class="kpi">
            <div class="kpi-l">Stock Tersedia</div>
            <div class="kpi-v">{{ number_format($totalStock, 0, ',', '.') }}</div>
            <div class="kpi-s">Total saldo seluruh part aktif</div>
        </div>
        <div class="kpi">
            <div class="kpi-l">Inbound Hari Ini</div>
            <div class="kpi-v">{{ $inboundToday }}<small>data scan</small></div>
            <div class="kpi-s">
                <span class="pill pill-good">TERCATAT DI SISTEM</span>
            </div>
        </div>
        <div class="kpi">
            <div class="kpi-l">Delay Delivery</div>
            <div class="kpi-v">{{ $delayCount }}<small>log hari ini</small></div>
            <div class="kpi-s">
                <span class="pill {{ $delayCount > 0 ? 'pill-crit' : 'pill-good' }}">
                    {{ $delayCount > 0 ? 'PERLU TINDAK LANJUT' : 'TIDAK ADA KENDALA' }}
                </span>
            </div>
        </div>
    </div>

    {{-- TAB HALAMAN --}}
    <div x-data="{
            tab: ['ringkasan', 'stok', 'delay', 'aktivitas'].includes(location.hash.slice(1)) ? location.hash.slice(1) : 'ringkasan',
            setTab(t) {
                this.tab = t;
                history.replaceState(null, '', '#' + t);
                if (t === 'aktivitas') {
                    this.$dispatch('activity-recap-open');
                }
            }
         }"
         @hashchange.window="if (['ringkasan', 'stok', 'delay', 'aktivitas'].includes(location.hash.slice(1))) { tab = location.hash.slice(1); if (tab === 'aktivitas') $dispatch('activity-recap-open'); }"
         class="space-y-[18px]">

        <div class="ptabs" role="tablist" aria-label="Bagian dashboard">
            <button type="button" role="tab" id="tab-ringkasan" aria-controls="pane-ringkasan"
                    :aria-selected="tab === 'ringkasan'" @click="setTab('ringkasan')">
                Ringkasan
            </button>
            <button type="button" role="tab" id="tab-stok" aria-controls="pane-stok"
                    :aria-selected="tab === 'stok'" @click="setTab('stok')">
                Stock
                @if($veryLowItems > 0)<span class="ptab-n num">{{ $veryLowItems }}</span>@endif
            </button>
            <button type="button" role="tab" id="tab-delay" aria-controls="pane-delay"
                    :aria-selected="tab === 'delay'" @click="setTab('delay')">
                Delay Delivery
                @if($delayCount > 0)<span class="ptab-n num">{{ $delayCount }}</span>@endif
            </button>
            <button type="button" role="tab" id="tab-aktivitas" aria-controls="pane-aktivitas"
                    :aria-selected="tab === 'aktivitas'" @click="setTab('aktivitas')">
                Rekap Aktivitas
            </button>
        </div>

        {{-- TAB 1: RINGKASAN --}}
        <div id="pane-ringkasan" role="tabpanel" aria-labelledby="tab-ringkasan"
             x-show="tab === 'ringkasan'" class="space-y-[18px]">

            {{-- 2. OUTPUT 7 HARI TERAKHIR & PERLU TINDAKAN --}}
            <div class="grid grid-cols-1 xl:grid-cols-3 gap-[18px] items-stretch">
                <section class="panel xl:col-span-2 flex flex-col">
                    <div class="panel-head" style="position: static;">
                        <h3 class="panel-title">Output Produksi 7 Hari Terakhir</h3>
                    </div>
                    <div class="panel-body flex-1 flex flex-col justify-between">
                        @php
                            $series = collect(range(6, 0))->map(function ($i) use ($outByDay) {
                                $d = \Carbon\Carbon::today()->subDays($i);
                                return ['label' => $d->translatedFormat('D d'), 'v' => (float) ($outByDay[$d->toDateString()] ?? 0)];
                            });
                            $rawMaxProd  = (float) $series->max('v');
                            $intOnlyProd = ($rawMaxProd <= 0 || $rawMaxProd >= 4);
                            $targetProd  = $rawMaxProd > 0 ? ($rawMaxProd * 1.08) : 10.0;
                            $mantissas   = [1.0, 2.0, 2.5, 5.0];
                            $tickCounts  = [4, 5];
                            $expBase     = (int) floor(log10(max($targetProd / 5.0, 1e-6)));
                            $bestAxis    = null;

                            for ($e = $expBase - 1; $e <= $expBase + 2; $e++) {
                                $mag = pow(10, $e);
                                foreach ($mantissas as $m) {
                                    $stepVal = round($m * $mag, 8);
                                    if ($stepVal <= 0) {
                                        continue;
                                    }
                                    if ($intOnlyProd && ($stepVal < 1 || abs($stepVal - round($stepVal)) > 1e-9)) {
                                        continue;
                                    }
                                    foreach ($tickCounts as $cnt) {
                                        $candMax = round($stepVal * $cnt, 8);
                                        if ($candMax + 1e-9 < $targetProd) {
                                            continue;
                                        }
                                        $isHalf = abs($m - 2.5) < 1e-9 ? 1 : 0;
                                        if (
                                            $bestAxis === null
                                            || $candMax < $bestAxis['max'] - 1e-9
                                            || (abs($candMax - $bestAxis['max']) <= 1e-9 && $isHalf < $bestAxis['is_half'])
                                        ) {
                                            $bestAxis = ['max' => $candMax, 'step' => $stepVal, 'count' => $cnt, 'is_half' => $isHalf];
                                        }
                                    }
                                }
                            }

                            $max    = $bestAxis ? (float) $bestAxis['max'] : max(4.0, ceil($targetProd / 4) * 4);
                            $yStep  = $bestAxis ? (float) $bestAxis['step'] : ($max / 4);
                            $yCount = $bestAxis ? (int) $bestAxis['count'] : 4;
                            $yTicks = [];
                            for ($ti = 0; $ti <= $yCount; $ti++) {
                                $yTicks[] = round($yStep * $ti, 8);
                            }
                            $fmtProdTick = static function (float $v): string {
                                if (abs($v - round($v)) < 1e-6) {
                                    return number_format($v, 0, ',', '.');
                                }
                                return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
                            };
                            $maxTickLen = strlen($fmtProdTick($max));
                            $W = 560; $H = 225; $L = max(46, 14 + $maxTickLen * 7); $R = 12; $T = 20; $B = 28; $step = ($W - $L - $R) / 7; $bw = 36;
                        @endphp
                        <svg viewBox="0 0 {{ $W }} {{ $H }}" class="w-full h-auto min-h-[210px] sm:min-h-[250px]" role="img" aria-label="Output produksi 7 hari terakhir">
                            @foreach ($yTicks as $ti => $tv)
                                @php $y = $T + ($H - $T - $B) * (1 - ($ti / $yCount)); @endphp
                                <line x1="{{ $L }}" x2="{{ $W - $R }}" y1="{{ $y }}" y2="{{ $y }}" stroke="var(--line)" stroke-width="1"/>
                                <text x="{{ $L - 8 }}" y="{{ $y + 4 }}" text-anchor="end" fill="var(--mut)" font-size="11" font-family="Inter, sans-serif">{{ $fmtProdTick($tv) }}</text>
                            @endforeach
                            @foreach ($series as $i => $s)
                                @php
                                    $h = $s['v'] > 0 ? (($H - $T - $B) * $s['v'] / $max) : 0;
                                    $x = $L + $step * $i + ($step - $bw) / 2;
                                @endphp
                                @if($s['v'] > 0 && $h > 0)
                                    <rect x="{{ $x }}" y="{{ $H - $B - $h }}" width="{{ $bw }}" height="{{ $h }}" rx="2" fill="var(--c1)" @if($i === 6) opacity=".6" @endif>
                                        <title>{{ $s['label'] }}: {{ number_format($s['v'], 0, ',', '.') }}</title>
                                    </rect>
                                    <text x="{{ $x + $bw / 2 }}" y="{{ $H - $B - $h - 5 }}" text-anchor="middle" fill="var(--ink2)" font-size="11" font-weight="600" font-family="Inter, sans-serif">{{ number_format($s['v'], 0, ',', '.') }}</text>
                                @else
                                    <text x="{{ $x + $bw / 2 }}" y="{{ $H - $B - 6 }}" text-anchor="middle" fill="var(--mut)" font-size="10.5" font-family="Inter, sans-serif">0</text>
                                @endif
                                <text x="{{ $x + $bw / 2 }}" y="{{ $H - 8 }}" text-anchor="middle" fill="var(--mut)" font-size="11" font-family="Inter, sans-serif">{{ $s['label'] }}</text>
                            @endforeach
                        </svg>
                        <p class="hint mt-2">Batang terakhir merupakan akumulasi output hari ini.</p>
                    </div>
                </section>

                <section class="panel flex flex-col">
                    <div class="panel-head" style="position: static;">
                        <h3 class="panel-title">Perlu Tindakan</h3>
                    </div>
                    <div class="panel-body flex-1 flex flex-col justify-between gap-4">
                        <div class="divide-y divide-slate-200 border-b border-slate-200 text-[13px]">
                            <div class="flex items-center justify-between py-3.5 first:pt-1">
                                <div>
                                    <div class="font-semibold text-slate-900">Stock Kritis</div>
                                    <div class="text-xs text-slate-500 mt-0.5">Ketahanan stock kurang dari 1 hari</div>
                                </div>
                                <span class="pill {{ $veryLowItems > 0 ? 'pill-crit' : 'pill-good' }} num">{{ $veryLowItems }}</span>
                            </div>
                            <div class="flex items-center justify-between py-3.5">
                                <div>
                                    <div class="font-semibold text-slate-900">Stock Rendah</div>
                                    <div class="text-xs text-slate-500 mt-0.5">Di bawah Std Day 2</div>
                                </div>
                                <span class="pill {{ $lowStockItems > 0 ? 'pill-warn' : 'pill-good' }} num">{{ $lowStockItems }}</span>
                            </div>
                            <div class="flex items-center justify-between py-3.5">
                                <div>
                                    <div class="font-semibold text-slate-900">Delay Delivery Hari Ini</div>
                                    <div class="text-xs text-slate-500 mt-0.5">Kendala pengiriman hari ini</div>
                                </div>
                                <span class="pill {{ $delayCount ? 'pill-crit' : 'pill-good' }} num">{{ $delayCount }}</span>
                            </div>
                            <div class="flex items-center justify-between py-3.5">
                                <div>
                                    <div class="font-semibold text-slate-900">Lot Aktif</div>
                                    <div class="text-xs text-slate-500 mt-0.5">WIP ON PROGRESS</div>
                                </div>
                                <span class="pill pill-info num">{{ $runningLots }}</span>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <a href="{{ route('inventory_stocks.index') }}" class="btn btn-sm flex-1">Inventory Stock</a>
                            <a href="{{ route('problem_delays.index') }}" class="btn btn-sm flex-1">Delay Delivery</a>
                        </div>
                    </div>
                </section>
            </div>

            {{-- 3. LOT AKTIF (LIVE WIP) --}}
            <section class="panel">
                <div class="panel-head" style="position: static;">
                    <div class="panel-title">
                        <span>Lot Aktif</span>
                        <span class="count-chip"><span>{{ $activeLots->count() }}</span><span>LOT</span></span>
                    </div>
                    <a href="{{ route('lot_tracers.index') }}" class="btn btn-sm btn-primary">
                        <x-icon name="route" />
                        <span>Lot Tracer</span>
                    </a>
                </div>
                <div class="tbl-wrap tbl-no-freeze">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th class="w-[12%]">Lot</th>
                                <th class="w-[30%]">Produk</th>
                                <th class="w-[18%]">Proses</th>
                                <th class="w-[18%]">Progres Produksi</th>
                                <th class="num w-[12%]">Act FG / WIP</th>
                                <th class="w-[10%] text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($activeLots as $lot)
                                @php
                                    $pct = $lot->target_qty_estimasi > 0
                                        ? min(100, round(($lot->actual_qty_prod / $lot->target_qty_estimasi) * 100))
                                        : 0;
                                    $uOut = $lot->targetItem?->uom ?? 'PCS';
                                @endphp
                                <tr>
                                    <td class="num font-semibold text-accent">{{ $lot->lot_number }}</td>
                                    <td class="font-medium text-slate-900">{{ $lot->targetItem?->part_name ?? '-' }}</td>
                                    <td class="text-slate-600 text-xs">{{ $lot->process?->process_name ?? '-' }}</td>
                                    <td>
                                        <div class="inline-flex items-center gap-2.5" style="width: 164px;">
                                            <span class="track"><i style="width:{{ $pct }}%"></i></span>
                                            <span class="num text-xs font-semibold text-slate-700" style="width: 34px; text-align: right; flex: 0 0 34px;">{{ $pct }}%</span>
                                        </div>
                                    </td>
                                    <td class="num text-xs whitespace-nowrap">
                                        <b class="text-emerald-700">{{ floatval($lot->act_fg) }} {{ $uOut }}</b> / <b class="text-amber-700">WIP {{ floatval($lot->qty_wip) }} {{ $uOut }}</b>
                                    </td>
                                    <td class="text-center">
                                        @if($lot->status_lot === 'ON PROGRESS')
                                            <span class="pill pill-good">ON PROGRESS</span>
                                        @else
                                            <span class="pill pill-neu">FINISH</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6"><div class="empty">Belum ada Lot yang berjalan.</div></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        {{-- TAB 2: STOCK --}}
        <div id="pane-stok" role="tabpanel" aria-labelledby="tab-stok"
             x-show="tab === 'stok'" x-cloak class="space-y-[18px]">

            {{-- 4. PRIORITAS STOCK --}}
            <section class="panel"
                     x-data="morningPriorityTable({{ Js::from($dashboardItems) }}, {{ Js::from($allCompaniesList) }}, {{ Js::from(route('exports.stock')) }}, {{ Js::from($waSummaryMeta) }})"
                     @copy-wa-summary.window="copyWaSummary()">
                <div class="panel-head" style="position: static;">
                    <div class="panel-title">
                        <span>Prioritas Stock</span>
                        <span class="count-chip"><span x-text="priorityRows.length"></span><span>ITEM</span></span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                        <input type="text" x-model="q"
                               placeholder="Cari Part No / Part Name..."
                               class="h-8 text-xs px-2.5 w-full sm:w-44">

                        <select x-model="fGroup" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                            <option value="TARGET_PROD">FG + FG/KOMPONEN</option>
                            <option value="MATERIAL">Material (RM + KOMPONEN + FG/KOMPONEN)</option>
                            <option value="FG">FG</option>
                            <option value="FG/KOMPONEN">FG/KOMPONEN</option>
                            <option value="KOMPONEN">KOMPONEN</option>
                            <option value="RM">RM</option>
                            <option value="TRANSIT">TRANSIT</option>
                            <option value="ALL">Semua Tipe</option>
                        </select>

                        <select x-model="fCompany" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                            <option value="">Semua Perusahaan</option>
                            @foreach($allCompaniesList as $c)
                                <option value="{{ $c['id'] }}">{{ $c['code'] }} — {{ $c['name'] }}</option>
                            @endforeach
                        </select>

                        <button type="button"
                                x-show="q || fGroup !== 'TARGET_PROD' || fCompany !== ''" x-cloak
                                @click="q=''; fGroup='TARGET_PROD'; fCompany=''"
                                class="btn btn-sm">
                            Reset
                        </button>

                        <span class="btn-group">
                            <button type="button" class="btn btn-sm"
                                    :class="waCopied ? 'btn-primary' : ''"
                                    @click="copyWaSummary()"
                                    title="Salin ringkasan Prioritas Stock 07:00 sesuai filter aktif untuk WhatsApp">
                                <x-icon name="copy" x-show="!waCopied" />
                                <x-icon name="check" x-show="waCopied" x-cloak />
                                <span x-text="waCopied ? 'Tersalin' : 'Salin WA'"></span>
                            </button>
                            <button type="button" class="btn btn-sm" @click="exportPriority('xlsx')"
                                    title="Export Prioritas Stock 07:00 sesuai filter aktif ke Excel (.xlsx)">
                                <x-icon name="download" />
                                <span>Excel</span>
                            </button>
                            <button type="button" class="btn btn-sm" @click="exportPriority('pdf')"
                                    title="Export Prioritas Stock 07:00 sesuai filter aktif ke PDF">
                                <x-icon name="file-text" />
                                <span>PDF</span>
                            </button>
                        </span>
                    </div>
                </div>

                {{-- Fallback manual jika browser membatasi salin clipboard otomatis --}}
                <div x-show="waFallbackText !== ''" x-cloak class="px-4 py-3 bg-slate-50 border-b border-slate-200 space-y-2">
                    <div class="flex items-center justify-between gap-2 text-xs">
                        <span class="font-semibold text-slate-700">Browser membatasi salin otomatis. Tekan Ctrl+C untuk menyalin ringkasan WhatsApp di bawah:</span>
                        <button type="button" class="act-btn flex-none" @click="waFallbackText = ''"
                                title="Tutup pratinjau WhatsApp" aria-label="Tutup pratinjau WhatsApp">
                            <x-icon name="x" />
                        </button>
                    </div>
                    <textarea x-ref="waFallbackArea" readonly rows="7"
                              class="w-full text-xs font-mono p-2.5 rounded border border-slate-300 bg-white text-slate-800"
                              x-model="waFallbackText"
                              @focus="$el.select()"></textarea>
                </div>

                <div class="tbl-wrap tbl-no-freeze" style="max-height: 540px;">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th class="w-[6%] text-center">Prioritas</th>
                                <th class="w-[27%]">Part No &amp; Part Name</th>
                                <th class="w-[10%] text-center">Tipe</th>
                                <th class="w-[13%]">Perusahaan</th>
                                <th class="num w-[11%]">Std 1 / Std 2</th>
                                <th class="num w-[10%]">Stock 07:00</th>
                                <th class="num w-[10%]">Stock Saat Ini</th>
                                <th class="num w-[6%]">WIP</th>
                                <th class="w-[7%] text-center">Status 07:00</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="(row, idx) in priorityRows" :key="row.id">
                                <tr>
                                    <td class="text-center num font-bold text-slate-700" x-text="'#' + (idx + 1)"></td>
                                    <td>
                                        <div class="flex items-center justify-between gap-2">
                                            <div class="min-w-0">
                                                <div class="num text-xs font-bold text-accent" x-text="row.part_no"></div>
                                                <div class="font-semibold text-slate-900 truncate" x-text="row.part_name"></div>
                                            </div>
                                            <button type="button" class="act-btn flex-none" title="Informasi Item"
                                                    @click="$dispatch('open-material-info', { id: row.id, part_no: row.part_no, part_name: row.part_name })">
                                                <x-icon name="info" />
                                            </button>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <span class="ty" :class="tyClass(row.type)" x-text="row.type"></span>
                                    </td>
                                    <td>
                                        <div class="font-bold text-xs text-accent" x-text="row.company_code"></div>
                                        <span class="pill mt-0.5"
                                              :class="row.company_type === 'CUSTOMER' ? 'pill-good' : (row.company_type === 'INTERNAL' ? 'pill-warn' : 'pill-info')"
                                              x-text="row.company_type"></span>
                                    </td>
                                    <td class="num text-xs text-slate-600">
                                        <span class="font-semibold text-slate-800" x-text="row.std_day_1"></span>
                                        <span class="text-slate-400">/</span>
                                        <span x-text="row.std_day_2 + ' ' + row.uom"></span>
                                    </td>
                                    <td class="num whitespace-nowrap">
                                        <span class="text-[13.5px] font-bold"
                                              :class="row.stock_07 <= 0 ? 'text-rose-700' : (row.status_07 === 'VERY LOW' ? 'text-rose-600' : 'text-amber-700')"
                                              x-text="row.stock_07"></span>
                                        <span class="text-[11px] text-slate-500" x-text="row.uom"></span>
                                        <div class="text-[10.5px] text-slate-400" x-text="row.ratio_07 + ' Hr'"></div>
                                    </td>
                                    <td class="num whitespace-nowrap">
                                        <span class="font-bold text-slate-900" x-text="row.current_stock"></span>
                                        <span class="text-[11px] text-slate-500" x-text="row.uom"></span>
                                    </td>
                                    <td class="num whitespace-nowrap">
                                        <span class="font-semibold"
                                              :class="row.wip_active > 0 ? 'text-amber-700' : 'text-slate-400'"
                                              x-text="row.wip_active + ' ' + row.uom"></span>
                                    </td>
                                    <td class="text-center">
                                        <span class="pill" :class="pillClass(row.status_07)" x-text="row.status_07"></span>
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="priorityRows.length === 0">
                                <td colspan="9">
                                    <div class="empty">Tidak ada item berstatus Empty, Very Low, atau Low Stock pada filter ini.</div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- 5. DETAIL STOCK (KESIAPAN PRODUK — PER ITEM & POTENSI SIAP KIRIM) --}}
            <section class="panel"
                     x-data="dashboardStockVerticalChart({{ Js::from($dashboardItems) }}, {{ Js::from($allCompaniesList) }}, {{ Js::from($sharedMaterialsList) }}, '{{ $defaultStockCompanyId }}', {{ Js::from(route('exports.stock')) }})">
                <div class="panel-head" style="position: static;">
                    <div class="panel-title">
                        <span>Detail Stock (Kesiapan Produk)</span>
                        <span class="count-chip"><span x-text="chartItems.length"></span><span>ITEM</span></span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                        {{-- Switch 1: Bentuk Grafik --}}
                        <span class="btn-group" role="group" aria-label="Bentuk grafik">
                            <button type="button" class="btn btn-sm"
                                    :class="chartView === 'grouped' ? 'btn-primary' : ''"
                                    @click="chartView = 'grouped'; refreshChartData()">
                                <span>Per Item</span>
                            </button>
                            <button type="button" class="btn btn-sm"
                                    :class="chartView === 'stacked' ? 'btn-primary' : ''"
                                    @click="chartView = 'stacked'; refreshChartData()">
                                <span>Potensi</span>
                            </button>
                        </span>

                        {{-- Switch 2: Waktu Data --}}
                        <span class="btn-group" role="group" aria-label="Waktu data">
                            <button type="button" class="btn btn-sm"
                                    :class="snapshotMode === 'now' ? 'btn-primary' : ''"
                                    @click="snapshotMode = 'now'; refreshChartData()">
                                <span>Live</span>
                            </button>
                            <button type="button" class="btn btn-sm"
                                    :class="snapshotMode === '07' ? 'btn-primary' : ''"
                                    @click="snapshotMode = '07'; refreshChartData()">
                                <span>07:00</span>
                            </button>
                        </span>

                        <select x-ref="stockCompanySelect" x-model="fCompany" @change="page = 1; refreshChartData()"
                                class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Perusahaan">
                            <option value="">Semua Perusahaan</option>
                            <template x-for="c in availableCompanies" :key="'sc-' + c.id">
                                <option :value="String(c.id)"
                                        :selected="String(c.id) === String(fCompany)"
                                        x-text="c.code + ' — ' + c.name"></option>
                            </template>
                        </select>

                        <select x-model="fCategory" @change="onCategoryChange()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Tipe Produk">
                            <option value="FG_FGK">FG + FG/KOMPONEN</option>
                            <option value="FG">FG</option>
                            <option value="FG/KOMPONEN">FG/KOMPONEN</option>
                            <option value="KOMPONEN">KOMPONEN (BOM)</option>
                            <option value="ALL_PROD">Semua Produk</option>
                        </select>

                        <select x-model="fSharedMat" @change="onSharedMatChange()"
                                class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Material Pembentuk">
                            <option value="">Semua Item</option>
                            @foreach($sharedMaterialsList as $sm)
                                <option value="{{ $sm['id'] }}">{{ $sm['label'] }}</option>
                            @endforeach
                        </select>

                        <button type="button"
                                x-show="fCompany !== effectiveDefaultCompanyId || fCategory !== 'FG_FGK' || fSharedMat !== '' || snapshotMode !== 'now' || chartView !== 'grouped' || scaleMode !== 'qty' || fShortOnly" x-cloak
                                @click="resetStockChart()"
                                class="btn btn-sm">
                            Reset
                        </button>

                        <span class="btn-group">
                            <button type="button" class="btn btn-sm" @click="exportChart('xlsx')"
                                    title="Export Detail Stock sesuai filter aktif ke Excel (.xlsx)">
                                <x-icon name="download" />
                                <span>Excel</span>
                            </button>
                            <button type="button" class="btn btn-sm" @click="exportChart('pdf')"
                                    title="Export Detail Stock beserta Grafik ke PDF">
                                <x-icon name="file-text" />
                                <span>PDF</span>
                            </button>
                        </span>
                    </div>
                </div>

                <div class="panel-body space-y-3">
                    {{-- Bar Legenda + Filter Kurang & Skala Qty / Hari --}}
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center text-xs font-medium text-slate-600" style="gap: 8px 20px;">
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-mat"></i>Material</span>
                            <span class="inline-flex items-center gap-1.5" x-show="chartView === 'grouped'"><i class="dsw dsw-short"></i>Material kurang</span>
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-wip"></i>WIP</span>
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg"></i>Stock FG</span>
                            <span class="inline-flex items-center gap-2" x-show="chartView === 'grouped'"><i class="dsw dsw-tgt"></i>Target 2 Hari</span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <span class="btn-group" role="group" aria-label="Filter status target">
                                <button type="button" class="btn btn-sm"
                                        :class="!fShortOnly ? 'btn-primary' : ''"
                                        @click="fShortOnly = false; page = 1; refreshChartData()">
                                    <span>Semua</span>
                                </button>
                                <button type="button" class="btn btn-sm"
                                        :class="fShortOnly ? 'btn-primary' : ''"
                                        title="Hanya tampilkan produk atau material di bawah Target 2 Hari"
                                        @click="fShortOnly = true; page = 1; refreshChartData()">
                                    <span>Kurang</span>
                                </button>
                            </span>

                            <span class="btn-group" role="group" aria-label="Skala sumbu grafik">
                                <button type="button" class="btn btn-sm"
                                        :class="scaleMode === 'qty' ? 'btn-primary' : ''"
                                        @click="scaleMode = 'qty'; page = 1; refreshChartData()">
                                    <span>Qty</span>
                                </button>
                                <button type="button" class="btn btn-sm"
                                        :class="scaleMode === 'days' ? 'btn-primary' : ''"
                                        title="Setarakan satuan ke Hari Ketahanan (Stock dibagi Std Day 1)"
                                        @click="scaleMode = 'days'; page = 1; refreshChartData()">
                                    <span>Hari</span>
                                </button>
                            </span>
                        </div>
                    </div>

                    {{-- Ringkasan item terpilih (2 kolom kiri-kanan dengan lebar kolom tabel terkunci) --}}
                    <template x-if="hoveredItem">
                        <div class="rounded border border-slate-200 bg-slate-50 px-3.5 py-3 text-xs space-y-2.5">
                            {{-- Baris 1: identitas dan status sejajar langsung di samping SHARED RM --}}
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="ty" :class="tyClass(hoveredItem.type)" x-text="hoveredItem.type"></span>
                                <span class="num font-semibold text-accent"
                                      x-show="hoveredItem.part_no && hoveredItem.part_no !== '-'"
                                      x-text="hoveredItem.part_no"></span>
                                <span class="font-bold text-slate-900" x-text="hoveredItem.part_name"></span>
                                <span class="bdg bdg-neu" x-text="hoveredItem.company_code"></span>
                                <span class="bdg bdg-info" x-show="hoveredItem.has_shared_input"
                                      title="Salah satu bahan baku dipakai bersama beberapa part">SHARED RM</span>
                                <span class="bdg" :class="statusBdgClass(hoveredItem)" x-text="statusBadgeText(hoveredItem)"></span>
                            </div>

                            {{-- Mode Produk: 2 Kolom Kiri-Kanan --}}
                            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 pt-2.5 border-t border-slate-200">
                                {{-- Kolom Kiri: Kesiapan Produk (table-layout: fixed agar kolom tidak bergeser) --}}
                                <div class="rounded border border-slate-200 bg-white px-3 py-2.5 overflow-x-auto">
                                    <div class="mb-2">
                                        <span class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Kesiapan Produk</span>
                                    </div>
                                    <table class="w-full text-xs num" style="border-collapse: collapse; table-layout: fixed; min-width: 390px;">
                                        <colgroup>
                                            <col style="width: 13%;">
                                            <col style="width: 19%;">
                                            <col style="width: 16%;">
                                            <col style="width: 19%;">
                                            <col style="width: 17%;">
                                            <col style="width: 16%;">
                                        </colgroup>
                                        <thead>
                                            <tr class="text-[11px] font-medium text-slate-500 border-b border-slate-100">
                                                <th class="text-left pb-1.5 pr-2 font-medium">Satuan</th>
                                                <th class="text-right pb-1.5 px-2 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1.5"><i class="dsw dsw-mat"></i>Material</span>
                                                </th>
                                                <th class="text-right pb-1.5 px-2 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1.5"><i class="dsw dsw-wip"></i>WIP</span>
                                                </th>
                                                <th class="text-right pb-1.5 px-2 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1.5"><i class="dsw dsw-fg"></i>Stock FG</span>
                                                </th>
                                                <th class="text-right pb-1.5 px-2.5 font-semibold text-slate-700 border-l border-slate-200 whitespace-nowrap">Potensi</th>
                                                <th class="text-right pb-1.5 pl-2 font-medium whitespace-nowrap">Target</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr class="border-b border-slate-100">
                                                <td class="py-1.5 pr-2 font-sans font-semibold text-slate-500" x-text="hoveredItem.uom"></td>
                                                <td class="py-1.5 px-2 text-right font-bold text-slate-900" x-text="activeMatPot(hoveredItem)"></td>
                                                <td class="py-1.5 px-2 text-right font-bold text-slate-900" x-text="activeWip(hoveredItem)"></td>
                                                <td class="py-1.5 px-2 text-right font-bold text-accent" x-text="activeStock(hoveredItem)"></td>
                                                <td class="py-1.5 px-2.5 text-right font-bold text-slate-900 border-l border-slate-200" x-text="totalPipeline(hoveredItem)"></td>
                                                <td class="py-1.5 pl-2 text-right font-semibold text-slate-700" x-text="hoveredItem.std_day_2 > 0 ? hoveredItem.std_day_2 : '-'"></td>
                                            </tr>
                                            <tr>
                                                <td class="pt-1.5 pr-2 font-sans font-semibold text-slate-500">Hari</td>
                                                <td class="pt-1.5 px-2 text-right text-slate-600" x-text="fmtDays(activeMatPot(hoveredItem), hoveredItem.std_day_1)"></td>
                                                <td class="pt-1.5 px-2 text-right text-slate-600" x-text="fmtDays(activeWip(hoveredItem), hoveredItem.std_day_1)"></td>
                                                <td class="pt-1.5 px-2 text-right text-slate-600" x-text="fmtDays(activeStock(hoveredItem), hoveredItem.std_day_1)"></td>
                                                <td class="pt-1.5 px-2.5 text-right font-semibold text-slate-800 border-l border-slate-200" x-text="fmtDays(totalPipeline(hoveredItem), hoveredItem.std_day_1)"></td>
                                                <td class="pt-1.5 pl-2 text-right text-slate-600" x-text="hoveredItem.std_day_2 > 0 ? '2 Hr' : '-'"></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>

                                {{-- Kolom Kanan: Material Real Stock (table-layout: fixed agar kolom selalu konsisten) --}}
                                <div class="rounded border border-slate-200 bg-white px-3 py-2.5 overflow-x-auto">
                                    <div class="mb-2">
                                        <span class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Material Pembentuk Langsung</span>
                                    </div>
                                    <table class="w-full text-xs" style="border-collapse: collapse; table-layout: fixed; min-width: 410px;"
                                           x-show="hoveredItem.materials_detail && hoveredItem.materials_detail.length > 0">
                                        <colgroup>
                                            <col style="width: 38%;">
                                            <col style="width: 20%;">
                                            <col style="width: 21%;">
                                            <col style="width: 21%;">
                                        </colgroup>
                                        <thead>
                                            <tr class="text-[11px] font-medium text-slate-500 border-b border-slate-100">
                                                <th class="text-left pb-1.5 pr-2 font-medium">Nama Material</th>
                                                <th class="text-right pb-1.5 px-2.5 font-medium whitespace-nowrap">Stock</th>
                                                <th class="text-right pb-1.5 px-2.5 font-medium border-l border-slate-200 whitespace-nowrap">Target</th>
                                                <th class="text-right pb-1.5 pl-2.5 font-medium whitespace-nowrap">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-slate-100">
                                            <template x-for="mb in materialBarsFor(hoveredItem)" :key="'mrow-' + hoveredItem.id + '-' + mb.id">
                                                <tr :title="mb.tooltip">
                                                    <td class="py-1.5 pr-2 align-middle">
                                                        <div class="flex items-center gap-1.5 min-w-0">
                                                            <i class="dsw" :class="mb.isShort ? 'dsw-short' : 'dsw-mat'"></i>
                                                            <span class="font-semibold text-slate-800 truncate" x-text="mb.partName"></span>
                                                            <span class="bdg bdg-info bdg-sm flex-none" x-show="mb.isShared">SHARED</span>
                                                        </div>
                                                    </td>
                                                    <td class="py-1.5 px-2.5 text-right num whitespace-nowrap align-middle">
                                                        <div class="font-bold leading-tight"
                                                             :class="mb.isShort ? 'text-rose-700' : 'text-slate-900'"
                                                             x-text="mb.realStock + ' ' + mb.realUom"></div>
                                                        <div class="text-[10.5px] text-slate-500 leading-tight mt-0.5" x-text="mb.matDaysText"></div>
                                                    </td>
                                                    <td class="py-1.5 px-2.5 text-right num whitespace-nowrap border-l border-slate-200 align-middle">
                                                        <div class="font-semibold text-slate-700 leading-tight"
                                                             x-text="mb.matStd2 > 0 ? (mb.matStd2 + ' ' + mb.realUom) : '-'"></div>
                                                        <div class="text-[10.5px] text-slate-500 leading-tight mt-0.5" x-text="mb.matTargetDaysText"></div>
                                                    </td>
                                                    <td class="py-1.5 pl-2.5 text-right whitespace-nowrap align-middle">
                                                        <span x-show="mb.matStd2 > 0"
                                                              class="bdg bdg-sm"
                                                              :class="mb.gap < 0 ? 'bdg-crit' : (mb.gap > 0 ? 'bdg-good' : 'bdg-neu')"
                                                              x-text="mb.gap < 0 ? ('KURANG ' + Math.abs(mb.gap)) : (mb.gap > 0 ? ('LEBIH +' + mb.gap) : 'PAS')"></span>
                                                        <span x-show="mb.matStd2 <= 0" class="text-slate-400">-</span>
                                                    </td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                    <div class="text-xs text-slate-400 py-2"
                                         x-show="!hoveredItem.materials_detail || hoveredItem.materials_detail.length === 0">
                                        Belum ada resep BOM aktif.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>

                    {{-- MODE 1: PER ITEM (REAL STOCK MATERIAL + WIP + FG, GARIS TARGET PER BATANG) --}}
                    <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto"
                         x-show="pageItems.length > 0 && chartView === 'grouped'">
                        <div class="min-w-[720px]">
                            <div class="relative border-b border-l border-slate-300 ml-16 mr-2 flex items-end justify-around gap-4 px-4 pt-6"
                                 style="height: 255px;">
                                <template x-for="tk in yTicks" :key="'grp-g-' + tk.value">
                                    <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                         :style="'bottom:' + Math.round(tk.ratio * 205) + 'px'">
                                        <span class="num text-[10.5px] text-slate-400 absolute -left-16 -top-2 w-14 text-right whitespace-nowrap"
                                              x-text="formatAxisTick(tk.value)"></span>
                                    </div>
                                </template>
                                <span class="num text-[10.5px] text-slate-400 absolute -left-16 -bottom-2 w-14 text-right"
                                      x-text="scaleMode === 'days' ? '0 Hr' : '0'"></span>

                                <template x-for="it in pageItems" :key="'grp-' + it.id">
                                    <div class="relative flex flex-col items-center justify-end flex-1 rounded-t transition-colors cursor-pointer"
                                         :style="groupBoxStyle(it)"
                                         @mouseenter="hoveredItem = it"
                                         @focus="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">

                                        <div class="relative flex items-end justify-center" style="height: 205px; gap: 10px;">
                                            {{-- Batang material (real stock lapangan atau hari ketahanan + garis target material) --}}
                                            <template x-for="mb in materialBarsFor(it)" :key="'matbar-' + it.id + '-' + mb.id">
                                                <div class="relative flex flex-col items-center justify-end" style="width: 28px; height: 205px;" :title="mb.tooltip">
                                                    <div class="dvl"
                                                         :class="mb.isShort ? 'text-rose-700' : 'text-slate-600'"
                                                         :style="'position: absolute; left: 50%; transform: translateX(-50%); z-index: 20; bottom:' + valLabelBottom(mb.plotVal, mb.plotTarget) + 'px;'"
                                                         x-text="mb.plotLabel"></div>
                                                    <template x-if="mb.plotVal > 0">
                                                        <div class="w-full rounded-t-[2px] transition-all duration-200"
                                                             :style="'height:' + Math.max(3, barPx(mb.plotVal)) + 'px; background: ' + (mb.isShort ? '#FECDD3; border: 1px solid #E11D48;' : '#CBD5E1; border: 1px solid #94A3B8;') + ' border-bottom: none;'"></div>
                                                    </template>
                                                    <template x-if="mb.plotVal <= 0">
                                                        <div class="w-full"
                                                             :style="'height: 2px; background: ' + (mb.isShort ? '#FDA4AF' : '#CBD5E1')"></div>
                                                    </template>
                                                    <template x-if="mb.plotTarget > 0">
                                                        <div class="dtg" :style="'bottom:' + markerPx(mb.plotTarget) + 'px;'"
                                                             :title="'Target 2 Hari ' + mb.partName + ': ' + (scaleMode === 'days' ? '2 Hr (' + mb.matStd2 + ' ' + mb.realUom + ')' : (mb.matStd2 + ' ' + mb.realUom))"></div>
                                                    </template>
                                                </div>
                                            </template>

                                            {{-- Batang WIP --}}
                                            <div class="relative flex flex-col items-center justify-end" style="width: 28px; height: 205px;"
                                                 :title="'WIP: ' + activeWip(it) + ' ' + it.uom + (it.std_day_1 > 0 ? (' (' + fmtDays(activeWip(it), it.std_day_1) + ')') : '')">
                                                <div class="dvl"
                                                     :style="'position: absolute; left: 50%; transform: translateX(-50%); z-index: 20; color: #8A5A00; bottom:' + valLabelBottom(wipPlotVal(it), 0) + 'px;'"
                                                     x-text="wipPlotLabel(it)"></div>
                                                <template x-if="wipPlotVal(it) > 0">
                                                    <div class="w-full rounded-t-[2px] transition-all duration-200"
                                                         :style="'height:' + Math.max(3, barPx(wipPlotVal(it))) + 'px; background: #F59E0B;'"></div>
                                                </template>
                                                <template x-if="wipPlotVal(it) <= 0">
                                                    <div class="w-full" style="height: 2px; background: #F59E0B;"></div>
                                                </template>
                                            </div>

                                            {{-- Batang Stock FG + garis Target 2 Hari --}}
                                            <div class="relative flex flex-col items-center justify-end" style="width: 28px; height: 205px;"
                                                 :title="'Stock FG: ' + activeStock(it) + ' ' + it.uom + (it.std_day_1 > 0 ? (' (' + fmtDays(activeStock(it), it.std_day_1) + ')') : '')">
                                                <div class="dvl"
                                                     :style="'position: absolute; left: 50%; transform: translateX(-50%); z-index: 20; color: #0B5CAD; bottom:' + valLabelBottom(fgPlotVal(it), fgTargetPlotVal(it)) + 'px;'"
                                                     x-text="fgPlotLabel(it)"></div>
                                                <template x-if="fgPlotVal(it) > 0">
                                                    <div class="w-full rounded-t-[2px] transition-all duration-200"
                                                         :style="'height:' + Math.max(3, barPx(fgPlotVal(it))) + 'px; background: #0B5CAD;'"></div>
                                                </template>
                                                <template x-if="fgPlotVal(it) <= 0">
                                                    <div class="w-full" style="height: 2px; background: #0B5CAD;"></div>
                                                </template>

                                                <template x-if="fgTargetPlotVal(it) > 0">
                                                    <div class="dtg" :style="'bottom:' + markerPx(fgTargetPlotVal(it)) + 'px;'"
                                                         :title="'Target 2 Hari: ' + (scaleMode === 'days' ? '2 Hr (' + it.std_day_2 + ' ' + it.uom + ')' : (it.std_day_2 + ' ' + it.uom))"></div>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            {{-- Label sumbu X bersih: Part No, Part Name, Status, & SHARED --}}
                            <div class="ml-16 mr-2 flex items-start justify-around gap-4 px-4 pt-2.5">
                                <template x-for="it in pageItems" :key="'grplbl-' + it.id">
                                    <div class="flex-1 text-center cursor-pointer"
                                         :style="groupLabelStyle(it)"
                                         @mouseenter="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">
                                        <div class="num text-[11px] font-bold text-accent truncate"
                                             x-text="it.part_no !== '-' ? it.part_no : it.part_name"></div>
                                        <div class="text-[10.5px] text-slate-500 truncate mt-0.5" x-text="it.part_name"></div>
                                        <div class="mt-1.5 flex flex-wrap items-center justify-center gap-1">
                                            <span class="bdg bdg-sm" :class="statusBdgClass(it)" x-text="statusBadgeText(it)"></span>
                                            <span class="bdg bdg-info bdg-sm" x-show="it.has_shared_input"
                                                  title="Bahan baku dipakai bersama beberapa part">SHARED</span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- MODE 2: POTENSI (TUMPUK 3 LAPIS: MATERIAL BOTTLENECK + WIP + STOCK FG) --}}
                    <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto"
                         x-show="pageItems.length > 0 && chartView === 'stacked'" x-cloak>
                        <div class="min-w-[680px]">
                            <div class="relative border-b border-l border-slate-300 ml-16 mr-2 flex items-end justify-around gap-3 px-4 pt-6"
                                 style="height: 255px;">
                                <template x-for="tk in yTicks" :key="'stk-g-' + tk.value">
                                    <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                         :style="'bottom:' + Math.round(tk.ratio * 205) + 'px'">
                                        <span class="num text-[10.5px] text-slate-400 absolute -left-16 -top-2 w-14 text-right whitespace-nowrap"
                                              x-text="formatAxisTick(tk.value)"></span>
                                    </div>
                                </template>
                                <span class="num text-[10.5px] text-slate-400 absolute -left-16 -bottom-2 w-14 text-right"
                                      x-text="scaleMode === 'days' ? '0 Hr' : '0'"></span>

                                <template x-for="it in pageItems" :key="'stk-' + it.id">
                                    <div class="relative flex flex-col items-center justify-end flex-1 cursor-pointer rounded-t"
                                         :style="'height: 225px; max-width: 156px; min-width: 116px;' + (hoveredItem?.id === it.id ? ' background: var(--sunk);' : '')"
                                         @mouseenter="hoveredItem = it"
                                         @focus="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">

                                        <div class="relative flex flex-col items-center justify-end" style="width: 48px; height: 205px;">
                                            <div class="dvl"
                                                 :style="'position: absolute; left: 50%; transform: translateX(-50%); z-index: 20; font-size: 12px; font-weight: 700; color: var(--ink); bottom:' + stackedLabelBottom(it) + 'px;'"
                                                 x-text="stackedTotalLabel(it)"></div>
                                            <template x-if="stackedSegments(it).length > 0">
                                                <div class="w-full flex flex-col justify-end rounded-t-[2px] overflow-hidden">
                                                    <template x-for="(seg, sIdx) in stackedSegments(it)" :key="it.id + '-' + seg.key">
                                                        <div class="w-full transition-all duration-200"
                                                             :style="'height:' + seg.px + 'px; background:' + seg.bg + ';' + (sIdx > 0 ? ' border-top: 1.5px solid #fff;' : '')"
                                                             :title="seg.title"></div>
                                                    </template>
                                                </div>
                                            </template>
                                            <template x-if="stackedSegments(it).length === 0">
                                                <div class="w-full" style="height: 2px; background: #CBD5E1;"></div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <div class="ml-16 mr-2 flex items-start justify-around gap-3 px-4 pt-2.5">
                                <template x-for="it in pageItems" :key="'stklbl-' + it.id">
                                    <div class="flex-1 text-center cursor-pointer"
                                         style="max-width: 156px; min-width: 116px;"
                                         @mouseenter="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">
                                        <div class="num text-[11px] font-bold text-accent truncate"
                                             x-text="it.part_no !== '-' ? it.part_no : it.part_name"></div>
                                        <div class="text-[10.5px] text-slate-500 truncate mt-0.5" x-text="it.part_name"></div>
                                        <div class="mt-1.5 flex flex-wrap items-center justify-center gap-1">
                                            <span class="bdg bdg-sm" :class="statusBdgClass(it)" x-text="statusBadgeText(it)"></span>
                                            <span class="bdg bdg-info bdg-sm" x-show="it.has_shared_input"
                                                  title="Bahan baku dipakai bersama beberapa part">SHARED</span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- Navigasi Paginasi Grafik Detail Stock --}}
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs text-slate-600"
                         x-show="chartItems.length > 0">
                        <div>
                            Menampilkan
                            <b class="num text-slate-900" x-text="pageStart"></b>–<b class="num text-slate-900" x-text="pageEnd"></b>
                            dari <b class="num text-slate-900" x-text="chartItems.length"></b> item
                            <span class="text-slate-400" x-show="scaleMode === 'days'">(skala Hari, sumbu Y per halaman)</span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <select x-model.number="perPage" @change="page = 1; refreshChartData()"
                                    class="h-7 text-xs py-0 pl-2 pr-7" title="Jumlah item per halaman grafik">
                                <option value="8">8 / halaman</option>
                                <option value="12">12 / halaman</option>
                                <option value="20">20 / halaman</option>
                            </select>

                            <span class="btn-group" x-show="totalPages > 1">
                                <button type="button" class="btn btn-sm"
                                        :disabled="page <= 1"
                                        @click="goPage(page - 1)"
                                        title="Halaman sebelumnya" aria-label="Halaman sebelumnya">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" class="w-3.5 h-3.5" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12.5 5L7.5 10L12.5 15" />
                                    </svg>
                                </button>
                                <span class="btn btn-sm pointer-events-none num" x-text="page + ' / ' + totalPages"></span>
                                <button type="button" class="btn btn-sm"
                                        :disabled="page >= totalPages"
                                        @click="goPage(page + 1)"
                                        title="Halaman berikutnya" aria-label="Halaman berikutnya">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" class="w-3.5 h-3.5" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 5L12.5 10L7.5 15" />
                                    </svg>
                                </button>
                            </span>
                        </div>
                    </div>

                    <div x-show="chartItems.length === 0" class="empty">
                        Tidak ada item yang sesuai dengan filter.
                    </div>
                </div>
            </section>

            {{-- 6. TOTAL SEBARAN MATERIAL (KHUSUS RM & KOMPONEN) --}}
            <section class="panel"
                     x-data="dashboardMaterialDistributionChart({{ Js::from($dashboardItems) }}, {{ Js::from($allCompaniesList) }}, {{ Js::from(route('exports.material_distribution')) }})">
                <div class="panel-head" style="position: static;">
                    <div class="panel-title">
                        <span>Total Sebaran Material</span>
                        <span class="count-chip"><span x-text="distItems.length"></span><span>MATERIAL</span></span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                        {{-- Switch Waktu Data --}}
                        <span class="btn-group" role="group" aria-label="Waktu data sebaran material">
                            <button type="button" class="btn btn-sm"
                                    :class="snapshotMode === 'now' ? 'btn-primary' : ''"
                                    @click="snapshotMode = 'now'; refreshDistData()">
                                <span>Live</span>
                            </button>
                            <button type="button" class="btn btn-sm"
                                    :class="snapshotMode === '07' ? 'btn-primary' : ''"
                                    @click="snapshotMode = '07'; refreshDistData()">
                                <span>07:00</span>
                            </button>
                        </span>

                        <select x-model="fType" @change="onDistTypeChange()"
                                class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Tipe Material">
                            <option value="">RM &amp; Komponen</option>
                            <option value="RM">RM</option>
                            <option value="KOMPONEN">KOMPONEN</option>
                        </select>

                        <select x-ref="distCompanySelect" x-model="fCompany" @change="onDistCompanyChange()"
                                class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Perusahaan">
                            <option value="">Semua Perusahaan</option>
                            <template x-for="c in availableCompanies" :key="'dc-' + c.id">
                                <option :value="String(c.id)"
                                        :selected="String(c.id) === String(fCompany)"
                                        x-text="c.code + ' — ' + c.name"></option>
                            </template>
                        </select>

                        <select x-ref="distMaterialSelect" x-model="fItemId" @change="page = 1; refreshDistData()"
                                class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Fokus 1 Item">
                            <option value="">Semua Item</option>
                            <template x-for="m in materialOptions" :key="'dm-' + m.id">
                                <option :value="String(m.id)"
                                        :selected="String(m.id) === String(fItemId)"
                                        x-text="(m.part_no !== '-' ? m.part_no + ' — ' : '') + m.part_name"></option>
                            </template>
                        </select>

                        <button type="button"
                                x-show="fType !== '' || fCompany !== '' || fItemId !== '' || snapshotMode !== 'now' || scaleMode !== 'qty' || fShortOnly" x-cloak
                                @click="resetDistFilters()"
                                class="btn btn-sm">
                            Reset
                        </button>

                        <span class="btn-group">
                            <button type="button" class="btn btn-sm" @click="exportDist('xlsx')"
                                    title="Export Total Sebaran Material dan Rantai BOM ke Excel (.xlsx)">
                                <x-icon name="download" />
                                <span>Excel</span>
                            </button>
                            <button type="button" class="btn btn-sm" @click="exportDist('pdf')"
                                    title="Export Total Sebaran Material beserta Grafik ke PDF">
                                <x-icon name="file-text" />
                                <span>PDF</span>
                            </button>
                        </span>
                    </div>
                </div>

                <div class="panel-body space-y-3">
                    {{-- Bar Legenda 4 Lapisan + Filter Kurang & Skala Qty / Hari --}}
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center text-xs font-medium text-slate-600" style="gap: 8px 20px;">
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg"></i>Gudang Asal</span>
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-wip"></i>WIP di Mesin</span>
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-komp"></i>Terpasang di Komponen</span>
                            <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg-emb"></i>Terpasang di FG</span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <span class="btn-group" role="group" aria-label="Filter status gudang asal">
                                <button type="button" class="btn btn-sm"
                                        :class="!fShortOnly ? 'btn-primary' : ''"
                                        @click="fShortOnly = false; page = 1; refreshDistData()">
                                    <span>Semua</span>
                                </button>
                                <button type="button" class="btn btn-sm"
                                        :class="fShortOnly ? 'btn-primary' : ''"
                                        title="Hanya tampilkan material dengan Gudang Asal di bawah Target 2 Hari"
                                        @click="fShortOnly = true; page = 1; refreshDistData()">
                                    <span>Kurang</span>
                                </button>
                            </span>

                            <span class="btn-group" role="group" aria-label="Skala sumbu grafik sebaran">
                                <button type="button" class="btn btn-sm"
                                        :class="scaleMode === 'qty' ? 'btn-primary' : ''"
                                        @click="scaleMode = 'qty'; page = 1; refreshDistData()">
                                    <span>Qty</span>
                                </button>
                                <button type="button" class="btn btn-sm"
                                        :class="scaleMode === 'days' ? 'btn-primary' : ''"
                                        title="Setarakan satuan ke Hari Ketahanan (Stock dibagi Std Day 1)"
                                        @click="scaleMode = 'days'; page = 1; refreshDistData()">
                                    <span>Hari</span>
                                </button>
                            </span>
                        </div>
                    </div>

                    {{-- Kartu Rincian Material Terpilih (2 Kolom: Komposisi Sebaran & Rantai BOM) --}}
                    <template x-if="selectedItem">
                        <div class="rounded border border-slate-200 bg-slate-50 px-3.5 py-3 text-xs space-y-2.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="ty" :class="tyClass(selectedItem.type)" x-text="selectedItem.type"></span>
                                <span class="num font-semibold text-accent"
                                      x-show="selectedItem.part_no && selectedItem.part_no !== '-'"
                                      x-text="selectedItem.part_no"></span>
                                <span class="font-bold text-slate-900" x-text="selectedItem.part_name"></span>
                                <span class="bdg bdg-neu" x-text="selectedItem.company_code"></span>
                                <span class="bdg bdg-info" x-show="selectedItem.is_shared_material"
                                      :title="'Dipakai ' + selectedItem.used_output_count + ' part'">SHARED RM</span>
                                <span class="bdg" :class="warehouseBdgClass(selectedItem)" x-text="warehouseBadgeText(selectedItem)"></span>
                            </div>

                            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 pt-2.5 border-t border-slate-200 items-start">
                                {{-- Kolom Kiri: Komposisi Total Sebaran di Pabrik (Gudang Asal sejajar Target 2 Hr) --}}
                                <div class="rounded border border-slate-200 bg-white px-3 py-2.5 overflow-x-auto">
                                    <div class="mb-2 flex items-center justify-between gap-2">
                                        <span class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Total Sebaran di Pabrik</span>
                                    </div>
                                    <table class="w-full text-xs num" style="border-collapse: collapse; table-layout: fixed; min-width: 450px;">
                                        <colgroup>
                                            <col style="width: 11%;">
                                            <col style="width: 15%;">
                                            <col style="width: 17%;">
                                            <col style="width: 14%;">
                                            <col style="width: 14%;">
                                            <col style="width: 13%;">
                                            <col style="width: 16%;">
                                        </colgroup>
                                        <thead>
                                            <tr class="text-[11px] font-medium text-slate-500 border-b border-slate-100">
                                                <th class="text-left pb-1.5 pr-1 font-medium">Satuan</th>
                                                <th class="text-right pb-1.5 px-1.5 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1"><i class="dsw dsw-fg"></i>Gudang</span>
                                                </th>
                                                <th class="text-right pb-1.5 px-2 font-medium border-r border-slate-200 whitespace-nowrap">Target 2 Hr</th>
                                                <th class="text-right pb-1.5 px-1.5 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1"><i class="dsw dsw-wip"></i>Mesin</span>
                                                </th>
                                                <th class="text-right pb-1.5 px-1.5 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1"><i class="dsw dsw-komp"></i>Komp</span>
                                                </th>
                                                <th class="text-right pb-1.5 px-1.5 font-medium whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-end gap-1"><i class="dsw dsw-fg-emb"></i>FG</span>
                                                </th>
                                                <th class="text-right pb-1.5 pl-2 font-semibold text-slate-800 border-l border-slate-200 whitespace-nowrap">Total</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr class="border-b border-slate-100">
                                                <td class="py-1.5 pr-1 font-sans font-semibold text-slate-500" x-text="selectedItem.uom"></td>
                                                <td class="py-1.5 px-1.5 text-right font-bold text-accent" x-text="dsVal(selectedItem, 'warehouse')"></td>
                                                <td class="py-1.5 px-2 text-right font-semibold text-slate-700 border-r border-slate-200" x-text="selectedItem.std_day_2 > 0 ? selectedItem.std_day_2 : '-'"></td>
                                                <td class="py-1.5 px-1.5 text-right font-bold text-amber-700" x-text="dsVal(selectedItem, 'machine')"></td>
                                                <td class="py-1.5 px-1.5 text-right font-bold text-slate-700" x-text="dsVal(selectedItem, 'komponen')"></td>
                                                <td class="py-1.5 px-1.5 text-right font-bold text-emerald-700" x-text="dsVal(selectedItem, 'fg')"></td>
                                                <td class="py-1.5 pl-2 text-right font-bold text-slate-900 border-l border-slate-200" x-text="dsVal(selectedItem, 'total')"></td>
                                            </tr>
                                            <tr>
                                                <td class="pt-1.5 pr-1 font-sans font-semibold text-slate-500">Hari</td>
                                                <td class="pt-1.5 px-1.5 text-right text-slate-600" x-text="fmtDays(dsVal(selectedItem, 'warehouse'), selectedItem.std_day_1)"></td>
                                                <td class="pt-1.5 px-2 text-right text-slate-600 border-r border-slate-200" x-text="selectedItem.std_day_2 > 0 ? '2 Hr' : '-'"></td>
                                                <td class="pt-1.5 px-1.5 text-right text-slate-600" x-text="fmtDays(dsVal(selectedItem, 'machine'), selectedItem.std_day_1)"></td>
                                                <td class="pt-1.5 px-1.5 text-right text-slate-600" x-text="fmtDays(dsVal(selectedItem, 'komponen'), selectedItem.std_day_1)"></td>
                                                <td class="pt-1.5 px-1.5 text-right text-slate-600" x-text="fmtDays(dsVal(selectedItem, 'fg'), selectedItem.std_day_1)"></td>
                                                <td class="pt-1.5 pl-2 text-right font-semibold text-slate-800 border-l border-slate-200" x-text="fmtDays(dsVal(selectedItem, 'total'), selectedItem.std_day_1)"></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>

                                {{-- Kolom Kanan: Rantai BOM (tampil penuh tanpa scrollbar, WIP dapat dibuka per No Lot) --}}
                                <div class="rounded border border-slate-200 bg-white px-3 py-2.5 overflow-x-auto">
                                    <div class="mb-2 flex items-center justify-between gap-2">
                                        <span class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Rantai BOM</span>
                                        <span class="text-[10.5px] text-slate-500" x-text="selectedTrace.length + ' lokasi'"></span>
                                    </div>
                                    <table class="w-full text-xs" style="border-collapse: collapse; table-layout: fixed; min-width: 470px;">
                                        <colgroup>
                                            <col style="width: 26%;">
                                            <col style="width: 31%;">
                                            <col style="width: 14%;">
                                            <col style="width: 14%;">
                                            <col style="width: 15%;">
                                        </colgroup>
                                        <thead>
                                            <tr class="text-[11px] font-medium text-slate-500 border-b border-slate-100">
                                                <th class="text-left pb-1.5 pr-2 font-medium">Lokasi</th>
                                                <th class="text-left pb-1.5 px-1.5 font-medium">Part / Alur Proses</th>
                                                <th class="text-right pb-1.5 px-1.5 font-medium whitespace-nowrap">Qty Part</th>
                                                <th class="text-center pb-1.5 px-1 font-medium whitespace-nowrap">Rasio</th>
                                                <th class="text-right pb-1.5 pl-1.5 font-semibold text-slate-700 whitespace-nowrap">Jumlah</th>
                                            </tr>
                                        </thead>
                                        <template x-for="(tr, tIdx) in selectedTrace" :key="tr.key || ('tr-' + selectedItem.id + '-' + tIdx)">
                                            <tbody class="border-b border-slate-100">
                                                <tr :class="tr.is_wip_group ? 'cursor-pointer hover:bg-amber-50/40' : ''"
                                                    @click="if (tr.is_wip_group) toggleWip(tr.key)">
                                                    <td class="py-1.5 pr-2 align-middle">
                                                        <div class="flex items-center gap-1.5 min-w-0">
                                                            <i class="dsw" :class="stageSwatchClass(tr.stage)"></i>
                                                            <span class="font-semibold text-slate-800 truncate" x-text="tr.stage_label"></span>
                                                            <template x-if="tr.is_wip_group && tr.lot_count > 0">
                                                                <button type="button"
                                                                        class="act-btn flex-none ml-auto"
                                                                        :title="isWipExpanded(tr.key) ? 'Tutup rincian lot WIP' : ('Buka rincian ' + tr.lot_count + ' lot WIP')"
                                                                        :aria-label="isWipExpanded(tr.key) ? 'Tutup rincian lot WIP' : 'Buka rincian lot WIP'"
                                                                        :aria-expanded="isWipExpanded(tr.key)"
                                                                        @click.stop="toggleWip(tr.key)">
                                                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"
                                                                         class="w-3.5 h-3.5 transition-transform duration-150"
                                                                         :class="isWipExpanded(tr.key) ? 'rotate-180' : ''"
                                                                         aria-hidden="true">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 7.5L10 12.5L15 7.5" />
                                                                    </svg>
                                                                </button>
                                                            </template>
                                                        </div>
                                                    </td>
                                                    <td class="py-1.5 px-1.5 align-middle">
                                                        <div class="flex items-center gap-1.5 min-w-0">
                                                            <span class="font-semibold text-slate-900 truncate" x-text="tr.part_name"></span>
                                                            <span class="bdg bdg-warn bdg-sm flex-none"
                                                                  x-show="tr.is_wip_group && tr.lot_count > 0"
                                                                  x-text="tr.lot_count + ' LOT'"></span>
                                                        </div>
                                                        <div class="text-[10.5px] text-slate-500 truncate" x-text="tr.process_path"></div>
                                                    </td>
                                                    <td class="py-1.5 px-1.5 text-right num text-slate-600 whitespace-nowrap align-middle"
                                                        x-text="traceNodeQtyText(tr)"></td>
                                                    <td class="py-1.5 px-1 text-center num text-slate-600 whitespace-nowrap align-middle"
                                                        x-text="tr.ratio_text"></td>
                                                    <td class="py-1.5 pl-1.5 text-right num font-bold text-slate-900 whitespace-nowrap align-middle"
                                                        x-text="traceContrib(tr) + ' ' + selectedItem.uom"></td>
                                                </tr>

                                                {{-- Sub-baris Rincian per No Lot (saat baris WIP dibuka) --}}
                                                <template x-for="(lot, lIdx) in (tr.is_wip_group && isWipExpanded(tr.key) ? (tr.lots || []) : [])" :key="tr.key + '-lot-' + lIdx">
                                                    <tr class="bg-amber-50/60 border-t border-amber-100">
                                                        <td class="py-1.5 pr-2 pl-5 align-middle">
                                                            <div class="num text-[11px] font-semibold text-accent truncate" x-text="'LOT ' + lot.lot_number"></div>
                                                        </td>
                                                        <td class="py-1.5 px-1.5 align-middle">
                                                            <div class="text-[11px] font-medium text-slate-800 truncate" x-text="lot.part_name"></div>
                                                            <div class="text-[10px] text-slate-500 truncate" x-text="lot.process_name + ' (' + lot.role + ')'"></div>
                                                        </td>
                                                        <td class="py-1.5 px-1.5 text-right num text-[11px] text-slate-700 whitespace-nowrap align-middle"
                                                            x-text="lotNodeQty(lot) + ' ' + lot.item_uom"></td>
                                                        <td class="py-1.5 px-1 text-center num text-[11px] text-slate-600 whitespace-nowrap align-middle"
                                                            x-text="lot.ratio_text"></td>
                                                        <td class="py-1.5 pl-1.5 text-right num text-[11px] font-semibold text-amber-800 whitespace-nowrap align-middle"
                                                            x-text="lotContrib(lot) + ' ' + selectedItem.uom"></td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </template>
                                        <tfoot>
                                            <tr class="bg-slate-50 border-t border-slate-200">
                                                <td colspan="4" class="py-2 pr-2 text-right text-[11px] font-semibold uppercase tracking-wide text-slate-600">Total</td>
                                                <td class="py-2 pl-1.5 text-right num font-bold text-slate-900 whitespace-nowrap"
                                                    x-text="dsVal(selectedItem, 'total') + ' ' + selectedItem.uom"></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </template>

                    {{-- GRAFIK BATANG BERTUMPUK VERTIKAL (4 LAPISAN FISIK SEBARAN MATERIAL) --}}
                    <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto"
                         x-show="pageDistItems.length > 0">
                        <div class="min-w-[680px]">
                            <div class="relative border-b border-l border-slate-300 ml-16 mr-2 flex items-end justify-around gap-3 px-4 pt-6"
                                 style="height: 255px;">
                                <template x-for="tk in distYTicks" :key="'dst-g-' + tk.value">
                                    <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                         :style="'bottom:' + Math.round(tk.ratio * 205) + 'px'">
                                        <span class="num text-[10.5px] text-slate-400 absolute -left-16 -top-2 w-14 text-right whitespace-nowrap"
                                              x-text="formatDistAxisTick(tk.value)"></span>
                                    </div>
                                </template>
                                <span class="num text-[10.5px] text-slate-400 absolute -left-16 -bottom-2 w-14 text-right"
                                      x-text="scaleMode === 'days' ? '0 Hr' : '0'"></span>

                                <template x-for="it in pageDistItems" :key="'dst-' + it.id">
                                    <div class="relative flex flex-col items-center justify-end flex-1 cursor-pointer rounded-t transition-colors"
                                         :style="'height: 225px; max-width: 148px; min-width: 108px;' + (selectedItem?.id === it.id ? ' background: var(--sunk);' : '')"
                                         @mouseenter="selectedItem = it"
                                         @focus="selectedItem = it"
                                         @click="selectedItem = it; $dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">

                                        <div class="relative flex flex-col items-center justify-end" style="width: 48px; height: 205px;">
                                            <div class="dvl"
                                                 :style="'position: absolute; left: 50%; transform: translateX(-50%); z-index: 20; font-size: 12px; font-weight: 700; color: var(--ink); bottom:' + distLabelBottom(it) + 'px;'"
                                                 x-text="distTotalLabel(it)"></div>
                                            <template x-if="distStackedSegments(it).length > 0">
                                                <div class="w-full flex flex-col justify-end rounded-t-[2px] overflow-hidden">
                                                    <template x-for="(seg, sIdx) in distStackedSegments(it)" :key="it.id + '-' + seg.key">
                                                        <div class="w-full transition-all duration-200"
                                                             :style="'height:' + seg.px + 'px; background:' + seg.bg + ';' + (sIdx > 0 ? ' border-top: 1.5px solid #fff;' : '')"
                                                             :title="seg.title"></div>
                                                    </template>
                                                </div>
                                            </template>
                                            <template x-if="distStackedSegments(it).length === 0">
                                                <div class="w-full" style="height: 2px; background: #CBD5E1;"></div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <div class="ml-16 mr-2 flex items-start justify-around gap-3 px-4 pt-2.5">
                                <template x-for="it in pageDistItems" :key="'dstlbl-' + it.id">
                                    <div class="flex-1 text-center cursor-pointer"
                                         style="max-width: 148px; min-width: 108px;"
                                         @mouseenter="selectedItem = it"
                                         @click="selectedItem = it; $dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">
                                        <div class="num text-[11px] font-bold text-accent truncate"
                                             x-text="it.part_no !== '-' ? it.part_no : it.part_name"></div>
                                        <div class="text-[10.5px] text-slate-500 truncate mt-0.5"
                                             x-text="it.part_no !== '-' ? (it.part_name + ' (' + it.uom + ')') : it.uom"></div>
                                        <div class="mt-1.5 flex flex-wrap items-center justify-center gap-1">
                                            <span class="bdg bdg-sm" :class="warehouseBdgClass(it)" x-text="warehouseBadgeText(it)"></span>
                                            <span class="bdg bdg-info bdg-sm" x-show="it.is_shared_material"
                                                  :title="'Dipakai ' + it.used_output_count + ' part'">SHARED</span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- Navigasi Paginasi Grafik Total Sebaran Material --}}
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs text-slate-600"
                         x-show="distItems.length > 0">
                        <div>
                            Menampilkan
                            <b class="num text-slate-900" x-text="pageStart"></b>–<b class="num text-slate-900" x-text="pageEnd"></b>
                            dari <b class="num text-slate-900" x-text="distItems.length"></b> material
                            <span class="text-slate-400" x-show="scaleMode === 'days'">(skala Hari, sumbu Y per halaman)</span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <select x-model.number="perPage" @change="page = 1; refreshDistData()"
                                    class="h-7 text-xs py-0 pl-2 pr-7" title="Jumlah material per halaman grafik">
                                <option value="10">10 / halaman</option>
                                <option value="15">15 / halaman</option>
                                <option value="25">25 / halaman</option>
                            </select>

                            <span class="btn-group" x-show="totalPages > 1">
                                <button type="button" class="btn btn-sm"
                                        :disabled="page <= 1"
                                        @click="goPage(page - 1)"
                                        title="Halaman sebelumnya" aria-label="Halaman sebelumnya">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" class="w-3.5 h-3.5" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12.5 5L7.5 10L12.5 15" />
                                    </svg>
                                </button>
                                <span class="btn btn-sm pointer-events-none num" x-text="page + ' / ' + totalPages"></span>
                                <button type="button" class="btn btn-sm"
                                        :disabled="page >= totalPages"
                                        @click="goPage(page + 1)"
                                        title="Halaman berikutnya" aria-label="Halaman berikutnya">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" class="w-3.5 h-3.5" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 5L12.5 10L7.5 15" />
                                    </svg>
                                </button>
                            </span>
                        </div>
                    </div>

                    <div x-show="distItems.length === 0" class="empty">
                        Tidak ada material RM atau Komponen yang sesuai dengan filter.
                    </div>
                </div>
            </section>
        </div>

        {{-- TAB 3: DELAY DELIVERY (SUSUNAN ATAS-BAWAH AGAR LELUASA HINGGA 12 BULAN) --}}
        <div id="pane-delay" role="tabpanel" aria-labelledby="tab-delay"
             x-show="tab === 'delay'" x-cloak class="space-y-[18px]">

            <div x-data="dashboardDelayVerticalCharts({{ Js::from($allDelays) }}, {{ Js::from($allCompaniesList) }}, {{ Js::from($delayReasonsList) }}, '{{ $delayYears[0] ?? date('Y') }}', {{ Js::from(route('exports.problem_delays')) }})"
                 class="space-y-[18px]">

                {{-- FILTER ANALITIK DELAY DELIVERY --}}
                <section class="panel">
                    <div class="panel-head" style="position: static;">
                        <div class="panel-title">
                            <span>Filter Delay Delivery</span>
                            <span class="count-chip"><span x-text="filteredDelays.length"></span><span>KASUS</span></span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                            <select x-model="fYear" @change="refreshDelayData()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                                <option value="">Semua Tahun</option>
                                @foreach($delayYears as $yr)
                                    <option value="{{ $yr }}">Tahun {{ $yr }}</option>
                                @endforeach
                            </select>

                            <select x-model="fCompany" @change="refreshDelayData()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                                <option value="">Semua Perusahaan / Customer</option>
                                @foreach($allCompaniesList as $c)
                                    <option value="{{ $c['id'] }}">{{ $c['code'] }} — {{ $c['name'] }}</option>
                                @endforeach
                            </select>

                            <button type="button" class="btn btn-sm" @click="selectAllMonths()">Semua Bulan</button>
                            <button type="button" class="btn btn-sm" @click="resetDelayFilter()">Reset</button>

                            <span class="btn-group">
                                <button type="button" class="btn btn-sm" @click="exportDelays('xlsx')"
                                        title="Export Delay Delivery sesuai filter aktif ke Excel (.xlsx)">
                                    <x-icon name="download" />
                                    <span>Excel</span>
                                </button>
                                <button type="button" class="btn btn-sm" @click="exportDelays('pdf')"
                                        title="Export Delay Delivery sesuai filter aktif ke PDF">
                                    <x-icon name="file-text" />
                                    <span>PDF</span>
                                </button>
                            </span>
                        </div>
                    </div>

                    <div class="panel-body pt-3 pb-3 border-t border-slate-100 flex flex-wrap items-center gap-2">
                        <span class="text-xs font-semibold text-slate-600 mr-1">Bulan:</span>
                        <template x-for="m in allMonths" :key="m.num">
                            <button type="button"
                                    @click="toggleMonth(m.num)"
                                    class="h-7 px-2.5 rounded text-xs font-semibold border transition-colors"
                                    :class="selectedMonths.includes(m.num)
                                        ? 'bg-[#0B5CAD] text-white border-[#0B5CAD]'
                                        : 'bg-white text-slate-600 border-slate-300 hover:bg-slate-50'"
                                    x-text="m.short">
                            </button>
                        </template>
                    </div>
                </section>

                {{-- SUSUNAN ATAS-BAWAH (1 KOLOM PENUH) --}}
                <div class="space-y-[18px]">
                    {{-- GRAFIK 1: DELAY PER PERUSAHAAN --}}
                    <section class="panel">
                        <div class="panel-head" style="position: static;">
                            <div class="panel-title">
                                <span>Delay per Perusahaan</span>
                                <span class="count-chip"><span x-text="companyGroups.length"></span><span>PERUSAHAAN</span></span>
                            </div>
                        </div>

                        <div class="panel-body space-y-4">
                            <div class="flex flex-wrap items-center gap-3 px-3 py-2 rounded border border-slate-200 bg-slate-50 text-xs">
                                <span class="font-semibold text-slate-600">Periode:</span>
                                <template x-for="mLeg in activeMonthsLegend" :key="mLeg.month_key">
                                    <span class="inline-flex items-center gap-1.5 font-medium text-slate-700">
                                        <i class="inline-block w-3 h-3 rounded-sm" :style="'background:' + monthColor(mLeg.month_key)"></i>
                                        <span x-text="mLeg.label"></span>
                                    </span>
                                </template>
                            </div>

                            <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto" x-show="companyGroups.length > 0">
                                <div class="min-w-[600px]">
                                    <div class="relative h-[220px] border-b border-l border-slate-300 ml-12 mr-2 flex items-end justify-around gap-6 px-4 pt-6">
                                        <template x-for="tk in compYTicks" :key="'cg-' + tk.value">
                                            <div class="absolute left-0 right-0 border-t border-dashed border-slate-200 pointer-events-none"
                                                 :style="'bottom:' + Math.round(tk.ratio * 175) + 'px'">
                                                <span class="num text-[10px] text-slate-400 absolute -left-12 -top-2 w-10 text-right whitespace-nowrap"
                                                      x-text="formatDelayAxisTick(tk.value)"></span>
                                            </div>
                                        </template>
                                        <span class="num text-[10px] text-slate-400 absolute -left-12 -bottom-2 w-10 text-right">0</span>

                                        <template x-for="cGrp in companyGroups" :key="cGrp.company_id">
                                            <div class="flex flex-col items-center justify-end h-[175px] flex-1">
                                                <div class="flex items-end justify-center gap-2 h-full px-2">
                                                    <template x-for="mBar in cGrp.months" :key="cGrp.company_id + '-' + mBar.month_key">
                                                        <div class="flex flex-col items-center justify-end h-full group">
                                                            <span class="num text-[11px] font-bold mb-1 text-slate-700"
                                                                  x-text="mBar.count"></span>
                                                            <div class="w-7 rounded-t transition-all duration-200 group-hover:brightness-110"
                                                                 :style="'height:' + Math.max(4, Math.round((mBar.count / compYMax) * 155)) + 'px; background:' + monthColor(mBar.month_key) + '; box-shadow: inset 0 0 0 1px rgba(11,74,142,.25);'"
                                                                 :title="cGrp.company_code + ' (' + mBar.month_label + '): ' + mBar.count + ' kasus'">
                                                            </div>
                                                            <span class="num text-[10px] font-semibold text-slate-500 mt-1 whitespace-nowrap" x-text="mBar.month_short"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>

                                    <div class="ml-12 mr-2 flex items-start justify-around gap-6 px-4 pt-2.5">
                                        <template x-for="cGrp in companyGroups" :key="'clbl-' + cGrp.company_id">
                                            <div class="flex-1 text-center">
                                                <div class="font-bold text-xs text-accent" x-text="cGrp.company_code"></div>
                                                <div class="text-[11px] text-slate-600 truncate" x-text="cGrp.company_name"></div>
                                                <span class="count-chip mt-1"><span x-text="cGrp.total"></span><span>KASUS</span></span>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            <div class="tbl-wrap tbl-no-freeze" style="max-height: 280px;" x-show="partFrequencyList.length > 0">
                                <table class="tbl">
                                    <thead>
                                        <tr>
                                            <th class="w-[8%] text-center">No</th>
                                            <th class="w-[46%]">Part No &amp; Part Name</th>
                                            <th class="w-[18%]">Perusahaan</th>
                                            <th class="w-[14%] text-center">Tipe</th>
                                            <th class="num w-[14%]">Frekuensi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="(pf, pIdx) in partFrequencyList" :key="pf.key">
                                            <tr>
                                                <td class="text-center num text-slate-500" x-text="pIdx + 1"></td>
                                                <td>
                                                    <div class="num text-xs font-bold text-accent" x-text="pf.part_no"></div>
                                                    <div class="font-semibold text-slate-900" x-text="pf.part_name"></div>
                                                </td>
                                                <td>
                                                    <span class="font-bold text-xs text-slate-800" x-text="pf.company_code"></span>
                                                </td>
                                                <td class="text-center">
                                                    <span class="ty" :class="tyClass(pf.item_type)" x-text="pf.item_type"></span>
                                                </td>
                                                <td class="num">
                                                    <span class="pill pill-crit num" x-text="pf.count + ' KASUS'"></span>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>

                            <div x-show="companyGroups.length === 0" class="empty">
                                Tidak ada data delay delivery pada filter ini.
                            </div>
                        </div>
                    </section>

                    {{-- GRAFIK 2: DELAY PER PENYEBAB --}}
                    <section class="panel">
                        <div class="panel-head" style="position: static;">
                            <div class="panel-title">
                                <span>Delay per Penyebab</span>
                                <span class="count-chip"><span x-text="reasonGroups.length"></span><span>KATEGORI</span></span>
                            </div>
                        </div>

                        <div class="panel-body space-y-4">
                            <div class="flex flex-wrap items-center gap-3 px-3 py-2 rounded border border-slate-200 bg-slate-50 text-xs">
                                <span class="font-semibold text-slate-600">Periode:</span>
                                <template x-for="mLeg in activeMonthsLegend" :key="'r-' + mLeg.month_key">
                                    <span class="inline-flex items-center gap-1.5 font-medium text-slate-700">
                                        <i class="inline-block w-3 h-3 rounded-sm" :style="'background:' + monthColor(mLeg.month_key)"></i>
                                        <span x-text="mLeg.label"></span>
                                    </span>
                                </template>
                            </div>

                            <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto" x-show="reasonGroups.length > 0">
                                <div class="min-w-[600px]">
                                    <div class="relative h-[220px] border-b border-l border-slate-300 ml-12 mr-2 flex items-end justify-around gap-4 px-3 pt-6">
                                        <template x-for="tk in reasonYTicks" :key="'rg-' + tk.value">
                                            <div class="absolute left-0 right-0 border-t border-dashed border-slate-200 pointer-events-none"
                                                 :style="'bottom:' + Math.round(tk.ratio * 175) + 'px'">
                                                <span class="num text-[10px] text-slate-400 absolute -left-12 -top-2 w-10 text-right whitespace-nowrap"
                                                      x-text="formatDelayAxisTick(tk.value)"></span>
                                            </div>
                                        </template>
                                        <span class="num text-[10px] text-slate-400 absolute -left-12 -bottom-2 w-10 text-right">0</span>

                                        <template x-for="rGrp in reasonGroups" :key="rGrp.reason">
                                            <div class="flex flex-col items-center justify-end h-[175px] flex-1">
                                                <div class="flex items-end justify-center gap-1.5 h-full px-1">
                                                    <template x-for="mBar in rGrp.months" :key="rGrp.reason + '-' + mBar.month_key">
                                                        <div class="flex flex-col items-center justify-end h-full group">
                                                            <span class="num text-[11px] font-bold mb-1 text-slate-700"
                                                                  x-text="mBar.count"></span>
                                                            <div class="w-6 rounded-t transition-all duration-200 group-hover:brightness-110"
                                                                 :style="'height:' + Math.max(4, Math.round((mBar.count / reasonYMax) * 155)) + 'px; background:' + monthColor(mBar.month_key) + '; box-shadow: inset 0 0 0 1px rgba(11,74,142,.25);'"
                                                                 :title="rGrp.reason + ' (' + mBar.month_label + '): ' + mBar.count + ' kasus'">
                                                            </div>
                                                            <span class="num text-[9.5px] font-semibold text-slate-500 mt-1 whitespace-nowrap" x-text="mBar.month_short"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>

                                    <div class="ml-12 mr-2 flex items-start justify-around gap-4 px-3 pt-2.5">
                                        <template x-for="rGrp in reasonGroups" :key="'rlbl-' + rGrp.reason">
                                            <div class="flex-1 text-center">
                                                <span class="pill pill-neu" x-text="rGrp.reason"></span>
                                                <div class="mt-1">
                                                    <span class="count-chip"><span x-text="rGrp.total"></span><span>KASUS</span></span>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            <div class="tbl-wrap tbl-no-freeze" style="max-height: 280px;" x-show="reasonSummaryList.length > 0">
                                <table class="tbl">
                                    <thead>
                                        <tr>
                                            <th class="w-[8%] text-center">No</th>
                                            <th class="w-[24%]">Problem Reason</th>
                                            <th class="w-[52%]">Rincian Item Terdampak</th>
                                            <th class="num w-[16%]">Frekuensi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="(r, rIdx) in reasonSummaryList" :key="r.reason">
                                            <tr>
                                                <td class="text-center num text-slate-500" x-text="rIdx + 1"></td>
                                                <td>
                                                    <span class="pill pill-neu" x-text="r.reason"></span>
                                                </td>
                                                <td>
                                                    <div class="flex flex-wrap gap-1.5">
                                                        <template x-for="it in r.items" :key="r.reason + '-' + it.part_name">
                                                            <span class="count-chip count-chip-sub"
                                                                  x-text="(it.part_no !== '-' ? it.part_no + ' ' : '') + it.part_name + ': ' + it.count + 'x'"></span>
                                                        </template>
                                                    </div>
                                                </td>
                                                <td class="num">
                                                    <span class="pill pill-crit num" x-text="r.total + ' KASUS'"></span>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>

                            <div x-show="reasonGroups.length === 0" class="empty">
                                Tidak ada data problem reason pada filter ini.
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>

        {{-- TAB 4: REKAP AKTIVITAS (TAHUN / BULAN / MINGGU / HARI / DETAIL SCAN) --}}
        <div id="pane-aktivitas" role="tabpanel" aria-labelledby="tab-aktivitas"
             x-show="tab === 'aktivitas'" x-cloak class="space-y-[18px]">
            @include('dashboard.partials.activity-recap')
        </div>
    </div>

    <x-material-info-modal />

    <script>
        function computeNiceAxis(rawMax, opts = {}) {
            const integerOnly = Boolean(opts.integerOnly);
            const headroom = Number(opts.headroom || 1.08);
            const fallbackMax = Number(opts.fallbackMax || (integerOnly ? 4 : 10));
            const raw = Number(rawMax || 0);
            const target = raw > 0 ? raw * headroom : fallbackMax;

            const mantissas = [1, 2, 2.5, 5];
            const counts = [4, 5];
            const expBase = Math.floor(Math.log10(Math.max(target / 5, 1e-6)));

            let best = null;
            for (let e = expBase - 1; e <= expBase + 2; e++) {
                const mag = Math.pow(10, e);
                for (let mIdx = 0; mIdx < mantissas.length; mIdx++) {
                    const step = Number((mantissas[mIdx] * mag).toPrecision(10));
                    if (step <= 0) continue;
                    if (integerOnly && (step < 1 || Math.abs(step - Math.round(step)) > 1e-9)) continue;

                    for (let cIdx = 0; cIdx < counts.length; cIdx++) {
                        const count = counts[cIdx];
                        const max = Number((step * count).toPrecision(10));
                        if (max + 1e-9 < target) continue;

                        const isHalfStep = mantissas[mIdx] === 2.5 ? 1 : 0;
                        if (
                            !best
                            || max < best.max - 1e-9
                            || (Math.abs(max - best.max) <= 1e-9 && isHalfStep < best.isHalfStep)
                        ) {
                            best = { max, step, count, isHalfStep };
                        }
                    }
                }
            }

            if (!best) {
                const fallbackStep = integerOnly ? Math.max(1, Math.ceil(target / 4)) : (target / 4);
                best = { max: fallbackStep * 4, step: fallbackStep, count: 4 };
            }

            const ticks = [];
            for (let i = 1; i <= best.count; i++) {
                ticks.push({
                    ratio: i / best.count,
                    value: Number((best.step * i).toPrecision(10))
                });
            }

            return { max: best.max, step: best.step, count: best.count, ticks };
        }

        function formatNiceAxisNumber(val) {
            const n = Number(val || 0);
            if (!Number.isFinite(n)) return '0';
            if (Math.abs(n - Math.round(n)) < 1e-6) {
                return Math.round(n).toLocaleString('id-ID');
            }
            return Number(n.toFixed(2)).toLocaleString('id-ID', { maximumFractionDigits: 2 });
        }

        function morningPriorityTable(items, companies, exportBase, waMeta) {
            return {
                items: items || [],
                companies: companies || [],
                exportBase: exportBase,
                waMeta: waMeta || {},
                q: '',
                fGroup: 'TARGET_PROD',
                fCompany: '',
                waCopied: false,
                waTimer: null,
                waFallbackText: '',

                groupLabel(code) {
                    const map = {
                        TARGET_PROD: 'FG + FG/KOMPONEN',
                        MATERIAL: 'Material (RM + KOMPONEN + FG/KOMPONEN)',
                        FG: 'FG',
                        'FG/KOMPONEN': 'FG/KOMPONEN',
                        KOMPONEN: 'KOMPONEN',
                        RM: 'RM',
                        TRANSIT: 'TRANSIT',
                        ALL: 'Semua Tipe'
                    };
                    return map[code] || code;
                },
                companyFilterLabel() {
                    if (!this.fCompany) return 'Semua Perusahaan';
                    const found = this.companies.find(c => String(c.id) === String(this.fCompany));
                    return found ? `${found.code} - ${found.name}` : 'Perusahaan Terpilih';
                },
                formatWaLine(row, num) {
                    const tag = row.status_07 === 'EMPTY STOCK'
                        ? 'EMPTY'
                        : (row.status_07 === 'VERY LOW' ? 'VERY LOW' : 'LOW');
                    const partIdentity = (row.part_no && row.part_no !== '-')
                        ? `${row.part_no} - ${row.part_name}`
                        : row.part_name;
                    const tgtText = Number(row.std_day_2 || 0) > 0
                        ? `${row.std_day_2} ${row.uom}`
                        : '-';
                    return [
                        `${num}. [${tag}] ${partIdentity} [${row.company_code}]`,
                        `   Stock 07:00: ${row.stock_07} ${row.uom} (${row.ratio_07} Hr) | Target 2 Hr: ${tgtText} | WIP: ${row.wip_active} ${row.uom}`
                    ].join('\n');
                },
                buildWaSummaryText() {
                    const meta = this.waMeta || {};
                    const rows = this.priorityRows;
                    const maxItems = 15;
                    const shown = rows.slice(0, maxItems);
                    const critRows = shown.filter(r => ['EMPTY STOCK', 'VERY LOW'].includes(r.status_07));
                    const lowRows = shown.filter(r => r.status_07 === 'LOW STOCK');

                    const lines = [
                        '*RINGKASAN STOCK 07:00 WIB*',
                        'PT. Dian Raya Cipta',
                        meta.date_label || '',
                        '',
                        '*STATUS UMUM*',
                        `- Stock Kritis (< 1 Hr): ${meta.very_low_count ?? 0} item`,
                        `- Stock Rendah (< 2 Hr): ${meta.low_count ?? 0} item`,
                        `- Lot WIP Aktif: ${meta.running_lots ?? 0} lot`,
                        `- Delay Delivery Hari Ini: ${meta.delay_count ?? 0} kasus`,
                        ''
                    ];

                    if (rows.length === 0) {
                        lines.push('*PRIORITAS STOCK 07:00*');
                        lines.push('Semua item pada filter ini dalam kondisi aman (>= Target 2 Hr).');
                    } else {
                        let seq = 1;
                        if (critRows.length > 0) {
                            lines.push('*PRIORITAS PRODUKSI (EMPTY & VERY LOW)*');
                            critRows.forEach(r => {
                                lines.push(this.formatWaLine(r, seq++));
                            });
                        }
                        if (lowRows.length > 0) {
                            if (critRows.length > 0) lines.push('');
                            lines.push('*LOW STOCK (< TARGET 2 HR)*');
                            lowRows.forEach(r => {
                                lines.push(this.formatWaLine(r, seq++));
                            });
                        }
                        if (rows.length > maxItems) {
                            lines.push('');
                            lines.push(`... dan ${rows.length - maxItems} item lainnya (lihat lengkap di Excel/PDF 07:00)`);
                        }
                    }

                    const filterInfo = [this.groupLabel(this.fGroup), this.companyFilterLabel()];
                    if (this.q.trim()) {
                        filterInfo.push(`Cari: "${this.q.trim()}"`);
                    }

                    lines.push('');
                    lines.push(`_Filter: ${filterInfo.join(' | ')}_`);
                    lines.push('_Sumber: DRC Stock Control (07:00 WIB)_');

                    return lines.join('\n');
                },
                async copyWaSummary() {
                    const text = this.buildWaSummaryText();
                    let ok = false;

                    if (navigator.clipboard && window.isSecureContext) {
                        try {
                            await navigator.clipboard.writeText(text);
                            ok = true;
                        } catch (e) {
                            ok = false;
                        }
                    }

                    if (!ok) {
                        const ta = document.createElement('textarea');
                        ta.value = text;
                        ta.setAttribute('readonly', '');
                        ta.style.position = 'fixed';
                        ta.style.top = '-9999px';
                        ta.style.left = '-9999px';
                        document.body.appendChild(ta);
                        ta.select();
                        ta.setSelectionRange(0, text.length);
                        try {
                            ok = document.execCommand('copy');
                        } catch (e) {
                            ok = false;
                        }
                        document.body.removeChild(ta);
                    }

                    if (ok) {
                        this.waFallbackText = '';
                        this.waCopied = true;
                        clearTimeout(this.waTimer);
                        this.waTimer = setTimeout(() => { this.waCopied = false; }, 2500);
                        window.dispatchEvent(new CustomEvent('wa-summary-copied'));
                    } else {
                        this.waFallbackText = text;
                        if (location.hash !== '#stok') {
                            location.hash = 'stok';
                        }
                        this.$nextTick(() => {
                            if (this.$refs.waFallbackArea) {
                                this.$refs.waFallbackArea.focus();
                                this.$refs.waFallbackArea.select();
                            }
                        });
                    }
                },
                exportPriority(format) {
                    const params = new URLSearchParams();
                    params.set('format', format || 'xlsx');
                    params.set('snapshot_mode', '07');
                    params.set('priority_only', '1');
                    params.set('source', 'dashboard_priority');
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (this.fGroup && this.fGroup !== 'ALL') params.set('group', this.fGroup);
                    if (this.fCompany) params.set('company_id', this.fCompany);
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : t);
                },
                pillClass(status) {
                    if (status === 'EMPTY STOCK') return 'pill-empty';
                    if (status === 'VERY LOW') return 'pill-crit';
                    if (status === 'LOW STOCK') return 'pill-warn';
                    if (status === 'NORMAL STOCK') return 'pill-good';
                    if (status === 'OVERSTOCK') return 'pill-info';
                    return 'pill-neu';
                },
                statusRank(status) {
                    if (status === 'EMPTY STOCK') return 1;
                    if (status === 'VERY LOW') return 2;
                    if (status === 'LOW STOCK') return 3;
                    return 99;
                },
                get priorityRows() {
                    const search = this.q.trim().toLowerCase();
                    return this.items
                        .filter(it => {
                            if (!['EMPTY STOCK', 'VERY LOW', 'LOW STOCK'].includes(it.status_07)) {
                                return false;
                            }
                            if (this.fGroup === 'TARGET_PROD' && !['FG', 'FG/KOMPONEN'].includes(it.type)) {
                                return false;
                            } else if (this.fGroup === 'MATERIAL' && !['RM', 'KOMPONEN', 'FG/KOMPONEN'].includes(it.type)) {
                                return false;
                            } else if (!['ALL', 'TARGET_PROD', 'MATERIAL'].includes(this.fGroup) && it.type !== this.fGroup) {
                                return false;
                            }
                            if (this.fCompany !== '' && String(it.company_id) !== String(this.fCompany)) {
                                return false;
                            }
                            if (search !== '') {
                                const hay = (it.part_no + ' ' + it.part_name + ' ' + it.company_code).toLowerCase();
                                if (!hay.includes(search)) return false;
                            }
                            return true;
                        })
                        .sort((a, b) => {
                            const rA = this.statusRank(a.status_07);
                            const rB = this.statusRank(b.status_07);
                            if (rA !== rB) return rA - rB;
                            if (a.stock_07 !== b.stock_07) return a.stock_07 - b.stock_07;
                            if (a.ratio_07 !== b.ratio_07) return a.ratio_07 - b.ratio_07;
                            return b.std_day_1 - a.std_day_1;
                        });
                }
            };
        }

        function dashboardStockVerticalChart(items, companies, sharedMaterials, defaultCompanyId, exportBase) {
            return {
                items: items || [],
                companies: companies || [],
                sharedMaterials: sharedMaterials || [],
                defaultCompanyId: defaultCompanyId || '',
                effectiveDefaultCompanyId: defaultCompanyId || '',
                exportBase: exportBase,
                chartView: 'grouped',
                snapshotMode: 'now',
                scaleMode: 'qty',
                fShortOnly: false,
                fCompany: defaultCompanyId || '',
                fCategory: 'FG_FGK',
                fSharedMat: '',
                page: 1,
                perPage: 8,
                hoveredItem: null,
                chartItems: [],
                pageItems: [],
                yMax: 100,
                yTicks: [],
                materialBarsCache: {},
                stackedCache: {},

                get availableCompanies() {
                    return this.companies.filter(c => ['CUSTOMER', 'INTERNAL'].includes(c.type));
                },
                get totalPages() {
                    return Math.max(1, Math.ceil(this.chartItems.length / Math.max(1, Number(this.perPage) || 8)));
                },
                get pageStart() {
                    if (this.chartItems.length === 0) return 0;
                    return (this.page - 1) * this.perPage + 1;
                },
                get pageEnd() {
                    return Math.min(this.chartItems.length, this.page * this.perPage);
                },
                exportChart(format) {
                    const params = new URLSearchParams();
                    params.set('format', format || 'xlsx');
                    params.set('snapshot_mode', this.snapshotMode);
                    params.set('source', 'dashboard_detail_stock');
                    params.set('chart_view', this.chartView);
                    params.set('scale_mode', this.scaleMode);
                    if (this.fShortOnly) params.set('short_only', '1');
                    if (this.fCompany) params.set('company_id', this.fCompany);
                    if (this.fCategory) {
                        params.set('group', this.fCategory === 'KOMPONEN' ? 'KOMPONEN_BOM' : this.fCategory);
                    }
                    if (this.fSharedMat) {
                        params.set('material_id', this.fSharedMat);
                    }
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                init() {
                    const hasDefault = this.items.some(
                        it => ['FG', 'FG/KOMPONEN'].includes(it.type) && String(it.company_id) === String(this.fCompany)
                    );
                    if (!hasDefault) {
                        this.fCompany = '';
                        this.effectiveDefaultCompanyId = '';
                    }
                    this.refreshChartData();
                    this.$nextTick(() => {
                        if (this.$refs.stockCompanySelect) {
                            this.$refs.stockCompanySelect.value = String(this.fCompany || '');
                        }
                    });
                },
                goPage(targetPage) {
                    const next = Math.min(Math.max(1, Number(targetPage) || 1), this.totalPages);
                    if (next === this.page) return;
                    this.page = next;
                    this.refreshChartData();
                },
                isItemShort(it) {
                    if (!it) return false;
                    if (Number(it.std_day_2 || 0) > 0 && this.fgGap(it) < 0) return true;
                    const mats = Array.isArray(it.materials_detail) ? it.materials_detail : [];
                    for (let i = 0; i < mats.length; i++) {
                        const md = mats[i];
                        const mStd2 = Number(md.std_day_2 || 0);
                        const mStock = Number(this.snapshotMode === '07' ? (md.stock_07 ?? md.stock ?? 0) : (md.stock ?? 0));
                        if (mStd2 > 0 && Math.round((mStock - mStd2) * 100) / 100 < 0) {
                            return true;
                        }
                    }
                    return false;
                },
                computeChartItems() {
                    return this.items
                        .filter(it => {
                            if (!this.isEligibleProdItem(it)) {
                                return false;
                            }
                            if (this.fSharedMat !== '') {
                                const matId = Number(this.fSharedMat);
                                if (!Array.isArray(it.input_ids) || !it.input_ids.includes(matId)) {
                                    return false;
                                }
                            }
                            if (this.fCompany !== '' && String(it.company_id) !== String(this.fCompany)) {
                                return false;
                            }
                            if (this.fCategory === 'FG_FGK' && !['FG', 'FG/KOMPONEN'].includes(it.type)) {
                                return false;
                            } else if (this.fCategory === 'KOMPONEN' && !(it.type === 'KOMPONEN' && it.has_bom_inputs)) {
                                return false;
                            } else if (!['FG_FGK', 'KOMPONEN', 'ALL_PROD'].includes(this.fCategory) && it.type !== this.fCategory) {
                                return false;
                            }
                            if (this.fShortOnly && !this.isItemShort(it)) {
                                return false;
                            }
                            return true;
                        })
                        .sort((a, b) => {
                            const sA = this.activeStock(a);
                            const sB = this.activeStock(b);
                            if (this.scaleMode === 'days') {
                                const d1A = Number(a.std_day_1 || 0);
                                const d1B = Number(b.std_day_1 || 0);
                                if (d1A > 0 && d1B <= 0) return -1;
                                if (d1A <= 0 && d1B > 0) return 1;
                                if (d1A > 0 && d1B > 0) {
                                    const rA = Math.round((sA / d1A) * 10000) / 10000;
                                    const rB = Math.round((sB / d1B) * 10000) / 10000;
                                    if (Math.abs(rA - rB) > 0.0001) return rA - rB;
                                }
                            }
                            if (sA !== sB) {
                                return sA - sB;
                            }
                            return a.std_day_1 - b.std_day_1;
                        });
                },
                toDaysNum(val, std1) {
                    const s1 = Number(std1 || 0);
                    if (s1 <= 0) return null;
                    return Math.round((Number(val || 0) / s1) * 100) / 100;
                },
                fmtCompactNum(val) {
                    const n = Math.round(Number(val || 0) * 10) / 10;
                    return String(n);
                },
                formatAxisTick(val) {
                    if (this.scaleMode === 'days') {
                        return formatNiceAxisNumber(val) + ' Hr';
                    }
                    return formatNiceAxisNumber(val);
                },
                fgPlotVal(it) {
                    const raw = this.activeStock(it);
                    if (this.scaleMode === 'days') {
                        const d = this.toDaysNum(raw, it?.std_day_1);
                        return d !== null ? d : 0;
                    }
                    return raw;
                },
                fgPlotLabel(it) {
                    if (this.scaleMode === 'days') {
                        const d = this.toDaysNum(this.activeStock(it), it?.std_day_1);
                        return d !== null ? (this.fmtCompactNum(d) + ' Hr') : '-';
                    }
                    return String(this.activeStock(it));
                },
                fgTargetPlotVal(it) {
                    const std2 = Number(it?.std_day_2 || 0);
                    if (std2 <= 0) return 0;
                    return this.scaleMode === 'days' ? 2 : std2;
                },
                wipPlotVal(it) {
                    const raw = this.activeWip(it);
                    if (this.scaleMode === 'days') {
                        const d = this.toDaysNum(raw, it?.std_day_1);
                        return d !== null ? d : 0;
                    }
                    return raw;
                },
                wipPlotLabel(it) {
                    if (this.scaleMode === 'days') {
                        const d = this.toDaysNum(this.activeWip(it), it?.std_day_1);
                        return d !== null ? (this.fmtCompactNum(d) + ' Hr') : '-';
                    }
                    return String(this.activeWip(it));
                },
                matPotPlotVal(it) {
                    const raw = this.activeMatPot(it);
                    if (this.scaleMode === 'days') {
                        const d = this.toDaysNum(raw, it?.std_day_1);
                        return d !== null ? d : 0;
                    }
                    return raw;
                },
                totalPipelinePlotVal(it) {
                    if (this.scaleMode === 'days') {
                        if (Number(it?.std_day_1 || 0) <= 0) return 0;
                        return Math.round((this.fgPlotVal(it) + this.wipPlotVal(it) + this.matPotPlotVal(it)) * 100) / 100;
                    }
                    return this.totalPipeline(it);
                },
                stackedTotalLabel(it) {
                    if (this.scaleMode === 'days') {
                        if (Number(it?.std_day_1 || 0) <= 0) return '-';
                        return this.fmtCompactNum(this.totalPipelinePlotVal(it)) + ' Hr';
                    }
                    return String(this.totalPipeline(it));
                },
                buildStackedSegments(it) {
                    if (!it) return [];
                    if (this.scaleMode === 'days' && Number(it.std_day_1 || 0) <= 0) return [];

                    const fgRaw = this.activeStock(it);
                    const wipRaw = this.activeWip(it);
                    const matRaw = this.activeMatPot(it);

                    const fgPlot = this.fgPlotVal(it);
                    const wipPlot = this.wipPlotVal(it);
                    const matPlot = this.matPotPlotVal(it);

                    const rawSegs = [];
                    if (fgPlot > 0) {
                        rawSegs.push({
                            key: 'fg',
                            val: fgPlot,
                            bg: '#0B5CAD',
                            title: 'Stock FG: ' + fgRaw + ' ' + it.uom + (it.std_day_1 > 0 ? (' (' + this.fmtDays(fgRaw, it.std_day_1) + ')') : '')
                        });
                    }
                    if (wipPlot > 0) {
                        rawSegs.push({
                            key: 'wip',
                            val: wipPlot,
                            bg: '#F59E0B',
                            title: 'WIP: ' + wipRaw + ' ' + it.uom + (it.std_day_1 > 0 ? (' (' + this.fmtDays(wipRaw, it.std_day_1) + ')') : '')
                        });
                    }
                    if (matPlot > 0) {
                        rawSegs.push({
                            key: 'mat',
                            val: matPlot,
                            bg: '#CBD5E1',
                            title: 'Material (konversi BOM): ' + matRaw + ' ' + it.uom + (it.std_day_1 > 0 ? (' (' + this.fmtDays(matRaw, it.std_day_1) + ')') : '')
                        });
                    }

                    if (rawSegs.length === 0) return [];

                    const segs = rawSegs.map(s => ({
                        ...s,
                        px: Math.max(3, this.barPx(s.val))
                    }));

                    const sumPx = segs.reduce((acc, s) => acc + s.px, 0);
                    if (sumPx > 205) {
                        const scale = 205 / sumPx;
                        for (let i = 0; i < segs.length; i++) {
                            segs[i].px = Math.max(2, Math.floor(segs[i].px * scale));
                        }
                    }

                    return segs;
                },
                stackedSegments(it) {
                    if (!it) return [];
                    return this.stackedCache[it.id] || [];
                },
                stackedLabelBottom(it) {
                    const segs = this.stackedSegments(it);
                    const totalPx = segs.length > 0
                        ? segs.reduce((acc, s) => acc + s.px, 0)
                        : 2;
                    return Math.min(216, totalPx + 4);
                },
                refreshChartData() {
                    const list = this.computeChartItems();
                    const per = Math.max(1, Number(this.perPage) || 8);
                    const maxPage = Math.max(1, Math.ceil(list.length / per));
                    if (this.page > maxPage) this.page = maxPage;
                    if (this.page < 1) this.page = 1;

                    const start = (this.page - 1) * per;
                    const pageList = list.slice(start, start + per);

                    const barsCache = {};
                    let maxVal = 0;

                    for (let i = 0; i < pageList.length; i++) {
                        const it = pageList[i];
                        const mBars = this.buildMaterialBars(it);
                        barsCache[it.id] = mBars;

                        if (this.chartView === 'grouped') {
                            let localMax = Math.max(
                                this.fgPlotVal(it),
                                this.wipPlotVal(it),
                                this.fgTargetPlotVal(it)
                            );
                            for (let j = 0; j < mBars.length; j++) {
                                if (mBars[j].plotVal > localMax) localMax = mBars[j].plotVal;
                                if (mBars[j].plotTarget > localMax) localMax = mBars[j].plotTarget;
                            }
                            if (localMax > maxVal) maxVal = localMax;
                        } else {
                            const tot = this.totalPipelinePlotVal(it);
                            if (tot > maxVal) maxVal = tot;
                        }
                    }

                    this.materialBarsCache = barsCache;
                    this.chartItems = list;
                    this.pageItems = pageList;

                    const axis = pageList.length === 0
                        ? computeNiceAxis(0, {
                            integerOnly: this.scaleMode !== 'days',
                            fallbackMax: this.scaleMode === 'days' ? 4 : 100
                        })
                        : computeNiceAxis(maxVal, {
                            integerOnly: this.scaleMode !== 'days' && (maxVal <= 0 || maxVal >= 4),
                            fallbackMax: this.scaleMode === 'days' ? 4 : 10
                        });
                    this.yMax = axis.max;
                    this.yTicks = axis.ticks;

                    const nextStacked = {};
                    for (let i = 0; i < pageList.length; i++) {
                        nextStacked[pageList[i].id] = this.buildStackedSegments(pageList[i]);
                    }
                    this.stackedCache = nextStacked;

                    if (pageList.length > 0) {
                        const stillExists = this.hoveredItem && pageList.some(x => x.id === this.hoveredItem.id);
                        if (!stillExists) {
                            this.hoveredItem = pageList[0];
                        }
                    } else {
                        this.hoveredItem = null;
                    }
                },
                onCategoryChange() {
                    this.page = 1;
                    if (this.fCompany !== '') {
                        const validCompany = this.availableCompanies.some(c => String(c.id) === String(this.fCompany));
                        if (!validCompany || this.computeChartItems().length === 0) {
                            this.fCompany = '';
                        }
                    }
                    this.refreshChartData();
                    this.$nextTick(() => {
                        if (this.$refs.stockCompanySelect) {
                            this.$refs.stockCompanySelect.value = String(this.fCompany || '');
                        }
                    });
                },
                onSharedMatChange() {
                    this.page = 1;
                    if (this.fSharedMat !== '') {
                        this.fCompany = '';
                        this.fCategory = 'ALL_PROD';
                        this.$nextTick(() => {
                            if (this.$refs.stockCompanySelect) {
                                this.$refs.stockCompanySelect.value = '';
                            }
                        });
                    }
                    this.refreshChartData();
                },
                resetStockChart() {
                    this.fCompany = this.effectiveDefaultCompanyId;
                    this.fCategory = 'FG_FGK';
                    this.fSharedMat = '';
                    this.snapshotMode = 'now';
                    this.chartView = 'grouped';
                    this.scaleMode = 'qty';
                    this.fShortOnly = false;
                    this.page = 1;
                    this.refreshChartData();
                    this.$nextTick(() => {
                        if (this.$refs.stockCompanySelect) {
                            this.$refs.stockCompanySelect.value = String(this.fCompany || '');
                        }
                    });
                },
                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : t);
                },
                activeStock(it) {
                    if (!it) return 0;
                    return Number(this.snapshotMode === '07' ? (it.stock_07 ?? it.current_stock ?? 0) : (it.current_stock ?? 0));
                },
                activeWip(it) {
                    if (!it) return 0;
                    return Number(this.snapshotMode === '07' ? (it.wip_07 ?? it.wip_active ?? 0) : (it.wip_active ?? 0));
                },
                activeMatPot(it) {
                    if (!it) return 0;
                    return Number(this.snapshotMode === '07' ? (it.pot_max_07 ?? it.pot_max ?? 0) : (it.pot_max ?? 0));
                },
                totalPipeline(it) {
                    if (!it) return 0;
                    return Math.round((this.activeStock(it) + this.activeWip(it) + this.activeMatPot(it)) * 100) / 100;
                },
                fmtDays(val, std1) {
                    const s1 = Number(std1 || 0);
                    if (s1 <= 0) return '-';
                    const d = Math.round((Number(val || 0) / s1) * 100) / 100;
                    return d + ' Hr';
                },
                fgGap(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 0;
                    return Math.round((this.activeStock(it) - Number(it.std_day_2)) * 100) / 100;
                },
                materialBarsFor(it) {
                    if (!it) return [];
                    return this.materialBarsCache[it.id] || this.buildMaterialBars(it);
                },
                buildMaterialBars(it) {
                    if (!it) return [];
                    const list = Array.isArray(it.materials_detail) ? it.materials_detail : [];
                    const std1 = Number(it.std_day_1 || 0);

                    if (list.length === 0) {
                        return [];
                    }

                    return list.map((md, idx) => {
                        const realStock = Number(this.snapshotMode === '07' ? (md.stock_07 ?? md.stock ?? 0) : (md.stock ?? 0));
                        const matStd1   = Number(md.std_day_1 || 0);
                        const matStd2   = Number(md.std_day_2 || 0);
                        const realGap   = matStd2 > 0 ? Math.round((realStock - matStd2) * 100) / 100 : 0;
                        const isShort   = matStd2 > 0 && realStock < matStd2;
                        const val       = Number(this.snapshotMode === '07' ? (md.make_max_07 ?? md.make_max ?? 0) : (md.make_max ?? 0));
                        const days      = std1 > 0 ? Math.round((val / std1) * 100) / 100 : 0;
                        const matDays   = this.toDaysNum(realStock, matStd1);
                        const uom       = md.uom || '';
                        const gapInfo   = matStd2 > 0
                            ? (realGap < 0 ? (', Kurang ' + Math.abs(realGap) + ' ' + uom) : (realGap > 0 ? (', Lebih +' + realGap + ' ' + uom) : ', Pas'))
                            : '';

                        const plotVal = this.scaleMode === 'days'
                            ? (matDays !== null ? matDays : 0)
                            : realStock;
                        const plotTarget = this.scaleMode === 'days'
                            ? (matStd2 > 0 ? 2 : 0)
                            : matStd2;
                        const plotLabel = this.scaleMode === 'days'
                            ? (matDays !== null ? (this.fmtCompactNum(matDays) + ' Hr') : '-')
                            : String(realStock);

                        return {
                            id: md.id || ('m-' + idx),
                            partName: md.part_name || md.name || 'Material',
                            realStock: realStock,
                            realUom: uom,
                            matStd1: matStd1,
                            matStd2: matStd2,
                            matDaysText: this.fmtDays(realStock, matStd1),
                            matTargetDaysText: matStd2 > 0 ? '2 Hr' : '-',
                            plotVal: plotVal,
                            plotTarget: plotTarget,
                            plotLabel: plotLabel,
                            val: val,
                            days: days,
                            gap: realGap,
                            isShort: isShort,
                            isShared: Boolean(md.is_shared),
                            tooltip: (md.name || 'Material')
                                + ': ' + realStock + ' ' + uom
                                + (matDays !== null ? (' (' + matDays + ' Hr)') : '')
                                + (matStd2 > 0 ? (', Target 2 Hari ' + matStd2 + ' ' + uom) : '')
                                + gapInfo
                                + (md.is_shared ? ', SHARED RM' : '')
                        };
                    });
                },
                groupMinWidth(it) {
                    const barCount = this.materialBarsFor(it).length + 2;
                    return Math.max(116, barCount * 38 + 20);
                },
                groupBoxStyle(it) {
                    const minW = this.groupMinWidth(it);
                    const maxW = minW + 44;
                    const active = this.hoveredItem && this.hoveredItem.id === it.id
                        ? ' background: var(--sunk);'
                        : '';
                    return `height: 225px; min-width: ${minW}px; max-width: ${maxW}px; padding: 0 8px;${active}`;
                },
                groupLabelStyle(it) {
                    const minW = this.groupMinWidth(it);
                    const maxW = minW + 44;
                    return `min-width: ${minW}px; max-width: ${maxW}px;`;
                },
                statusBadgeText(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 'TANPA TARGET';
                    const gap = this.fgGap(it);
                    if (gap < 0) return 'KURANG ' + Math.abs(gap);
                    return 'CUKUP';
                },
                statusBdgClass(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 'bdg-neu';
                    return this.fgGap(it) < 0 ? 'bdg-crit' : 'bdg-good';
                },
                isEligibleProdItem(it) {
                    if (['FG', 'FG/KOMPONEN'].includes(it.type)) return true;
                    if (it.type === 'KOMPONEN' && it.has_bom_inputs) return true;
                    return false;
                },
                barPx(val) {
                    const v = Number(val || 0);
                    if (v <= 0 || this.yMax <= 0) return 0;
                    return Math.min(205, Math.round((v / this.yMax) * 205));
                },
                markerPx(val) {
                    const v = Number(val || 0);
                    if (v <= 0 || this.yMax <= 0) return 0;
                    return Math.min(202, Math.max(4, Math.round((v / this.yMax) * 205)));
                },
                valLabelBottom(val, targetVal = 0) {
                    const v     = Number(val || 0);
                    const t     = Number(targetVal || 0);
                    const valPx = v > 0 ? Math.max(3, this.barPx(v)) : 2;
                    let btm     = valPx + 4;
                    if (t > 0) {
                        const tgtPx = this.markerPx(t);
                        if (tgtPx >= valPx - 2 && tgtPx <= valPx + 18) {
                            btm = Math.max(btm, tgtPx + 5);
                        }
                    }
                    return Math.min(216, btm);
                }
            };
        }

        function dashboardMaterialDistributionChart(items, companies, exportBase) {
            return {
                items: (items || []).filter(it => ['RM', 'KOMPONEN'].includes(it.type) && it.downstream),
                companies: companies || [],
                exportBase: exportBase,
                snapshotMode: 'now',
                scaleMode: 'qty',
                fShortOnly: false,
                fType: '',
                fCompany: '',
                fItemId: '',
                page: 1,
                perPage: 10,
                distItems: [],
                pageDistItems: [],
                selectedItem: null,
                distYMax: 100,
                distYTicks: [],
                distStackedCache: {},
                expandedWipKeys: {},

                get availableCompanies() {
                    return this.companies.filter(c => ['SUPPLIER', 'INTERNAL'].includes(c.type));
                },
                get totalPages() {
                    return Math.max(1, Math.ceil(this.distItems.length / Math.max(1, Number(this.perPage) || 10)));
                },
                get pageStart() {
                    if (this.distItems.length === 0) return 0;
                    return (this.page - 1) * this.perPage + 1;
                },
                get pageEnd() {
                    return Math.min(this.distItems.length, this.page * this.perPage);
                },
                get materialOptions() {
                    return this.items.filter(it => {
                        if (this.fType !== '' && it.type !== this.fType) return false;
                        if (this.fCompany !== '' && String(it.company_id) !== String(this.fCompany)) return false;
                        return true;
                    });
                },
                get selectedTrace() {
                    if (!this.selectedItem || !this.selectedItem.downstream) return [];
                    const raw = Array.isArray(this.selectedItem.downstream.trace)
                        ? this.selectedItem.downstream.trace
                        : [];
                    const is07 = this.snapshotMode === '07';
                    const result = [];

                    for (let i = 0; i < raw.length; i++) {
                        const tr = raw[i];
                        if (!tr.is_wip_group) {
                            result.push(tr);
                            continue;
                        }

                        const activeLots = (Array.isArray(tr.lots) ? tr.lots : []).filter(lot => {
                            const c = Number(is07 ? (lot.contrib_07 ?? 0) : (lot.contrib_live ?? 0));
                            return c > 0;
                        });
                        const grpContrib = Number(is07 ? (tr.contrib_07 ?? 0) : (tr.contrib_live ?? 0));

                        if (grpContrib > 0 && activeLots.length > 0) {
                            result.push({
                                ...tr,
                                lot_count: activeLots.length,
                                lots: activeLots
                            });
                        }
                    }

                    return result;
                },
                init() {
                    this.refreshDistData();
                },
                goPage(targetPage) {
                    const next = Math.min(Math.max(1, Number(targetPage) || 1), this.totalPages);
                    if (next === this.page) return;
                    this.page = next;
                    this.refreshDistData();
                },
                toggleWip(key) {
                    if (!key) return;
                    this.expandedWipKeys = {
                        ...this.expandedWipKeys,
                        [key]: !this.expandedWipKeys[key]
                    };
                },
                isWipExpanded(key) {
                    return Boolean(key && this.expandedWipKeys[key]);
                },
                exportDist(format) {
                    const params = new URLSearchParams();
                    params.set('format', format || 'xlsx');
                    params.set('snapshot_mode', this.snapshotMode);
                    params.set('scale_mode', this.scaleMode);
                    if (this.fShortOnly) params.set('short_only', '1');
                    if (this.fType) params.set('type', this.fType);
                    if (this.fCompany) params.set('company_id', this.fCompany);
                    if (this.fItemId) params.set('item_id', this.fItemId);
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                dsVal(it, field) {
                    if (!it || !it.downstream) return 0;
                    const suffix = this.snapshotMode === '07' ? '_07' : '_live';
                    return Number(it.downstream[field + suffix] ?? 0);
                },
                dsPlotVal(it, field) {
                    const raw = this.dsVal(it, field);
                    if (this.scaleMode === 'days') {
                        const s1 = Number(it?.std_day_1 || 0);
                        if (s1 <= 0) return 0;
                        return Math.round((raw / s1) * 100) / 100;
                    }
                    return raw;
                },
                dsTotalPlotVal(it) {
                    if (this.scaleMode === 'days') {
                        if (Number(it?.std_day_1 || 0) <= 0) return 0;
                        return Math.round((
                            this.dsPlotVal(it, 'warehouse')
                            + this.dsPlotVal(it, 'machine')
                            + this.dsPlotVal(it, 'komponen')
                            + this.dsPlotVal(it, 'fg')
                        ) * 100) / 100;
                    }
                    return this.dsVal(it, 'total');
                },
                fmtCompactNum(val) {
                    const n = Math.round(Number(val || 0) * 10) / 10;
                    return String(n);
                },
                formatDistAxisTick(val) {
                    if (this.scaleMode === 'days') {
                        return formatNiceAxisNumber(val) + ' Hr';
                    }
                    return formatNiceAxisNumber(val);
                },
                distTotalLabel(it) {
                    if (this.scaleMode === 'days') {
                        if (Number(it?.std_day_1 || 0) <= 0) return '-';
                        return this.fmtCompactNum(this.dsTotalPlotVal(it)) + ' Hr';
                    }
                    return String(this.dsVal(it, 'total'));
                },
                buildDistStackedSegments(it) {
                    if (!it) return [];
                    if (this.scaleMode === 'days' && Number(it.std_day_1 || 0) <= 0) return [];

                    const layers = [
                        { key: 'fg',        label: 'Terpasang di FG',       bg: '#0B7A6B' },
                        { key: 'komponen',  label: 'Terpasang di Komponen', bg: '#64748B' },
                        { key: 'machine',   label: 'WIP di Mesin',          bg: '#F59E0B' },
                        { key: 'warehouse', label: (it.downstream?.warehouse_label || 'Gudang Asal'), bg: '#0B5CAD' }
                    ];

                    const rawSegs = [];
                    for (let i = 0; i < layers.length; i++) {
                        const l = layers[i];
                        const rawVal = this.dsVal(it, l.key);
                        const plotVal = this.dsPlotVal(it, l.key);
                        if (plotVal > 0) {
                            rawSegs.push({
                                key: l.key,
                                val: plotVal,
                                bg: l.bg,
                                title: l.label + ': ' + rawVal + ' ' + it.uom + (it.std_day_1 > 0 ? (' (' + this.fmtDays(rawVal, it.std_day_1) + ')') : '')
                            });
                        }
                    }

                    if (rawSegs.length === 0) return [];

                    const segs = rawSegs.map(s => ({
                        ...s,
                        px: Math.max(3, this.distBarPx(s.val))
                    }));

                    const sumPx = segs.reduce((acc, s) => acc + s.px, 0);
                    if (sumPx > 205) {
                        const scale = 205 / sumPx;
                        for (let i = 0; i < segs.length; i++) {
                            segs[i].px = Math.max(2, Math.floor(segs[i].px * scale));
                        }
                    }

                    return segs;
                },
                distStackedSegments(it) {
                    if (!it) return [];
                    return this.distStackedCache[it.id] || [];
                },
                traceNodeQtyText(tr) {
                    const raw = this.snapshotMode === '07' ? tr.node_qty_07 : tr.node_qty_live;
                    if (raw === null || raw === undefined) return '-';
                    const uom = tr.item_uom ? (' ' + tr.item_uom) : '';
                    return Number(raw) + uom;
                },
                traceContrib(tr) {
                    return Number(this.snapshotMode === '07' ? (tr.contrib_07 ?? 0) : (tr.contrib_live ?? 0));
                },
                lotNodeQty(lot) {
                    return Number(this.snapshotMode === '07' ? (lot.node_qty_07 ?? 0) : (lot.node_qty_live ?? 0));
                },
                lotContrib(lot) {
                    return Number(this.snapshotMode === '07' ? (lot.contrib_07 ?? 0) : (lot.contrib_live ?? 0));
                },
                refreshDistData() {
                    const list = this.items
                        .filter(it => {
                            if (this.fType !== '' && it.type !== this.fType) return false;
                            if (this.fCompany !== '' && String(it.company_id) !== String(this.fCompany)) return false;
                            if (this.fItemId !== '' && String(it.id) !== String(this.fItemId)) return false;
                            if (this.fShortOnly && !(Number(it.std_day_2 || 0) > 0 && this.warehouseGap(it) < 0)) return false;
                            return true;
                        })
                        .sort((a, b) => {
                            if (this.scaleMode === 'days') {
                                const s1A = Number(a.std_day_1 || 0);
                                const s1B = Number(b.std_day_1 || 0);
                                if (s1A > 0 && s1B <= 0) return -1;
                                if (s1A <= 0 && s1B > 0) return 1;
                                if (s1A > 0 && s1B > 0) {
                                    const dA = this.dsTotalPlotVal(a);
                                    const dB = this.dsTotalPlotVal(b);
                                    if (Math.abs(dB - dA) > 0.0001) return dB - dA;
                                }
                            } else {
                                const tA = this.dsVal(a, 'total');
                                const tB = this.dsVal(b, 'total');
                                if (tB !== tA) return tB - tA;
                            }
                            return String(a.part_name || '').localeCompare(String(b.part_name || ''));
                        });

                    const per = Math.max(1, Number(this.perPage) || 10);
                    const maxPage = Math.max(1, Math.ceil(list.length / per));
                    if (this.page > maxPage) this.page = maxPage;
                    if (this.page < 1) this.page = 1;

                    const start = (this.page - 1) * per;
                    const pageList = list.slice(start, start + per);

                    let maxVal = 0;
                    for (let i = 0; i < pageList.length; i++) {
                        const tot = this.dsTotalPlotVal(pageList[i]);
                        if (tot > maxVal) maxVal = tot;
                    }

                    this.distItems = list;
                    this.pageDistItems = pageList;

                    const axis = pageList.length === 0
                        ? computeNiceAxis(0, {
                            integerOnly: this.scaleMode !== 'days',
                            fallbackMax: this.scaleMode === 'days' ? 4 : 100
                        })
                        : computeNiceAxis(maxVal, {
                            integerOnly: this.scaleMode !== 'days' && (maxVal <= 0 || maxVal >= 4),
                            fallbackMax: this.scaleMode === 'days' ? 4 : 10
                        });
                    this.distYMax = axis.max;
                    this.distYTicks = axis.ticks;

                    const nextSegs = {};
                    for (let i = 0; i < pageList.length; i++) {
                        nextSegs[pageList[i].id] = this.buildDistStackedSegments(pageList[i]);
                    }
                    this.distStackedCache = nextSegs;

                    if (pageList.length > 0) {
                        const stillExists = this.selectedItem && pageList.some(x => x.id === this.selectedItem.id);
                        if (!stillExists) {
                            this.selectedItem = pageList[0];
                        }
                    } else {
                        this.selectedItem = null;
                    }
                },
                onDistTypeChange() {
                    this.page = 1;
                    if (this.fItemId !== '' && !this.materialOptions.some(m => String(m.id) === String(this.fItemId))) {
                        this.fItemId = '';
                    }
                    this.refreshDistData();
                    this.$nextTick(() => {
                        if (this.$refs.distMaterialSelect) {
                            this.$refs.distMaterialSelect.value = String(this.fItemId || '');
                        }
                    });
                },
                onDistCompanyChange() {
                    this.page = 1;
                    if (this.fItemId !== '' && !this.materialOptions.some(m => String(m.id) === String(this.fItemId))) {
                        this.fItemId = '';
                    }
                    this.refreshDistData();
                    this.$nextTick(() => {
                        if (this.$refs.distMaterialSelect) {
                            this.$refs.distMaterialSelect.value = String(this.fItemId || '');
                        }
                    });
                },
                resetDistFilters() {
                    this.fType = '';
                    this.fCompany = '';
                    this.fItemId = '';
                    this.snapshotMode = 'now';
                    this.scaleMode = 'qty';
                    this.fShortOnly = false;
                    this.page = 1;
                    this.expandedWipKeys = {};
                    this.refreshDistData();
                    this.$nextTick(() => {
                        if (this.$refs.distCompanySelect) this.$refs.distCompanySelect.value = '';
                        if (this.$refs.distMaterialSelect) this.$refs.distMaterialSelect.value = '';
                    });
                },
                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : t);
                },
                stageSwatchClass(stage) {
                    if (stage === 'warehouse') return 'dsw-fg';
                    if (stage === 'machine') return 'dsw-wip';
                    if (stage === 'komponen') return 'dsw-komp';
                    if (stage === 'fg') return 'dsw-fg-emb';
                    return 'dsw-mat';
                },
                fmtDays(val, std1) {
                    const s1 = Number(std1 || 0);
                    if (s1 <= 0) return '-';
                    const d = Math.round((Number(val || 0) / s1) * 100) / 100;
                    return d + ' Hr';
                },
                warehouseGap(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 0;
                    return Math.round((this.dsVal(it, 'warehouse') - Number(it.std_day_2)) * 100) / 100;
                },
                warehouseBadgeText(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 'TANPA TARGET';
                    const gap = this.warehouseGap(it);
                    if (gap < 0) return 'KURANG ' + Math.abs(gap);
                    return 'CUKUP';
                },
                warehouseBdgClass(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 'bdg-neu';
                    return this.warehouseGap(it) < 0 ? 'bdg-crit' : 'bdg-good';
                },
                distBarPx(val) {
                    const v = Number(val || 0);
                    if (v <= 0 || this.distYMax <= 0) return 0;
                    return Math.min(205, Math.round((v / this.distYMax) * 205));
                },
                distLabelBottom(it) {
                    const segs = this.distStackedSegments(it);
                    const totalPx = segs.length > 0
                        ? segs.reduce((acc, s) => acc + s.px, 0)
                        : 2;
                    return Math.min(216, totalPx + 4);
                }
            };
        }

        function dashboardDelayVerticalCharts(delays, companies, reasons, defaultYear, exportBase) {
            const ALL_MONTHS = [
                { num: 1, short: 'Jan', full: 'Januari' },
                { num: 2, short: 'Feb', full: 'Februari' },
                { num: 3, short: 'Mar', full: 'Maret' },
                { num: 4, short: 'Apr', full: 'April' },
                { num: 5, short: 'Mei', full: 'Mei' },
                { num: 6, short: 'Jun', full: 'Juni' },
                { num: 7, short: 'Jul', full: 'Juli' },
                { num: 8, short: 'Agu', full: 'Agustus' },
                { num: 9, short: 'Sep', full: 'September' },
                { num: 10, short: 'Okt', full: 'Oktober' },
                { num: 11, short: 'Nov', full: 'November' },
                { num: 12, short: 'Des', full: 'Desember' }
            ];

            return {
                delays: delays || [],
                companies: companies || [],
                reasons: reasons || [],
                defaultYear: defaultYear || '',
                exportBase: exportBase,
                allMonths: ALL_MONTHS,
                fYear: defaultYear || '',
                fCompany: '',
                selectedMonths: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
                filteredDelays: [],
                activeMonthsLegend: [],
                monthColorMap: {},
                companyGroups: [],
                compYMax: 4,
                compYTicks: [],
                partFrequencyList: [],
                reasonGroups: [],
                reasonYMax: 4,
                reasonYTicks: [],
                reasonSummaryList: [],

                init() {
                    this.refreshDelayData();
                },
                exportDelays(format) {
                    const params = new URLSearchParams();
                    params.set('format', format || 'xlsx');
                    params.set('source', 'dashboard_delay');
                    if (this.fYear) params.set('year', this.fYear);
                    if (this.fCompany) params.set('company_id', this.fCompany);
                    if (Array.isArray(this.selectedMonths) && this.selectedMonths.length > 0 && this.selectedMonths.length < 12) {
                        params.set('months', this.selectedMonths.join(','));
                    }
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                toggleMonth(mNum) {
                    if (this.selectedMonths.includes(mNum)) {
                        if (this.selectedMonths.length > 1) {
                            this.selectedMonths = this.selectedMonths.filter(x => x !== mNum);
                        }
                    } else {
                        this.selectedMonths.push(mNum);
                        this.selectedMonths.sort((a, b) => a - b);
                    }
                    this.refreshDelayData();
                },
                selectAllMonths() {
                    this.selectedMonths = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
                    this.refreshDelayData();
                },
                resetDelayFilter() {
                    this.fYear = this.defaultYear;
                    this.fCompany = '';
                    this.selectedMonths = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
                    this.refreshDelayData();
                },
                monthColor(mKey) {
                    return this.monthColorMap[String(mKey)] || 'rgb(11,74,142)';
                },
                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : t);
                },
                formatDelayAxisTick(val) {
                    return formatNiceAxisNumber(val);
                },
                refreshDelayData() {
                    const filtered = this.delays.filter(d => {
                        if (this.fYear !== '' && String(d.year) !== String(this.fYear)) return false;
                        if (this.fCompany !== '' && String(d.company_id) !== String(this.fCompany)) return false;
                        if (!this.selectedMonths.includes(Number(d.month_num))) return false;
                        return true;
                    });
                    this.filteredDelays = filtered;

                    const showYear = this.fYear === '';
                    const legMap = {};
                    const compMap = {};
                    const partMap = {};
                    const reasonMap = {};
                    const reasonSumMap = {};

                    filtered.forEach(d => {
                        const mNum = Number(d.month_num);
                        const mKey = String(d.month_key || (d.year + '-' + String(mNum).padStart(2, '0')));
                        const mObj = ALL_MONTHS.find(x => x.num === mNum);

                        if (!legMap[mKey]) {
                            legMap[mKey] = {
                                month_key: mKey,
                                month_num: mNum,
                                label: showYear ? d.month_label : (mObj ? mObj.full : d.month_label)
                            };
                        }

                        const cid = d.company_id;
                        if (!compMap[cid]) {
                            compMap[cid] = {
                                company_id: cid,
                                company_code: d.company_code,
                                company_name: d.company_name,
                                total: 0,
                                monthMap: {}
                            };
                        }
                        compMap[cid].total++;
                        if (!compMap[cid].monthMap[mKey]) {
                            compMap[cid].monthMap[mKey] = {
                                month_key: mKey,
                                month_num: mNum,
                                month_short: showYear ? d.month_short : (mObj ? mObj.short : d.month_short),
                                month_label: d.month_label,
                                count: 0
                            };
                        }
                        compMap[cid].monthMap[mKey].count++;

                        const pk = d.company_code + '|' + d.item_id;
                        if (!partMap[pk]) {
                            partMap[pk] = {
                                key: pk,
                                part_no: d.part_no,
                                part_name: d.part_name,
                                item_type: d.item_type,
                                company_code: d.company_code,
                                count: 0
                            };
                        }
                        partMap[pk].count++;

                        const r = d.problem_reason;
                        if (!reasonMap[r]) {
                            reasonMap[r] = { reason: r, total: 0, monthMap: {} };
                        }
                        reasonMap[r].total++;
                        if (!reasonMap[r].monthMap[mKey]) {
                            reasonMap[r].monthMap[mKey] = {
                                month_key: mKey,
                                month_num: mNum,
                                month_short: showYear ? d.month_short : (mObj ? mObj.short : d.month_short),
                                month_label: d.month_label,
                                count: 0
                            };
                        }
                        reasonMap[r].monthMap[mKey].count++;

                        if (!reasonSumMap[r]) {
                            reasonSumMap[r] = { reason: r, total: 0, itemsMap: {} };
                        }
                        reasonSumMap[r].total++;
                        if (!reasonSumMap[r].itemsMap[d.item_id]) {
                            reasonSumMap[r].itemsMap[d.item_id] = {
                                part_no: d.part_no,
                                part_name: d.part_name,
                                count: 0
                            };
                        }
                        reasonSumMap[r].itemsMap[d.item_id].count++;
                    });

                    const legend = Object.values(legMap).sort((a, b) => a.month_key.localeCompare(b.month_key));
                    this.activeMonthsLegend = legend;

                    const colorMap = {};
                    const n = legend.length;
                    const aRgb = [188, 211, 234];
                    const bRgb = [11, 74, 142];
                    legend.forEach((m, i) => {
                        const t = n <= 1 ? 1 : i / (n - 1);
                        colorMap[String(m.month_key)] = 'rgb(' + aRgb.map((v, k) => Math.round(v + (bRgb[k] - v) * t)).join(',') + ')';
                    });
                    this.monthColorMap = colorMap;

                    let cMax = 0;
                    this.companyGroups = Object.values(compMap)
                        .map(g => {
                            const months = Object.values(g.monthMap).sort((a, b) => a.month_key.localeCompare(b.month_key));
                            months.forEach(mb => { if (mb.count > cMax) cMax = mb.count; });
                            return { ...g, months };
                        })
                        .sort((a, b) => b.total - a.total);
                    const compAxis = computeNiceAxis(cMax, { integerOnly: true, fallbackMax: 4 });
                    this.compYMax = compAxis.max;
                    this.compYTicks = compAxis.ticks;

                    this.partFrequencyList = Object.values(partMap).sort((a, b) => b.count - a.count);

                    let rMax = 0;
                    this.reasonGroups = Object.values(reasonMap)
                        .map(g => {
                            const months = Object.values(g.monthMap).sort((a, b) => a.month_key.localeCompare(b.month_key));
                            months.forEach(mb => { if (mb.count > rMax) rMax = mb.count; });
                            return { ...g, months };
                        })
                        .sort((a, b) => b.total - a.total);
                    const reasonAxis = computeNiceAxis(rMax, { integerOnly: true, fallbackMax: 4 });
                    this.reasonYMax = reasonAxis.max;
                    this.reasonYTicks = reasonAxis.ticks;

                    this.reasonSummaryList = Object.values(reasonSumMap)
                        .map(g => ({
                            reason: g.reason,
                            total: g.total,
                            items: Object.values(g.itemsMap).sort((a, b) => b.count - a.count)
                        }))
                        .sort((a, b) => b.total - a.total);
                }
            };
        }
    </script>
</x-app-layout>