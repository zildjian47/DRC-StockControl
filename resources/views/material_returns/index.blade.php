<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Material Return"
                       subtitle="Riwayat pengembalian sisa material dari produksi ke gudang dan koreksi PPIC.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-material-returns')"
                            title="Export data Material Return sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Export Excel</span>
                    </button>
                    <a href="{{ route('material_returns.index', ['mode' => 'scanner']) }}" class="btn btn-primary">
                        <x-icon name="scan" />
                        <span>Scan</span>
                    </a>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $groupedReturns = $groupedReturns ?? ($groups ?? collect());
        $hpMeta = [
            'period'      => $historyPeriod['period'] ?? '30d',
            'start_date'  => $historyPeriod['start_date'] ?? '',
            'end_date'    => $historyPeriod['end_date'] ?? '',
            'loaded_from' => $historyPeriod['loaded_from'] ?? '',
            'loaded_to'   => $historyPeriod['loaded_to'] ?? '',
        ];
    @endphp

    <div class="panel"
         x-data="matReturnPage({{ $groupedReturns->count() }}, {{ Js::from(route('exports.material_returns')) }}, {{ Js::from(route('material_returns.index')) }}, {{ Js::from($hpMeta) }})"
         @export-material-returns.window="exportData()"
         x-init="recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Transaksi Material Return</span>
                <span class="count-chip"><span x-text="visibleCount"></span><span>DATA</span></span>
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
                       placeholder="Cari Lot / Material / Output / Petugas..."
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

                <select x-model="fBomType" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Tipe BOM</option>
                    <option value="SINGLE">SINGLE</option>
                    <option value="MULTI-INPUT">MULTI-INPUT</option>
                    <option value="MULTI-OUTPUT">MULTI-OUTPUT</option>
                    <option value="KOMBINASI">KOMBINASI</option>
                </select>

                <select x-model="fStatus" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Status</option>
                    <option value="TERCATAT">TERCATAT</option>
                    <option value="DIKOREKSI">DIKOREKSI</option>
                </select>

                <button type="button"
                        x-show="q || startDate || endDate || startTime || endTime || fBomType || fStatus || period === 'custom'" x-cloak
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
                        <th class="w-[11%]">Petugas Scan</th>
                        <th class="w-[12%]">No. Lot &amp; Tipe BOM</th>
                        <th class="w-[23%]">Material &amp; Pendamping</th>
                        <th class="num w-[11%]">Qty Return</th>
                        <th class="w-[16%]">Output Item</th>
                        <th class="w-[6%] text-center">Status</th>
                        <th class="w-[5%] text-center">Aksi</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse($groupedReturns as $idx => $grp)
                        @php
                            $first      = $grp['first'];
                            $dt         = \Carbon\Carbon::parse($first->date_time);
                            $bType      = $grp['bom_type'];
                            $matItem    = $first->materialItem;
                            $uName      = $first->user?->name ?? 'Operator';
                            $uRole      = $first->user?->role_label ?? 'Staff';
                            $currStock  = floatval($stockMap[$first->material_item_id] ?? 0);
                            $batchKey   = $grp['batch_key'] ?? ('LEGACY-' . $grp['lot_number']);
                            $maxAllowed = floatval($grp['max_allowed'] ?? ($maxAllowedMap[$batchKey] ?? $grp['qty_trigger']));

                            $editPayload = [
                                'id'               => $first->id,
                                'lot'              => $grp['lot_number'],
                                'batch_key'        => $first->return_batch ?: null,
                                'part_no'          => $matItem?->part_no ?: '-',
                                'part_name'        => $matItem?->part_name ?? '-',
                                'qty'              => floatval($grp['qty_trigger']),
                                'uom'              => $matItem?->uom ?? '',
                                'stock'            => $currStock,
                                'max_allowed'      => $maxAllowed,
                                'lot_is_finish'    => (bool) ($grp['lot_is_finish'] ?? false),
                                'status'           => $grp['status_label'],
                                'qty_original'     => $grp['qty_original'] ?? null,
                                'corrected_by'     => $grp['corrected_by_name'] ?? null,
                                'corrected_at_fmt' => $grp['corrected_at_fmt'] ?? null,
                                'correction_notes' => $grp['correction_notes'] ?? null,
                            ];
                        @endphp
                        <tr data-row
                            data-search="{{ trim($grp['search_index'] . ' ' . strtolower((string) ($first->return_batch ?? '') . ' ' . (string) ($grp['correction_notes'] ?? ''))) }}"
                            data-date="{{ $grp['date_only'] }}"
                            data-time="{{ $grp['time_only'] }}"
                            data-bomtype="{{ $bType }}"
                            data-status="{{ $grp['status_label'] }}"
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
                                <div class="num font-bold text-accent">{{ $grp['lot_number'] }}</div>
                                <div class="mt-1 flex items-center gap-1 flex-wrap">
                                    @if($bType === 'SINGLE')
                                        <span class="pill pill-neu">SINGLE</span>
                                    @elseif($bType === 'MULTI-INPUT')
                                        <span class="pill pill-info">MULTI-INPUT</span>
                                    @elseif($bType === 'MULTI-OUTPUT')
                                        <span class="pill pill-warn">MULTI-OUTPUT</span>
                                    @else
                                        <span class="pill pill-good">KOMBINASI</span>
                                    @endif
                                </div>
                            </td>

                            {{-- KOLOM MATERIAL & PENDAMPING --}}
                            <td class="p-0">
                                <div class="divide-y divide-slate-200">
                                    <div class="subrow justify-between gap-2">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <span class="pill pill-good w-[88px] justify-center flex-none">TRIGGER</span>
                                            <div class="min-w-0 leading-tight">
                                                <div class="num text-[11px] font-bold text-accent truncate">{{ $matItem?->part_no ?: '-' }}</div>
                                                <div class="text-xs font-semibold text-slate-900 truncate">{{ $matItem?->part_name ?? '-' }}</div>
                                            </div>
                                        </div>
                                        <span class="num text-[11px] font-semibold text-slate-500 flex-none">{{ $matItem?->uom ?? '' }}</span>
                                    </div>

                                    @foreach($grp['companions'] as $comp)
                                        <div class="subrow justify-between gap-2 bg-slate-50/60">
                                            <div class="flex items-center gap-2 min-w-0">
                                                <span class="pill pill-neu w-[88px] justify-center flex-none">PENDAMPING</span>
                                                <div class="min-w-0 leading-tight">
                                                    <div class="num text-[11px] font-bold text-slate-600 truncate">{{ $comp['part_no'] }}</div>
                                                    <div class="text-xs font-medium text-slate-700 truncate">{{ $comp['part_name'] }}</div>
                                                </div>
                                            </div>
                                            <span class="num text-[11px] font-semibold text-slate-500 flex-none">{{ $comp['uom'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- KOLOM QTY RETURN SEJAJAR BARIS DEMI BARIS --}}
                            <td class="p-0 num">
                                <div class="divide-y divide-slate-200">
                                    <div class="subrow-qty">
                                        <span class="text-[13.5px] font-bold text-emerald-700">+{{ floatval($grp['qty_trigger']) }}</span>
                                        <span class="text-[11px] text-slate-500">{{ $matItem?->uom ?? '' }}</span>
                                    </div>
                                    @foreach($grp['companions'] as $comp)
                                        <div class="subrow-qty bg-slate-50/60">
                                            <span class="text-xs font-semibold text-emerald-600">+{{ floatval($comp['qty']) }}</span>
                                            <span class="text-[11px] text-slate-500">{{ $comp['uom'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- KOLOM OUTPUT ITEM --}}
                            <td class="p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($grp['outputs'] as $out)
                                        <div class="px-3 py-2 leading-tight">
                                            <div class="num text-[11px] font-bold text-accent">{{ $out['part_no'] }}</div>
                                            <div class="text-xs font-semibold text-slate-900">{{ $out['part_name'] }}</div>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            <td class="text-center">
                                @if($grp['status_label'] === 'DIKOREKSI')
                                    <span class="pill pill-info" title="{{ !empty($grp['corrected_by_name']) ? 'Dikoreksi oleh ' . $grp['corrected_by_name'] : 'DIKOREKSI' }}">DIKOREKSI</span>
                                @else
                                    <span class="pill pill-good">TERCATAT</span>
                                @endif
                            </td>
                            <td class="text-center">
                                <button type="button" class="act-btn" title="Koreksi Qty Material Return"
                                        @click="openEdit({{ Js::from($editPayload) }})">
                                    <x-icon name="edit" />
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9"><div class="empty">Belum ada data transaksi Material Return pada periode ini.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL KOREKSI QTY MATERIAL RETURN (2 Panel Abu) --}}
        <div x-show="editOpen" x-cloak class="modal-backdrop" @click.self="editOpen = false" @keydown.escape.window="editOpen = false">
            <div class="panel dlg w-full max-w-2xl" role="dialog" aria-label="Koreksi Qty Material Return">
                <div class="panel-head">
                    <h3 class="panel-title">Koreksi Qty Material Return</h3>
                    <button type="button" class="act-btn" @click="editOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('material_returns.verify_batch') }}" method="POST" novalidate
                      @submit.prevent="submitEdit($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <div class="dlg-split">
                        <aside class="dlg-side">
                            <div class="dlg-k">Lot &amp; Material Trigger</div>
                            <div class="sumc">
                                <div class="pill pill-info w-fit num" x-text="'LOT: ' + editLot"></div>
                                <div class="dlg-code num mt-1" x-text="editPartNo"></div>
                                <div class="dlg-name" x-text="editPartName"></div>
                            </div>
                            <div class="dlg-list">
                                <div><span>Qty Return Tercatat</span><b class="num" x-text="editOldQty + ' ' + editUom"></b></div>
                                <div><span>Qty Return Koreksi</span><b class="num text-accent" x-text="(evalCalc(editNewQty) ?? editOldQty) + ' ' + editUom"></b></div>
                                <div><span>Maks. Return</span><b class="num text-emerald-700" x-text="editMaxAllowed + ' ' + editUom"></b></div>
                            </div>

                            <div x-show="editStatus === 'DIKOREKSI'" x-cloak class="sumc text-xs space-y-1">
                                <div class="dlg-k">Riwayat Koreksi</div>
                                <div x-show="editQtyOriginal !== null">
                                    <span class="text-slate-500">Qty Awal:</span>
                                    <b class="num text-slate-900" x-text="editQtyOriginal + ' ' + editUom"></b>
                                </div>
                                <div x-show="editCorrectedBy">
                                    <span class="text-slate-500">Oleh:</span>
                                    <b class="text-slate-900" x-text="editCorrectedBy"></b>
                                </div>
                                <div x-show="editCorrectedAtFmt" class="num text-[11px] text-slate-500" x-text="editCorrectedAtFmt"></div>
                                <div x-show="editSavedNotes" class="text-[11px] text-slate-700 break-words" x-text="'Alasan: ' + editSavedNotes"></div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="editLotIsFinish" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="'Lot ' + editLot + ' sudah berstatus FINISH sehingga Material Return tidak dapat dikoreksi.'"></span>
                            </div>

                            <div x-show="editError && !editLotIsFinish" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="editError"></span>
                            </div>

                            <input type="hidden" :name="'items[' + editId + '][qty_check]'" value="DIKOREKSI">
                            <div>
                                <label class="lbl" for="mr_actual_qty">Qty Material Return (Trigger) Sebenarnya</label>
                                <div class="inp-calc">
                                    <input id="mr_actual_qty" type="text"
                                           :name="'items[' + editId + '][actual_qty]'"
                                           x-model="editNewQty" required
                                           :disabled="editLotIsFinish"
                                           placeholder="Contoh: 10 atau 2*5"
                                           class="num w-full h-9 font-semibold">
                                    <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                        <x-icon name="calc" />
                                    </span>
                                </div>
                                <div class="calc-preview" x-show="!editLotIsFinish && String(editNewQty || '').trim() !== '' && evalCalc(editNewQty) !== null" x-cloak>
                                    Hasil: <b x-text="evalCalc(editNewQty)"></b> <span x-text="editUom"></span>
                                </div>
                                <div class="calc-err" x-show="!editLotIsFinish && String(editNewQty || '').trim() !== '' && evalCalc(editNewQty) === null" x-cloak>
                                    <x-icon name="alert" />
                                    <span>Format perhitungan tidak valid</span>
                                </div>
                            </div>

                            <div>
                                <label class="lbl" for="mr_corr_notes">Alasan Koreksi <span style="font-weight:400;color:var(--mut)">(Opsional)</span></label>
                                <input id="mr_corr_notes" type="text"
                                       :name="'items[' + editId + '][correction_notes]'"
                                       x-model="editNotes"
                                       :disabled="editLotIsFinish"
                                       placeholder="Contoh: Revisi sisa fisik material yang dikembalikan ke gudang"
                                       maxlength="500"
                                       class="w-full h-9 text-xs">
                                <p class="hint">Koreksi otomatis menyesuaikan stok Trigger, komponen pendamping, serta Qty Return, Estimasi, dan WIP di Lot Tracer.</p>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="editOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary" :disabled="editLotIsFinish">Simpan Koreksi</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function matReturnPage(initialCount, exportBase, indexBase, historyPeriod) {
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
                fBomType: '',
                fStatus: '',
                exportBase: exportBase,
                visibleCount: initialCount,
                editOpen: false,
                editError: '',
                editId: null,
                editLot: '',
                editPartNo: '',
                editPartName: '',
                editOldQty: 0,
                editNewQty: '',
                editUom: '',
                editStock: 0,
                editMaxAllowed: 0,
                editLotIsFinish: false,
                editStatus: 'TERCATAT',
                editQtyOriginal: null,
                editCorrectedBy: null,
                editCorrectedAtFmt: null,
                editSavedNotes: null,
                editNotes: '',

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
                exportData() {
                    const params = new URLSearchParams();
                    const effStart = window.DRCFilter
                        ? window.DRCFilter.effectiveExportStartDate(this)
                        : (this.startDate || (this.loadedPeriod !== 'all' ? this.loadedFrom : ''));
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (effStart) params.set('start_date', effStart);
                    if (this.endDate) params.set('end_date', this.endDate);
                    if (this.startTime) params.set('start_time', this.startTime);
                    if (this.endTime) params.set('end_time', this.endTime);
                    if (this.fBomType) params.set('bom_type', this.fBomType);
                    if (this.fStatus) params.set('qty_check', this.fStatus);
                    const qs = params.toString();
                    window.location.href = qs ? `${this.exportBase}?${qs}` : this.exportBase;
                },
                openEdit(p) {
                    this.editId = p.id;
                    this.editLot = p.lot;
                    this.editPartNo = p.part_no;
                    this.editPartName = p.part_name;
                    this.editOldQty = Number(p.qty) || 0;
                    this.editNewQty = String(p.qty);
                    this.editUom = p.uom;
                    this.editStock = Number(p.stock) || 0;
                    this.editMaxAllowed = Number(p.max_allowed) || 0;
                    this.editLotIsFinish = Boolean(p.lot_is_finish);
                    this.editStatus = p.status || 'TERCATAT';
                    this.editQtyOriginal = p.qty_original ?? null;
                    this.editCorrectedBy = p.corrected_by ?? null;
                    this.editCorrectedAtFmt = p.corrected_at_fmt ?? null;
                    this.editSavedNotes = p.correction_notes ?? null;
                    this.editNotes = p.correction_notes || '';
                    this.editError = '';
                    this.editOpen = true;
                },
                evalCalc(raw) {
                    return window.DRCCalc ? window.DRCCalc.eval(raw, 2) : null;
                },
                submitEdit(formEl) {
                    this.editError = '';
                    if (this.editLotIsFinish) {
                        this.editError = 'Lot ' + this.editLot + ' sudah berstatus FINISH sehingga Material Return tidak dapat dikoreksi.';
                        return;
                    }
                    if (String(this.editNewQty || '').trim() === '') {
                        this.editError = 'Qty koreksi wajib diisi.';
                        return;
                    }
                    const val = this.evalCalc(this.editNewQty);
                    if (val === null) {
                        this.editError = 'Format perhitungan tidak valid.';
                        return;
                    }
                    if (val <= 0) {
                        this.editError = 'Qty koreksi harus lebih dari 0.';
                        return;
                    }
                    if (val > MAX_QTY) {
                        this.editError = 'Qty koreksi melebihi batas maksimal 99.999.999,99.';
                        return;
                    }
                    if (val > this.editMaxAllowed + 0.0001) {
                        this.editError = 'Qty koreksi melebihi sisa material belum diproduksi (maksimal ' + this.editMaxAllowed + ' ' + this.editUom + ').';
                        return;
                    }
                    const diff = Math.round((val - this.editOldQty) * 100) / 100;
                    const nextStock = Math.round((this.editStock + diff) * 100) / 100;
                    if (diff < 0 && nextStock < -0.0001) {
                        this.editError = 'Stok gudang ' + this.editPartName + ' tidak cukup untuk koreksi return (tersedia ' + this.editStock + ' ' + this.editUom + ').';
                        return;
                    }
                    if (nextStock > MAX_QTY) {
                        this.editError = 'Stok gudang ' + this.editPartName + ' melebihi batas maksimal 99.999.999,99.';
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
                    this.fBomType = '';
                    this.fStatus = '';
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
                    const bt = el.dataset.bomtype || '';
                    const st = el.dataset.status || '';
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
                    if (this.fBomType && bt !== this.fBomType) return false;
                    if (this.fStatus && st !== this.fStatus) return false;
                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        let c = 0;
                        root.querySelectorAll('tbody tr[data-row]').forEach(tr => {
                            if (this.matchRow(tr)) {
                                c++;
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = c;
                            }
                        });
                        this.visibleCount = c;
                    });
                }
            };
        }
    </script>
</x-app-layout>