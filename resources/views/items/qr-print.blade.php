<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cetak Label QR · DRC Stock Control</title>

    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <x-local-fonts :extraBold="true" />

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
        .preview-scroll {
            overflow-x: auto;
            padding-bottom: 6px;
            -webkit-overflow-scrolling: touch;
        }

        /* =========================================================
           GRID CETAK A4 PORTRAIT & TERMAL
           ========================================================= */
        .qr-group-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin: 14px 0 8px;
            padding: 0 2px;
            font-size: 12px;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .qr-group-block:first-child .qr-group-head {
            margin-top: 0;
        }
        .qr-grid {
            display: grid;
            align-items: start;
        }
        .qr-grid.layout-a4_2 {
            grid-template-columns: repeat(2, 98mm);
            justify-content: center;
            gap: 3.5mm;
        }
        .qr-grid.layout-a4_3 {
            grid-template-columns: repeat(3, auto);
            justify-content: center;
            gap: 3mm;
        }
        .qr-grid.layout-a4_4 {
            grid-template-columns: repeat(4, auto);
            justify-content: center;
            gap: 2.5mm;
        }
        .qr-grid.layout-thermal {
            grid-template-columns: 1fr;
            max-width: 98mm;
            margin: 0 auto;
            gap: 4mm;
        }

        .lbl-wrap {
            width: 98mm;
            break-inside: avoid;
            page-break-inside: avoid;
            background: #FFFFFF;
            box-shadow: 0 1px 4px rgba(15, 30, 51, 0.12);
        }
        .layout-a4_3 .lbl-wrap {
            zoom: 0.64;
        }
        .layout-a4_4 .lbl-wrap {
            zoom: 0.48;
        }

        /* =========================================================
           TEMPLATE 1A: LABEL RAK NON-RM (STORE ... — 98mm x 50mm · A4 ÷ 5 / 10 Label/A4)
           QR besar 19.5mm di atas kolom kanan, Visual Part tepat di bawah QR
           ========================================================= */
        .rack-card {
            width: 98mm;
            height: 50mm;
            border: 1pt solid #243E6B;
            background: #FFFFFF;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            color: #0F172A;
        }
        .rack-top {
            height: 38.4mm;
            flex: 0 0 38.4mm;
            display: flex;
            overflow: hidden;
        }
        .rack-left {
            flex: 1 1 auto;
            min-width: 0;
            height: 38.4mm;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rack-banner {
            background: #2C4673;
            color: #FFFFFF;
            height: 7.6mm;
            flex: 0 0 7.6mm;
            padding: 0 1.8mm;
            display: flex;
            align-items: center;
            gap: 1.8mm;
            overflow: hidden;
        }
        .rack-logo {
            background: #FFFFFF;
            color: #1E3A63;
            font-weight: 800;
            font-style: italic;
            font-size: 8.2pt;
            line-height: 1;
            padding: 0.85mm 1.5mm;
            border-radius: 1px;
            letter-spacing: -0.02em;
            flex: none;
        }
        .rack-title {
            font-weight: 800;
            font-size: 11.2pt;
            letter-spacing: 0.02em;
            line-height: 1;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rack-party {
            background: #EDF2F8;
            border-bottom: 1pt solid #CBD5E1;
            height: 4.2mm;
            flex: 0 0 4.2mm;
            padding: 0 2mm;
            display: flex;
            align-items: center;
            gap: 1.5mm;
            font-size: 6pt;
            line-height: 1;
            overflow: hidden;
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
            height: 26.6mm;
            flex: 0 0 26.6mm;
            padding: 1mm 2mm 0.9mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
        }
        .rack-lbl {
            font-size: 4.8pt;
            font-weight: 700;
            color: #64748B;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            line-height: 1;
        }
        .rack-partname {
            font-size: 8pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.12;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-top: 0.3mm;
        }
        .rack-partno {
            font-size: 8.2pt;
            font-weight: 800;
            color: #1E293B;
            line-height: 1.1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-top: 0.25mm;
        }
        .rack-qty-row {
            display: flex;
            align-items: stretch;
            gap: 1.8mm;
            height: 10mm;
            flex: 0 0 10mm;
            overflow: hidden;
        }
        .rack-qty-box {
            background: #2C4673;
            color: #FFFFFF;
            border-radius: 2px;
            width: 15mm;
            height: 10mm;
            flex: 0 0 15mm;
            padding: 0.7mm 0.8mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            line-height: 1;
            overflow: hidden;
        }
        .rack-qty-k {
            font-size: 4.4pt;
            font-weight: 700;
            letter-spacing: 0.03em;
            opacity: 0.9;
        }
        .rack-qty-v {
            font-size: 10.5pt;
            font-weight: 800;
            margin: 0.5mm 0 0.3mm;
            font-variant-numeric: tabular-nums;
        }
        .rack-qty-u {
            font-size: 4.9pt;
            font-weight: 700;
            opacity: 0.95;
        }
        .rack-bom {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 0.8mm;
            overflow: hidden;
        }
        .rack-bom-v {
            font-size: 5.9pt;
            font-weight: 700;
            color: #0F172A;
            line-height: 1.15;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rack-side-col {
            width: 24.5mm;
            height: 38.4mm;
            flex: 0 0 24.5mm;
            border-left: 1pt solid #243E6B;
            display: flex;
            flex-direction: column;
            background: #FFFFFF;
            overflow: hidden;
        }
        .rack-qr-top {
            height: 22.2mm;
            flex: 0 0 22.2mm;
            padding: 0.5mm 0.8mm 0.4mm;
            border-bottom: 0.75pt solid #CBD5E1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            overflow: hidden;
        }
        .rack-qr-lbl {
            font-size: 4.4pt;
            font-weight: 800;
            color: #243E6B;
            letter-spacing: 0.04em;
            line-height: 1;
            margin-bottom: 0.4mm;
        }
        .rack-qr-img {
            width: 19.5mm;
            height: 19.5mm;
            display: block;
            object-fit: contain;
        }
        .rack-vis-bot {
            height: 16.2mm;
            flex: 0 0 16.2mm;
            padding: 0.45mm 1mm 0.65mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            overflow: hidden;
        }
        .rack-vis-lbl {
            font-size: 4.2pt;
            font-weight: 700;
            color: #64748B;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            line-height: 1;
        }
        .rack-visual-box {
            width: 22mm;
            height: 12.8mm;
            flex: 0 0 12.8mm;
            border: 0.8pt solid #CBD5E1;
            border-radius: 1.5px;
            background: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            padding: 0.4mm;
        }
        .rack-visual-box img {
            width: 100%;
            height: 100%;
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
            display: block;
        }
        .rack-mon-head {
            background: #2C4673;
            color: #FFFFFF;
            height: 3mm;
            flex: 0 0 3mm;
            font-size: 4.9pt;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            padding: 0 2mm;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 2mm;
            line-height: 1;
            overflow: hidden;
        }
        .rack-mon-box {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 50%;
            text-align: right;
            font-weight: 800;
        }
        .rack-mon-tbl {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            table-layout: fixed;
            flex: 1 1 auto;
        }
        .rack-mon-tbl th {
            background: #EDF2F8;
            background-clip: padding-box;
            color: #1E293B;
            height: 3.1mm;
            font-size: 5.1pt;
            font-weight: 800;
            text-align: center;
            padding: 0 1mm;
            border-right: 1pt solid #94A3B8;
            border-bottom: 1pt solid #94A3B8;
            line-height: 1;
        }
        .rack-mon-tbl th:last-child,
        .rack-mon-tbl td:last-child {
            border-right: 0;
        }
        .rack-mon-tbl td {
            background: #FFFFFF;
            border-right: 1pt solid #94A3B8;
        }

        /* =========================================================
           TEMPLATE 1B: LABEL RAK RAW MATERIAL (A4 PORTRAIT ÷ 3)
           Ukuran 194mm x 86mm · Jarak potong 8mm antar baris (3 baris/halaman)
           ========================================================= */
        .rm-rack-list {
            display: block;
        }
        .rm-lbl-wrap {
            width: 194mm;
            margin: 0 auto 8mm;
            break-inside: avoid;
            page-break-inside: avoid;
            background: #FFFFFF;
            box-shadow: 0 1px 4px rgba(15, 30, 51, 0.12);
        }
        .rm-lbl-wrap:last-child {
            margin-bottom: 0;
        }
        .rm-rack-card {
            width: 194mm;
            height: 86mm;
            border: 1.2pt solid #0F172A;
            background: #FFFFFF;
            color: #0F172A;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-head {
            height: 13mm;
            flex: 0 0 13mm;
            display: flex;
            border-bottom: 1pt solid #0F172A;
            overflow: hidden;
        }
        .rm-brand {
            width: 34mm;
            flex: 0 0 34mm;
            border-right: 1pt solid #0F172A;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19pt;
            font-weight: 800;
            font-style: italic;
            letter-spacing: -0.02em;
            line-height: 1;
            color: #0F172A;
        }
        .rm-title {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14.5pt;
            font-weight: 800;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: #0F172A;
            line-height: 1;
        }
        .rm-rak {
            width: 38mm;
            flex: 0 0 38mm;
            border-left: 1pt solid #0F172A;
            padding: 1.2mm 2mm;
            display: flex;
            flex-direction: column;
        }
        .rm-k {
            font-size: 6.4pt;
            font-weight: 700;
            color: #475569;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            line-height: 1;
        }
        .rm-mid {
            height: 49mm;
            flex: 0 0 49mm;
            display: flex;
            border-bottom: 1pt solid #0F172A;
            overflow: hidden;
        }
        .rm-mid-left {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-row-partno {
            height: 16mm;
            flex: 0 0 16mm;
            border-bottom: 1pt solid #0F172A;
            padding: 1mm 2.5mm;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-row-partname {
            height: 16mm;
            flex: 0 0 16mm;
            border-bottom: 1pt solid #0F172A;
            padding: 1mm 2.5mm;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-v-lg {
            flex: 1 1 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.1;
            text-align: center;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rm-v-md {
            flex: 1 1 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12.5pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.15;
            text-align: center;
            text-transform: uppercase;
            overflow: hidden;
        }
        .rm-v-clamp {
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            word-break: break-word;
        }
        .rm-row-spec {
            height: 17mm;
            flex: 0 0 17mm;
            display: flex;
            overflow: hidden;
        }
        .rm-spec-box {
            flex: 1 1 auto;
            min-width: 0;
            border-right: 1pt solid #0F172A;
            padding: 1mm 2.5mm;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-spec-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 2mm;
            min-width: 0;
        }
        .rm-box-tag {
            font-size: 6pt;
            font-weight: 800;
            color: #0F172A;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 52%;
            line-height: 1;
        }
        .rm-v-spec {
            flex: 1 1 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11.8pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.15;
            text-align: center;
            text-transform: uppercase;
            overflow: hidden;
        }
        .rm-metric-box {
            width: 27mm;
            flex: 0 0 27mm;
            border-right: 1pt solid #0F172A;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-metric-box:last-child {
            border-right: 0;
        }
        .rm-metric-h {
            height: 5mm;
            flex: 0 0 5mm;
            border-bottom: 0.8pt solid #0F172A;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 6.8pt;
            font-weight: 800;
            letter-spacing: 0.03em;
            color: #0F172A;
            text-transform: uppercase;
            line-height: 1;
        }
        .rm-metric-v {
            flex: 1 1 auto;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 0 1mm;
            text-align: center;
            overflow: hidden;
        }
        .rm-metric-num {
            font-size: 11.2pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.05;
            font-variant-numeric: tabular-nums;
            word-break: break-word;
        }
        .rm-metric-uom {
            font-size: 5.6pt;
            font-weight: 700;
            color: #475569;
            margin-top: 0.6mm;
            line-height: 1;
        }
        .rm-qr-col {
            width: 38mm;
            flex: 0 0 38mm;
            border-left: 1pt solid #0F172A;
            padding: 2mm 1.5mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: #FFFFFF;
            overflow: hidden;
        }
        .rm-qr-lbl {
            font-size: 6.8pt;
            font-weight: 800;
            letter-spacing: 0.05em;
            color: #0F172A;
            margin-bottom: 1.4mm;
            line-height: 1;
        }
        .rm-qr-img {
            width: 32mm;
            height: 32mm;
            display: block;
            object-fit: contain;
        }
        .rm-foot {
            height: 24mm;
            flex: 1 1 auto;
            display: flex;
            overflow: hidden;
        }
        .rm-parties {
            width: 66mm;
            flex: 0 0 66mm;
            border-right: 1pt solid #0F172A;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .rm-party-row {
            height: 12mm;
            flex: 0 0 12mm;
            border-bottom: 1pt solid #0F172A;
            display: flex;
            align-items: center;
            background: #FFFFFF;
            overflow: hidden;
        }
        .rm-party-row:last-child {
            border-bottom: 0;
            flex: 1 1 auto;
        }
        .rm-party-k {
            width: 15.5mm;
            flex: 0 0 15.5mm;
            height: 100%;
            padding-left: 2mm;
            border-right: 0.8pt solid #CBD5E1;
            display: flex;
            align-items: center;
            font-size: 6.8pt;
            font-weight: 800;
            color: #475569;
            text-transform: uppercase;
            line-height: 1;
        }
        .rm-party-v {
            flex: 1 1 auto;
            min-width: 0;
            padding: 0 2.5mm;
            text-align: center;
            font-size: 11pt;
            font-weight: 800;
            color: #0F172A;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rm-stok-col {
            flex: 1 1 0;
            border-right: 1pt solid #0F172A;
            display: flex;
            flex-direction: column;
            background: #FFFFFF;
        }
        .rm-stok-col:last-child {
            border-right: 0;
        }
        .rm-stok-h {
            height: 6.5mm;
            flex: 0 0 6.5mm;
            border-bottom: 0.8pt solid #0F172A;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 7.8pt;
            font-weight: 800;
            color: #0F172A;
            text-transform: uppercase;
            line-height: 1;
        }
        .rm-stok-body {
            flex: 1 1 auto;
            background: #FFFFFF;
        }

        /* =========================================================
           TEMPLATE 2A: LABEL MATERIAL SUPPLIER (QC PASS — 98mm x 80mm)
           ========================================================= */
        .mat-card {
            width: 98mm;
            height: 80mm;
            background: #FFFFFF;
            color: #0F172A;
        }
        .mat-tbl {
            width: 100%;
            height: 100%;
            border-collapse: separate;
            border-spacing: 0;
            border-top: 1pt solid #0F172A;
            border-left: 1pt solid #0F172A;
            table-layout: fixed;
        }
        .mat-tbl td {
            border-right: 1pt solid #0F172A;
            border-bottom: 1pt solid #0F172A;
            padding: 0.4mm 1.8mm;
            vertical-align: middle;
            background: transparent;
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
            font-size: 8.8pt;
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
            padding-top: 1.4mm !important;
            color: #0F172A;
        }
        .mat-k {
            font-size: 6pt;
            font-weight: 800;
            text-transform: uppercase;
            color: #0F172A;
            line-height: 1.1;
            white-space: nowrap;
        }
        .mat-v {
            font-size: 7pt;
            font-weight: 800;
            color: #0F172A;
            line-height: 1.15;
            text-transform: uppercase;
            word-break: break-word;
        }
        .mat-clamp-1 {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .mat-clamp-2 {
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            max-height: 7.4mm;
            line-height: 1.18;
        }
        .mat-shared-tag {
            display: inline-block;
            font-size: 5.2pt;
            font-weight: 800;
            border: 0.9pt solid #0F172A;
            padding: 0.1mm 1mm;
            margin-left: 1mm;
            border-radius: 1.5px;
            vertical-align: middle;
            line-height: 1.1;
        }
        .mat-checks {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1.5mm;
            padding: 0 0.5mm;
        }
        .mat-chk-item {
            display: inline-flex;
            align-items: center;
            gap: 1.1mm;
            font-size: 6.2pt;
            font-weight: 800;
            white-space: nowrap;
        }
        .chk-box {
            display: inline-block;
            width: 3.2mm;
            height: 3.2mm;
            border: 1pt solid #0F172A;
            background: #FFFFFF;
            flex: none;
        }
        .mat-uom {
            font-size: 6.2pt;
            font-weight: 800;
            color: #334155;
            text-align: right;
            white-space: nowrap;
        }
        .mat-qr-cell {
            text-align: center;
            vertical-align: middle !important;
            padding: 1mm !important;
        }
        .mat-qr-img {
            width: 25.5mm;
            height: 25.5mm;
            margin: 0 auto;
            display: block;
            object-fit: contain;
        }

        /* =========================================================
           TEMPLATE 2B: PRODUCT LABEL (98mm x 60mm) — KOLOM TIPE BOX TERSENDIRI
           ========================================================= */
        .prod-card {
            width: 98mm;
            height: 60mm;
            background: #FFFFFF;
            color: #0F172A;
        }
        .prod-tbl {
            width: 100%;
            height: 100%;
            border-collapse: separate;
            border-spacing: 0;
            border-top: 1pt solid #0F172A;
            border-left: 1pt solid #0F172A;
            table-layout: fixed;
        }
        .prod-tbl td {
            border-right: 1pt solid #0F172A;
            border-bottom: 1pt solid #0F172A;
            padding: 0.5mm 0.9mm;
            vertical-align: middle;
            background: transparent;
        }
        .prod-brand {
            font-size: 13pt;
            font-weight: 800;
            font-style: italic;
            text-align: center;
            letter-spacing: -0.02em;
            line-height: 1;
        }
        .prod-title {
            font-size: 13pt;
            font-weight: 800;
            text-align: center;
            letter-spacing: 0.03em;
            line-height: 1;
        }
        .prod-chk-cell {
            padding: 0.8mm 1.8mm !important;
            vertical-align: middle !important;
        }
        .prod-chk-title {
            font-size: 5.3pt;
            font-weight: 800;
            text-align: center;
            border-bottom: 1pt solid #0F172A;
            padding-bottom: 0.5mm;
            margin-bottom: 1mm;
            line-height: 1;
            letter-spacing: 0.02em;
        }
        .prod-chk-grid {
            display: grid;
            align-items: center;
        }
        .prod-chk-grid.cols-1 {
            grid-template-columns: 1fr;
            gap: 1.1mm;
            padding: 0 3mm;
        }
        .prod-chk-grid.cols-2 {
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1.1mm 2.2mm;
        }
        .prod-chk-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.8mm;
            font-size: 5.6pt;
            font-weight: 800;
            line-height: 1;
            white-space: nowrap;
        }
        .prod-chk-box {
            display: inline-block;
            width: 2.9mm;
            height: 2.9mm;
            border: 1pt solid #0F172A;
            background: #FFFFFF;
            flex: none;
        }
        .prod-col-h {
            font-size: 5.4pt;
            font-weight: 800;
            text-align: center;
            text-transform: uppercase;
            background: transparent;
            line-height: 1.12;
            padding: 0.4mm 0.5mm !important;
        }
        .prod-val-cust {
            font-size: 10.5pt;
            font-weight: 800;
            text-align: center;
            line-height: 1.1;
            text-transform: uppercase;
            word-break: break-word;
        }
        .prod-val-partno {
            font-size: 7.8pt;
            font-weight: 800;
            text-align: center;
            line-height: 1.15;
            word-break: break-word;
        }
        .prod-val-partname {
            font-size: 7.8pt;
            font-weight: 800;
            text-align: center;
            line-height: 1.15;
            text-transform: uppercase;
            word-break: break-word;
        }
        .prod-val-qty {
            font-size: 11.5pt;
            font-weight: 800;
            text-align: center;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }
        .prod-val-uom {
            font-size: 5.4pt;
            font-weight: 700;
            color: #475569;
            margin-top: 0.5mm;
            text-align: center;
            line-height: 1;
        }
        .prod-val-box-cell {
            font-size: 6.4pt;
            font-weight: 800;
            color: #0F172A;
            text-align: center;
            text-transform: uppercase;
            line-height: 1.15;
            word-break: break-word;
        }
        .prod-val-box-clamp {
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .prod-qr-img {
            width: 18mm;
            height: 18mm;
            margin: 0 auto;
            display: block;
            object-fit: contain;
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

        @media (max-width: 639px) {
            .print-toolbar {
                padding: 10px 12px;
            }
            .sheet-wrap {
                margin: 12px auto 28px;
                padding: 0 12px;
            }
        }

        @page {
            size: A4 portrait;
            margin: 6mm 5mm;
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
            .preview-scroll {
                overflow: visible !important;
                padding: 0 !important;
            }
            .lbl-wrap,
            .rm-lbl-wrap {
                box-shadow: none !important;
            }
            .print-break-before {
                page-break-before: always;
                break-before: page;
            }
            .qr-grid.layout-a4_2 {
                grid-template-columns: repeat(2, 98mm);
                justify-content: center;
                gap: 3.5mm;
            }
            .qr-grid.layout-a4_3 {
                grid-template-columns: repeat(3, auto);
                justify-content: center;
                gap: 3mm;
            }
            .qr-grid.layout-a4_4 {
                grid-template-columns: repeat(4, auto);
                justify-content: center;
                gap: 2.5mm;
            }
            .qr-grid.layout-thermal {
                display: block;
                max-width: none;
            }
            .layout-thermal .lbl-wrap {
                width: 98mm;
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
        <div class="max-w-6xl mx-auto flex flex-wrap items-center justify-between gap-2.5">
            <div class="flex items-center gap-2.5 min-w-0">
                <a href="{{ route('items.index') }}"
                   class="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-1.5 rounded bg-white/10 text-white hover:bg-white/20 flex-none">
                    <x-icon name="chevron-left" />
                    <span>Master Item</span>
                </a>
                <div class="leading-tight min-w-0">
                    <div class="text-sm font-bold text-white">Cetak Label QR</div>
                    <div class="text-[11px] text-slate-300 truncate">
                        <b class="num text-white" x-text="queue.length">{{ $labels->count() }}</b> item ·
                        <b class="num text-white" x-text="totalStickers">{{ $labels->count() }}</b> label ·
                        <span class="hidden sm:inline">Domain: <b class="num text-white">{{ $currentUrl }}</b></span>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                {{-- SWITCH MODE TEMPLATE --}}
                <div class="inline-flex flex-wrap rounded bg-white/10 p-0.5 text-xs" role="group" aria-label="Mode template cetak">
                    <button type="button" @click="template = 'rack'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="template === 'rack' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Label Rak
                    </button>
                    <button type="button" @click="template = 'label'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="template === 'label' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        Label Barang
                    </button>
                </div>

                {{-- SWITCH UKURAN / KOLOM --}}
                <div class="inline-flex flex-wrap rounded bg-white/10 p-0.5 text-xs" role="group" aria-label="Ukuran cetak">
                    <button type="button" @click="layout = 'a4_2'"
                            class="px-2.5 py-1 rounded font-semibold transition"
                            :class="layout === 'a4_2' ? 'bg-white text-slate-900' : 'text-slate-200 hover:text-white'">
                        2 Kolom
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
                    <x-icon name="printer" />
                    <span>Cetak (<span class="num" x-text="totalStickers">{{ $labels->count() }}</span>)</span>
                </button>
            </div>
        </div>
    </header>

    <div class="sheet-wrap">
        @if($isLocalUrl)
            <div class="alert alert-warn text-xs mb-4 no-print">
                <x-icon name="alert" />
                <div>
                    Alamat cetak saat ini <b class="num">{{ $currentUrl }}</b>. QR tetap terbaca lewat scanner aplikasi; cetak ulang setelah domain permanen aktif untuk scan kamera bawaan HP.
                </div>
            </div>
        @endif

        <div x-show="libError" x-cloak class="alert alert-crit text-xs mb-4 no-print">
            <x-icon name="alert" />
            <span>Pustaka lokal <code>public/vendor/qrcode/qrcode.min.js</code> tidak ditemukan.</span>
        </div>

        {{-- PANEL ATUR ITEM, MUAT PER TIPE, & JUMLAH LABEL (OTOMATIS TERSEMBUNYI SAAT PRINT) --}}
        <section class="panel mb-5 no-print">
            <div class="panel-head" style="position: static;">
                <div class="panel-title">
                    <span>Daftar Cetak</span>
                    <span class="count-chip"><span x-text="queue.length"></span><span>ITEM</span></span>
                    <span class="count-chip count-chip-sub"><span x-text="totalStickers"></span><span>LABEL</span></span>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex items-center gap-1.5 text-xs">
                        <label for="bulk_qr_qty" class="font-semibold text-slate-600">Qty Semua:</label>
                        <input id="bulk_qr_qty" type="number" min="1" max="100" x-model.number="bulkQty"
                               class="num h-8 w-16 text-center text-xs font-semibold px-1.5">
                        <button type="button" @click="applyBulkQty()" :disabled="queue.length === 0" class="btn btn-sm">
                            Terapkan
                        </button>
                    </div>
                    <button type="button" @click="panelOpen = !panelOpen"
                            class="act-btn"
                            :title="panelOpen ? 'Sembunyikan daftar cetak' : 'Tampilkan daftar cetak'"
                            :aria-label="panelOpen ? 'Sembunyikan daftar cetak' : 'Tampilkan daftar cetak'">
                        <x-icon x-show="panelOpen" name="chevron-up" />
                        <x-icon x-show="!panelOpen" x-cloak name="chevron-down" />
                    </button>
                </div>
            </div>

            <div x-show="panelOpen" class="panel-body space-y-3.5">
                {{-- BAR MUAT CEPAT BERDASARKAN TIPE ITEM --}}
                <div class="flex flex-wrap items-center gap-1.5 pb-3 border-b border-slate-100 text-xs">
                    <span class="font-semibold text-slate-600 mr-1">Muat Cepat:</span>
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
                            @click="clearQueue()"
                            title="Kosongkan daftar cetak">
                        <x-icon name="trash" />
                        <span>Kosongkan</span>
                    </button>
                </div>

                {{-- BAR TAMBAH ITEM AKTIF LAIN (SEARCHABLE COMBOBOX) --}}
                <div class="grid grid-cols-1 md:grid-cols-[minmax(0,1fr)_96px_auto] gap-2.5 items-end">
                    <div class="relative" @click.outside="dropdownOpen = false">
                        <label class="lbl" for="qr_add_search">Tambah Item</label>
                        <input id="qr_add_search"
                               type="text"
                               x-model="searchAdd"
                               @focus="dropdownOpen = true; activeIdx = 0"
                               @input="dropdownOpen = true; activeIdx = 0; selectedAddItem = null"
                               @keydown.down.prevent="moveActive(1)"
                               @keydown.up.prevent="moveActive(-1)"
                               @keydown.enter.prevent="pickActiveOrSelected()"
                               @keydown.escape="dropdownOpen = false"
                               placeholder="Cari Part No, Part Name, Tipe, Perusahaan, atau Tipe Box..."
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
                                        <span class="text-slate-500" x-text="' (' + opt.company_code + ' · ' + opt.uom + (opt.box_type ? ' · ' + opt.box_type : '') + ')'"></span>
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
                        <label class="lbl" for="qr_add_qty">Qty</label>
                        <input id="qr_add_qty" type="number" min="1" max="100" x-model.number="addQty"
                               class="num w-full h-9 text-center text-xs font-semibold">
                    </div>

                    <button type="button"
                            @click="addSelectedToQueue()"
                            :disabled="!selectedAddItem"
                            class="btn btn-primary h-9">
                        <x-icon name="plus" />
                        <span>Tambah</span>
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
                                        <span class="text-slate-500 num" x-text="' (' + item.company_code + ' · ' + item.uom + (item.box_type ? ' · ' + item.box_type : '') + ')'"></span>
                                    </div>
                                    <span class="pill pill-neu flex-none"
                                          x-show="template === 'rack'"
                                          x-text="item.type === 'RM' ? 'RM · A4÷3' : 'RAK · 10×5'"></span>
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
                                    <button type="button" @click="removeItem(item.id)" class="act-btn danger ml-1" title="Hapus dari daftar cetak" aria-label="Hapus dari daftar cetak">
                                        <x-icon name="trash" />
                                    </button>
                                </div>
                            </div>
                        </template>

                        <div x-show="queue.length === 0" class="p-4 text-center text-xs text-slate-500">
                            Daftar cetak kosong. Pilih tipe di Muat Cepat atau cari item di atas.
                        </div>
                    </div>
                </div>

                <p class="hint" style="margin: 0">
                    Setelan cetak: <b>A4 Portrait · Scale 100% · Background graphics aktif</b>. Template berbeda ukuran dipisah halaman otomatis (Label Rak Non-RM = 10 label/halaman A4; Label Rak RM = 3 baris/halaman A4 dengan jarak potong 8 mm).
                </p>
            </div>
        </section>

        {{-- =====================================================================
             MODE 1: PRATINJAU & CETAK LABEL RAK (NON-RM 10×5 CM & RM A4 ÷ 3)
             ===================================================================== --}}
        <template x-if="template === 'rack' && expandedCards.length > 0">
            <div>
                {{-- GRUP 1A: LABEL RAK NON-RM (98mm x 50mm — 10 Label/A4 Portrait) --}}
                <div class="qr-group-block" x-show="nonRmRackCards.length > 0">
                    <div class="qr-group-head no-print">
                        <span>Label Rak · 10×5 cm (10 Label/A4)</span>
                        <span class="count-chip"><span x-text="nonRmRackCards.length"></span><span>LABEL</span></span>
                    </div>
                    <div class="preview-scroll">
                        <div class="qr-grid" :class="'layout-' + layout">
                            <template x-for="card in nonRmRackCards" :key="'rk-' + card._key">
                                <div class="lbl-wrap">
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
                                            </div>

                                            <div class="rack-side-col">
                                                <div class="rack-qr-top">
                                                    <div class="rack-qr-lbl">SCAN HERE</div>
                                                    <img class="rack-qr-img" :src="card._qrUri" :alt="'QR ' + card.part_name">
                                                </div>
                                                <div class="rack-vis-bot">
                                                    <div class="rack-vis-lbl">VISUAL PART</div>
                                                    <div class="rack-visual-box">
                                                        <img x-show="card.image_url" :src="card.image_url" :alt="card.part_name" decoding="async">
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="rack-mon-head">
                                            <span class="truncate" x-text="'MONITORING STOK ' + card.type"></span>
                                            <span class="rack-mon-box" x-show="card.box_type" x-text="'TIPE BOX: ' + card.box_type"></span>
                                        </div>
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
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                {{-- GRUP 1B: LABEL RAK RAW MATERIAL (A4 PORTRAIT ÷ 3 — 194mm x 86mm, 3 BARIS/HALAMAN) --}}
                <div class="qr-group-block"
                     x-show="rmRackCards.length > 0"
                     :class="nonRmRackCards.length > 0 ? 'print-break-before' : ''">
                    <div class="qr-group-head no-print">
                        <span>Label Rak Raw Material · A4 ÷ 3 (19,4×8,6 cm · 3 Baris/Halaman)</span>
                        <span class="count-chip"><span x-text="rmRackCards.length"></span><span>LABEL</span></span>
                    </div>
                    <div class="preview-scroll">
                        <div class="rm-rack-list">
                            <template x-for="card in rmRackCards" :key="'rmrk-' + card._key">
                                <div class="rm-lbl-wrap">
                                    <article class="rm-rack-card">
                                        {{-- BARIS 1: HEADER DRC · LINE STORE RAW MATERIAL · RAK --}}
                                        <div class="rm-head">
                                            <div class="rm-brand">DRC</div>
                                            <div class="rm-title">LINE STORE RAW MATERIAL</div>
                                            <div class="rm-rak">
                                                <span class="rm-k">RAK :</span>
                                            </div>
                                        </div>

                                        {{-- BARIS 2–4: PART NO · PART NAME · SPEC RM + BQ + QTY/KBN | QR CODE --}}
                                        <div class="rm-mid">
                                            <div class="rm-mid-left">
                                                <div class="rm-row-partno">
                                                    <span class="rm-k">PART NO :</span>
                                                    <div class="rm-v-lg num" x-text="card.rm_part_no"></div>
                                                </div>
                                                <div class="rm-row-partname">
                                                    <span class="rm-k">PART NAME :</span>
                                                    <div class="rm-v-md">
                                                        <span class="rm-v-clamp" x-text="card.rm_part_name"></span>
                                                    </div>
                                                </div>
                                                <div class="rm-row-spec">
                                                    <div class="rm-spec-box">
                                                        <div class="rm-spec-head">
                                                            <span class="rm-k">SPEC RAW MATERIAL :</span>
                                                            <span class="rm-box-tag" x-show="card.box_type" x-text="'TIPE BOX: ' + card.box_type"></span>
                                                        </div>
                                                        <div class="rm-v-spec">
                                                            <span class="rm-v-clamp" x-text="card.part_name"></span>
                                                        </div>
                                                    </div>
                                                    <div class="rm-metric-box">
                                                        <div class="rm-metric-h">BQ</div>
                                                        <div class="rm-metric-v">
                                                            <div class="rm-metric-num num" x-text="card.rm_bq"></div>
                                                            <div class="rm-metric-uom" x-show="card.rm_bq !== '-' && card.rm_bq_uom" x-text="card.rm_bq_uom"></div>
                                                        </div>
                                                    </div>
                                                    <div class="rm-metric-box">
                                                        <div class="rm-metric-h">QTY / KBN</div>
                                                        <div class="rm-metric-v">
                                                            <div class="rm-metric-num num" x-text="card.qty_kanban > 0 ? card.qty_kanban : '-'"></div>
                                                            <div class="rm-metric-uom" x-text="card.uom"></div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="rm-qr-col">
                                                <div class="rm-qr-lbl">SCAN HERE</div>
                                                <img class="rm-qr-img" :src="card._qrUri" :alt="'QR ' + card.part_name">
                                            </div>
                                        </div>

                                        {{-- BARIS 5: SUPP & CUST (POLOS) · STOK MIN · STOK MAX --}}
                                        <div class="rm-foot">
                                            <div class="rm-parties">
                                                <div class="rm-party-row">
                                                    <div class="rm-party-k">SUPP :</div>
                                                    <div class="rm-party-v" x-text="card.rm_supplier"></div>
                                                </div>
                                                <div class="rm-party-row">
                                                    <div class="rm-party-k">CUST :</div>
                                                    <div class="rm-party-v" x-text="card.rm_customer"></div>
                                                </div>
                                            </div>
                                            <div class="rm-stok-col">
                                                <div class="rm-stok-h" x-text="'STOK MIN (' + card.uom + ')'"></div>
                                                <div class="rm-stok-body"></div>
                                            </div>
                                            <div class="rm-stok-col">
                                                <div class="rm-stok-h" x-text="'STOK MAX (' + card.uom + ')'"></div>
                                                <div class="rm-stok-body"></div>
                                            </div>
                                        </div>
                                    </article>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        {{-- =====================================================================
             MODE 2: PRATINJAU & CETAK LABEL BARANG PER TIPE (DIPISAH 6 CM VS 8 CM)
             ===================================================================== --}}
        <template x-if="template === 'label' && expandedCards.length > 0">
            <div>
                {{-- GRUP 2A: PRODUCT LABEL (98mm x 60mm) — KOLOM TIPE BOX TERSENDIRI --}}
                <div class="qr-group-block" x-show="productCards.length > 0">
                    <div class="qr-group-head no-print">
                        <span>Product Label · 10×6 cm</span>
                        <span class="count-chip"><span x-text="productCards.length"></span><span>LABEL</span></span>
                    </div>
                    <div class="preview-scroll">
                        <div class="qr-grid" :class="'layout-' + layout">
                            <template x-for="card in productCards" :key="'pr-' + card._key">
                                <div class="lbl-wrap">
                                    <article class="prod-card">
                                        <table class="prod-tbl">
                                            <colgroup>
                                                <col style="width: 14mm;">
                                                <col style="width: 21mm;">
                                                <col style="width: 15mm;">
                                                <col style="width: 15mm;">
                                                <col style="width: 14mm;">
                                                <col style="width: 19mm;">
                                            </colgroup>
                                            <tbody>
                                                <tr style="height: 24%;">
                                                    <td class="prod-brand">DRC</td>
                                                    <td class="prod-title" colspan="3">PRODUCT LABEL</td>
                                                    <td class="prod-chk-cell" colspan="2">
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
                                                <tr style="height: 9%;">
                                                    <td class="prod-col-h" x-text="card.party_short"></td>
                                                    <td class="prod-col-h">PART NO</td>
                                                    <td class="prod-col-h" colspan="2">PART NAME</td>
                                                    <td class="prod-col-h">QTY/KBN</td>
                                                    <td class="prod-col-h">TIPE BOX</td>
                                                </tr>
                                                <tr style="height: 24%;">
                                                    <td class="prod-val-cust" x-text="card.company_short || card.company_code"></td>
                                                    <td class="prod-val-partno num" x-text="card.part_no"></td>
                                                    <td class="prod-val-partname" colspan="2" x-text="card.part_name"></td>
                                                    <td>
                                                        <div class="prod-val-qty" x-text="card.qty_kanban > 0 ? card.qty_kanban : '-'"></div>
                                                        <div class="prod-val-uom" x-text="card.uom"></div>
                                                    </td>
                                                    <td class="prod-val-box-cell">
                                                        <div class="prod-val-box-clamp" x-text="card.box_type || '-'"></div>
                                                    </td>
                                                </tr>
                                                <tr style="height: 10%;">
                                                    <td class="prod-col-h">NO LOT</td>
                                                    <td class="prod-col-h">QR CODE</td>
                                                    <td class="prod-col-h" x-text="card.date_col_1"></td>
                                                    <td class="prod-col-h" x-text="card.date_col_2"></td>
                                                    <td class="prod-col-h" colspan="2">STATUS QC</td>
                                                </tr>
                                                <tr style="height: 33%;">
                                                    <td></td>
                                                    <td style="text-align: center; padding: 0.4mm;">
                                                        <img class="prod-qr-img" :src="card._qrUri" :alt="'QR ' + card.part_name">
                                                    </td>
                                                    <td></td>
                                                    <td></td>
                                                    <td colspan="2"></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </article>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                {{-- GRUP 2B: LABEL MATERIAL SUPPLIER (98mm x 80mm) — OTOMATIS HALAMAN BARU SAAT PRINT --}}
                <div class="qr-group-block"
                     x-show="materialCards.length > 0"
                     :class="productCards.length > 0 ? 'print-break-before' : ''">
                    <div class="qr-group-head no-print">
                        <span>Label Material QC Pass · 10×8 cm</span>
                        <span class="count-chip"><span x-text="materialCards.length"></span><span>LABEL</span></span>
                    </div>
                    <div class="preview-scroll">
                        <div class="qr-grid" :class="'layout-' + layout">
                            <template x-for="card in materialCards" :key="'mt-' + card._key">
                                <div class="lbl-wrap">
                                    <article class="mat-card">
                                        <table class="mat-tbl">
                                            <colgroup>
                                                <col style="width: 26mm;">
                                                <col style="width: 42mm;">
                                                <col style="width: 30mm;">
                                            </colgroup>
                                            <tbody>
                                                <tr style="height: 9.5%;">
                                                    <td class="mat-brand">DRC</td>
                                                    <td class="mat-co">PT. DIAN RAYA CIPTA</td>
                                                    <td class="mat-qc" rowspan="2">QC PASS</td>
                                                </tr>
                                                <tr style="height: 7.5%;">
                                                    <td class="mat-k">TGL DITERIMA</td>
                                                    <td></td>
                                                </tr>
                                                <tr style="height: 8%;">
                                                    <td class="mat-k">DARI PERUSAHAAN</td>
                                                    <td class="mat-v" colspan="2">
                                                        <div class="mat-clamp-1" x-text="card.company_code + ' — ' + card.company_name"></div>
                                                    </td>
                                                </tr>
                                                <tr style="height: 11.5%;">
                                                    <td class="mat-k">TUJUAN PART</td>
                                                    <td class="mat-v" colspan="2">
                                                        <div class="mat-clamp-2">
                                                            <span x-text="card.target_display"></span>
                                                            <span class="mat-shared-tag" x-show="card.is_shared">SHARED</span>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <tr style="height: 9%;">
                                                    <td class="mat-k">MATERIAL</td>
                                                    <td class="mat-v" colspan="2">
                                                        <div class="mat-clamp-2">
                                                            <span x-text="card.material_self_display"></span>
                                                            <span class="mat-shared-tag" x-show="card.box_type" x-text="'TIPE BOX: ' + card.box_type"></span>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <tr style="height: 7.5%;">
                                                    <td class="mat-k">LOKASI AREA</td>
                                                    <td colspan="2"></td>
                                                </tr>
                                                <tr style="height: 8%;">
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
                                                <tr style="height: 11%;">
                                                    <td class="mat-k">JUMLAH</td>
                                                    <td class="mat-uom" x-text="card.uom"></td>
                                                    <td class="mat-qr-cell" rowspan="4">
                                                        <img class="mat-qr-img" :src="card._qrUri" :alt="'QR ' + card.part_name">
                                                    </td>
                                                </tr>
                                                <tr style="height: 9.3%;">
                                                    <td class="mat-k">PENERIMA 1</td>
                                                    <td></td>
                                                </tr>
                                                <tr style="height: 9.3%;">
                                                    <td class="mat-k">PENERIMA 2</td>
                                                    <td></td>
                                                </tr>
                                                <tr style="height: 9.4%;">
                                                    <td class="mat-k">SISA MATERIAL</td>
                                                    <td class="mat-uom" x-text="card.uom"></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </article>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </template>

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
                qrUriCache: {},
                totalStickers: 0,
                expandedCards: [],
                nonRmRackCards: [],
                rmRackCards: [],
                productCards: [],
                materialCards: [],

                init() {
                    if (typeof window.qrcode !== 'function') {
                        this.libError = true;
                    }
                    this.rebuildCards();
                },
                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : (t || 'FG'));
                },
                clampQty(v) {
                    const n = parseInt(v, 10);
                    if (isNaN(n) || n < 1) return 1;
                    return Math.min(100, n);
                },
                rebuildCards() {
                    const all = [];
                    const nonRmRacks = [];
                    const rmRacks = [];
                    const prods = [];
                    const mats = [];
                    let total = 0;

                    for (let q = 0; q < this.queue.length; q++) {
                        const it = this.queue[q];
                        const count = this.clampQty(it.qty);
                        const uri = this.qrDataUri(it.qr_url);
                        total += count;

                        for (let i = 0; i < count; i++) {
                            const card = {
                                ...it,
                                _key: `${it.id}-${i}`,
                                _qrUri: uri
                            };
                            all.push(card);
                            if (it.type === 'RM') {
                                rmRacks.push(card);
                            } else {
                                nonRmRacks.push(card);
                            }
                            if (it.label_kind === 'material') {
                                mats.push(card);
                            } else {
                                prods.push(card);
                            }
                        }
                    }

                    this.totalStickers = total;
                    this.expandedCards = all;
                    this.nonRmRackCards = nonRmRacks;
                    this.rmRackCards = rmRacks;
                    this.productCards = prods;
                    this.materialCards = mats;
                },
                normalizeQty(item) {
                    item.qty = this.clampQty(item.qty);
                    this.rebuildCards();
                },
                stepQty(item, delta) {
                    item.qty = this.clampQty((parseInt(item.qty, 10) || 1) + delta);
                    this.rebuildCards();
                },
                applyBulkQty() {
                    const q = this.clampQty(this.bulkQty);
                    this.bulkQty = q;
                    this.queue.forEach(it => { it.qty = q; });
                    this.rebuildCards();
                },
                clearQueue() {
                    this.queue = [];
                    this.rebuildCards();
                },
                countCatalogByType(tp) {
                    return this.catalog.filter(it => it.type === tp).length;
                },
                loadByType(tp) {
                    const matched = tp === 'ALL'
                        ? this.catalog
                        : this.catalog.filter(it => it.type === tp);
                    this.queue = matched.map(it => ({ ...it, qty: 1 }));
                    this.rebuildCards();
                },
                isInQueue(id) {
                    return this.queue.some(x => Number(x.id) === Number(id));
                },
                get filteredCatalog() {
                    const kw = this.searchAdd.trim().toLowerCase();
                    if (!kw) return this.catalog.slice(0, 60);
                    return this.catalog.filter(it => {
                        const hay = `${it.part_no} ${it.part_name} ${it.type} ${it.company_code} ${it.uom} ${it.box_type || ''}`.toLowerCase();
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
                    this.rebuildCards();
                },
                removeItem(id) {
                    this.queue = this.queue.filter(x => Number(x.id) !== Number(id));
                    this.rebuildCards();
                },
                qrDataUri(text) {
                    const key = String(text || '');
                    if (!key || typeof window.qrcode !== 'function') return '';
                    if (this.qrUriCache[key]) return this.qrUriCache[key];

                    // Level L + margin 2 menghasilkan modul QR lebih besar & quiet zone lebih jelas untuk kamera iPhone
                    const qr = window.qrcode(0, 'L');
                    qr.addData(key);
                    qr.make();
                    let svg = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
                    if (!svg.includes('xmlns=')) {
                        svg = svg.replace('<svg', '<svg xmlns="http://www.w3.org/2000/svg"');
                    }
                    const uri = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
                    this.qrUriCache[key] = uri;
                    return uri;
                }
            };
        }
    </script>
</body>
</html>