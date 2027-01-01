<x-scanner-layout :backUrl="route('stock_adjustments.index')">
    <x-slot name="header">Scanner Stock Adjustment</x-slot>

    <div x-data="adjScanner({{ Js::from(route('stock_adjustments.lookup')) }}, {{ Js::from($allScansData ?? []) }}, '{{ now()->format('Y-m-d') }}')"
         x-init="initScanner()"
         @pageshow.window="isSubmitting = false"
         class="space-y-3.5">

        <div class="scan-stepper">
            <div class="scan-step" :class="step === 1 ? 'active' : 'done'">
                <span class="scan-step-num">
                    <span x-show="step === 1">1</span>
                    <x-icon x-show="step > 1" x-cloak name="check" class="w-3.5 h-3.5" />
                </span>
                <span class="truncate">Scan Item</span>
            </div>
            <div class="scan-step" :class="step === 2 ? 'active' : ''">
                <span class="scan-step-num">2</span>
                <span class="truncate">Input Adjustment</span>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <div class="panel-title">
                    <span x-show="step === 1">Langkah 1 · Scan Item</span>
                    <span x-show="step === 2" x-cloak>Langkah 2 · Input Adjustment</span>
                </div>
                <span class="pill pill-info">SEMUA TIPE ITEM</span>
            </div>

            <div class="panel-body space-y-4">
                {{-- STEP 1: SCAN QR ITEM + DROPDOWN PPIC --}}
                <div x-show="step === 1">
                    <div class="camera-box mb-2.5">
                        <div id="qr-reader" x-show="cameraActive"></div>
                        <div class="scan-scope-guide" x-show="cameraActive"></div>

                        <div x-show="!cameraActive" class="p-6 text-center space-y-3">
                            <div class="w-12 h-12 rounded bg-white/10 text-white grid place-items-center mx-auto">
                                <x-icon name="scan" class="w-6 h-6" />
                            </div>
                            <div class="text-xs text-slate-300 leading-relaxed">
                                Scan QR rak atau label part.
                            </div>
                            <button type="button" @click="activateCamera()" class="btn btn-primary">
                                <x-icon name="scan" />
                                <span>Aktifkan Kamera</span>
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2 mb-3">
                        <span class="text-[11.5px] text-slate-500"
                              x-text="isLookingUp ? 'Memeriksa kode...' : (cameraActive ? 'Kamera aktif' : 'Kamera nonaktif')"></span>
                        <button type="button" x-show="cameraActive" x-cloak @click="stopCamera()" class="btn btn-sm">
                            <x-icon name="x" />
                            <span>Matikan</span>
                        </button>
                    </div>

                    @if(auth()->user()?->isPpic())
                        <div>
                            <label class="lbl" for="ppic_adj_select">Pilih Item (PPIC)</label>
                            <select id="ppic_adj_select"
                                    x-model="selectedDropdownCode"
                                    @change="onDropdownPick()"
                                    :disabled="isLookingUp"
                                    class="w-full h-10 text-xs font-semibold">
                                <option value="">-- Cari &amp; Pilih Item Aktif --</option>
                                @foreach($ppicOptions ?? [] as $opt)
                                    <option value="{{ $opt['code'] }}">{{ $opt['label'] }}</option>
                                @endforeach
                            </select>
                            <p class="hint">
                                @if(count($ppicOptions ?? []) === 0)
                                    Belum ada Master Item aktif.
                                @else
                                    {{ count($ppicOptions) }} item tersedia.
                                @endif
                            </p>
                        </div>
                    @endif
                </div>

                {{-- STEP 2: INPUT ADJUSTMENT --}}
                <div x-show="step === 2" x-cloak class="space-y-4">
                    <div class="p-3 rounded bg-slate-50 border border-slate-200 flex items-center justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="ty" :class="tyClass(selectedItem?.type)" x-text="selectedItem?.type"></span>
                                <span class="text-xs font-semibold text-slate-600" x-text="selectedItem?.company_code"></span>
                            </div>
                            <div class="num text-xs font-bold text-accent mt-1" x-text="selectedItem?.part_no || '-'"></div>
                            <div class="text-xs font-semibold text-slate-900 break-words" x-text="selectedItem?.part_name"></div>
                        </div>
                        <div class="text-right whitespace-nowrap flex-none">
                            <div class="text-[11px] text-slate-500">Stok Sistem</div>
                            <div class="num text-sm font-bold text-slate-900" x-text="qtySystem + ' ' + (selectedItem?.uom ?? '')"></div>
                        </div>
                    </div>

                    <form action="{{ route('stock_adjustments.store') }}" method="POST" novalidate
                          @submit.prevent="submitForm($el)"
                          class="space-y-4">
                        @csrf
                        <input type="hidden" name="mode" value="scanner">
                        <input type="hidden" name="item_id" :value="selectedItem?.id">
                        <input type="hidden" name="input_mode" :value="inputMode">
                        <input type="hidden" name="expected_qty_system" :value="qtySystem">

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

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="lbl" for="sc_adj_actual">Qty Actual / Fisik</label>
                                <div class="inp-calc">
                                    <input id="sc_adj_actual" type="text" name="qty_actual" x-model="rawActual" @input="onInputActual()"
                                           placeholder="Contoh: 120 atau 3*40" class="num w-full h-11 font-semibold">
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
                                <label class="lbl" for="sc_adj_diff">Qty Diff / Selisih (+/-)</label>
                                <div class="inp-calc">
                                    <input id="sc_adj_diff" type="text" name="qty_diff" x-model="rawDiff" @input="onInputDiff()"
                                           placeholder="Contoh: -5 atau +10" class="num w-full h-11 font-semibold">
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

                        <div class="dlg-list">
                            <div>
                                <span>Stok</span>
                                <b class="num inline-flex items-center gap-1 flex-wrap justify-end"
                                   :class="resultDiff > 0 ? 'text-emerald-700' : (resultDiff < 0 ? 'text-rose-700' : 'text-slate-800')">
                                    <span x-text="qtySystem"></span>
                                    <x-icon name="chevron-right" class="w-3.5 h-3.5 text-slate-400" />
                                    <span x-text="resultActual + ' ' + (selectedItem?.uom || '') + ' (' + (resultDiff > 0 ? '+' : '') + resultDiff + ')'"></span>
                                </b>
                            </div>
                            <div x-show="adjType === 'STOCK OPNAME'">
                                <span>Akurasi STO</span>
                                <b class="num text-slate-900" x-text="previewAccuracyLabel"></b>
                            </div>
                        </div>

                        <div>
                            <label class="lbl" for="sc_adj_notes">Catatan (Opsional)</label>
                            <input id="sc_adj_notes" type="text" name="notes" maxlength="500" placeholder="Keterangan penyesuaian..." class="w-full h-10 text-xs">
                        </div>

                        <button type="submit" :disabled="isSubmitting" class="btn btn-primary btn-lg w-full">
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Stock Adjustment'"></span>
                        </button>
                    </form>

                    <button type="button" class="btn w-full" @click="resetAll()" :disabled="isSubmitting">Batal &amp; Scan Ulang</button>
                </div>
            </div>
        </div>

        {{-- PANEL RIWAYAT SCAN --}}
        <div class="panel">
            <div class="panel-head">
                <div class="panel-title">
                    <span>Riwayat Scan Stock Adjustment</span>
                    <span class="count-chip"><span x-text="filteredHistory.length"></span><span>SCAN</span></span>
                </div>
            </div>
            <div class="p-2.5 sm:p-3 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center gap-2">
                <input type="date" x-model="histDate" class="h-8 text-xs px-2 flex-1 min-w-[125px] sm:flex-none sm:w-36">
                <input type="text" x-model="histSearch" placeholder="Cari Part / Kategori / Qty..." class="h-8 text-xs px-2.5 flex-1 min-w-[130px]">
                <button type="button" x-show="histSearch || histDate !== todayStr" x-cloak
                        @click="histSearch = ''; histDate = todayStr"
                        class="act-btn flex-none" title="Kembali ke Hari Ini" aria-label="Kembali ke Hari Ini">
                    <x-icon name="restore" />
                </button>
            </div>
            <div class="divide-y divide-slate-200 max-h-80 overflow-y-auto">
                <template x-for="s in filteredHistory" :key="s.id">
                    <div class="p-3 flex items-center justify-between gap-3 text-xs bg-white hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="pill"
                                      :class="s.adj_type === 'LOSS' ? 'pill-crit' : (['SURPLUS', 'FOUND', 'REPAIR'].includes(s.adj_type) ? 'pill-good' : 'pill-info')"
                                      x-text="s.adj_type"></span>
                                <span class="num text-[11px] text-slate-500" x-text="s.date_fmt"></span>
                                <span class="text-[11px] text-slate-500" x-text="'· ' + s.user_name"></span>
                            </div>
                            <div class="num font-bold text-accent mt-1" x-text="s.part_no"></div>
                            <div class="font-semibold text-slate-900 break-words" x-text="s.part_name"></div>
                        </div>
                        <div class="text-right num whitespace-nowrap flex-none">
                            <div class="text-sm font-bold"
                                 :class="s.qty_diff > 0 ? 'text-emerald-700' : (s.qty_diff < 0 ? 'text-rose-700' : 'text-slate-700')"
                                 x-text="(s.qty_diff > 0 ? '+' : '') + s.qty_diff + ' ' + s.uom"></div>
                            <div class="text-[11px] text-slate-500" x-text="'Actual: ' + s.qty_actual"></div>
                            <div class="text-[11px] font-semibold text-slate-700"
                                 x-show="s.accuracy_pct !== null && s.accuracy_pct !== undefined"
                                 x-text="'Akurasi: ' + s.accuracy_label"></div>
                        </div>
                    </div>
                </template>
                <div x-show="filteredHistory.length === 0" class="empty">
                    Tidak ada riwayat scan pada tanggal / pencarian ini.
                </div>
            </div>
        </div>
    </div>

    <script>
        function adjScanner(lookupUrl, allScans, todayStr) {
            const MAX_QTY = 99999999.99;
            return {
                lookupUrl: lookupUrl,
                step: 1,
                cameraActive: false,
                isLookingUp: false,
                isSubmitting: false,
                selectedDropdownCode: '',
                lastCamCode: '',
                lastCamAt: 0,
                allScans: allScans || [],
                todayStr: todayStr,
                histDate: todayStr,
                histSearch: '',
                selectedItem: null,
                adjType: 'STOCK OPNAME',
                qtySystem: 0,
                rawActual: '',
                rawDiff: '',
                inputMode: 'actual',

                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : (t || 'RM'));
                },
                notifyError(msg) {
                    if (window.DRCToast) window.DRCToast.show(msg, 'crit');
                },
                clearToast() {
                    if (window.DRCToast) window.DRCToast.hide();
                },
                initScanner() {
                    if (window.DRCScanner && window.DRCScanner.isPermitted()) {
                        this.activateCamera();
                    }
                },
                async activateCamera() {
                    this.cameraActive = true;
                    await this.$nextTick();
                    const ok = await window.DRCScanner.start(
                        'qr-reader',
                        (decoded) => this.handleScan(decoded, true),
                        (err) => {
                            this.cameraActive = false;
                            this.notifyError(err);
                        }
                    );
                    if (!ok) this.cameraActive = false;
                },
                async stopCamera() {
                    if (window.DRCScanner) {
                        await window.DRCScanner.stop();
                    }
                    this.cameraActive = false;
                },
                onDropdownPick() {
                    const code = String(this.selectedDropdownCode || '').trim();
                    if (!code) return;
                    this.handleScan(code, false);
                },
                async handleScan(rawCode, fromCamera = false) {
                    const c = String(rawCode || '').trim();
                    if (!c || this.isLookingUp) return;
                    const key = c.toUpperCase();
                    if (fromCamera) {
                        const now = Date.now();
                        if (this.lastCamCode === key && (now - this.lastCamAt) < 900) return;
                        this.lastCamCode = key;
                        this.lastCamAt = now;
                    }

                    this.isLookingUp = true;
                    try {
                        const url = `${this.lookupUrl}?code=${encodeURIComponent(c)}`;
                        const res = await fetch(url, {
                            method: 'GET',
                            credentials: 'same-origin',
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        });
                        if (res.redirected || res.status === 401 || res.status === 419) {
                            this.notifyError('Sesi habis, silakan muat ulang halaman untuk masuk kembali.');
                            return;
                        }
                        const contentType = res.headers.get('content-type') || '';
                        if (!contentType.includes('application/json')) {
                            this.notifyError('Sesi habis atau respons server tidak valid. Silakan muat ulang halaman.');
                            return;
                        }
                        if (!res.ok) {
                            throw new Error(`Gagal memeriksa kode (HTTP ${res.status}).`);
                        }
                        const data = await res.json();
                        if (!data.ok || !data.item) {
                            this.notifyError(data.message || `Kode "${rawCode}" tidak ditemukan.`);
                            return;
                        }

                        this.clearToast();
                        this.selectedItem = data.item;
                        this.qtySystem = data.item.stock;
                        this.rawActual = String(data.item.stock);
                        this.rawDiff = '0';
                        this.inputMode = 'actual';
                        this.lastCamCode = '';
                        this.lastCamAt = 0;
                        this.step = 2;
                        await this.stopCamera();
                    } catch (err) {
                        this.notifyError((err && err.message) ? err.message : 'Gagal menghubungi server. Periksa koneksi jaringan.');
                    } finally {
                        this.selectedDropdownCode = '';
                        this.isLookingUp = false;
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
                submitForm(formEl) {
                    if (this.isSubmitting) return;
                    if (!this.selectedItem) {
                        this.notifyError('Scan item terlebih dahulu.');
                        return;
                    }
                    if (!this.adjType) {
                        this.notifyError('Pilih kategori adjustment terlebih dahulu.');
                        return;
                    }

                    const hasActual = String(this.rawActual || '').trim() !== '';
                    const hasDiff = String(this.rawDiff || '').trim() !== '';
                    if (!hasActual && !hasDiff) {
                        this.notifyError('Qty Actual atau Qty Diff wajib diisi.');
                        return;
                    }

                    const parsedActual = hasActual ? this.evalCalc(this.rawActual) : null;
                    const parsedDiff = hasDiff ? this.evalCalc(this.rawDiff) : null;

                    if (hasActual && parsedActual === null) {
                        this.notifyError('Format perhitungan Qty Actual tidak valid.');
                        return;
                    }
                    if (hasDiff && parsedDiff === null) {
                        this.notifyError('Format perhitungan Qty Diff tidak valid.');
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
                        this.notifyError('Qty Actual tidak boleh minus.');
                        return;
                    }
                    if (qtyActual > MAX_QTY || Math.abs(qtyDiff) > MAX_QTY) {
                        this.notifyError('Nilai Qty Adjustment melebihi batas maksimal 99.999.999,99.');
                        return;
                    }
                    if (this.adjType === 'LOSS' && qtyActual >= this.qtySystem) {
                        this.notifyError(`Kategori LOSS: Qty Actual harus lebih kecil dari Qty System (${this.qtySystem}).`);
                        return;
                    }
                    if (['SURPLUS', 'FOUND', 'REPAIR'].includes(this.adjType) && qtyActual <= this.qtySystem) {
                        this.notifyError(`Kategori ${this.adjType}: Qty Actual harus lebih besar dari Qty System (${this.qtySystem}).`);
                        return;
                    }

                    this.isSubmitting = true;
                    formEl.submit();
                },
                get filteredHistory() {
                    return this.allScans.filter(s => {
                        if (this.histDate && s.date !== this.histDate) return false;
                        if (this.histSearch) {
                            const q = this.histSearch.toLowerCase();
                            const hay = `${s.part_no} ${s.part_name} ${s.adj_type} ${s.qty_diff} ${s.qty_actual} ${s.accuracy_label || ''} ${s.user_name}`.toLowerCase();
                            if (!hay.includes(q)) return false;
                        }
                        return true;
                    });
                },
                resetAll() {
                    this.isSubmitting = false;
                    this.selectedItem = null;
                    this.adjType = 'STOCK OPNAME';
                    this.qtySystem = 0;
                    this.rawActual = '';
                    this.rawDiff = '';
                    this.inputMode = 'actual';
                    this.selectedDropdownCode = '';
                    this.lastCamCode = '';
                    this.lastCamAt = 0;
                    this.clearToast();
                    this.step = 1;
                    if (window.DRCScanner && window.DRCScanner.isPermitted()) {
                        this.activateCamera();
                    }
                }
            };
        }
    </script>
</x-scanner-layout>