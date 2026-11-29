<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cetak Label QR Info Rak · DRC Stock Control</title>

    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="{{ asset('vendor/qrcode/qrcode.min.js') }}"></script>

    <style>
        body {
            font-family: var(--font-body);
            background: var(--bg);
            color: var(--ink);
            margin: 0;
        }
        .print-toolbar {
            position: sticky;
            top: 0;
            z-index: 40;
            background: var(--side);
            color: #fff;
            border-bottom: 2px solid var(--accent);
            padding: 10px 18px;
        }
        .sheet-wrap {
            max-width: 1120px;
            margin: 18px auto 36px;
            padding: 0 16px;
        }

        /* Grid A4 */
        .qr-grid {
            display: grid;
            gap: 12px;
        }
        .qr-grid.layout-a4_3 {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
        .qr-grid.layout-a4_4 {
            grid-template-columns: repeat(4, minmax(0, 1fr));
        }
        .qr-grid.layout-thermal {
            grid-template-columns: 1fr;
            max-width: 300px;
            margin: 0 auto;
        }

        .qr-card {
            background: #FFFFFF;
            border: 1.5px solid #CBD5E1;
            border-radius: 6px;
            padding: 10px;
            display: flex;
            flex-direction: column;
            gap: 8px;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .qr-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            padding-bottom: 6px;
            border-bottom: 1px solid #E2E8F0;
        }
        .qr-brand {
            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: #0F1E33;
        }
        .qr-body {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .layout-a4_4 .qr-body {
            flex-direction: column;
            text-align: center;
            gap: 6px;
        }
        .qr-svg-box {
            width: 96px;
            height: 96px;
            flex: 0 0 96px;
            border: 1px solid #E2E8F0;
            border-radius: 4px;
            padding: 3px;
            background: #FFFFFF;
            display: grid;
            place-items: center;
        }
        .layout-a4_4 .qr-svg-box {
            width: 108px;
            height: 108px;
            flex: 0 0 108px;
        }
        .layout-thermal .qr-svg-box {
            width: 112px;
            height: 112px;
            flex: 0 0 112px;
        }
        .qr-svg-box svg {
            width: 100%;
            height: 100%;
            display: block;
        }
        .qr-meta {
            min-width: 0;
            flex: 1;
        }
        .qr-partno {
            font-size: 11px;
            font-weight: 700;
            color: #1D4ED8;
            word-break: break-word;
            line-height: 1.2;
        }
        .qr-partname {
            font-size: 12px;
            font-weight: 700;
            color: #0F172A;
            word-break: break-word;
            line-height: 1.25;
            margin-top: 2px;
        }
        .qr-sub {
            font-size: 10px;
            font-weight: 600;
            color: #475569;
            margin-top: 4px;
        }
        .qr-foot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 9px;
            color: #64748B;
            padding-top: 5px;
            border-top: 1px dashed #CBD5E1;
        }

        /* Dropdown Pencarian Tambah Item */
        .qr-combo-menu {
            position: absolute;
            left: 0;
            right: 0;
            top: calc(100% + 4px);
            z-index: 30;
            max-height: 240px;
            overflow-y: auto;
            background: #FFFFFF;
            border: 1px solid var(--line2);
            border-radius: var(--r);
            box-shadow: 0 8px 24px rgba(15, 30, 51, 0.14);
        }

        @page {
            margin: 8mm;
        }

        @media print {
            body {
                background: #FFFFFF !important;
            }
            .no-print {
                display: none !important;
            }
            .sheet-wrap {
                max-width: none !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            .qr-grid {
                gap: 6mm;
            }
            .qr-grid.layout-a4_3 {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
            .qr-grid.layout-a4_4 {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
            .qr-grid.layout-thermal {
                display: block;
                max-width: none;
            }
            .layout-thermal .qr-card {
                width: 68mm;
                margin: 0 auto 4mm;
                page-break-after: always;
                break-after: page;
            }
            .layout-thermal .qr-card:last-child {
                page-break-after: auto;
                break-after: auto;
            }
            .qr-card {
                border: 1px solid #94A3B8;
                box-shadow: none !important;
            }
        }
    </style>
</head>
<body x-data="qrPrintPage({{ Js::from($layout) }})">

    <script type="application/json" id="qr-initial-labels">{!! json_encode($labels, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
    <script type="application/json" id="qr-all-items">{!! json_encode($allActiveItems ?? $labels, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>

    {{-- TOOLBAR NON-PRINT --}}
    <header class="print-toolbar no-print">
        <div class="max-w-6xl mx-auto flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <a href="{{ route('items.index') }}"
                   class="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-1.5 rounded bg-white/10 text-white hover:bg-white/20">
                    <x-icon name="chevron-left" />
                    <span>Master Item</span>
                </a>
                <div class="leading-tight">
                    <div class="text-sm font-bold text-white">Cetak Label QR Info Rak</div>
                    <div class="text-[11px] text-slate-300">
                        <b class="num text-white" x-text="queue.length">{{ $labels->count() }}</b> item ·
                        <b class="num text-white" x-text="totalStickers">{{ $labels->count() }}</b> stiker ·
                        Domain QR: <b class="num text-white">{{ $currentUrl }}</b>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex rounded bg-white/10 p-0.5 text-xs">
                    <button type="button" @click="layout = 'a4_3'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'a4_3' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        A4 · 3 Kolom
                    </button>
                    <button type="button" @click="layout = 'a4_4'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'a4_4' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        A4 · 4 Kolom
                    </button>
                    <button type="button" @click="layout = 'thermal'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'thermal' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Label Termal
                    </button>
                </div>

                <button type="button"
                        @click="window.print()"
                        :disabled="totalStickers === 0"
                        class="btn btn-primary btn-sm">
                    <svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M6 9V2h12v7"/>
                        <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>
                        <rect x="6" y="14" width="12" height="8"/>
                    </svg>
                    <span>Cetak / Simpan PDF (<span class="num" x-text="totalStickers">{{ $labels->count() }}</span>)</span>
                </button>
            </div>
        </div>
    </header>

    <div class="sheet-wrap">
        @if($isLocalUrl)
            <div class="alert alert-warn text-xs leading-relaxed mb-4 no-print">
                <x-icon name="alert" />
                <div>
                    Anda sedang mencetak dari alamat lokal / tunnel sementara (<b class="num">{{ $currentUrl }}</b>).
                    Stiker QR ini <b>tetap kebal ganti domain</b> saat dipindai lewat menu <b>Cek Info Stok</b> maupun seluruh modul scanner di dalam aplikasi,
                    namun untuk scan langsung lewat kamera bawaan HP, cetak ulang setelah domain permanen pabrik aktif.
                </div>
            </div>
        @endif

        <div x-show="libError" x-cloak class="alert alert-crit text-xs mb-4 no-print">
            <x-icon name="alert" />
            <span>Pustaka lokal <code>public/vendor/qrcode/qrcode.min.js</code> belum ditemukan. Unduh file tersebut terlebih dahulu lalu muat ulang halaman ini.</span>
        </div>

        {{-- PANEL ATUR ITEM & JUMLAH STIKER (OTOMATIS TERSEMBUNYI SAAT PRINT) --}}
        <section class="panel mb-5 no-print">
            <div class="panel-head" style="position: static;">
                <div class="panel-title">
                    <span>Atur Item &amp; Jumlah Stiker</span>
                    <span class="count-chip"><span x-text="queue.length"></span><span>ITEM</span></span>
                    <span class="count-chip count-chip-sub"><span x-text="totalStickers"></span><span>TOTAL STIKER</span></span>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex items-center gap-1.5 text-xs">
                        <label for="bulk_qr_qty" class="font-semibold text-slate-600">Set Semua Qty:</label>
                        <input id="bulk_qr_qty" type="number" min="1" max="100" x-model.number="bulkQty"
                               class="num h-8 w-16 text-center text-xs font-semibold px-1.5">
                        <button type="button" @click="applyBulkQty()" :disabled="queue.length === 0" class="btn btn-sm">
                            Terapkan
                        </button>
                    </div>
                    <button type="button" @click="panelOpen = !panelOpen" class="btn btn-sm">
                        <span x-text="panelOpen ? 'Sembunyikan Daftar' : 'Tampilkan Daftar'"></span>
                    </button>
                </div>
            </div>

            <div x-show="panelOpen" class="panel-body space-y-3.5">
                {{-- BAR TAMBAH ITEM AKTIF LAIN (SEARCHABLE COMBOBOX) --}}
                <div class="grid grid-cols-1 md:grid-cols-[minmax(0,1fr)_96px_auto] gap-2.5 items-end">
                    <div class="relative" @click.outside="dropdownOpen = false">
                        <label class="lbl" for="qr_add_search">Tambah Item Aktif Lain ke Antrean Cetak</label>
                        <input id="qr_add_search"
                               type="text"
                               x-model="searchAdd"
                               @focus="dropdownOpen = true; activeIdx = 0"
                               @input="dropdownOpen = true; activeIdx = 0; selectedAddItem = null"
                               @keydown.down.prevent="moveActive(1)"
                               @keydown.up.prevent="moveActive(-1)"
                               @keydown.enter.prevent="pickActiveOrSelected()"
                               @keydown.escape="dropdownOpen = false"
                               placeholder="Ketik Part No, Part Name, Tipe, atau Perusahaan..."
                               autocomplete="off"
                               class="w-full h-9 text-xs px-2.5">

                        <div x-show="dropdownOpen" x-cloak class="qr-combo-menu">
                            <template x-for="(opt, idx) in filteredCatalog" :key="opt.id">
                                <button type="button"
                                        @mouseenter="activeIdx = idx"
                                        @mousedown.prevent="chooseCatalogItem(opt)"
                                        class="w-full text-left px-3 py-2 text-xs flex items-center justify-between gap-2 border-b border-slate-100 last:border-0"
                                        :class="idx === activeIdx ? 'bg-blue-50 text-accent font-semibold' : 'text-slate-800 hover:bg-slate-50'">
                                    <div class="min-w-0 truncate">
                                        <span class="num font-bold text-accent" x-show="opt.part_no !== '-'" x-text="opt.part_no + ' — '"></span>
                                        <span x-text="opt.part_name"></span>
                                        <span class="text-slate-500" x-text="' (' + opt.company_code + ' · ' + opt.uom + ')'"></span>
                                    </div>
                                    <div class="flex items-center gap-1.5 flex-none">
                                        <span class="ty" :class="tyClass(opt.type)" x-text="opt.type"></span>
                                        <span x-show="isInQueue(opt.id)" class="pill pill-info">ADA</span>
                                    </div>
                                </button>
                            </template>
                            <div x-show="filteredCatalog.length === 0" class="px-3 py-3 text-center text-xs text-slate-500">
                                Item aktif tidak ditemukan.
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="lbl" for="qr_add_qty">Qty Stiker</label>
                        <input id="qr_add_qty" type="number" min="1" max="100" x-model.number="addQty"
                               class="num w-full h-9 text-center text-xs font-semibold">
                    </div>

                    <button type="button"
                            @click="addSelectedToQueue()"
                            :disabled="!selectedAddItem"
                            class="btn btn-primary h-9">
                        <x-icon name="plus" />
                        <span>Tambah ke Cetak</span>
                    </button>
                </div>

                {{-- DAFTAR ITEM YANG AKAN DICETAK & INPUT QTY MASING-MASING --}}
                <div class="border border-slate-200 rounded overflow-hidden">
                    <div class="max-h-60 overflow-y-auto divide-y divide-slate-200 bg-white">
                        <template x-for="(item, qIdx) in queue" :key="item.id">
                            <div class="px-3 py-2 flex flex-wrap items-center justify-between gap-2.5 text-xs hover:bg-slate-50">
                                <div class="flex items-center gap-2 min-w-0 flex-1">
                                    <span class="num text-[11px] font-semibold text-slate-400 w-5 text-center" x-text="qIdx + 1"></span>
                                    <span class="ty flex-none" :class="tyClass(item.type)" x-text="item.type"></span>
                                    <div class="min-w-0 truncate">
                                        <span class="num font-bold text-accent" x-show="item.part_no !== '-'" x-text="item.part_no + ' — '"></span>
                                        <span class="font-semibold text-slate-900" x-text="item.part_name"></span>
                                        <span class="text-slate-500 num" x-text="' (' + item.company_code + ' · ' + item.uom + ')'"></span>
                                    </div>
                                </div>

                                <div class="flex items-center gap-1.5 flex-none">
                                    <span class="text-[11px] text-slate-500 mr-0.5">Qty:</span>
                                    <button type="button" @click="stepQty(item, -1)" class="btn btn-sm px-2" aria-label="Kurangi qty">−</button>
                                    <input type="number" min="1" max="100"
                                           x-model.number="item.qty"
                                           @blur="normalizeQty(item)"
                                           @change="normalizeQty(item)"
                                           aria-label="Jumlah stiker"
                                           class="num h-7 w-14 text-center text-xs font-bold px-1">
                                    <button type="button" @click="stepQty(item, 1)" class="btn btn-sm px-2" aria-label="Tambah qty">+</button>
                                    <button type="button" @click="removeItem(item.id)" class="act-btn danger ml-1" title="Hapus dari daftar cetak">
                                        <x-icon name="trash" />
                                    </button>
                                </div>
                            </div>
                        </template>

                        <div x-show="queue.length === 0" class="p-4 text-center text-xs text-slate-500">
                            Daftar cetak kosong. Tambahkan item melalui kolom pencarian di atas.
                        </div>
                    </div>
                </div>

                <p class="hint" style="margin: 0">
                    Tips: Seluruh stiker dari daftar di atas langsung disusun rapat di 1 lembar A4 (mode <b>A4 · 3 Kolom</b> / <b>A4 · 4 Kolom</b>). Pada jendela printer browser cukup biarkan <b>Copies = 1</b>.
                </p>
            </div>
        </section>

        {{-- PRATINJAU & AREA CETAK STIKER QR --}}
        <div class="qr-grid" :class="'layout-' + layout" x-show="expandedCards.length > 0">
            <template x-for="card in expandedCards" :key="card._key">
                <article class="qr-card">
                    <div class="qr-card-top">
                        <span class="qr-brand">DRC · INFO STOK RAK</span>
                        <span class="ty" :class="tyClass(card.type)" x-text="card.type"></span>
                    </div>

                    <div class="qr-body">
                        <div class="qr-svg-box" x-html="qrSvg(card.qr_url)" :aria-label="'QR ' + card.part_name"></div>
                        <div class="qr-meta">
                            <div class="qr-partno num" x-show="card.part_no !== '-'" x-text="card.part_no"></div>
                            <div class="qr-partname" x-text="card.part_name"></div>
                            <div class="qr-sub num" x-text="card.company_code + ' · ' + card.uom"></div>
                        </div>
                    </div>

                    <div class="qr-foot num">
                        <span x-text="'ID #' + card.id"></span>
                        <span>Scan untuk cek stok</span>
                    </div>
                </article>
            </template>
        </div>

        <div x-show="expandedCards.length === 0" x-cloak class="panel panel-body text-center text-xs text-slate-500 no-print">
            Belum ada label QR yang dipilih untuk dicetak.
        </div>

        <noscript>
            <div class="qr-grid layout-{{ $layout }}">
                @foreach($labels as $lb)
                    <article class="qr-card">
                        <div class="qr-card-top">
                            <span class="qr-brand">DRC · INFO STOK RAK</span>
                            <span class="ty ty-{{ $lb['type'] === 'FG/KOMPONEN' ? 'FGK' : $lb['type'] }}">{{ $lb['type'] }}</span>
                        </div>
                        <div class="qr-meta">
                            @if($lb['part_no'] !== '-')
                                <div class="qr-partno num">{{ $lb['part_no'] }}</div>
                            @endif
                            <div class="qr-partname">{{ $lb['part_name'] }}</div>
                            <div class="qr-sub num">{{ $lb['company_code'] }} · {{ $lb['uom'] }}</div>
                        </div>
                        <div class="qr-foot num">
                            <span>ID #{{ $lb['id'] }}</span>
                            <span>Scan untuk cek stok</span>
                        </div>
                    </article>
                @endforeach
            </div>
        </noscript>
    </div>

    <script>
        function qrPrintPage(initialLayout) {
            const parseJsonEl = (id) => {
                try {
                    const el = document.getElementById(id);
                    return el ? JSON.parse(el.textContent || '[]') : [];
                } catch (e) {
                    return [];
                }
            };

            const initialQueue = parseJsonEl('qr-initial-labels').map(it => ({
                ...it,
                qty: Math.max(1, Math.min(100, parseInt(it.qty, 10) || 1))
            }));
            const catalogItems = parseJsonEl('qr-all-items');

            return {
                layout: initialLayout || 'a4_3',
                panelOpen: true,
                libError: false,
                queue: initialQueue,
                catalog: catalogItems,
                bulkQty: 2,
                searchAdd: '',
                addQty: 1,
                selectedAddItem: null,
                dropdownOpen: false,
                activeIdx: 0,
                svgCache: {},

                init() {
                    if (typeof window.qrcode !== 'function') {
                        this.libError = true;
                    }
                },
                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : (t || 'FG'));
                },
                clampQty(v) {
                    const n = parseInt(v, 10);
                    if (isNaN(n) || n < 1) return 1;
                    return Math.min(100, n);
                },
                normalizeQty(item) {
                    item.qty = this.clampQty(item.qty);
                },
                stepQty(item, delta) {
                    item.qty = this.clampQty((parseInt(item.qty, 10) || 1) + delta);
                },
                applyBulkQty() {
                    const q = this.clampQty(this.bulkQty);
                    this.bulkQty = q;
                    this.queue.forEach(it => { it.qty = q; });
                },
                isInQueue(id) {
                    return this.queue.some(x => Number(x.id) === Number(id));
                },
                get filteredCatalog() {
                    const kw = this.searchAdd.trim().toLowerCase();
                    if (!kw) return this.catalog.slice(0, 60);
                    return this.catalog.filter(it => {
                        const hay = `${it.part_no} ${it.part_name} ${it.type} ${it.company_code} ${it.uom}`.toLowerCase();
                        return hay.includes(kw);
                    }).slice(0, 60);
                },
                moveActive(step) {
                    const max = this.filteredCatalog.length - 1;
                    if (max < 0) return;
                    this.activeIdx = Math.min(max, Math.max(0, this.activeIdx + step));
                },
                chooseCatalogItem(opt) {
                    this.selectedAddItem = opt;
                    this.searchAdd = (opt.part_no !== '-' ? opt.part_no + ' — ' : '') + opt.part_name;
                    this.dropdownOpen = false;
                },
                pickActiveOrSelected() {
                    if (this.dropdownOpen && this.filteredCatalog.length > 0) {
                        const opt = this.filteredCatalog[this.activeIdx] || this.filteredCatalog[0];
                        if (opt) {
                            this.chooseCatalogItem(opt);
                            this.addSelectedToQueue();
                            return;
                        }
                    }
                    if (this.selectedAddItem) {
                        this.addSelectedToQueue();
                    }
                },
                addSelectedToQueue() {
                    if (!this.selectedAddItem) return;
                    const qty = this.clampQty(this.addQty);
                    const existing = this.queue.find(x => Number(x.id) === Number(this.selectedAddItem.id));
                    if (existing) {
                        existing.qty = this.clampQty((parseInt(existing.qty, 10) || 1) + qty);
                    } else {
                        this.queue.push({ ...this.selectedAddItem, qty });
                    }
                    this.selectedAddItem = null;
                    this.searchAdd = '';
                    this.addQty = 1;
                    this.dropdownOpen = false;
                },
                removeItem(id) {
                    this.queue = this.queue.filter(x => Number(x.id) !== Number(id));
                },
                get totalStickers() {
                    return this.queue.reduce((sum, it) => sum + this.clampQty(it.qty), 0);
                },
                get expandedCards() {
                    const out = [];
                    this.queue.forEach(it => {
                        const count = this.clampQty(it.qty);
                        for (let i = 0; i < count; i++) {
                            out.push({
                                ...it,
                                _key: `${it.id}-${i}`
                            });
                        }
                    });
                    return out;
                },
                qrSvg(text) {
                    const key = String(text || '');
                    if (!key || typeof window.qrcode !== 'function') return '';
                    if (this.svgCache[key]) return this.svgCache[key];

                    const qr = window.qrcode(0, 'M');
                    qr.addData(key);
                    qr.make();
                    const svg = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
                    this.svgCache[key] = svg;
                    return svg;
                }
            };
        }
    </script>
</body>
</html>