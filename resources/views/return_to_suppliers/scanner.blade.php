<x-scanner-layout :backUrl="route('return_to_suppliers.index')">
    <x-slot name="header">Scanner Return to Supplier</x-slot>

    @php
        $isPpic = auth()->user()?->isPpic() ?? false;
    @endphp

    <div x-data="retSupScanner({{ Js::from(route('return_to_suppliers.lookup')) }}, {{ Js::from($allScansData ?? []) }}, '{{ now()->format('Y-m-d') }}')"
         x-init="initScanner()"
         @pageshow.window="isSubmitting = false"
         class="space-y-3.5">

        <div class="scan-stepper">
            <div class="scan-step" :class="step === 1 ? 'active' : 'done'">
                <span class="scan-step-num" x-text="step > 1 ? '✓' : '1'"></span>
                <span class="truncate">Scan Item</span>
            </div>
            <div class="scan-step" :class="step === 2 ? 'active' : ''">
                <span class="scan-step-num">2</span>
                <span class="truncate">Input Qty</span>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <div class="panel-title">
                    <span x-show="step === 1">Langkah 1 · Scan Item Return</span>
                    <span x-show="step === 2" x-cloak>Langkah 2 · Input Qty</span>
                </div>
                <span class="pill pill-info">RM · KOMPONEN · TRANSIT</span>
            </div>

            <div class="panel-body space-y-4">
                <div x-show="step === 1">
                    <div class="camera-box mb-2.5">
                        <div id="qr-reader" x-show="cameraActive"></div>
                        <div class="scan-scope-guide" x-show="cameraActive"></div>

                        <div x-show="!cameraActive" class="p-6 text-center space-y-3">
                            <div class="w-12 h-12 rounded bg-white/10 text-white grid place-items-center mx-auto">
                                <x-icon name="scan" class="w-6 h-6" />
                            </div>
                            <div class="text-xs text-slate-300 leading-relaxed">
                                @if($isPpic)
                                    Aktifkan kamera untuk scan QR Rak / label part, atau pilih item melalui daftar pilihan PPIC di bawah.
                                @else
                                    Aktifkan kamera untuk scan stiker QR Rak atau label part fisik.
                                @endif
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

                    @if($isPpic)
                        <div>
                            <label class="lbl" for="ppic_rts_select">Pilih Item Return to Supplier (Khusus PPIC)</label>
                            <select id="ppic_rts_select"
                                    x-model="selectedDropdownCode"
                                    @change="onDropdownPick()"
                                    :disabled="isLookingUp"
                                    class="w-full h-10 text-xs font-semibold">
                                <option value="">-- Cari &amp; Pilih Item Retur Supplier --</option>
                                @foreach($ppicOptions ?? [] as $opt)
                                    <option value="{{ $opt['code'] }}">{{ $opt['label'] }}</option>
                                @endforeach
                            </select>
                            <p class="hint">
                                @if(count($ppicOptions ?? []) === 0)
                                    Belum ada item Supplier (RM, KOMPONEN, TRANSIT) dengan stok tersedia (&gt; 0).
                                @else
                                    Menampilkan {{ count($ppicOptions) }} item Supplier dengan stok &gt; 0. Ketik Part No / Part Name pada kolom pencarian dropdown.
                                @endif
                            </p>
                        </div>
                    @else
                        <div class="alert alert-info text-xs leading-relaxed">
                            <x-icon name="info" />
                            <div>Wajib menggunakan kamera untuk scan stiker QR fisik. Jika stiker QR rusak atau tidak terbaca, hubungi bagian <b>PPIC</b>.</div>
                        </div>
                    @endif
                </div>

                <div x-show="step === 2" x-cloak class="space-y-4">
                    <div class="p-3 rounded bg-slate-50 border border-slate-200 flex items-center justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="ty" :class="tyClass(scannedItem?.type)" x-text="scannedItem?.type"></span>
                                <span class="text-xs font-semibold text-slate-600" x-text="scannedItem?.company_code"></span>
                            </div>
                            <div class="num text-xs font-bold text-accent mt-1" x-text="scannedItem?.part_no || '-'"></div>
                            <div class="text-xs font-semibold text-slate-900 break-words" x-text="scannedItem?.part_name"></div>
                        </div>
                        <div class="text-right whitespace-nowrap flex-none">
                            <div class="text-[11px] text-slate-500">Stok Tersedia</div>
                            <div class="num text-sm font-bold text-emerald-700" x-text="(scannedItem?.stock ?? 0) + ' ' + (scannedItem?.uom ?? '')"></div>
                        </div>
                    </div>

                    <form action="{{ route('return_to_suppliers.store') }}" method="POST" novalidate
                          @submit.prevent="submitForm($el)"
                          class="space-y-4">
                        @csrf
                        <input type="hidden" name="mode" value="scanner">
                        <input type="hidden" name="item_id" :value="scannedItem?.id">

                        <div>
                            <label class="lbl">Qty Return to Supplier (<span x-text="scannedItem?.uom"></span>)</label>
                            <div class="inp-calc">
                                <input type="text" name="qty" x-model="rawQty" required
                                       placeholder="Contoh: 10"
                                       class="num w-full h-14 text-2xl text-center font-bold pl-[30px]">
                                <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                    <x-icon name="calc" />
                                </span>
                            </div>
                            <div class="calc-preview text-center" x-show="String(rawQty || '').trim() !== '' && evalCalc(rawQty) !== null" x-cloak>
                                Hasil: <b x-text="evalCalc(rawQty)"></b> <span x-text="scannedItem?.uom || ''"></span>
                            </div>
                            <div class="calc-err justify-center w-full" x-show="String(rawQty || '').trim() !== '' && evalCalc(rawQty) === null" x-cloak>
                                <x-icon name="alert" />
                                <span>Format perhitungan tidak valid</span>
                            </div>
                        </div>

                        <div class="dlg-list" x-show="parsedQty > 0" x-cloak>
                            <div>
                                <span>Stok</span>
                                <b class="num"
                                   :class="parsedQty > (scannedItem?.stock || 0) ? 'text-rose-700' : 'text-slate-900'"
                                   x-text="(scannedItem?.stock ?? 0) + ' → ' + Math.round(((scannedItem?.stock || 0) - parsedQty) * 100) / 100 + ' ' + (scannedItem?.uom || '')"></b>
                            </div>
                        </div>

                        <button type="submit" :disabled="isSubmitting" class="btn btn-primary btn-lg w-full">
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Return to Supplier'"></span>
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
                    <span>Riwayat Scan Return to Supplier</span>
                    <span class="count-chip"><span x-text="filteredHistory.length"></span><span>SCAN</span></span>
                </div>
            </div>
            <div class="p-3 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center gap-2">
                <input type="date" x-model="histDate" class="h-8 text-xs px-2 w-36">
                <input type="text" x-model="histSearch" placeholder="Cari Part / Supplier / Qty..." class="h-8 text-xs px-2.5 flex-1 min-w-[140px]">
                <button type="button" x-show="histSearch || histDate !== todayStr" x-cloak
                        @click="histSearch = ''; histDate = todayStr" class="btn btn-sm">
                    Hari Ini
                </button>
            </div>
            <div class="divide-y divide-slate-200 max-h-80 overflow-y-auto">
                <template x-for="s in filteredHistory" :key="s.id">
                    <div class="p-3 flex items-center justify-between gap-3 text-xs bg-white hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="text-[11px] font-bold text-slate-700" x-text="s.supplier"></span>
                                <span class="num text-[11px] text-slate-500" x-text="'· ' + s.date_fmt"></span>
                                <span class="text-[11px] text-slate-500" x-text="'· ' + s.user_name"></span>
                            </div>
                            <div class="num font-bold text-accent mt-1" x-text="s.part_no"></div>
                            <div class="font-semibold text-slate-900 break-words" x-text="s.part_name"></div>
                        </div>
                        <div class="text-right whitespace-nowrap flex-none">
                            <span class="num text-sm font-bold text-rose-700" x-text="'-' + s.qty + ' ' + s.uom"></span>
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
        function retSupScanner(lookupUrl, allScans, todayStr) {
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
                scannedItem: null,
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
                        this.scannedItem = data.item;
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
                    if (raw === null || raw === undefined) return null;
                    const expr = String(raw).replace(/,/g, '.').replace(/[xX]/g, '*').replace(/:/g, '/').replace(/\s+/g, '');
                    if (!expr || !/^[0-9\.\+\-\*\/\(\)]+$/.test(expr) || /[\+\-\*\/]{2,}/.test(expr)) return null;
                    try {
                        const r = Function('return (' + expr + ')')();
                        return (typeof r === 'number' && isFinite(r)) ? Math.round(r * 100) / 100 : null;
                    } catch (e) {
                        return null;
                    }
                },
                get parsedQty() {
                    const r = this.evalCalc(this.rawQty);
                    return (r !== null && r > 0) ? r : 0;
                },
                submitForm(formEl) {
                    if (this.isSubmitting) return;
                    if (!this.scannedItem) {
                        this.notifyError('Scan item terlebih dahulu.');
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
                    if (val > (this.scannedItem.stock || 0) + 0.0001) {
                        this.notifyError(`Stok kurang. Tersedia: ${this.scannedItem.stock} ${this.scannedItem.uom}.`);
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
                            const hay = `${s.part_no} ${s.part_name} ${s.supplier} ${s.qty} ${s.user_name}`.toLowerCase();
                            if (!hay.includes(q)) return false;
                        }
                        return true;
                    });
                },
                resetAll() {
                    this.isSubmitting = false;
                    this.scannedItem = null;
                    this.rawQty = '';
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