<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Stock Adjustment"
                       subtitle="Penyesuaian saldo stok fisik gudang dan akurasi Stock Opname.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-stock-adj', 'xlsx')"
                            title="Export data Stock Adjustment sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Excel</span>
                    </button>
                    <button type="button" class="btn" @click="$dispatch('export-stock-adj', 'pdf')"
                            title="Export Berita Acara Stock Adjustment sesuai filter aktif ke PDF">
                        <x-icon name="file-text" />
                        <span>PDF</span>
                    </button>
                    <a href="{{ route('stock_adjustments.index', ['mode' => 'scanner']) }}" class="btn">
                        <x-icon name="scan" />
                        <span>Scan</span>
                    </a>
                    <button type="button" class="btn btn-primary" @click="$dispatch('open-add-adj')">
                        <x-icon name="plus" />
                        <span>Input Adjustment</span>
                    </button>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $itemsJs = $items->map(fn ($it) => [
            'id'           => $it->id,
            'part_no'      => $it->part_no ?: '-',
            'part_name'    => $it->part_name,
            'type'         => $it->type,
            'uom'          => $it->uom,
            'company_code' => $it->company?->company_code ?? 'INTERNAL',
            'stock'        => floatval($it->inventoryStock?->current_stock ?? 0),
        ])->values();

        $reopenAdd = ($errors->any() || session('error')) && old('_modal') === 'add';
        $oldAddPayload = [
            'item_id'         => $reopenAdd ? (string) old('item_id', '') : '',
            'adjustment_type' => $reopenAdd ? (string) old('adjustment_type', $types[0] ?? 'STOCK OPNAME') : ($types[0] ?? 'STOCK OPNAME'),
            'qty_actual'      => $reopenAdd ? (string) old('qty_actual', '') : '',
            'qty_diff'        => $reopenAdd ? (string) old('qty_diff', '') : '',
            'input_mode'      => $reopenAdd ? (string) old('input_mode', 'actual') : 'actual',
            'notes'           => $reopenAdd ? (string) old('notes', '') : '',
        ];

        $hpMeta = [
            'period'      => $historyPeriod['period'] ?? '30d',
            'start_date'  => $historyPeriod['start_date'] ?? '',
            'end_date'    => $historyPeriod['end_date'] ?? '',
            'loaded_from' => $historyPeriod['loaded_from'] ?? '',
            'loaded_to'   => $historyPeriod['loaded_to'] ?? '',
        ];
    @endphp

    <div class="panel"
         x-data="stockAdjPage({{ $adjustments->count() }}, {{ Js::from($itemsJs) }}, {{ $reopenAdd ? 'true' : 'false' }}, {{ Js::from($oldAddPayload) }}, {{ Js::from(route('exports.stock_adjustments')) }}, {{ Js::from(route('stock_adjustments.index')) }}, {{ Js::from($hpMeta) }})"
         @open-add-adj.window="addOpen = true; addError = ''"
         @export-stock-adj.window="exportData($event.detail)"
         x-init="initOld(); recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Riwayat Stock Adjustment</span>
                <span class="count-chip"><span x-text="visibleCount"></span><span>DATA</span></span>
                <span class="count-chip count-chip-sub" x-show="visibleStoCount > 0" x-cloak
                      :title="'Rata-rata akurasi dari ' + visibleStoCount + ' data STOCK OPNAME yang tampil'">
                    <span>RATA STO:</span>
                    <span x-text="fmtAccuracyPct(avgStoAccuracy)"></span>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <select x-ref="periodSelect" x-model="period" @change="changePeriod()"
                        class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0"
                        title="Rentang data yang dimuat dari server">
                    <option value="30d">30 Hari</option>
                    <option value="90d">90 Hari</option>
                    <option value="all">Semua Data</option>
                    <option value="custom" x-show="period === 'custom'" x-cloak>Rentang Tanggal</option>
                </select>

                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari Part / Catatan / Petugas PPIC..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto">
                    <span class="text-[11px] font-semibold text-slate-500">Tgl</span>
                    <input type="date" x-model="startDate"
                           @change="onDateChange('start')"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32">
                    <span class="text-slate-400">–</span>
                    <input type="date" x-model="endDate" :min="startDate" @change="onDateChange('end')"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32">
                </div>

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto"
                     title="Filter jam harian per shift (mendukung shift malam lintas tengah malam, mis. 22:00–06:00)">
                    <span class="text-[11px] font-semibold text-slate-500">Jam/Hr</span>
                    <input type="time" x-model="startTime" @change="recalc()" class="h-8 text-xs px-2 flex-1 min-w-[85px] sm:flex-none sm:w-24">
                    <span class="text-slate-400">–</span>
                    <input type="time" x-model="endTime" @change="recalc()" class="h-8 text-xs px-2 flex-1 min-w-[85px] sm:flex-none sm:w-24">
                </div>

                <select x-model="fAdjType" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Kategori</option>
                    @foreach($types as $t)
                        <option value="{{ $t }}">{{ $t }}</option>
                    @endforeach
                </select>

                <div class="inline-flex items-center gap-1.5" title="Tampilkan item STOCK OPNAME dengan akurasi di bawah nilai ini">
                    <span class="text-[11px] font-semibold text-slate-500">Akurasi &lt;</span>
                    <input type="number" x-model="fAccBelow" @input="recalc()"
                           min="0" max="100" step="0.01" placeholder="%"
                           aria-label="Filter akurasi STO di bawah persen"
                           class="num h-8 text-xs px-2 w-16">
                </div>

                <select x-model="sortBy" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" aria-label="Urutkan data">
                    <option value="latest">Urut: Terbaru</option>
                    <option value="accuracy_asc">Urut: Akurasi Terendah</option>
                    <option value="accuracy_desc">Urut: Akurasi Tertinggi</option>
                </select>

                <button type="button"
                        x-show="q || startDate || endDate || startTime || endTime || fAdjType || String(fAccBelow).trim() !== '' || sortBy !== 'latest' || period === 'custom'" x-cloak
                        @click="resetFilter()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[4%] text-center">No</th>
                        <th class="w-[12%] col-time">Tanggal &amp; Waktu</th>
                        <th class="w-[11%]">Petugas PPIC</th>
                        <th class="w-[19%]">Part No &amp; Part Name</th>
                        <th class="w-[7%] text-center">Tipe</th>
                        <th class="w-[10%] text-center">Kategori</th>
                        <th class="num w-[7%]">Stock Sistem</th>
                        <th class="num w-[7%]">Stock Aktual</th>
                        <th class="num w-[8%]">Selisih (+/-)</th>
                        <th class="num w-[6%]">Akurasi</th>
                        <th class="w-[9%]">Catatan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($adjustments as $idx => $adj)
                        @php
                            $dt       = \Carbon\Carbon::parse($adj->date_time);
                            $uName    = $adj->user?->name ?? 'PPIC';
                            $uRole    = $adj->user?->role_label ?? 'PPIC';
                            $partNo   = $adj->item?->part_no ?: '-';
                            $partName = $adj->item?->part_name ?? '-';
                            $itemType = $adj->item?->type ?? '-';
                            $uom      = $adj->item?->uom ?? '';
                            $compCode = $adj->item?->company?->company_code ?? 'INTERNAL';
                            $tyCls    = 'ty-' . ($itemType === 'FG/KOMPONEN' ? 'FGK' : $itemType);
                            $diff     = floatval($adj->qty_diff);
                            $accPct   = $adj->accuracy_pct;
                            $accLabel = $adj->accuracy_label;
                            $catPill  = match ($adj->adjustment_type) {
                                'LOSS'                       => 'pill-crit',
                                'SURPLUS', 'FOUND', 'REPAIR' => 'pill-good',
                                'STOCK OPNAME'               => 'pill-info',
                                default                      => 'pill-neu',
                            };
                        @endphp
                        <tr data-row
                            data-orig-idx="{{ $idx }}"
                            data-search="{{ strtolower($partNo . ' ' . $partName . ' ' . $compCode . ' ' . $uName . ' ' . $adj->adjustment_type . ' ' . ($adj->notes ?? '')) }}"
                            data-date="{{ $dt->format('Y-m-d') }}"
                            data-time="{{ $dt->format('H:i') }}"
                            data-adjtype="{{ $adj->adjustment_type }}"
                            data-acc="{{ $accPct !== null ? $accPct : '' }}"
                            x-show="matchRow($el)">
                            <td class="text-center num font-semibold text-slate-500" data-col-no>{{ $idx + 1 }}</td>
                            <td class="num col-time text-left whitespace-nowrap">
                                <div class="font-semibold text-slate-900">{{ $dt->format('d M Y') }}</div>
                                <div class="text-xs text-slate-500">{{ $dt->format('H:i') }} WIB</div>
                            </td>
                            <td>
                                <div class="font-semibold text-slate-900">{{ $uName }}</div>
                                <div class="text-[11px] text-slate-500">{{ $uRole }}</div>
                            </td>
                            <td>
                                <div class="num text-xs font-bold text-accent">{{ $partNo }}</div>
                                <div class="font-semibold text-slate-900">{{ $partName }}</div>
                                <div class="text-[11px] text-slate-500">{{ $compCode }}</div>
                            </td>
                            <td class="text-center">
                                <span class="ty {{ $tyCls }}">{{ $itemType }}</span>
                            </td>
                            <td class="text-center">
                                <span class="pill {{ $catPill }}">{{ $adj->adjustment_type }}</span>
                            </td>
                            <td class="num text-slate-600 whitespace-nowrap">
                                {{ floatval($adj->qty_system) }} <span class="text-[11px] text-slate-400">{{ $uom }}</span>
                            </td>
                            <td class="num font-semibold text-slate-900 whitespace-nowrap">
                                {{ floatval($adj->qty_actual) }} <span class="text-[11px] text-slate-500">{{ $uom }}</span>
                            </td>
                            <td class="num whitespace-nowrap">
                                <span class="text-[13.5px] font-bold {{ $diff > 0 ? 'text-emerald-700' : ($diff < 0 ? 'text-rose-700' : 'text-slate-700') }}">
                                    {{ $diff > 0 ? '+' : '' }}{{ $diff }}
                                </span>
                                <span class="text-[11px] text-slate-500">{{ $uom }}</span>
                            </td>
                            <td class="num whitespace-nowrap {{ $accPct !== null ? 'font-semibold text-slate-900' : 'text-slate-400' }}">
                                {{ $accLabel }}
                            </td>
                            <td class="text-xs text-slate-600 break-words">
                                {{ $adj->notes ?: '-' }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="11"><div class="empty">Belum ada data transaksi Stock Adjustment pada periode ini.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL INPUT STOCK ADJUSTMENT (2 Panel Abu) --}}
        <div x-show="addOpen" x-cloak class="modal-backdrop" @click.self="addOpen = false" @keydown.escape.window="addOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Input Stock Adjustment">
                <div class="panel-head">
                    <h3 class="panel-title">Input Stock Adjustment</h3>
                    <button type="button" class="act-btn" @click="addOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('stock_adjustments.store') }}" method="POST" novalidate
                      @submit.prevent="submitAdd($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="_modal" value="add">
                    <input type="hidden" name="input_mode" :value="inputMode">
                    <input type="hidden" name="expected_qty_system" :value="qtySystem">

                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Pratinjau Penyesuaian</div>
                            <template x-if="selectedItem">
                                <div class="sumc">
                                    <div class="dlg-code num" x-text="selectedItem.part_no"></div>
                                    <div class="dlg-name" x-text="selectedItem.part_name"></div>
                                    <div class="flex items-center gap-2 mt-1">
                                        <span class="ty" :class="'ty-' + (selectedItem.type === 'FG/KOMPONEN' ? 'FGK' : selectedItem.type)" x-text="selectedItem.type"></span>
                                        <span class="text-xs font-semibold text-slate-500" x-text="selectedItem.company_code"></span>
                                    </div>
                                </div>
                            </template>
                            <template x-if="!selectedItem">
                                <p class="hint">Pilih item aktif untuk melihat saldo sistem dan simulasi selisih.</p>
                            </template>

                            <div class="dlg-list" x-show="selectedItem">
                                <div><span>Stock Sistem</span><b class="num" x-text="qtySystem + ' ' + (selectedItem?.uom || '')"></b></div>
                                <div><span>Stock Aktual</span><b class="num text-slate-900" x-text="resultActual + ' ' + (selectedItem?.uom || '')"></b></div>
                                <div>
                                    <span>Selisih (+/-)</span>
                                    <b class="num"
                                       :class="resultDiff > 0 ? 'text-emerald-700' : (resultDiff < 0 ? 'text-rose-700' : 'text-slate-700')"
                                       x-text="(resultDiff > 0 ? '+' : '') + resultDiff + ' ' + (selectedItem?.uom || '')"></b>
                                </div>
                                <div x-show="adjType === 'STOCK OPNAME'">
                                    <span>Akurasi STO</span>
                                    <b class="num text-slate-900" x-text="previewAccuracyLabel"></b>
                                </div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="addError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="addError"></span>
                            </div>

                            <div>
                                <label class="lbl" for="adj_item_id">Pilih Item</label>
                                <select id="adj_item_id" name="item_id" x-model="selectedItemId" @change="onItemChange()" required class="w-full h-9 text-xs">
                                    <option value="">-- Pilih Item --</option>
                                    @foreach($items as $it)
                                        <option value="{{ $it->id }}">
                                            {{ $it->part_no ? $it->part_no . ' — ' : '' }}{{ $it->part_name }} [{{ $it->type }} · Stok: {{ floatval($it->inventoryStock?->current_stock ?? 0) }} {{ $it->uom }}]
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <span class="lbl">Kategori Adjustment</span>
                                <div class="opt-chips">
                                    @foreach($types as $t)
                                        <label>
                                            <input type="radio" name="adjustment_type" value="{{ $t }}" x-model="adjType" required>
                                            <span>{{ $t }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="lbl" for="adj_actual">Qty Actual / Fisik</label>
                                    <div class="inp-calc">
                                        <input id="adj_actual" type="text" name="qty_actual" x-model="rawActual" @input="onInputActual()"
                                               placeholder="Contoh: 120 atau 3*40"
                                               class="num w-full h-9 font-semibold">
                                        <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                            <x-icon name="calc" />
                                        </span>
                                    </div>
                                    <div class="calc-preview" x-show="String(rawActual || '').trim() !== '' && evalCalc(rawActual) !== null" x-cloak>
                                        Hasil: <b x-text="evalCalc(rawActual)"></b> <span x-text="selectedItem?.uom || ''"></span>
                                    </div>
                                    <div class="calc-err" x-show="String(rawActual || '').trim() !== '' && evalCalc(rawActual) === null" x-cloak>
                                        <x-icon name="alert" />
                                        <span>Format perhitungan tidak valid</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="lbl" for="adj_diff">Qty Diff / Selisih (+/-)</label>
                                    <div class="inp-calc">
                                        <input id="adj_diff" type="text" name="qty_diff" x-model="rawDiff" @input="onInputDiff()"
                                               placeholder="Contoh: -5 atau +10"
                                               class="num w-full h-9 font-semibold">
                                        <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                            <x-icon name="calc" />
                                        </span>
                                    </div>
                                    <div class="calc-preview" x-show="String(rawDiff || '').trim() !== '' && evalCalc(rawDiff) !== null" x-cloak>
                                        Hasil: <b x-text="(evalCalc(rawDiff) > 0 ? '+' : '') + evalCalc(rawDiff)"></b> <span x-text="selectedItem?.uom || ''"></span>
                                    </div>
                                    <div class="calc-err" x-show="String(rawDiff || '').trim() !== '' && evalCalc(rawDiff) === null" x-cloak>
                                        <x-icon name="alert" />
                                        <span>Format perhitungan tidak valid</span>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <label class="lbl" for="adj_notes">Catatan <span style="font-weight:400;color:var(--mut)">(Opsional)</span></label>
                                <input id="adj_notes" type="text" name="notes" x-model="notes"
                                       placeholder="Contoh: Hasil stok opname bulanan gudang"
                                       maxlength="500"
                                       class="w-full h-9 text-xs">
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="addOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Adjustment</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function stockAdjPage(initialCount, itemsList, openInitially, oldAdd, exportBase, indexBase, historyPeriod) {
            const MAX_QTY = 99999999.99;
            const hp = historyPeriod || {};
            return {
                loadedPeriod: hp.period || '30d',
                period: hp.period || '30d',
                loadedFrom: hp.loaded_from || '',
                loadedTo: hp.loaded_to || '',
                indexBase: indexBase,
                q: '',
                startDate: hp.start_date || '',
                endDate: hp.end_date || '',
                startTime: '',
                endTime: '',
                fAdjType: '',
                fAccBelow: '',
                sortBy: 'latest',
                exportBase: exportBase,
                visibleCount: initialCount,
                visibleStoCount: 0,
                avgStoAccuracy: null,
                itemsList: itemsList || [],
                addOpen: openInitially,
                addError: '',
                selectedItemId: (oldAdd && oldAdd.item_id) ? String(oldAdd.item_id) : '',
                adjType: (oldAdd && oldAdd.adjustment_type) ? oldAdd.adjustment_type : 'STOCK OPNAME',
                qtySystem: 0,
                rawActual: (oldAdd && oldAdd.qty_actual !== undefined) ? String(oldAdd.qty_actual) : '',
                rawDiff: (oldAdd && oldAdd.qty_diff !== undefined) ? String(oldAdd.qty_diff) : '',
                inputMode: (oldAdd && oldAdd.input_mode) ? oldAdd.input_mode : 'actual',
                notes: (oldAdd && oldAdd.notes) ? String(oldAdd.notes) : '',

                changePeriod() {
                    if (window.DRCFilter) {
                        window.DRCFilter.handlePeriodChange(this);
                        return;
                    }
                    if (this.period === 'custom') return;
                    window.location.href = this.period === '30d' ? this.indexBase : `${this.indexBase}?period=${encodeURIComponent(this.period)}`;
                },
                onDateChange(changedField = 'start') {
                    if (window.DRCFilter) {
                        window.DRCFilter.handleDateChange(this, changedField);
                        return;
                    }
                    this.recalc();
                },
                exportData(format) {
                    const params = new URLSearchParams();
                    const effStart = window.DRCFilter
                        ? window.DRCFilter.effectiveExportStartDate(this)
                        : (this.startDate || (this.loadedPeriod !== 'all' ? this.loadedFrom : ''));
                    params.set('format', format || 'xlsx');
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (effStart) params.set('start_date', effStart);
                    if (this.endDate) params.set('end_date', this.endDate);
                    if (this.startTime) params.set('start_time', this.startTime);
                    if (this.endTime) params.set('end_time', this.endTime);
                    if (this.fAdjType) params.set('adjustment_type', this.fAdjType);
                    if (String(this.fAccBelow).trim() !== '') params.set('accuracy_below', String(this.fAccBelow).trim());
                    if (this.sortBy && this.sortBy !== 'latest') params.set('sort', this.sortBy);
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                get selectedItem() {
                    return this.itemsList.find(x => String(x.id) === String(this.selectedItemId)) || null;
                },
                initOld() {
                    if (this.selectedItem) {
                        this.qtySystem = Number(this.selectedItem.stock) || 0;
                    }
                },
                onItemChange() {
                    if (this.selectedItem) {
                        this.qtySystem = Number(this.selectedItem.stock) || 0;
                        this.rawActual = String(this.qtySystem);
                        this.rawDiff = '0';
                        this.inputMode = 'actual';
                    } else {
                        this.qtySystem = 0;
                        this.rawActual = '';
                        this.rawDiff = '';
                    }
                },
                evalCalc(raw) {
                    return window.DRCCalc ? window.DRCCalc.eval(raw, 2) : null;
                },
                calcAccuracyPct(type, sys, act) {
                    if (String(type || '').toUpperCase().trim() !== 'STOCK OPNAME') return null;
                    const s = Math.round((Number(sys) || 0) * 100) / 100;
                    const a = Math.round((Number(act) || 0) * 100) / 100;
                    if (Math.abs(s) < 0.0001) {
                        return Math.abs(a) < 0.0001 ? 100 : 0;
                    }
                    const diff = Math.abs(a - s);
                    const acc = Math.max(0, (1 - (diff / Math.abs(s))) * 100);
                    return Math.round(acc * 100) / 100;
                },
                fmtAccuracyPct(pct) {
                    if (pct === null || pct === undefined || isNaN(pct)) return '-';
                    const rounded = Math.round(Number(pct) * 100) / 100;
                    return String(rounded) + '%';
                },
                get resultActual() {
                    const a = this.evalCalc(this.rawActual);
                    return a === null ? this.qtySystem : a;
                },
                get resultDiff() {
                    const d = this.evalCalc(this.rawDiff);
                    return d === null ? 0 : d;
                },
                get previewAccuracyLabel() {
                    if (!this.selectedItem) return '-';
                    const acc = this.calcAccuracyPct(this.adjType, this.qtySystem, this.resultActual);
                    return this.fmtAccuracyPct(acc);
                },
                onInputActual() {
                    this.inputMode = 'actual';
                    const val = this.evalCalc(this.rawActual);
                    if (val !== null) {
                        const diff = Math.round((val - this.qtySystem) * 100) / 100;
                        this.rawDiff = (diff > 0 ? '+' : '') + diff;
                    }
                },
                onInputDiff() {
                    this.inputMode = 'diff';
                    const val = this.evalCalc(this.rawDiff);
                    if (val !== null) {
                        const act = Math.round((this.qtySystem + val) * 100) / 100;
                        this.rawActual = String(act);
                    }
                },
                submitAdd(formEl) {
                    this.addError = '';
                    if (!this.selectedItemId || !this.selectedItem) {
                        this.addError = 'Item wajib dipilih terlebih dahulu.';
                        return;
                    }
                    if (!this.adjType) {
                        this.addError = 'Kategori adjustment wajib dipilih.';
                        return;
                    }

                    const hasActual = String(this.rawActual || '').trim() !== '';
                    const hasDiff = String(this.rawDiff || '').trim() !== '';
                    if (!hasActual && !hasDiff) {
                        this.addError = 'Qty Actual atau Qty Diff wajib diisi.';
                        return;
                    }

                    const parsedActual = hasActual ? this.evalCalc(this.rawActual) : null;
                    const parsedDiff = hasDiff ? this.evalCalc(this.rawDiff) : null;

                    if (hasActual && parsedActual === null) {
                        this.addError = 'Format perhitungan Qty Actual tidak valid.';
                        return;
                    }
                    if (hasDiff && parsedDiff === null) {
                        this.addError = 'Format perhitungan Qty Diff tidak valid.';
                        return;
                    }

                    let qtyActual, qtyDiff;
                    if (this.inputMode === 'diff' && parsedDiff !== null) {
                        qtyDiff = parsedDiff;
                        qtyActual = Math.round((this.qtySystem + qtyDiff) * 100) / 100;
                    } else if (parsedActual !== null) {
                        qtyActual = parsedActual;
                        qtyDiff = Math.round((qtyActual - this.qtySystem) * 100) / 100;
                    } else {
                        qtyDiff = parsedDiff;
                        qtyActual = Math.round((this.qtySystem + qtyDiff) * 100) / 100;
                    }

                    if (qtyActual < 0) {
                        this.addError = 'Qty Actual tidak boleh minus.';
                        return;
                    }
                    if (qtyActual > MAX_QTY || Math.abs(qtyDiff) > MAX_QTY) {
                        this.addError = 'Nilai Qty Adjustment melebihi batas maksimal 99.999.999,99.';
                        return;
                    }
                    if (this.adjType === 'LOSS' && qtyActual >= this.qtySystem) {
                        this.addError = 'Kategori LOSS: Qty Actual harus lebih kecil dari Qty System (' + this.qtySystem + ').';
                        return;
                    }
                    if (['SURPLUS', 'FOUND', 'REPAIR'].includes(this.adjType) && qtyActual <= this.qtySystem) {
                        this.addError = 'Kategori ' + this.adjType + ': Qty Actual harus lebih besar dari Qty System (' + this.qtySystem + ').';
                        return;
                    }

                    formEl.submit();
                },
                resetFilter() {
                    if (this.loadedPeriod === 'custom') {
                        window.location.href = this.indexBase;
                        return;
                    }
                    this.q = '';
                    this.startDate = '';
                    this.endDate = '';
                    this.startTime = '';
                    this.endTime = '';
                    this.fAdjType = '';
                    this.fAccBelow = '';
                    this.sortBy = 'latest';
                    this.period = this.loadedPeriod;
                    this.$nextTick(() => {
                        if (this.$refs.periodSelect) this.$refs.periodSelect.value = this.period;
                        this.recalc();
                    });
                },
                matchRow(el) {
                    const s = el.dataset.search || '';
                    const d = el.dataset.date || '';
                    const t = el.dataset.time || '';
                    const at = el.dataset.adjtype || '';
                    const accRaw = el.dataset.acc || '';
                    const kw = this.q.trim().toLowerCase();

                    if (kw && !s.includes(kw)) return false;
                    if (this.startDate && d < this.startDate) return false;
                    if (this.endDate && d > this.endDate) return false;
                    if (window.DRCFilter) {
                        if (!window.DRCFilter.matchTimeRange(t, this.startTime, this.endTime)) return false;
                    } else {
                        if (this.startTime && t < this.startTime) return false;
                        if (this.endTime && t > this.endTime) return false;
                    }
                    if (this.fAdjType && at !== this.fAdjType) return false;

                    if (String(this.fAccBelow).trim() !== '') {
                        const threshold = parseFloat(this.fAccBelow);
                        if (!isNaN(threshold) && threshold >= 0 && threshold <= 100) {
                            if (accRaw === '') return false;
                            const accVal = parseFloat(accRaw);
                            if (isNaN(accVal) || accVal >= threshold) return false;
                        }
                    }

                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        const tbody = root.querySelector('tbody');
                        const rows = Array.from(root.querySelectorAll('tbody tr[data-row]'));

                        if (tbody && rows.length > 1) {
                            rows.sort((a, b) => {
                                const idxA = Number(a.dataset.origIdx || 0);
                                const idxB = Number(b.dataset.origIdx || 0);
                                if (this.sortBy === 'latest') {
                                    return idxA - idxB;
                                }

                                const hasA = (a.dataset.acc || '') !== '';
                                const hasB = (b.dataset.acc || '') !== '';
                                if (!hasA && !hasB) return idxA - idxB;
                                if (!hasA) return 1;
                                if (!hasB) return -1;

                                const valA = parseFloat(a.dataset.acc);
                                const valB = parseFloat(b.dataset.acc);
                                if (valA !== valB) {
                                    return this.sortBy === 'accuracy_asc' ? (valA - valB) : (valB - valA);
                                }
                                return idxA - idxB;
                            });
                            rows.forEach(tr => tbody.appendChild(tr));
                        }

                        let c = 0;
                        let stoCount = 0;
                        let stoSum = 0;
                        rows.forEach(tr => {
                            if (this.matchRow(tr)) {
                                c++;
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = c;
                                if ((tr.dataset.acc || '') !== '') {
                                    const av = parseFloat(tr.dataset.acc);
                                    if (!isNaN(av)) {
                                        stoCount++;
                                        stoSum += av;
                                    }
                                }
                            }
                        });
                        this.visibleCount = c;
                        this.visibleStoCount = stoCount;
                        this.avgStoAccuracy = stoCount > 0 ? Math.round((stoSum / stoCount) * 100) / 100 : null;
                    });
                }
            };
        }
    </script>
</x-app-layout>