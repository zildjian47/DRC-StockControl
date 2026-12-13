<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cetak Label QR · DRC Stock Control</title>

    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="{{ asset('vendor/qrcode/qrcode.min.js') }}"></script>

    <style>
        * {
            box-sizing: border-box;
        }
        body {
            font-family: var(--font-body);
            background: var(--bg);
            color: var(--ink);
            margin: 0;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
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
            max-width: 1140px;
            margin: 18px auto 40px;
            padding: 0 16px;
        }

        /* =========================================================
           GRID CETAK A4 & TERMAL
           ========================================================= */
        .qr-grid {
            display: grid;
            gap: 4mm;
            align-items: start;
        }
        .qr-grid.layout-a4_2 {
            grid-template-columns: repeat(2, 100mm);
            justify-content: center;
            gap: 3mm;
        }
        .qr-grid.layout-a4_3 {
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 3mm;
        }
        .qr-grid.layout-a4_4 {
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 2.5mm;
        }
        .qr-grid.layout-thermal {
            grid-template-columns: 1fr;
            max-width: 100mm;
            margin: 0 auto;
            gap: 4mm;
        }

        .lbl-wrap {
            break-inside: avoid;
            page-break-inside: avoid;
            background: #FFFFFF;
            box-shadow: 0 1px 4px rgba(15, 30, 51, 0.12);
        }

        /* =========================================================
           TEMPLATE 1: LABEL RAK (STORE ... — 100mm x 50mm)
           ========================================================= */
        .rack-card {
            width: 100mm;
            height: 50mm;
            border: 1.4px solid #243E6B;
            background: #FFFFFF;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            color: #0F172A;
        }
        .rack-top {
            flex: 1 1 auto;
            display: flex;
            min-height: 0;
        }
        .rack-left {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }
        .rack-banner {
            background: #2C4673;
            color: #FFFFFF;
            height: 7.4mm;
            padding: 0 2mm;
            display: flex;
            align-items: center;
            gap: 2mm;
            flex: none;
        }
        .rack-logo {
            background: #FFFFFF;
            color: #1E3A63;
            font-weight: 800;
            font-style: italic;
            font-size: 8.5pt;
            line-height: 1;
            padding: 0.9mm 1.6mm;
            border-radius: 1px;
            letter-spacing: -0.02em;
            flex: none;
        }
        .rack-title {
            font-weight: 800;
            font-size: 10.5pt;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rack-party {
            background: #EDF2F8;
            border-bottom: 0.8px solid #CBD5E1;
            padding: 0.7mm 2mm;
            display: flex;
            align-items: baseline;
            gap: 1.5mm;
            font-size: 6.2pt;
            line-height: 1.15;
            flex: none;
        }
        .rack-party-k {
            color: #475569;
            font-weight: 700;
            text-transform: uppercase;
            flex: none;
        }
        .rack-party-v {
            color: #0F172A;
            font-weight: 800;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rack-info {
            flex: 1 1 auto;
            min-height: 0;
            padding: 1mm 2mm 0.8mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 0.8mm;
        }
        .rack-lbl {
            font-size: 5pt;
            font-weight: 700;
            color: #64748B;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            line-height: 1;
        }
        .rack-partname {
            font-size: 8.4pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.12;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-top: 0.4mm;
        }
        .rack-mid {
            display: flex;
            align-items: stretch;
            gap: 2mm;
            flex: 1 1 auto;
            min-height: 0;
        }
        .rack-mid-left {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .rack-partno {
            font-size: 8.8pt;
            font-weight: 800;
            color: #1E293B;
            line-height: 1.1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-top: 0.3mm;
        }
        .rack-qty-row {
            display: flex;
            align-items: stretch;
            gap: 1.8mm;
            margin-top: 0.8mm;
        }
        .rack-qty-box {
            background: #2C4673;
            color: #FFFFFF;
            border-radius: 2px;
            width: 15.5mm;
            flex: none;
            padding: 0.8mm 1mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            line-height: 1;
        }
        .rack-qty-k {
            font-size: 4.5pt;
            font-weight: 700;
            letter-spacing: 0.03em;
            opacity: 0.9;
        }
        .rack-qty-v {
            font-size: 11pt;
            font-weight: 800;
            margin: 0.5mm 0 0.3mm;
            font-variant-numeric: tabular-nums;
        }
        .rack-qty-u {
            font-size: 5pt;
            font-weight: 700;
            opacity: 0.95;
        }
        .rack-bom {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 0.7mm;
        }
        .rack-bom-v {
            font-size: 6pt;
            font-weight: 700;
            color: #0F172A;
            line-height: 1.15;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rack-visual {
            width: 24mm;
            flex: 0 0 24mm;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .rack-visual-box {
            flex: 1 1 auto;
            min-height: 14mm;
            margin-top: 0.4mm;
            border: 0.8px solid #CBD5E1;
            border-radius: 1.5px;
            background: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            padding: 0.5mm;
        }
        .rack-visual-box img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
            display: block;
        }
        .rack-qr-col {
            width: 21.5mm;
            flex: 0 0 21.5mm;
            border-left: 1px solid #243E6B;
            padding: 1mm 1.2mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: #FFFFFF;
        }
        .rack-qr-lbl {
            font-size: 5.5pt;
            font-weight: 800;
            color: #243E6B;
            letter-spacing: 0.04em;
            margin-bottom: 0.8mm;
        }
        .rack-qr-svg {
            width: 18.5mm;
            height: 18.5mm;
            display: grid;
            place-items: center;
        }
        .rack-qr-svg svg {
            width: 100%;
            height: 100%;
            display: block;
        }
        .rack-mon-head {
            background: #2C4673;
            color: #FFFFFF;
            font-size: 5.2pt;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            padding: 0.6mm 2mm;
            line-height: 1.1;
            flex: none;
        }
        .rack-mon-tbl {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            height: 9.8mm;
            flex: none;
        }
        .rack-mon-tbl th {
            background: #EDF2F8;
            color: #1E293B;
            font-size: 5.4pt;
            font-weight: 800;
            text-align: center;
            padding: 0.5mm 1mm;
            border-right: 0.9px solid #94A3B8;
            border-bottom: 0.9px solid #94A3B8;
            line-height: 1.1;
        }
        .rack-mon-tbl th:last-child,
        .rack-mon-tbl td:last-child {
            border-right: 0;
        }
        .rack-mon-tbl td {
            height: 6.2mm;
            background: #FFFFFF;
            border-right: 0.9px solid #94A3B8;
        }

        /* =========================================================
           TEMPLATE 2A: LABEL MATERIAL (QC PASS — 100mm x 80mm)
           ========================================================= */
        .mat-card {
            width: 100mm;
            height: 80mm;
            border: 1.4px solid #0F172A;
            background: #FFFFFF;
            color: #0F172A;
            overflow: hidden;
        }
        .mat-tbl {
            width: 100%;
            height: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .mat-tbl td {
            border: 0.85px solid #0F172A;
            padding: 0.8mm 1.8mm;
            vertical-align: middle;
            overflow: hidden;
        }
        .mat-brand {
            font-size: 13pt;
            font-weight: 800;
            font-style: italic;
            text-align: center;
            letter-spacing: -0.02em;
            line-height: 1;
        }
        .mat-co {
            font-size: 9pt;
            font-weight: 800;
            text-align: center;
            letter-spacing: 0.02em;
            line-height: 1.1;
        }
        .mat-qc {
            font-size: 8.5pt;
            font-weight: 800;
            text-align: center;
            vertical-align: top !important;
            padding-top: 1.5mm !important;
            color: #1E293B;
        }
        .mat-k {
            font-size: 6.2pt;
            font-weight: 800;
            text-transform: uppercase;
            color: #1E293B;
            line-height: 1.1;
        }
        .mat-v {
            font-size: 7.4pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.15;
            text-transform: uppercase;
            word-break: break-word;
        }
        .mat-shared-tag {
            display: inline-block;
            font-size: 5.4pt;
            font-weight: 800;
            border: 0.8px solid #0F172A;
            padding: 0.2mm 1.2mm;
            margin-left: 1mm;
            border-radius: 1.5px;
            vertical-align: middle;
        }
        .mat-checks {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 2mm;
        }
        .mat-chk-item {
            display: inline-flex;
            align-items: center;
            gap: 1.2mm;
            font-size: 6.4pt;
            font-weight: 800;
            white-space: nowrap;
        }
        .chk-box {
            display: inline-block;
            width: 3.4mm;
            height: 3.4mm;
            border: 1px solid #0F172A;
            background: #FFFFFF;
            flex: none;
        }
        .mat-uom {
            font-size: 6.4pt;
            font-weight: 800;
            color: #334155;
            text-align: right;
            white-space: nowrap;
        }
        .mat-qr-cell {
            text-align: center;
            vertical-align: middle !important;
            padding: 1.2mm !important;
        }
        .mat-qr-svg {
            width: 24.5mm;
            height: 24.5mm;
            margin: 0 auto;
            display: grid;
            place-items: center;
        }
        .mat-qr-svg svg {
            width: 100%;
            height: 100%;
            display: block;
        }

        /* =========================================================
           TEMPLATE 2B: PRODUCT LABEL (FM-QC-006 Rev.01 — 100mm x 60mm)
           ========================================================= */
        .prod-card {
            width: 100mm;
            height: 60mm;
            background: #FFFFFF;
            color: #0F172A;
            display: flex;
            flex-direction: column;
            padding: 0.8mm 1mm 1mm;
            overflow: hidden;
        }
        .prod-docno {
            font-size: 5.4pt;
            font-weight: 700;
            text-align: right;
            color: #334155;
            line-height: 1.1;
            margin-bottom: 0.6mm;
            flex: none;
        }
        .prod-tbl {
            width: 100%;
            flex: 1 1 auto;
            border-collapse: collapse;
            table-layout: fixed;
            border: 1.4px solid #0F172A;
        }
        .prod-tbl td {
            border: 0.85px solid #0F172A;
            padding: 0.6mm 1.2mm;
            vertical-align: middle;
            overflow: hidden;
        }
        .prod-brand {
            font-size: 13.5pt;
            font-weight: 800;
            font-style: italic;
            text-align: center;
            letter-spacing: -0.02em;
            line-height: 1;
        }
        .prod-title {
            font-size: 13.5pt;
            font-weight: 800;
            text-align: center;
            letter-spacing: 0.03em;
            line-height: 1;
        }
        .prod-chk-cell {
            padding: 0.7mm 1.2mm !important;
            vertical-align: middle !important;
        }
        .prod-chk-title {
            font-size: 5.2pt;
            font-weight: 800;
            text-align: center;
            border-bottom: 0.7px solid #0F172A;
            padding-bottom: 0.4mm;
            margin-bottom: 0.7mm;
            line-height: 1;
        }
        .prod-chk-grid {
            display: grid;
            gap: 0.8mm 1.5mm;
        }
        .prod-chk-grid.cols-1 {
            grid-template-columns: 1fr;
        }
        .prod-chk-grid.cols-2 {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .prod-chk-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1mm;
            font-size: 6pt;
            font-weight: 800;
            line-height: 1;
        }
        .prod-chk-box {
            display: inline-block;
            width: 3.1mm;
            height: 3.1mm;
            border: 0.95px solid #0F172A;
            background: #FFFFFF;
            flex: none;
        }
        .prod-col-h {
            font-size: 6pt;
            font-weight: 800;
            text-align: center;
            text-transform: uppercase;
            background: #F8FAFC;
            line-height: 1.1;
            padding: 0.7mm 0.8mm !important;
        }
        .prod-val-cust {
            font-size: 10.5pt;
            font-weight: 800;
            text-align: center;
            line-height: 1.1;
            word-break: break-word;
        }
        .prod-val-partno {
            font-size: 8.6pt;
            font-weight: 800;
            text-align: center;
            line-height: 1.15;
            word-break: break-word;
        }
        .prod-val-partname {
            font-size: 8.2pt;
            font-weight: 800;
            text-align: center;
            line-height: 1.15;
            text-transform: uppercase;
            word-break: break-word;
        }
        .prod-val-qty {
            font-size: 13pt;
            font-weight: 800;
            text-align: center;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }
        .prod-val-uom {
            font-size: 5.5pt;
            font-weight: 700;
            color: #475569;
            margin-top: 0.4mm;
            text-align: center;
        }
        .prod-qr-svg {
            width: 16.5mm;
            height: 16.5mm;
            margin: 0 auto;
            display: grid;
            place-items: center;
        }
        .prod-qr-svg svg {
            width: 100%;
            height: 100%;
            display: block;
        }

        /* Skala adaptif saat user memilih A4 3 Kolom / 4 Kolom */
        .layout-a4_3 .rack-card,
        .layout-a4_3 .mat-card,
        .layout-a4_3 .prod-card,
        .layout-a4_4 .rack-card,
        .layout-a4_4 .mat-card,
        .layout-a4_4 .prod-card {
            width: 100%;
        }
        .layout-a4_3 .lbl-wrap {
            zoom: 0.64;
        }
        .layout-a4_4 .lbl-wrap {
            zoom: 0.48;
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
            size: A4 portrait;
            margin: 5mm 3mm;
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
            .lbl-wrap {
                box-shadow: none !important;
            }
            .qr-grid.layout-a4_2 {
                grid-template-columns: repeat(2, 100mm);
                justify-content: start;
                gap: 3mm;
            }
            .qr-grid.layout-a4_3 {
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 3mm;
            }
            .qr-grid.layout-a4_4 {
                grid-template-columns: repeat(4, minmax(0, 1fr));
                gap: 2.5mm;
            }
            .qr-grid.layout-thermal {
                display: block;
                max-width: none;
            }
            .layout-thermal .lbl-wrap {
                width: 100mm;
                margin: 0 auto 3mm;
                page-break-after: always;
                break-after: page;
            }
            .layout-thermal .lbl-wrap:last-child {
                page-break-after: auto;
                break-after: auto;
            }
        }
    </style>
</head>
<body x-data="qrPrintPage({{ Js::from($layout) }}, {{ Js::from($template) }})">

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
                    <div class="text-sm font-bold text-white">Cetak Label QR</div>
                    <div class="text-[11px] text-slate-300">
                        <b class="num text-white" x-text="queue.length">{{ $labels->count() }}</b> item ·
                        <b class="num text-white" x-text="totalStickers">{{ $labels->count() }}</b> label ·
                        Domain QR: <b class="num text-white">{{ $currentUrl }}</b>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                {{-- SWITCH MODE TEMPLATE --}}
                <div class="inline-flex rounded bg-white/10 p-0.5 text-xs" role="group" aria-label="Mode template cetak">
                    <button type="button" @click="template = 'rack'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="template === 'rack' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Label Rak (10×5 cm)
                    </button>
                    <button type="button" @click="template = 'label'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="template === 'label' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Label Barang per Tipe
                    </button>
                </div>

                {{-- SWITCH UKURAN / KOLOM --}}
                <div class="inline-flex rounded bg-white/10 p-0.5 text-xs" role="group" aria-label="Ukuran cetak">
                    <button type="button" @click="layout = 'a4_2'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'a4_2' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Ukuran Asli (2 Kolom)
                    </button>
                    <button type="button" @click="layout = 'a4_3'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'a4_3' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        3 Kolom
                    </button>
                    <button type="button" @click="layout = 'a4_4'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'a4_4' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        4 Kolom
                    </button>
                    <button type="button" @click="layout = 'thermal'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'thermal' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Termal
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
                    <span>Cetak / PDF (<span class="num" x-text="totalStickers">{{ $labels->count() }}</span>)</span>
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
                    Label QR ini <b>tetap kebal ganti domain</b> saat dipindai lewat menu <b>Cek Info Stok</b> maupun seluruh modul scanner di dalam aplikasi,
                    namun untuk scan langsung lewat kamera bawaan HP, cetak ulang setelah domain permanen pabrik aktif.
                </div>
            </div>
        @endif

        <div x-show="libError" x-cloak class="alert alert-crit text-xs mb-4 no-print">
            <x-icon name="alert" />
            <span>Pustaka lokal <code>public/vendor/qrcode/qrcode.min.js</code> belum ditemukan. Unduh file tersebut terlebih dahulu lalu muat ulang halaman ini.</span>
        </div>

        {{-- PANEL ATUR ITEM, MUAT PER TIPE, & JUMLAH LABEL (OTOMATIS TERSEMBUNYI SAAT PRINT) --}}
        <section class="panel mb-5 no-print">
            <div class="panel-head" style="position: static;">
                <div class="panel-title">
                    <span>Atur Item &amp; Jumlah Label</span>
                    <span class="count-chip"><span x-text="queue.length"></span><span>ITEM</span></span>
                    <span class="count-chip count-chip-sub"><span x-text="totalStickers"></span><span>TOTAL LABEL</span></span>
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
                {{-- BAR MUAT CEPAT BERDASARKAN TIPE ITEM --}}
                <div class="flex flex-wrap items-center gap-1.5 pb-3 border-b border-slate-100 text-xs">
                    <span class="font-semibold text-slate-600 mr-1">Muat Cepat per Tipe:</span>
                    <button type="button" class="btn btn-sm" @click="loadByType('ALL')">
                        <span>Semua</span>
                        <span class="count-chip" x-text="catalog.length"></span>
                    </button>
                    <template x-for="tp in ['FG', 'FG/KOMPONEN', 'KOMPONEN', 'RM', 'TRANSIT']" :key="'load-' + tp">
                        <button type="button" class="btn btn-sm"
                                :disabled="countCatalogByType(tp) === 0"
                                @click="loadByType(tp)">
                            <span x-text="tp"></span>
                            <span class="count-chip count-chip-sub" x-text="countCatalogByType(tp)"></span>
                        </button>
                    </template>
                    <button type="button" class="btn btn-sm btn-danger ml-auto"
                            x-show="queue.length > 0" x-cloak
                            @click="queue = []">
                        Kosongkan
                    </button>
                </div>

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
                        <label class="lbl" for="qr_add_qty">Qty Label</label>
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
                                    <span class="pill pill-neu flex-none"
                                          x-show="template === 'label'"
                                          x-text="item.label_kind === 'material' ? 'QC PASS · 10×8' : 'PRODUCT · 10×6'"></span>
                                </div>

                                <div class="flex items-center gap-1.5 flex-none">
                                    <span class="text-[11px] text-slate-500 mr-0.5">Qty:</span>
                                    <button type="button" @click="stepQty(item, -1)" class="btn btn-sm px-2" aria-label="Kurangi qty">−</button>
                                    <input type="number" min="1" max="100"
                                           x-model.number="item.qty"
                                           @blur="normalizeQty(item)"
                                           @change="normalizeQty(item)"
                                           aria-label="Jumlah label"
                                           class="num h-7 w-14 text-center text-xs font-bold px-1">
                                    <button type="button" @click="stepQty(item, 1)" class="btn btn-sm px-2" aria-label="Tambah qty">+</button>
                                    <button type="button" @click="removeItem(item.id)" class="act-btn danger ml-1" title="Hapus dari daftar cetak">
                                        <x-icon name="trash" />
                                    </button>
                                </div>
                            </div>
                        </template>

                        <div x-show="queue.length === 0" class="p-4 text-center text-xs text-slate-500">
                            Daftar cetak kosong. Klik tombol <b>Muat Cepat per Tipe</b> atau cari item di atas.
                        </div>
                    </div>
                </div>

                <p class="hint" style="margin: 0">
                    Tips Cetak Presisi: Pada jendela print browser pilih kertas <b>A4</b>, <b>Scale: 100%</b>, dan aktifkan <b>Background graphics</b> agar warna biru Label Rak tercetak persis (Label Rak <b>10×5 cm</b>, Product Label <b>10×6 cm</b>, Material QC Pass <b>10×8 cm</b>).
                </p>
            </div>
        </section>

        {{-- =====================================================================
             PRATINJAU & AREA CETAK LABEL QR
             ===================================================================== --}}
        <div class="qr-grid" :class="'layout-' + layout" x-show="expandedCards.length > 0">
            <template x-for="card in expandedCards" :key="template + '-' + card._key">
                <div class="lbl-wrap">
                    {{-- MODE 1: LABEL RAK (STORE ... — 100mm x 50mm) --}}
                    <template x-if="template === 'rack'">
                        <article class="rack-card">
                            <div class="rack-top">
                                <div class="rack-left">
                                    <div class="rack-banner">
                                        <span class="rack-logo">DRC</span>
                                        <span class="rack-title" x-text="card.rack_title"></span>
                                    </div>
                                    <div class="rack-party">
                                        <span class="rack-party-k" x-text="card.party_label"></span>
                                        <span class="rack-party-v" x-text="card.company_name"></span>
                                    </div>
                                    <div class="rack-info">
                                        <div>
                                            <div class="rack-lbl">PART NAME</div>
                                            <div class="rack-partname" x-text="card.part_name"></div>
                                        </div>

                                        <div class="rack-mid">
                                            <div class="rack-mid-left">
                                                <div>
                                                    <div class="rack-lbl">PART NO</div>
                                                    <div class="rack-partno num" x-text="card.part_no"></div>
                                                </div>

                                                <div class="rack-qty-row">
                                                    <div class="rack-qty-box">
                                                        <span class="rack-qty-k">QTY / BOX</span>
                                                        <span class="rack-qty-v" x-text="card.qty_kanban > 0 ? card.qty_kanban : '-'"></span>
                                                        <span class="rack-qty-u" x-text="card.uom"></span>
                                                    </div>
                                                    <div class="rack-bom">
                                                        <div>
                                                            <div class="rack-lbl">PROSES</div>
                                                            <div class="rack-bom-v" x-text="card.processes_text"></div>
                                                        </div>
                                                        <div>
                                                            <div class="rack-lbl" x-text="card.materials_text !== '-' ? 'MATERIAL' : (card.target_display !== '-' ? 'DIPAKAI DI' : 'MATERIAL')"></div>
                                                            <div class="rack-bom-v" x-text="card.materials_text !== '-' ? card.materials_text : card.target_display"></div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="rack-visual">
                                                <div class="rack-lbl">VISUAL PART</div>
                                                <div class="rack-visual-box">
                                                    <img x-show="card.image_url" :src="card.image_url" :alt="card.part_name">
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="rack-qr-col">
                                    <div class="rack-qr-lbl">SCAN HERE</div>
                                    <div class="rack-qr-svg" x-html="qrSvg(card.qr_url)" :aria-label="'QR ' + card.part_name"></div>
                                </div>
                            </div>

                            <div class="rack-mon-head" x-text="'MONITORING STOK ' + card.type"></div>
                            <table class="rack-mon-tbl">
                                <thead>
                                    <tr>
                                        <th x-text="'STD MIN (' + card.uom + ')'"></th>
                                        <th x-text="'STD MAKS (' + card.uom + ')'"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                </tbody>
                            </table>
                        </article>
                    </template>

                    {{-- MODE 2A: LABEL MATERIAL SUPPLIER (QC PASS — 100mm x 80mm) --}}
                    <template x-if="template === 'label' && card.label_kind === 'material'">
                        <article class="mat-card">
                            <table class="mat-tbl">
                                <colgroup>
                                    <col style="width: 27mm;">
                                    <col style="width: 43mm;">
                                    <col style="width: 30mm;">
                                </colgroup>
                                <tbody>
                                    <tr style="height: 7.5mm;">
                                        <td class="mat-brand">DRC</td>
                                        <td class="mat-co">PT. DIAN RAYA CIPTA</td>
                                        <td class="mat-qc" rowspan="2">QC PASS</td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">TGL DITERIMA</td>
                                        <td></td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">DARI PERUSAHAAN</td>
                                        <td class="mat-v" colspan="2" x-text="card.company_code + ' — ' + card.company_name"></td>
                                    </tr>
                                    <tr style="height: 8mm;">
                                        <td class="mat-k">TUJUAN PART</td>
                                        <td class="mat-v" colspan="2">
                                            <span x-text="card.target_display"></span>
                                            <span class="mat-shared-tag" x-show="card.is_shared">SHARED</span>
                                        </td>
                                    </tr>
                                    <tr style="height: 8mm;">
                                        <td class="mat-k">MATERIAL</td>
                                        <td class="mat-v" colspan="2" x-text="card.material_self_display"></td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">LOKASI AREA</td>
                                        <td colspan="2"></td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">CEK SCAN QR</td>
                                        <td colspan="2">
                                            <div class="mat-checks">
                                                <template x-for="ck in card.scan_checks" :key="'mc-' + card._key + '-' + ck">
                                                    <span class="mat-chk-item">
                                                        <span class="chk-box"></span>
                                                        <span x-text="ck"></span>
                                                    </span>
                                                </template>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr style="height: 11mm;">
                                        <td class="mat-k">JUMLAH</td>
                                        <td class="mat-uom" x-text="card.uom"></td>
                                        <td class="mat-qr-cell" rowspan="4">
                                            <div class="mat-qr-svg" x-html="qrSvg(card.qr_url)" :aria-label="'QR ' + card.part_name"></div>
                                        </td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">PENERIMA 1</td>
                                        <td></td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">PENERIMA 2</td>
                                        <td></td>
                                    </tr>
                                    <tr style="height: 6.5mm;">
                                        <td class="mat-k">SISA MATERIAL</td>
                                        <td class="mat-uom" x-text="card.uom"></td>
                                    </tr>
                                </tbody>
                            </table>
                        </article>
                    </template>

                    {{-- MODE 2B: PRODUCT LABEL (FM-QC-006 Rev.01 — 100mm x 60mm) --}}
                    <template x-if="template === 'label' && card.label_kind === 'product'">
                        <article class="prod-card">
                            <div class="prod-docno">No Doc : FM-QC-006 Rev.01</div>
                            <table class="prod-tbl">
                                <colgroup>
                                    <col style="width: 18mm;">
                                    <col style="width: 24mm;">
                                    <col style="width: 18mm;">
                                    <col style="width: 17mm;">
                                    <col style="width: 21mm;">
                                </colgroup>
                                <tbody>
                                    <tr style="height: 14.5mm;">
                                        <td class="prod-brand">DRC</td>
                                        <td class="prod-title" colspan="3">PRODUCT LABEL</td>
                                        <td class="prod-chk-cell">
                                            <div class="prod-chk-title">CEK SCAN QR</div>
                                            <div class="prod-chk-grid" :class="card.scan_checks.length > 2 ? 'cols-2' : 'cols-1'">
                                                <template x-for="ck in card.scan_checks" :key="'pc-' + card._key + '-' + ck">
                                                    <div class="prod-chk-row">
                                                        <span x-text="ck"></span>
                                                        <span class="prod-chk-box"></span>
                                                    </div>
                                                </template>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr style="height: 5mm;">
                                        <td class="prod-col-h" x-text="card.party_short"></td>
                                        <td class="prod-col-h">PART NO</td>
                                        <td class="prod-col-h" colspan="2">PART NAME</td>
                                        <td class="prod-col-h">QTY/KBN</td>
                                    </tr>
                                    <tr style="height: 13.5mm;">
                                        <td class="prod-val-cust" x-text="card.company_code"></td>
                                        <td class="prod-val-partno num" x-text="card.part_no"></td>
                                        <td class="prod-val-partname" colspan="2" x-text="card.part_name"></td>
                                        <td>
                                            <div class="prod-val-qty" x-text="card.qty_kanban > 0 ? card.qty_kanban : '-'"></div>
                                            <div class="prod-val-uom" x-text="card.uom"></div>
                                        </td>
                                    </tr>
                                    <tr style="height: 5mm;">
                                        <td class="prod-col-h">NO LOT</td>
                                        <td class="prod-col-h">QR CODE</td>
                                        <td class="prod-col-h" x-text="card.date_col_1"></td>
                                        <td class="prod-col-h" x-text="card.date_col_2"></td>
                                        <td class="prod-col-h">STATUS QC</td>
                                    </tr>
                                    <tr style="height: 18mm;">
                                        <td></td>
                                        <td style="text-align: center; padding: 0.6mm;">
                                            <div class="prod-qr-svg" x-html="qrSvg(card.qr_url)" :aria-label="'QR ' + card.part_name"></div>
                                        </td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                </tbody>
                            </table>
                        </article>
                    </template>
                </div>
            </template>
        </div>

        <div x-show="expandedCards.length === 0" x-cloak class="panel panel-body text-center text-xs text-slate-500 no-print">
            Belum ada label QR yang dipilih untuk dicetak.
        </div>

        <noscript>
            <div class="qr-grid layout-{{ $layout }}">
                @foreach($labels as $lb)
                    <article class="rack-card">
                        <div class="rack-banner">
                            <span class="rack-logo">DRC</span>
                            <span class="rack-title">{{ $lb['rack_title'] }}</span>
                        </div>
                        <div class="rack-info">
                            <div class="rack-partname">{{ $lb['part_name'] }}</div>
                            <div class="rack-partno num">{{ $lb['part_no'] }}</div>
                            <div class="rack-bom-v">{{ $lb['company_code'] }} · {{ $lb['uom'] }}</div>
                        </div>
                    </article>
                @endforeach
            </div>
        </noscript>
    </div>

    <script>
        function qrPrintPage(initialLayout, initialTemplate) {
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
                layout: initialLayout || 'a4_2',
                template: initialTemplate || 'rack',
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
                countCatalogByType(tp) {
                    return this.catalog.filter(it => it.type === tp).length;
                },
                loadByType(tp) {
                    const matched = tp === 'ALL'
                        ? this.catalog
                        : this.catalog.filter(it => it.type === tp);
                    this.queue = matched.map(it => ({ ...it, qty: 1 }));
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
                    const svg = qr.createSvgTag({ cellSize: 4, margin: 1, scalable: true });
                    this.svgCache[key] = svg;
                    return svg;
                }
            };
        }
    </script>
</body>
</html>