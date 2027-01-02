<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Production"
                       subtitle="Riwayat hasil produksi per Nomor Lot dan sinkronisasi Lot Tracer.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-productions')"
                            title="Export data Production sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Export Excel</span>
                    </button>
                    <a href="{{ route('productions.index', ['mode' => 'scanner']) }}" class="btn btn-primary">
                        <x-icon name="scan" />
                        <span>Scan</span>
                    </a>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $hpMeta = [
            'period'      => $historyPeriod['period'] ?? '30d',
            'start_date'  => $historyPeriod['start_date'] ?? '',
            'end_date'    => $historyPeriod['end_date'] ?? '',
            'loaded_from' => $historyPeriod['loaded_from'] ?? '',
            'loaded_to'   => $historyPeriod['loaded_to'] ?? '',
        ];
    @endphp

    <div class="panel"
         x-data="productionPage({{ $productions->count() }}, {{ Js::from(route('exports.productions')) }}, {{ Js::from(route('productions.index')) }}, {{ Js::from($hpMeta) }})"
         @export-productions.window="exportData()"
         x-init="recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Transaksi Production</span>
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
                       placeholder="Cari Lot / Item / Petugas Scan..."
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

                <select x-model="fType" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Tipe</option>
                    <option value="FG">FG</option>
                    <option value="FG/KOMPONEN">FG/KOMPONEN</option>
                    <option value="KOMPONEN">KOMPONEN</option>
                </select>

                <select x-model="fStatus" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Status</option>
                    <option value="TERCATAT">TERCATAT</option>
                    <option value="DIKOREKSI">DIKOREKSI</option>
                </select>

                <button type="button"
                        x-show="q || startDate || endDate || startTime || endTime || fType || fStatus || period === 'custom'" x-cloak
                        @click="resetFilter()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[5%] text-center">No</th>
                        <th class="w-[15%] col-time">Tanggal &amp; Waktu</th>
                        <th class="w-[14%]">Petugas Scan</th>
                        <th class="w-[12%] text-center">No. Lot</th>
                        <th class="w-[24%]">Item Hasil Produksi</th>
                        <th class="w-[9%] text-center">Tipe</th>
                        <th class="num w-[9%]">Qty Production</th>
                        <th class="w-[7%] text-center">Status</th>
                        <th class="w-[5%] text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($productions as $idx => $prod)
                        @php
                            $dt            = \Carbon\Carbon::parse($prod->date_time);
                            $statusText    = $prod->qty_check === 'DIKOREKSI' ? 'DIKOREKSI' : 'TERCATAT';
                            $uName         = $prod->user?->name ?? 'Operator';
                            $uRole         = $prod->user?->role_label ?? 'Staff';
                            $partNo        = $prod->item?->part_no ?: '-';
                            $partName      = $prod->item?->part_name ?? '-';
                            $itemType      = $prod->item?->type ?? '-';
                            $uom           = $prod->item?->uom ?? '';
                            $tyCls         = 'ty-' . ($itemType === 'FG/KOMPONEN' ? 'FGK' : $itemType);
                            $currStock     = floatval($stockMap[$prod->item_id] ?? 0);
                            $lotRow        = $lotMap[$prod->lot_number . '|' . $prod->item_id] ?? null;
                            $lotTargetEst  = $lotRow ? floatval($lotRow->target_qty_estimasi) : floatval($prod->qty);
                            $lotActualProd = $lotRow ? floatval($lotRow->actual_qty_prod) : floatval($prod->qty);
                            $lotQtyNg      = $lotRow ? floatval($lotRow->qty_ng) : 0;
                            $lotIsFinish   = $lotRow && $lotRow->status_lot === 'FINISH';

                            $editPayload = [
                                'id'               => $prod->id,
                                'lot'              => $prod->lot_number,
                                'part_no'          => $partNo,
                                'part_name'        => $partName,
                                'type'             => $itemType,
                                'qty'              => floatval($prod->qty),
                                'uom'              => $uom,
                                'stock'            => $currStock,
                                'lot_target_est'   => $lotTargetEst,
                                'lot_actual'       => $lotActualProd,
                                'lot_ng'           => $lotQtyNg,
                                'lot_is_finish'    => $lotIsFinish,
                                'status'           => $statusText,
                                'qty_original'     => $prod->qty_original !== null ? floatval($prod->qty_original) : null,
                                'corrected_by'     => $prod->correctedBy?->name ?? null,
                                'corrected_at_fmt' => $prod->corrected_at ? \Carbon\Carbon::parse($prod->corrected_at)->format('d M Y, H:i') : null,
                                'correction_notes' => $prod->correction_notes ?: null,
                            ];
                        @endphp
                        <tr data-row
                            data-search="{{ strtolower($prod->lot_number . ' ' . $partNo . ' ' . $partName . ' ' . $uName . ' ' . ($prod->correction_notes ?? '')) }}"
                            data-date="{{ $dt->format('Y-m-d') }}"
                            data-time="{{ $dt->format('H:i') }}"
                            data-type="{{ $itemType }}"
                            data-status="{{ $statusText }}"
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
                            <td class="text-center num font-bold text-accent">{{ $prod->lot_number }}</td>
                            <td>
                                <div class="num text-xs font-bold text-accent">{{ $partNo }}</div>
                                <div class="font-semibold text-slate-900">{{ $partName }}</div>
                            </td>
                            <td class="text-center">
                                <span class="ty {{ $tyCls }}">{{ $itemType }}</span>
                            </td>
                            <td class="num whitespace-nowrap">
                                <span class="text-[13.5px] font-bold text-emerald-700">+{{ floatval($prod->qty) }}</span>
                                <span class="text-[11px] text-slate-500">{{ $uom }}</span>
                            </td>
                            <td class="text-center">
                                @if($statusText === 'DIKOREKSI')
                                    <span class="pill pill-info" title="{{ $prod->correctedBy ? 'Dikoreksi oleh ' . $prod->correctedBy->name : 'DIKOREKSI' }}">DIKOREKSI</span>
                                @else
                                    <span class="pill pill-good">TERCATAT</span>
                                @endif
                            </td>
                            <td class="text-center">
                                <button type="button" class="act-btn" title="Koreksi Qty Production"
                                        @click="openEdit({{ Js::from($editPayload) }})">
                                    <x-icon name="edit" />
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9"><div class="empty">Belum ada data transaksi Production pada periode ini.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL KOREKSI QTY PRODUCTION (2 Panel Abu) --}}
        <div x-show="editOpen" x-cloak class="modal-backdrop" @click.self="editOpen = false" @keydown.escape.window="editOpen = false">
            <div class="panel dlg w-full max-w-2xl" role="dialog" aria-label="Koreksi Qty Production">
                <div class="panel-head">
                    <h3 class="panel-title">Koreksi Qty Production</h3>
                    <button type="button" class="act-btn" @click="editOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('productions.verify_batch') }}" method="POST" novalidate
                      @submit.prevent="submitEdit($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <div class="dlg-split">
                        <aside class="dlg-side">
                            <div class="dlg-k">Lot &amp; Item Produksi</div>
                            <div class="sumc">
                                <div class="pill pill-info w-fit num" x-text="'LOT: ' + editLot"></div>
                                <div class="dlg-code num mt-1" x-text="editPartNo"></div>
                                <div class="dlg-name" x-text="editPartName"></div>
                                <div class="mt-1">
                                    <span class="ty" :class="'ty-' + (editType === 'FG/KOMPONEN' ? 'FGK' : editType)" x-text="editType"></span>
                                </div>
                            </div>
                            <div class="dlg-list">
                                <div><span>Qty Tercatat</span><b class="num" x-text="editOldQty + ' ' + editUom"></b></div>
                                <div><span>Qty Koreksi</span><b class="num text-accent" x-text="(evalCalc(editNewQty) ?? editOldQty) + ' ' + editUom"></b></div>
                                <div><span>Target Est Lot</span><b class="num text-slate-700" x-text="editLotTargetEst + ' ' + editUom"></b></div>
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
                                <span x-text="'Lot ' + editLot + ' sudah berstatus FINISH sehingga tidak dapat dikoreksi.'"></span>
                            </div>

                            <div x-show="editError && !editLotIsFinish" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="editError"></span>
                            </div>

                            <div x-show="isOverYieldPreview && !editLotIsFinish && !editError" x-cloak class="alert alert-warn text-xs">
                                <x-icon name="alert" />
                                <span>Qty melebihi target estimasi Lot (over-yield). Pastikan angka sudah benar; sisa WIP Lot akan otomatis menjadi 0.</span>
                            </div>

                            <input type="hidden" :name="'items[' + editId + '][qty_check]'" value="DIKOREKSI">
                            <div>
                                <label class="lbl" for="prod_actual_qty">Qty Production Sebenarnya</label>
                                <div class="inp-calc">
                                    <input id="prod_actual_qty" type="text"
                                           :name="'items[' + editId + '][actual_qty]'"
                                           x-model="editNewQty" required
                                           :disabled="editLotIsFinish"
                                           placeholder="Contoh: 60 atau 2*30"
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
                                <label class="lbl" for="prod_corr_notes">Alasan Koreksi <span style="font-weight:400;color:var(--mut)">(Opsional)</span></label>
                                <input id="prod_corr_notes" type="text"
                                       :name="'items[' + editId + '][correction_notes]'"
                                       x-model="editNotes"
                                       :disabled="editLotIsFinish"
                                       placeholder="Contoh: Penyesuaian hasil stamping aktual"
                                       maxlength="500"
                                       class="w-full h-9 text-xs">
                                <p class="hint">Koreksi otomatis menyesuaikan stok gudang serta Actual Prod, Act FG, dan WIP pada Lot Tracer.</p>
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
        function productionPage(initialCount, exportBase, indexBase, historyPeriod) {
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
                fType: '',
                fStatus: '',
                exportBase: exportBase,
                visibleCount: initialCount,
                editOpen: false,
                editError: '',
                editId: null,
                editLot: '',
                editPartNo: '',
                editPartName: '',
                editType: 'FG',
                editOldQty: 0,
                editNewQty: '',
                editUom: '',
                editStock: 0,
                editLotTargetEst: 0,
                editLotActual: 0,
                editLotNg: 0,
                editLotIsFinish: false,
                editStatus: 'TERCATAT',
                editQtyOriginal: null,
                editCorrectedBy: null,
                editCorrectedAtFmt: null,
                editSavedNotes: null,
                editNotes: '',

                get isOverYieldPreview() {
                    const val = this.evalCalc(this.editNewQty);
                    if (val === null || val <= 0 || this.editLotTargetEst <= 0) return false;
                    const diff = Math.round((val - this.editOldQty) * 100) / 100;
                    const nextLotActual = Math.round((this.editLotActual + diff) * 100) / 100;
                    return nextLotActual > this.editLotTargetEst + 0.0001;
                },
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
                    if (this.fType) params.set('type', this.fType);
                    if (this.fStatus) params.set('qty_check', this.fStatus);
                    const qs = params.toString();
                    window.location.href = qs ? `${this.exportBase}?${qs}` : this.exportBase;
                },
                openEdit(p) {
                    this.editId = p.id;
                    this.editLot = p.lot;
                    this.editPartNo = p.part_no;
                    this.editPartName = p.part_name;
                    this.editType = p.type;
                    this.editOldQty = Number(p.qty) || 0;
                    this.editNewQty = String(p.qty);
                    this.editUom = p.uom;
                    this.editStock = Number(p.stock) || 0;
                    this.editLotTargetEst = Number(p.lot_target_est) || 0;
                    this.editLotActual = Number(p.lot_actual) || 0;
                    this.editLotNg = Number(p.lot_ng) || 0;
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
                        this.editError = 'Lot ' + this.editLot + ' sudah berstatus FINISH sehingga tidak dapat dikoreksi.';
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
                    const diff = Math.round((val - this.editOldQty) * 100) / 100;
                    const nextLotActual = Math.round((this.editLotActual + diff) * 100) / 100;
                    const nextStock = Math.round((this.editStock + diff) * 100) / 100;
                    if (nextLotActual < this.editLotNg - 0.0001) {
                        this.editError = 'Qty koreksi Lot ' + this.editLot + ' tidak boleh lebih kecil dari Qty NG (' + this.editLotNg + ' ' + this.editUom + ').';
                        return;
                    }
                    if (nextLotActual > MAX_QTY) {
                        this.editError = 'Akumulasi hasil produksi Lot ' + this.editLot + ' melebihi batas maksimal 99.999.999,99.';
                        return;
                    }
                    if (nextStock < -0.0001) {
                        this.editError = 'Stok ' + this.editPartName + ' tidak boleh minus akibat koreksi (stok saat ini: ' + this.editStock + ' ' + this.editUom + ').';
                        return;
                    }
                    if (nextStock > MAX_QTY) {
                        this.editError = 'Stok ' + this.editPartName + ' melebihi batas maksimal 99.999.999,99.';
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
                    this.fType = '';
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
                    const tp = el.dataset.type || '';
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
                    if (this.fType && tp !== this.fType) return false;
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