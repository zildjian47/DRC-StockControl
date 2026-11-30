<x-scanner-layout :backUrl="route('material_returns.index')">
    <x-slot name="header">Scanner Material Return</x-slot>

    @php
        $isPpic = auth()->user()?->isPpic() ?? false;
    @endphp

    <div x-data="matReturnScanner({{ Js::from(route('material_returns.lookup')) }}, {{ Js::from($allScansData ?? []) }}, '{{ now()->format('Y-m-d') }}')"
         x-init="initScanner()"
         @pageshow.window="isSubmitting = false"
         class="space-y-3.5">

        {{-- VISUAL STEPPER --}}
        <div class="scan-stepper">
            <div class="scan-step" :class="step === 1 ? 'active' : (step > 1 ? 'done' : '')">
                <span class="scan-step-num" x-text="step > 1 ? '✓' : '1'"></span>
                <span class="truncate">Material</span>
            </div>
            <div class="scan-step" :class="step === 2 ? 'active' : (step > 2 ? 'done' : '')">
                <span class="scan-step-num" x-text="step > 2 ? '✓' : '2'"></span>
                <span class="truncate">Output</span>
            </div>
            <div class="scan-step" :class="step === 3 ? 'active' : ''">
                <span class="scan-step-num">3</span>
                <span class="truncate">Lot &amp; Qty</span>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <div class="panel-title">
                    <span x-show="step === 1">Langkah 1 · Scan Material</span>
                    <span x-show="step === 2" x-cloak>Langkah 2 · Pilih / Scan Output</span>
                    <span x-show="step === 3" x-cloak>Langkah 3 · Lot &amp; Qty</span>
                </div>
                <span class="pill pill-info">LOT ON PROGRESS</span>
            </div>

            <div class="panel-body space-y-4">
                {{-- AREA KAMERA (STEP 1 & 2) --}}
                <div x-show="step === 1 || step === 2">
                    <div class="camera-box mb-2.5">
                        <div id="qr-reader" x-show="cameraActive"></div>
                        <div class="scan-scope-guide" x-show="cameraActive"></div>

                        <div x-show="!cameraActive" class="p-6 text-center space-y-3">
                            <div class="w-12 h-12 rounded bg-white/10 text-white grid place-items-center mx-auto">
                                <x-icon name="scan" class="w-6 h-6" />
                            </div>
                            <div class="text-xs text-slate-300 leading-relaxed" x-show="step === 1">
                                @if($isPpic)
                                    Aktifkan kamera untuk scan QR Material Retur, atau pilih material melalui daftar pilihan PPIC di bawah.
                                @else
                                    Aktifkan kamera untuk scan stiker QR Rak atau label part Material fisik.
                                @endif
                            </div>
                            <div class="text-xs text-slate-300 leading-relaxed" x-show="step === 2" x-cloak>
                                Aktifkan kamera untuk scan QR Target Output, atau langsung pilih dari daftar Target Output Lot aktif di bawah.
                            </div>
                            <button type="button" @click="activateCamera()" class="btn btn-primary">
                                <x-icon name="scan" /> Aktifkan Kamera
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2 mb-3">
                        <span class="text-[11.5px] text-slate-500"
                              x-text="isLookingUp ? 'Memeriksa kode...' : (cameraActive ? 'Kamera aktif — bidik QR Rak atau label part' : 'Kamera nonaktif')"></span>
                        <button type="button" x-show="cameraActive" x-cloak @click="stopCamera()" class="btn btn-sm">
                            Matikan Kamera
                        </button>
                    </div>

                    <div x-show="step === 2 && materialItem" x-cloak class="p-3 rounded bg-slate-50 border border-slate-200 mb-3 flex items-center justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="ty" :class="tyClass(materialItem?.type)" x-text="materialItem?.type"></span>
                                <span class="text-[11px] font-semibold uppercase text-slate-500">Material Retur</span>
                            </div>
                            <div class="num text-xs font-bold text-accent mt-1" x-text="materialItem?.part_no || '-'"></div>
                            <div class="text-xs font-semibold text-slate-900 break-words" x-text="materialItem?.part_name"></div>
                        </div>
                        <button type="button" @click="resetAll()" class="text-xs font-semibold text-rose-600 hover:underline flex-none">Ganti</button>
                    </div>

                    {{-- LANGKAH 1: SEARCHABLE DROPDOWN KHUSUS PPIC / WAJIB KAMERA UNTUK STAFF --}}
                    <div x-show="step === 1">
                        @if($isPpic)
                            <div>
                                <label class="lbl" for="ppic_mr_step1_select">Pilih Material Retur (Khusus PPIC)</label>
                                <select id="ppic_mr_step1_select"
                                        x-model="selectedStep1Code"
                                        @change="onStep1Pick()"
                                        :disabled="isLookingUp"
                                        class="w-full h-10 text-xs font-semibold">
                                    <option value="">-- Cari &amp; Pilih Material Lot Aktif --</option>
                                    @foreach($ppicOptions ?? [] as $opt)
                                        <option value="{{ $opt['code'] }}">{{ $opt['label'] }}</option>
                                    @endforeach
                                </select>
                                <p class="hint">
                                    @if(count($ppicOptions ?? []) === 0)
                                        Belum ada material dengan Lot ON PROGRESS yang masih memiliki sisa material di mesin (&gt; 0).
                                    @else
                                        Menampilkan {{ count($ppicOptions) }} material yang memiliki Lot ON PROGRESS bersisa mesin (&gt; 0).
                                    @endif
                                </p>
                            </div>
                        @else
                            <div class="alert alert-info text-xs leading-relaxed">
                                <x-icon name="info" />
                                <div>Langkah 1 wajib menggunakan kamera untuk scan stiker QR Material fisik. Jika stiker QR rusak atau tidak terbaca, hubungi bagian <b>PPIC</b>.</div>
                            </div>
                        @endif
                    </div>

                    {{-- LANGKAH 2: SEARCHABLE DROPDOWN TARGET OUTPUT (PPIC & STAFF, BERPATOKAN LOT_TRACERS AKTIF) --}}
                    <div x-show="step === 2" x-cloak>
                        <label class="lbl" for="mr_step2_select">Pilih Target Output (Lot ON PROGRESS Bersisa Mesin)</label>
                        <select id="mr_step2_select"
                                x-ref="step2Select"
                                x-model="selectedStep2Code"
                                @change="onStep2Pick()"
                                :disabled="isLookingUp || step2Options.length === 0"
                                class="w-full h-10 text-xs font-semibold">
                            <option value="">-- Cari &amp; Pilih Target Output --</option>
                            <template x-for="opt in step2Options" :key="opt.code">
                                <option :value="String(opt.code)"
                                        :selected="String(opt.code) === String(selectedStep2Code)"
                                        x-text="opt.label"></option>
                            </template>
                        </select>
                        <p class="hint" x-show="step2Options.length > 0">
                            Menampilkan <b class="num" x-text="step2Options.length"></b> Target Output dari Lot ON PROGRESS yang masih bersisa material di mesin (bisa juga scan QR Output lewat kamera).
                        </p>
                        <p class="hint text-rose-700" x-show="step2Options.length === 0" x-cloak>
                            Tidak ada Target Output Lot aktif yang tersisa untuk material ini.
                        </p>
                    </div>
                </div>

                {{-- STEP 3: PILIH LOT & INPUT QTY RETURN --}}
                <div x-show="step === 3" x-cloak class="space-y-4">
                    <div class="p-3 rounded bg-slate-50 border border-slate-200 space-y-2 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="ty" :class="tyClass(materialItem?.type)" x-text="materialItem?.type"></span>
                                    <span class="text-[11px] font-semibold text-slate-500 uppercase">Material</span>
                                </div>
                                <div class="font-bold text-slate-900 break-words mt-1" x-text="(materialItem?.part_no ? materialItem.part_no + ' — ' : '') + (materialItem?.part_name || '')"></div>
                            </div>
                            <span class="num text-xs font-semibold text-slate-600 flex-none" x-text="materialItem?.uom"></span>
                        </div>
                        <div class="pt-2 border-t border-slate-200 flex items-center justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <div class="text-[11px] font-semibold text-slate-500 uppercase">Target Output</div>
                                <div class="font-bold text-accent break-words mt-0.5" x-text="(targetItem?.part_no ? targetItem.part_no + ' — ' : '') + (targetItem?.part_name || '')"></div>
                            </div>
                        </div>
                    </div>

                    <form action="{{ route('material_returns.store') }}" method="POST" novalidate
                          @submit.prevent="submitForm($el)"
                          class="space-y-4">
                        @csrf
                        <input type="hidden" name="mode" value="scanner">
                        <input type="hidden" name="material_item_id" :value="materialItem?.id">
                        <input type="hidden" name="target_item_id" :value="targetItem?.id">

                        <div>
                            <label class="lbl">Nomor Lot Aktif</label>
                            <select name="lot_number" x-ref="lotSelect" x-model="lotNumber" required class="w-full h-11 text-xs font-semibold">
                                <option value="">-- Pilih Nomor Lot --</option>
                                <template x-for="lt in matchingLots" :key="lt.lot_number">
                                    <option :value="String(lt.lot_number)"
                                            :selected="String(lt.lot_number) === String(lotNumber)"
                                            x-text="lt.lot_number + ' · Sisa: ' + lt.mat_saat_ini + ' ' + lt.mat_uom"></option>
                                </template>
                            </select>
                        </div>

                        <div x-show="selectedLotObj" class="p-3 rounded bg-blue-50/70 border border-blue-200 flex items-center justify-between text-xs">
                            <span class="text-blue-900 font-medium">Sisa Material di Mesin</span>
                            <b class="num text-sm text-accent" x-text="(selectedLotObj?.mat_saat_ini ?? 0) + ' ' + (materialItem?.uom || '')"></b>
                        </div>

                        <div>
                            <label class="lbl">Qty Material Return (<span x-text="materialItem?.uom || 'Unit'"></span>)</label>
                            <div class="inp-calc">
                                <input type="text" name="qty" x-model="rawQty" required
                                       placeholder="Contoh: 5"
                                       class="num w-full h-14 text-2xl text-center font-bold pl-[30px]">
                                <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                    <x-icon name="calc" />
                                </span>
                            </div>
                            <div class="calc-preview text-center" x-show="String(rawQty || '').trim() !== '' && evalCalc(rawQty) !== null" x-cloak>
                                Hasil: <b x-text="evalCalc(rawQty)"></b> <span x-text="materialItem?.uom || ''"></span>
                            </div>
                            <div class="calc-err justify-center w-full" x-show="String(rawQty || '').trim() !== '' && evalCalc(rawQty) === null" x-cloak>
                                <x-icon name="alert" />
                                <span>Format perhitungan tidak valid</span>
                            </div>
                        </div>

                        <div class="dlg-list" x-show="selectedLotObj && parsedQty > 0" x-cloak>
                            <div>
                                <span>Sisa Mesin</span>
                                <b class="num"
                                   :class="parsedQty > (selectedLotObj?.mat_saat_ini || 0) ? 'text-rose-700' : 'text-slate-900'"
                                   x-text="(selectedLotObj?.mat_saat_ini ?? 0) + ' → ' + Math.round(((selectedLotObj?.mat_saat_ini || 0) - parsedQty) * 100) / 100 + ' ' + (materialItem?.uom || '')"></b>
                            </div>
                        </div>

                        <button type="submit" :disabled="isSubmitting" class="btn btn-primary btn-lg w-full">
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Material Return'"></span>
                        </button>
                    </form>

                    <button type="button" @click="resetAll()" :disabled="isSubmitting" class="btn w-full">
                        Batal &amp; Scan Ulang
                    </button>
                </div>
            </div>
        </div>

        {{-- PANEL RIWAYAT SCAN --}}
        <div class="panel">
            <div class="panel-head">
                <div class="panel-title">
                    <span>Riwayat Scan Material Return</span>
                    <span class="count-chip"><span x-text="filteredHistory.length"></span><span>SCAN</span></span>
                </div>
            </div>
            <div class="p-3 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center gap-2">
                <input type="date" x-model="histDate" class="h-8 text-xs px-2 w-36">
                <input type="text" x-model="histSearch" placeholder="Cari Lot / Part / Qty..." class="h-8 text-xs px-2.5 flex-1 min-w-[140px]">
                <button type="button" x-show="histSearch || histDate !== todayStr" x-cloak
                        @click="histSearch = ''; histDate = todayStr" class="btn btn-sm">
                    Hari Ini
                </button>
            </div>
            <div class="divide-y divide-slate-200 max-h-80 overflow-y-auto">
                <template x-for="s in filteredHistory" :key="s.batch_key || s.id">
                    <div class="p-3 flex items-center justify-between gap-3 text-xs bg-white hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="pill pill-info num" x-text="s.lot_number"></span>
                                <span class="num text-[11px] text-slate-500" x-text="s.date_fmt"></span>
                                <span class="text-[11px] text-slate-500" x-text="'· ' + s.user_name"></span>
                            </div>
                            <div class="font-semibold text-slate-900 mt-1 break-words" x-text="(s.mat_no !== '-' ? s.mat_no + ' — ' : '') + s.mat_name"></div>
                            <div class="text-[11px] text-slate-500 break-words" x-text="'Target: ' + s.targets"></div>
                        </div>
                        <div class="text-right whitespace-nowrap flex-none">
                            <span class="num text-sm font-bold text-emerald-700" x-text="'+' + s.qty + ' ' + s.mat_uom"></span>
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
        function matReturnScanner(lookupUrl, allScans, todayStr) {
            const MAX_QTY = 99999999.99;
            return {
                lookupUrl: lookupUrl,
                step: 1,
                cameraActive: false,
                isLookingUp: false,
                isSubmitting: false,
                selectedStep1Code: '',
                selectedStep2Code: '',
                step2Options: [],
                lastCamCode: '',
                lastCamAt: 0,
                allScans: allScans || [],
                todayStr: todayStr,
                histDate: todayStr,
                histSearch: '',

                materialItem: null,
                targetItem: null,
                matchingLots: [],
                lotNumber: '',
                rawQty: '',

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
                onStep1Pick() {
                    const code = String(this.selectedStep1Code || '').trim();
                    if (!code) return;
                    this.handleScan(code, false);
                },
                onStep2Pick() {
                    const code = String(this.selectedStep2Code || '').trim();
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
                        const params = new URLSearchParams({
                            step: String(this.step),
                            code: c
                        });
                        if (this.step === 2 && this.materialItem) {
                            params.set('material_item_id', String(this.materialItem.id));
                        }

                        const res = await fetch(`${this.lookupUrl}?${params.toString()}`, {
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

                        if (this.step === 1) {
                            this.clearToast();
                            this.materialItem = data.item;
                            this.step2Options = Array.isArray(data.step2_options) ? data.step2_options : [];
                            if (fromCamera) {
                                this.lastCamCode = key;
                                this.lastCamAt = Date.now() + 600;
                            }
                            this.step = 2;
                            this.$nextTick(() => {
                                if (this.$refs.step2Select) {
                                    this.$refs.step2Select.value = '';
                                }
                            });
                        } else if (this.step === 2) {
                            this.clearToast();
                            if (data.material_item) {
                                this.materialItem = data.material_item;
                            }
                            this.targetItem = data.item;
                            this.matchingLots = Array.isArray(data.lots) ? data.lots : [];
                            this.lotNumber = this.matchingLots.length === 1 ? String(this.matchingLots[0].lot_number) : '';
                            this.lastCamCode = '';
                            this.lastCamAt = 0;
                            this.step = 3;
                            this.$nextTick(() => {
                                if (this.$refs.lotSelect) {
                                    this.$refs.lotSelect.value = String(this.lotNumber || '');
                                }
                            });
                            await this.stopCamera();
                        }
                    } catch (err) {
                        this.notifyError((err && err.message) ? err.message : 'Gagal menghubungi server. Periksa koneksi jaringan.');
                    } finally {
                        this.selectedStep1Code = '';
                        this.selectedStep2Code = '';
                        this.isLookingUp = false;
                    }
                },
                get selectedLotObj() {
                    return this.matchingLots.find(l => String(l.lot_number) === String(this.lotNumber)) || null;
                },
                evalCalc(raw) {
                    return window.DRCCalc ? window.DRCCalc.eval(raw, 2) : null;
                },
                get parsedQty() {
                    const r = this.evalCalc(this.rawQty);
                    return (r !== null && r > 0) ? r : 0;
                },
                submitForm(formEl) {
                    if (this.isSubmitting) return;
                    if (!this.materialItem || !this.targetItem) {
                        this.notifyError('Scan Material dan Target Output terlebih dahulu.');
                        return;
                    }
                    if (!this.lotNumber || !this.selectedLotObj) {
                        this.notifyError('Pilih Nomor Lot terlebih dahulu.');
                        return;
                    }
                    if (String(this.rawQty || '').trim() === '') {
                        this.notifyError('Qty wajib diisi.');
                        return;
                    }
                    const val = this.evalCalc(this.rawQty);
                    if (val === null) {
                        this.notifyError('Format perhitungan tidak valid.');
                        return;
                    }
                    if (val <= 0) {
                        this.notifyError('Qty harus lebih dari 0.');
                        return;
                    }
                    if (val > MAX_QTY) {
                        this.notifyError('Qty melebihi batas maksimal 99.999.999,99.');
                        return;
                    }
                    if ((this.materialItem.stock || 0) + val > MAX_QTY) {
                        this.notifyError('Total stok melebihi batas maksimal 99.999.999,99.');
                        return;
                    }
                    if (val > this.selectedLotObj.mat_saat_ini + 0.0001) {
                        this.notifyError(`Qty melebihi sisa material di mesin (tersedia ${this.selectedLotObj.mat_saat_ini} ${this.materialItem?.uom || ''}).`);
                        return;
                    }
                    if (this.$refs.lotSelect) {
                        this.$refs.lotSelect.value = String(this.lotNumber);
                    }
                    this.isSubmitting = true;
                    formEl.submit();
                },
                get filteredHistory() {
                    return this.allScans.filter(s => {
                        if (this.histDate && s.date !== this.histDate) return false;
                        if (this.histSearch) {
                            const q = this.histSearch.toLowerCase();
                            const hay = `${s.lot_number} ${s.mat_no} ${s.mat_name} ${s.targets} ${s.qty} ${s.user_name}`.toLowerCase();
                            if (!hay.includes(q)) return false;
                        }
                        return true;
                    });
                },
                resetAll() {
                    this.isSubmitting = false;
                    this.materialItem = null;
                    this.targetItem = null;
                    this.matchingLots = [];
                    this.step2Options = [];
                    this.lotNumber = '';
                    this.rawQty = '';
                    this.selectedStep1Code = '';
                    this.selectedStep2Code = '';
                    this.lastCamCode = '';
                    this.lastCamAt = 0;
                    if (this.$refs.step2Select) {
                        this.$refs.step2Select.value = '';
                    }
                    if (this.$refs.lotSelect) {
                        this.$refs.lotSelect.value = '';
                    }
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