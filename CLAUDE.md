# Aturan UI & Rekayasa DRC Stock Control (Navy Console)

Berlaku pada setiap pembuatan, perubahan, maupun audit kode PHP, Blade, CSS, dan Alpine.js di proyek DRC Stock Control.

---

## 1. Struktur & Komponen UI (Navy Console)

### Struktur Halaman
- Halaman desktop: `<x-app-layout>` + `<x-slot name="header"><x-page-header ...>`. Jangan membungkus isi dengan `py-6` atau `max-w-7xl`.
- Halaman HP scanner: `<x-scanner-layout>`. Auth: `<x-guest-layout>`.
- Menu sidebar hanya diubah di `config/plantline_menu.php`.
- Pesan sukses/error halaman: `<x-flash />`.

### Komponen Baku (`resources/css/app.css` — jangan ditulis ulang dengan utility)
`panel`, `panel-head`, `panel-title`, `panel-body`, `panel-foot`, `btn`, `btn-primary`, `btn-danger`, `btn-crit`, `btn-sm`, `btn-lg`, `btn-group`, `link-act`, `act-btn`, `lbl`, `hint`, `seg`, `tbl-wrap`, `tbl`, `num`, `empty`, `pill` (`pill-good/warn/crit/info/neu/empty`), `ty` (`ty-RM/FG/KOMPONEN/TRANSIT/FGK`), `count-chip`, `count-chip-sub`, `dlg`, `dlg-split`, `dlg-split-wide`, `dlg-side`, `dlg-main`, `dlg-k`, `dlg-list`, `opt-chips`, `sbar`, `rel`, `flow`, `fbar`, `tl-*`, `alert` (`alert-good/warn/crit/info`), `kpis`/`kpi`, `track`, `sumc`, `cons`, `plist`, `mono-tile`, `flow3`, `flow3-links`, `fcol`, `fh3`, `fmid`, `nodec`, `pnode`, `rr`, `trg`, `hasil`, `inp-calc`, `inp-calc-ic`, `calc-preview`, `calc-err`, `bom-grp-box`, `ptabs`, `ptab-n`, `bdg` (`bdg-neu/info/good/warn/crit`, `bdg-sm`), `dsw` (`dsw-mat/short/wip/fg/tgt`), `dvl`, `dbk`, `dtg`.

### Aturan Tampilan & Simetri
- **Header aksi & `.btn-group`:** Dua atau lebih aksi bersebelahan di header halaman dibungkus `<span class="btn-group">`: aksi biasa di kiri, satu `btn-primary` di kanan. `.page-head` dan `page-header.blade.php` selalu `align-items: center`.
- **Simetri tombol, badge, & notifikasi:** Jangan menimpa `height`, `line-height`, atau `padding` vertikal pada `.btn`, `.count-chip`, `.pill`, `.ty`, atau `.alert` menggunakan utility Tailwind di template. Jika komponen di `@layer components` memerlukan metrik tetap (seperti `line-height: 1.5` pada `.alert` agar ikon `16px` tetap sejajar saat memakai `text-xs`), kunci langsung di `resources/css/app.css`.
- **Penamaan tombol:** Portal scanner memakai teks `Scan` dengan ikon `scan`; tombol tambah form memakai awalan `Input ...` (`Input Item`, `Input BOM`, `Input Perusahaan`, `Input Proses`, `Input Adjustment`, `Input NG`, `Input Delay`).
- **Modal dua panel abu:** Form tambah/edit/input utama memakai `<div class="panel dlg w-full max-w-3xl">` berisi `dlg-split` dengan `dlg-side` (abu, pratinjau hidup) dan `dlg-main` (field), bebas scrollbar horizontal (`overflow-x: hidden`).
- **Modal Input BOM (`flow3`):** Material Input (`nodec inp` abu) → Proses (`pnode`) → Target Output (`nodec out`), dengan garis SVG yang digambar ulang melalui `drawLinks()`.
- **Dialog Nonaktifkan / Hapus Permanen:** Master Item dan Kelompok BOM memakai dialog dua panel abu (punya riwayat → `btn-primary` Nonaktifkan; belum punya riwayat → `btn-crit` Hapus Permanen; kiri `sumc` + `dlg-list`, kanan pesan + `cons`). Hapus lain (Perusahaan, Proses, Log Delay), Aktifkan Kembali, dan Tutup Lot memakai konfirmasi global `open-confirm`.
- **Pill tipe perusahaan:** `SUPPLIER` = `pill-info`, `INTERNAL` = `pill-warn`, `CUSTOMER` = `pill-good`.
- **Input kalkulator:** Field yang mendukung ekspresi `+`, `-`, `*`, `/` dibungkus `.inp-calc` dengan `<span class="inp-calc-ic"><x-icon name="calc" /></span>`, `.calc-preview`, dan `.calc-err`.
- **Indikator & Tipografi:** `.count-chip`, `.pill`, dan `.ty` selalu huruf kapital (`uppercase`). Font utama dan angka memakai `Inter` dengan `tabular-nums`.
- **Badge persegi (panel Detail Stock):** Penanda perusahaan, `SHARED RM`, dan status `KURANG n`/`CUKUP` memakai `.bdg` (persegi, `border-radius: 3px`, tinggi sama dengan `.ty`), bukan `.pill` bulat. Jangan menimpa `height`/`padding` `.bdg` dengan utility Tailwind.
- **Teks seminimal mungkin:** Tampilan data tidak diisi kalimat penjelasan. Angka tidak diulang, satuan ditulis sekali, konversi (`matRatio`, `wipRatio`, `activeRatio`, `pipelineRatio`) dan `(n Hr)` tidak ditampilkan di panel. Penjelasan cukup lewat `title`/tooltip.
- **Tanpa simbol karakter dekoratif:** Dilarang memakai `→ ← › » • · ✓ ✗ ▲ ▼` sebagai ornamen di Blade, teks Alpine, atau tooltip. Gunakan ikon SVG, garis pemisah, atau jarak. Pengecualian: `—` di dalam teks `<option>`. Dijaga tes di `StabilizationRegressionTest`.
- **Grafik Detail Stock (Vertikal bersih):** Batang tipis (28px), satu garis target `.dtg` per item, kode kecil `.dbk` di bawah batang, angka `.dvl` di atas batang, tanpa kotak legenda abu. Warna tetap: abu = Material (merah muda bila kurang), kuning = WIP, biru = Stock FG, garis putus-putus gelap = Target 2 Hari. Header panel (filter sampai Excel/PDF) tidak diubah.
- **Dashboard & Grafik:** Bagian besar dibagi tab `.ptabs` memakai `x-show` (bukan `x-if`) dengan hash URL. KPI selalu satu pita `.kpis` di luar tab. Grafik batang bulanan memakai satu ramp warna biru (`monthColor`), angka di atas batang memakai `text-slate-700`, dan pengelompokan bulan lintas tahun wajib memakai kunci `YYYY-MM` (`month_key`).

---

## 2. Aturan Wajib Minimalisir Bug (Engineering Guardrails)

### A. Single Source of Truth (Anti Copy-Paste Logika)
- **Kalkulator Frontend:** Wajib menggunakan `window.DRCCalc.eval(raw, 2)` atau `window.DRCCalc.evalNonNegative(raw, 8)` di `resources/js/app.js`. Dilarang menulis parser lokal dengan `Function()` atau `eval()` (rawan bug bilangan oktal pada angka berawalan nol seperti `010`).
- **Kalkulator Backend:** Paritas aturan operator dan tanda unary (`+`/`-` hanya di awal atau tepat setelah `(`) antara `window.DRCCalc`, `Bom::parseCalculatorValue()`, dan `StockAdjustmentController::parseSignedCalculatorValue()` harus identik 100%.
- **Pembulatan Estimasi BOM:** Rumus konversi rasio `qty / qty_usage` di seluruh Controller, Model, dan Service wajib seragam:
  `abs($raw - round($raw)) < 0.001 ? round($raw) : round($raw, 2)`.
- **Presisi Floating-Point:** Sebelum memanggil `floor()` atau `ceil()` pada pembagian desimal (seperti `Potensi Max` atau `Std Day 1`), wajib bungkus dengan `round(..., 6)` untuk mencegah artefak IEEE-754.

### B. Checklist Wajib Alpine.js 3 (Sebelum Menulis/Mengubah View)
1. **Akses DOM selalu via `this.$root`, dilarang `this.$el`:** Di Alpine.js 3, ketika method (seperti `recalc()` atau listener global) dipanggil dari elemen anak (`@input`, `@change`, `@click`), `this.$el` menunjuk ke elemen pemicu, bukan ke root `x-data`. Selalu tangkap `const root = this.$root;` sebelum `this.$nextTick(...)`.
2. **Sinkronisasi `<select>` dengan `<template x-for>`:** Setiap `<select>` yang opsinya dirender dinamis wajib memiliki:
   - `x-ref="..."` pada elemen `<select>`,
   - `:value="String(...)"` dan `:selected="String(...) === String(model)"` pada `<option>`,
   - Sinkronisasi DOM eksplisit (`this.$refs.xxx.value = ...`) di dalam `this.$nextTick()` setelah array opsi berubah dan tepat sebelum `formEl.submit()`.
3. **Kunci `:key` unik pada daftar dinamis:** Daftar form yang bisa ditambah/dihapus di tengah (seperti baris Input/Output BOM) wajib memakai ID unik (`_uid`), bukan indeks array (`idx`).
4. **Reopen modal saat validasi gagal:** Variabel `$reopenAdd` pada modal input wajib memeriksa `($errors->any() || session('error')) && old('_modal') === 'add'` dan memulihkan isian `old(...)` ke state Alpine.

### C. Validasi Lintas Modul Harus Simetris & Sadar `SoftDeletes`
- Setiap aturan master (tipe item, tipe perusahaan, stok minimum, status Lot) wajib diverifikasi simetris sepanjang rantai: **Master (`index`/`store`/`update`) → `lookup()` → `store()` → `verifyBatch()` → `Export`**.
- **Aturan `SoftDeletes` (`Item` & `Bom`):**
  - Transaksi baru (`store`, `lookup`, dropdown aktif, refresh `InventoryStock`): wajib hanya menerima item & BOM aktif (`whereNull('deleted_at')`), termasuk memeriksa seluruh saudara output (`MO-`/`CB-`) dan komponen pendamping.
  - Histori, Lot lama/berjalan, koreksi, dan Export histori: wajib memakai `withTrashed()` dengan urutan prioritas `orderByRaw('deleted_at IS NULL DESC')->orderBy('id', 'asc')` agar BOM aktif selalu diutamakan di atas BOM arsip.
- **Anti-Deadlock & Anti-N+1:** Kunci beberapa stok dengan `lockForUpdate()` wajib diurutkan `sort($ids, SORT_NUMERIC)` lebih dulu; koleksi `LotTracer` pada loop wajib menggunakan `LotTracer::preloadForCollection()`.

### D. Regression Test & Guardrail Wajib Setiap Perbaikan
- Setiap bug yang ditemukan saat audit atau uji lapangan wajib dikunci dengan tes baru di `tests/Feature/StabilizationRegressionTest.php` agar tidak pernah kambuh.
- Perubahan kode belum dianggap selesai sebelum seluruh checklist berikut lulus:
  1. `php artisan optimize:clear`
  2. `npm run build` (bila ada perubahan CSS/JS)
  3. `php artisan test` lulus 100% (termasuk pemindaian statis Blade anti-`this.$el` & anti-`Function()`).


# PROMPT: Detail Stock "Vertikal bersih" + badge persegi + aturan tanpa simbol karakter

> Cara pakai: buka proyek Laravel di AI coding assistant (Claude Code, Cursor, dll.), lalu tempel **seluruh isi file ini** sebagai pesan pertama. Kode kamu sudah memakai Navy Console + Bagian B, C, dan D dari prompt sebelumnya, jadi **jangan ulangi bagian itu**.
>
> Ditulis dari `dashboard.blade.php` terbaru (panel `{{-- 5. DETAIL STOCK ... --}}`, baris 389–870) dan `CLAUDE.md` terbaru, dan dari preview yang sudah dikunci: **Detail Stock, pilihan 1 "Vertikal bersih"**.
>
> Aturan keras: jangan ubah controller, route, query `@php`, nama variabel, filter, tombol Excel/PDF, `exportChart()`, `onCategoryChange()`, `onSharedMatChange()`, `syncHovered()`, `resetStockChart()`, `yMax`, `barPx()`, `markerPx()`, `chartItems`, `materialBars()`, dan nama event `open-material-info`. Header panel (Per Material/Total, Live/07:00, tiga dropdown, Reset, Excel, PDF) **tidak diubah sama sekali**. Yang berubah: legenda, ringkasan item, tiga grafik batang, badge, dan beberapa teks.

## 1. Keputusan yang dikunci

| Area | Keputusan |
|---|---|
| Bentuk grafik | **Vertikal bersih**: batang tipis, satu garis target per item, label kode kecil di bawah tiap batang, angka di atas batang. Tidak ada kotak legenda abu, tidak ada konversi satuan |
| Warna | Tetap: abu = Material, merah muda = Material kurang (hanya Per Material), kuning = WIP, biru = Stock FG, garis putus-putus gelap = Target 2 Hari |
| Badge | Semua penanda identitas dan status di panel ini (perusahaan, SHARED RM, KURANG/CUKUP) memakai **badge persegi** `.bdg`, seragam dengan `.ty` (FG). Bukan `.pill` bulat |
| Teks | Seminimal mungkin. Angka tidak diulang. Satuan ditulis sekali. Tidak ada kalimat penjelasan di dalam grafik |
| Konversi | Dibuang dari tampilan: "40 BATANG ke 80 PCS" dan "(2 Hr)". Fungsinya (`matRatio`, `wipRatio`, `activeRatio`, `pipelineRatio`) **tetap ada**, hanya tidak dipanggil lagi di panel ini |
| Simbol karakter | Tidak ada `→ ← › » · • ✓ ▲ ▼` sebagai ornamen. Gunakan ikon SVG, garis pemisah, atau jarak |

Tidak berlaku (jangan dikerjakan): pilihan grafik 2 sampai 5 dari preview, perubahan rumus, perubahan urutan item, mengganti `.pill` di halaman lain.

## 2. CSS komponen tambahan

### 2.1 Tambahkan di akhir `@layer components` pada `resources/css/app.css`

Sebelum menempel, buka definisi `.ty` yang sudah ada dan **samakan** `height`, `padding`, `border-radius`, dan `font-size` `.bdg` dengannya (nilai di bawah adalah nilai `.ty` saat ini: 20px, 0 7px, 3px, 11px).

```css
  /* ===== Badge persegi: identitas dan status (seragam dengan .ty) ===== */
  .bdg {
    display: inline-flex;
    align-items: center;
    height: 20px;
    padding: 0 7px;
    border-radius: 3px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.02em;
    text-transform: uppercase;
    white-space: nowrap;
  }
  .bdg-neu  { background: var(--sunk);    color: var(--ink2); border: 1px solid var(--line); }
  .bdg-info { background: var(--info-bg); color: var(--info); }
  .bdg-good { background: var(--good-bg); color: var(--good); }
  .bdg-warn { background: var(--warn-bg); color: var(--warn); }
  .bdg-crit { background: var(--crit-bg); color: var(--crit); }
  .bdg-sm   { height: 18px; padding: 0 6px; font-size: 10px; }

  /* ===== Detail Stock: kotak warna, angka, kode batang, garis target ===== */
  .dsw { display: inline-block; width: 10px; height: 10px; border-radius: 2px; flex: none; }
  .dsw-mat   { background: #CBD5E1; border: 1px solid #94A3B8; }
  .dsw-short { background: #FECDD3; border: 1px solid #E11D48; }
  .dsw-wip   { background: #F59E0B; }
  .dsw-fg    { background: #0B5CAD; }
  .dsw-tgt   { width: 18px; height: 0; border-radius: 0; border-top: 2px dashed #0F1E33; }

  .dvl {
    font-variant-numeric: tabular-nums;
    font-size: 11px;
    font-weight: 600;
    line-height: 1;
    white-space: nowrap;
    text-shadow: -1.5px 0 #fff, 1.5px 0 #fff, 0 -1.5px #fff, 0 1.5px #fff;
  }
  .dbk {
    display: inline-block;
    text-align: center;
    font-size: 10px;
    font-weight: 500;
    line-height: 1;
    color: var(--mut);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .dtg {
    position: absolute;
    left: -6px;
    right: -6px;
    border-top: 1.6px dashed #0F1E33;
    z-index: 10;
    pointer-events: none;
  }
```

Kotak warna dan garis di CSS ini memakai heksa karena sama dengan warna batang yang sudah dipakai di panel ini (abu `#CBD5E1`, WIP `#F59E0B`, FG `#0B5CAD`). Jangan mengganti warna.

## 3. Tambahan kecil di fungsi Alpine `dashboardStockVerticalChart(...)`

Tambahkan dua method baru di dekat `statusBadgeClass(it)`. Jangan mengubah method lain kecuali dua perubahan di bawahnya.

```js
                statusBdgClass(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 'bdg-neu';
                    return this.fgGap(it) < 0 ? 'bdg-crit' : 'bdg-good';
                },
                matKey(mb) {
                    if (!mb || mb.id === 'empty') return 'BOM';
                    const w = String(mb.partName || '').trim().split(/[\s\-\/]+/)[0] || '';
                    return w.length > 6 ? w.slice(0, 6) : w;
                },
```

### 3.1 Ganti isi `statusBadgeText(it)`

Status menjadi dua kata kerja yang jelas: KURANG n atau CUKUP.

```js
                statusBadgeText(it) {
                    if (!it || Number(it.std_day_2 || 0) <= 0) return 'TANPA TARGET';
                    const gap = this.fgGap(it);
                    const unit = this.isRealStockMode ? (' ' + it.uom) : '';
                    if (gap < 0) return 'KURANG ' + Math.abs(gap) + unit;
                    return 'CUKUP';
                },
```

### 3.2 Ganti isi `groupBoxStyle(it)` (hanya bagian `active`)

Sorotan item terpilih menjadi latar abu tipis tanpa garis tepi.

```js
                    const active = this.hoveredItem && this.hoveredItem.id === it.id
                        ? ' background: var(--sunk);'
                        : '';
```

### 3.3 Buang konversi dan simbol dari tooltip di `materialBars(it)`

Di dalam `list.map(...)` ganti dua hal:

```js
                        const gapInfo   = std2 > 0
                            ? (gap < 0 ? (', Kurang ' + Math.abs(gap)) : (gap > 0 ? (', Lebih +' + gap) : ', Pas'))
                            : '';
```

dan

```js
                            tooltip: (md.name || 'Material')
                                + ': ' + val + ' ' + it.uom
                                + gapInfo
                                + (md.is_shared ? ', SHARED RM' : '')
```

Variabel `realStock`, `days`, dan field `realStock`/`days` di objek hasil **tetap** (dipakai di tempat lain), hanya tidak masuk ke teks.

## 4. Markup Detail Stock — ganti bagian di dalam `<div class="panel-body space-y-3">`

Mulai dari komentar `{{-- Legenda Grafik Bersih ... --}}` sampai tepat sebelum `<div x-show="chartItems.length === 0" class="empty">`. Header panel (`panel-head`) di atasnya **tidak disentuh**. Ganti isinya dengan 4.1 sampai 4.5 berurutan.

### 4.1 Legenda tipis (tanpa kotak abu)

```blade
                    {{-- Legenda --}}
                    <div class="flex flex-wrap items-center text-xs font-medium text-slate-600" style="gap: 8px 20px;">
                        <template x-if="!isRealStockMode">
                            <div class="flex flex-wrap items-center" style="gap: 8px 20px;">
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-mat"></i>Material</span>
                                <span class="inline-flex items-center gap-1.5" x-show="chartView === 'grouped'"><i class="dsw dsw-short"></i>Material kurang</span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-wip"></i>WIP</span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg"></i>Stock FG</span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-tgt"></i>Target 2 Hari</span>
                            </div>
                        </template>
                        <template x-if="isRealStockMode">
                            <div class="flex flex-wrap items-center" style="gap: 8px 20px;">
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg"></i>Stock Gudang</span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-short"></i>Stock Gudang kurang</span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-wip"></i>WIP</span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-tgt"></i>Target 2 Hari</span>
                            </div>
                        </template>
                    </div>
```

### 4.2 Ringkasan item terpilih (tiga baris, tanpa konversi, tanpa panah)

Ganti seluruh `<template x-if="hoveredItem"> ... </template>` dengan:

```blade
                    {{-- Ringkasan item terpilih --}}
                    <template x-if="hoveredItem">
                        <div class="rounded border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs space-y-2">
                            {{-- Baris 1: identitas dan status --}}
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="ty" :class="tyClass(hoveredItem.type)" x-text="hoveredItem.type"></span>
                                <span class="num font-semibold text-accent"
                                      x-show="hoveredItem.part_no && hoveredItem.part_no !== '-'"
                                      x-text="hoveredItem.part_no"></span>
                                <span class="font-bold text-slate-900" x-text="hoveredItem.part_name"></span>
                                <span class="bdg bdg-neu" x-text="hoveredItem.company_code"></span>
                                <span class="bdg bdg-info" x-show="!isRealStockMode && hoveredItem.has_shared_input"
                                      title="Salah satu bahan baku dipakai bersama beberapa part">SHARED RM</span>
                                <span class="bdg bdg-info" x-show="isRealStockMode && hoveredItem.is_shared_material"
                                      :title="'Dipakai ' + hoveredItem.used_output_count + ' part'">SHARED RM</span>
                                <span class="flex-1"></span>
                                <span class="bdg" :class="statusBdgClass(hoveredItem)" x-text="statusBadgeText(hoveredItem)"></span>
                            </div>

                            {{-- Baris 2: angka. Mode Produk --}}
                            <div class="num flex flex-wrap items-center text-slate-600" style="gap: 6px 20px;" x-show="!isRealStockMode">
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-mat"></i>Material <b class="text-slate-900" x-text="activeMatPot(hoveredItem)"></b></span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-wip"></i>WIP <b class="text-slate-900" x-text="hoveredItem.wip_active"></b></span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg"></i>Stock FG <b class="text-slate-900" x-text="activeStock(hoveredItem)"></b></span>
                                <span class="inline-block bg-slate-300" style="width: 1px; height: 14px;"></span>
                                <span>Total <b class="text-slate-900" x-text="totalPipeline(hoveredItem)"></b></span>
                                <span>Target <b class="text-slate-900" x-text="hoveredItem.std_day_2"></b></span>
                                <span class="text-slate-400" x-text="hoveredItem.uom"></span>
                            </div>

                            {{-- Baris 2: angka. Mode Real Stock RM dan Komponen --}}
                            <div class="num flex flex-wrap items-center text-slate-600" style="gap: 6px 20px;" x-show="isRealStockMode">
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-fg"></i>Stock Gudang <b class="text-slate-900" x-text="activeStock(hoveredItem)"></b></span>
                                <span class="inline-flex items-center gap-1.5"><i class="dsw dsw-wip"></i>WIP <b class="text-slate-900" x-text="hoveredItem.wip_active"></b></span>
                                <span class="inline-block bg-slate-300" style="width: 1px; height: 14px;"></span>
                                <span>Total <b class="text-slate-900" x-text="totalPipeline(hoveredItem)"></b></span>
                                <span>Target <b class="text-slate-900" x-text="hoveredItem.std_day_2"></b></span>
                                <span class="text-slate-400" x-text="hoveredItem.uom"></span>
                            </div>

                            {{-- Baris 3 (Mode Produk): material pembentuk --}}
                            <div class="flex flex-wrap items-center gap-1.5 pt-2 border-t border-slate-200"
                                 x-show="!isRealStockMode && hoveredItem.materials_detail && hoveredItem.materials_detail.length > 0">
                                <span class="text-[11px] font-semibold text-slate-500">Material pembentuk</span>
                                <template x-for="mb in materialBars(hoveredItem)" :key="'mchip-' + hoveredItem.id + '-' + mb.id">
                                    <span class="inline-flex items-center gap-2 bg-white border text-[11.5px]"
                                          style="height: 26px; padding: 0 9px; border-radius: 3px;"
                                          :class="mb.isShort ? 'border-rose-300' : 'border-slate-300'">
                                        <b class="text-slate-800" x-text="mb.partName"></b>
                                        <span class="num text-slate-600" x-text="mb.val"></span>
                                        <span x-show="hoveredItem.std_day_2 > 0" class="font-semibold"
                                              :class="mb.gap < 0 ? 'text-rose-700' : (mb.gap > 0 ? 'text-emerald-700' : 'text-slate-500')"
                                              x-text="mb.gap < 0 ? ('Kurang ' + Math.abs(mb.gap)) : (mb.gap > 0 ? ('Lebih +' + mb.gap) : 'Pas')"></span>
                                        <span class="bdg bdg-info bdg-sm" x-show="mb.isShared">SHARED</span>
                                    </span>
                                </template>
                            </div>
                        </div>
                    </template>
```

### 4.3 Mode 1 (Per Material) — ganti seluruh blok `{{-- MODE 1 ... --}}`

Perubahan: garis bantu solid tipis (bukan putus-putus), satu garis target untuk seluruh grup, angka dengan halo putih supaya tidak tertimpa garis, kode kecil (PIPA, WELD, WIP, FG) di bawah batang, badge status persegi.

```blade
                    {{-- MODE 1: PER MATERIAL --}}
                    <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto"
                         x-show="chartItems.length > 0 && !isRealStockMode && chartView === 'grouped'">
                        <div class="min-w-[720px]">
                            <div class="relative border-b border-l border-slate-300 ml-12 mr-2 flex items-end justify-around gap-4 px-4 pt-6"
                                 style="height: 255px;">
                                <template x-for="g in [0.25, 0.5, 0.75, 1]" :key="'grp-g-' + g">
                                    <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                         :style="'bottom:' + (g * 205) + 'px'">
                                        <span class="num text-[10.5px] text-slate-400 absolute -left-12 -top-2 w-10 text-right"
                                              x-text="Math.round(yMax * g)"></span>
                                    </div>
                                </template>
                                <span class="num text-[10.5px] text-slate-400 absolute -left-12 -bottom-2 w-10 text-right">0</span>

                                <template x-for="it in chartItems" :key="'grp-' + it.id">
                                    <div class="relative flex flex-col items-center justify-end flex-1 rounded-t transition-colors cursor-pointer"
                                         :style="groupBoxStyle(it)"
                                         @mouseenter="hoveredItem = it"
                                         @focus="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">

                                        <div class="relative flex items-end justify-center" style="height: 205px; gap: 8px;">
                                            {{-- Batang material (satu per komponen) --}}
                                            <template x-for="mb in materialBars(it)" :key="'matbar-' + it.id + '-' + mb.id">
                                                <div class="flex flex-col items-center justify-end" style="width: 28px; height: 205px;" :title="mb.tooltip">
                                                    <div class="dvl mb-1" :class="mb.isShort ? 'text-rose-700' : 'text-slate-600'" x-text="mb.val"></div>
                                                    <div class="w-full rounded-t-[2px] transition-all duration-200"
                                                         x-show="mb.val > 0"
                                                         :style="'height:' + Math.max(3, barPx(mb.val)) + 'px; background: ' + (mb.isShort ? '#FECDD3; border: 1px solid #E11D48;' : '#CBD5E1; border: 1px solid #94A3B8;') + ' border-bottom: none;'"></div>
                                                    <div class="w-full" style="height: 2px;"
                                                         :style="'background: ' + (mb.isShort ? '#FDA4AF' : '#CBD5E1')"
                                                         x-show="mb.val <= 0"></div>
                                                </div>
                                            </template>

                                            {{-- Batang WIP --}}
                                            <div class="flex flex-col items-center justify-end" style="width: 28px; height: 205px;"
                                                 :title="'WIP: ' + it.wip_active + ' ' + it.uom">
                                                <div class="dvl mb-1" style="color: #8A5A00;" x-text="it.wip_active"></div>
                                                <div class="w-full rounded-t-[2px] transition-all duration-200" x-show="it.wip_active > 0"
                                                     :style="'height:' + Math.max(3, barPx(it.wip_active)) + 'px; background: #F59E0B;'"></div>
                                                <div class="w-full" style="height: 2px; background: #F59E0B;" x-show="it.wip_active <= 0"></div>
                                            </div>

                                            {{-- Batang Stock FG --}}
                                            <div class="flex flex-col items-center justify-end" style="width: 28px; height: 205px;"
                                                 :title="'Stock FG: ' + activeStock(it) + ' ' + it.uom">
                                                <div class="dvl mb-1" style="color: #0B5CAD;" x-text="activeStock(it)"></div>
                                                <div class="w-full rounded-t-[2px] transition-all duration-200" x-show="activeStock(it) > 0"
                                                     :style="'height:' + Math.max(3, barPx(activeStock(it))) + 'px; background: #0B5CAD;'"></div>
                                                <div class="w-full" style="height: 2px; background: #0B5CAD;" x-show="activeStock(it) <= 0"></div>
                                            </div>

                                            {{-- Satu garis target untuk seluruh grup --}}
                                            <template x-if="it.std_day_2 > 0">
                                                <div class="dtg" :style="'bottom:' + markerPx(it.std_day_2) + 'px;'"
                                                     :title="'Target 2 Hari: ' + it.std_day_2 + ' ' + it.uom"></div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            {{-- Label sumbu X: kode batang, part no, nama, status --}}
                            <div class="ml-12 mr-2 flex items-start justify-around gap-4 px-4 pt-2">
                                <template x-for="it in chartItems" :key="'grplbl-' + it.id">
                                    <div class="flex-1 text-center cursor-pointer"
                                         :style="groupLabelStyle(it)"
                                         @mouseenter="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">
                                        <div class="flex justify-center" style="gap: 8px;">
                                            <template x-for="mb in materialBars(it)" :key="'mk-' + it.id + '-' + mb.id">
                                                <span class="dbk" style="width: 28px;" x-text="matKey(mb)"></span>
                                            </template>
                                            <span class="dbk" style="width: 28px;">WIP</span>
                                            <span class="dbk" style="width: 28px;">FG</span>
                                        </div>
                                        <div class="num text-[11px] font-bold text-accent truncate mt-2"
                                             x-text="it.part_no !== '-' ? it.part_no : it.part_name"></div>
                                        <div class="text-[10.5px] text-slate-500 truncate mt-0.5" x-text="it.part_name"></div>
                                        <div class="mt-1.5">
                                            <span class="bdg bdg-sm" :class="statusBdgClass(it)" x-text="statusBadgeText(it)"></span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
```

### 4.4 Mode 2 (Total) — ganti seluruh blok `{{-- MODE 2 ... --}}`

Perubahan: celah putih 1.5px antar lapisan (bukan garis tepi), angka total tebal di atas batang, dan **garis target ditambahkan** (sebelumnya tidak ada di mode ini).

```blade
                    {{-- MODE 2: TOTAL --}}
                    <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto"
                         x-show="chartItems.length > 0 && !isRealStockMode && chartView === 'stacked'" x-cloak>
                        <div class="min-w-[680px]">
                            <div class="relative border-b border-l border-slate-300 ml-12 mr-2 flex items-end justify-around gap-3 px-4 pt-6"
                                 style="height: 255px;">
                                <template x-for="g in [0.25, 0.5, 0.75, 1]" :key="'stk-g-' + g">
                                    <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                         :style="'bottom:' + (g * 205) + 'px'">
                                        <span class="num text-[10.5px] text-slate-400 absolute -left-12 -top-2 w-10 text-right"
                                              x-text="Math.round(yMax * g)"></span>
                                    </div>
                                </template>
                                <span class="num text-[10.5px] text-slate-400 absolute -left-12 -bottom-2 w-10 text-right">0</span>

                                <template x-for="it in chartItems" :key="'stk-' + it.id">
                                    <div class="relative flex flex-col items-center justify-end flex-1 cursor-pointer rounded-t"
                                         :style="'height: 225px; max-width: 96px; min-width: 64px;' + (hoveredItem?.id === it.id ? ' background: var(--sunk);' : '')"
                                         @mouseenter="hoveredItem = it"
                                         @focus="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">

                                        <div class="relative flex flex-col items-center justify-end" style="width: 48px; height: 205px;">
                                            <div class="dvl mb-1" style="font-size: 12px; font-weight: 700; color: var(--ink);" x-text="totalPipeline(it)"></div>
                                            <div class="w-full flex flex-col justify-end rounded-t-[2px] overflow-hidden">
                                                <div class="w-full transition-all duration-200" x-show="activeStock(it) > 0"
                                                     :style="'height:' + Math.max(3, barPx(activeStock(it))) + 'px; background: #0B5CAD; border-top: 1.5px solid #fff;'"
                                                     :title="'Stock FG: ' + activeStock(it) + ' ' + it.uom"></div>
                                                <div class="w-full transition-all duration-200" x-show="it.wip_active > 0"
                                                     :style="'height:' + Math.max(3, barPx(it.wip_active)) + 'px; background: #F59E0B; border-top: 1.5px solid #fff;'"
                                                     :title="'WIP: ' + it.wip_active + ' ' + it.uom"></div>
                                                <div class="w-full transition-all duration-200" x-show="activeMatPot(it) > 0"
                                                     :style="'height:' + Math.max(3, barPx(activeMatPot(it))) + 'px; background: #CBD5E1; border-top: 1.5px solid #fff;'"
                                                     :title="'Material: ' + activeMatPot(it) + ' ' + it.uom"></div>
                                            </div>
                                            <template x-if="it.std_day_2 > 0">
                                                <div class="dtg" :style="'bottom:' + markerPx(it.std_day_2) + 'px;'"
                                                     :title="'Target 2 Hari: ' + it.std_day_2 + ' ' + it.uom"></div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <div class="ml-12 mr-2 flex items-start justify-around gap-3 px-4 pt-2.5">
                                <template x-for="it in chartItems" :key="'stklbl-' + it.id">
                                    <div class="flex-1 text-center cursor-pointer"
                                         style="max-width: 96px; min-width: 64px;"
                                         @mouseenter="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">
                                        <div class="num text-[11px] font-bold text-accent truncate"
                                             x-text="it.part_no !== '-' ? it.part_no : it.part_name"></div>
                                        <div class="text-[10.5px] text-slate-500 truncate mt-0.5" x-text="it.part_name"></div>
                                        <div class="mt-1.5">
                                            <span class="bdg bdg-sm" :class="statusBdgClass(it)" x-text="statusBadgeText(it)"></span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
```

### 4.5 Mode 3 (Real Stock RM dan Komponen) — ganti seluruh blok `{{-- MODE 3 ... --}}`

Logika tetap (batang Stock Gudang berwarna merah muda-tua bila `fgGap(it) < 0`, batang WIP, satu garis target). Hanya bahasa visualnya disamakan.

```blade
                    {{-- MODE 3: REAL STOCK RM DAN KOMPONEN --}}
                    <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto"
                         x-show="chartItems.length > 0 && isRealStockMode" x-cloak>
                        <div class="min-w-[680px]">
                            <div class="relative border-b border-l border-slate-300 ml-12 mr-2 flex items-end justify-around gap-4 px-4 pt-6"
                                 style="height: 255px;">
                                <template x-for="g in [0.25, 0.5, 0.75, 1]" :key="'rm-g-' + g">
                                    <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                         :style="'bottom:' + (g * 205) + 'px'">
                                        <span class="num text-[10.5px] text-slate-400 absolute -left-12 -top-2 w-10 text-right"
                                              x-text="Math.round(yMax * g)"></span>
                                    </div>
                                </template>
                                <span class="num text-[10.5px] text-slate-400 absolute -left-12 -bottom-2 w-10 text-right">0</span>

                                <template x-for="it in chartItems" :key="'rm-' + it.id">
                                    <div class="relative flex flex-col items-center justify-end flex-1 rounded-t transition-colors cursor-pointer"
                                         :style="'height: 225px; max-width: 140px; min-width: 96px; padding: 0 8px;' + (hoveredItem?.id === it.id ? ' background: var(--sunk);' : '')"
                                         @mouseenter="hoveredItem = it"
                                         @focus="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">

                                        <div class="relative flex items-end justify-center" style="height: 205px; gap: 8px;">
                                            <div class="flex flex-col items-center justify-end" style="width: 34px; height: 205px;"
                                                 :title="'Stock Gudang: ' + activeStock(it) + ' ' + it.uom">
                                                <div class="dvl mb-1" :style="'color:' + (fgGap(it) < 0 ? '#BE123C' : '#0B5CAD')" x-text="activeStock(it)"></div>
                                                <div class="w-full rounded-t-[2px] transition-all duration-200" x-show="activeStock(it) > 0"
                                                     :style="'height:' + Math.max(3, barPx(activeStock(it))) + 'px; background: ' + (fgGap(it) < 0 ? '#E11D48;' : '#0B5CAD;')"></div>
                                                <div class="w-full" style="height: 2px;" :style="'background:' + (fgGap(it) < 0 ? '#E11D48' : '#0B5CAD')" x-show="activeStock(it) <= 0"></div>
                                            </div>
                                            <div class="flex flex-col items-center justify-end" style="width: 28px; height: 205px;"
                                                 :title="'WIP: ' + it.wip_active + ' ' + it.uom">
                                                <div class="dvl mb-1" style="color: #8A5A00;" x-text="it.wip_active"></div>
                                                <div class="w-full rounded-t-[2px] transition-all duration-200" x-show="it.wip_active > 0"
                                                     :style="'height:' + Math.max(3, barPx(it.wip_active)) + 'px; background: #F59E0B;'"></div>
                                                <div class="w-full" style="height: 2px; background: #F59E0B;" x-show="it.wip_active <= 0"></div>
                                            </div>
                                            <template x-if="it.std_day_2 > 0">
                                                <div class="dtg" :style="'bottom:' + markerPx(it.std_day_2) + 'px;'"
                                                     :title="'Target 2 Hari: ' + it.std_day_2 + ' ' + it.uom"></div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <div class="ml-12 mr-2 flex items-start justify-around gap-4 px-4 pt-2">
                                <template x-for="it in chartItems" :key="'rmlbl-' + it.id">
                                    <div class="flex-1 text-center cursor-pointer"
                                         style="max-width: 140px; min-width: 96px;"
                                         @mouseenter="hoveredItem = it"
                                         @click="$dispatch('open-material-info', { id: it.id, part_no: it.part_no, part_name: it.part_name })">
                                        <div class="flex justify-center" style="gap: 8px;">
                                            <span class="dbk" style="width: 34px;">Gudang</span>
                                            <span class="dbk" style="width: 28px;">WIP</span>
                                        </div>
                                        <div class="num text-[11px] font-bold text-accent truncate mt-2"
                                             x-text="it.part_no !== '-' ? it.part_no : it.part_name"></div>
                                        <div class="text-[10.5px] text-slate-500 truncate mt-0.5"
                                             x-text="it.part_no !== '-' ? (it.part_name + ' (' + it.uom + ')') : it.uom"></div>
                                        <div class="mt-1.5">
                                            <span class="bdg bdg-sm" :class="statusBdgClass(it)" x-text="statusBadgeText(it)"></span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
```

## 5. Bersihkan simbol karakter di `dashboard.blade.php`

| Lokasi (baris saat ini) | Sekarang | Jadi |
|---|---|---|
| 4, `subtitle` header halaman | `... translatedFormat('l, d F Y') }} · Monitoring real-time` | hanya tanggal: `subtitle="{{ \Carbon\Carbon::now()->translatedFormat('l, d F Y') }}"` |
| 556, badge SHARED RM mode real stock | `'SHARED RM · ' + used_output_count + ' PART'` | sudah diganti di 4.2 (teks `SHARED RM`, jumlah part di `title`) |
| 627, panah antar nilai | `<span ...>→</span>` | dihapus bersama blok lama di 4.2 |
| 877, label di bawah item tanpa part no | `(it.uom + ' · ' + it.company_code)` | sudah diganti di 4.5 (`it.uom`) |
| 1429 dan 1444, tooltip | `' · Kurang '`, `' → '` | sudah diganti di 3.3 |

Pengecualian yang **dibiarkan**: tanda pisah `—` di dalam `<option>` (baris 278, 433, 922) karena elemen `<option>` tidak bisa memuat ikon, dan filter di header panel tidak boleh diubah.

## 6. Aturan permanen (CLAUDE.md)

Perbarui `CLAUDE.md` dengan versi terlampir (`CLAUDE.md`): daftar komponen ditambah `bdg`, `bdg-neu/info/good/warn/crit`, `bdg-sm`, `dsw`, `dvl`, `dbk`, `dtg`, dan bagian **Aturan Tampilan & Simetri** mendapat tiga aturan baru (badge persegi, teks seminimal mungkin, tanpa simbol karakter). Jangan menghapus aturan yang sudah ada.

## 7. Tes regresi dan verifikasi

### 7.1 Tambahkan ke `tests/Feature/StabilizationRegressionTest.php`

```php
    public function test_dashboard_tidak_memakai_simbol_karakter_dekoratif(): void
    {
        $blade = file_get_contents(resource_path('views/dashboard.blade.php'));

        foreach (['→', '←', '›', '»', '•', '·', '✓', '✗', '▲', '▼'] as $glyph) {
            $this->assertStringNotContainsString(
                $glyph,
                $blade,
                "dashboard.blade.php memakai simbol karakter '{$glyph}'. Pakai ikon SVG, garis pemisah, atau jarak."
            );
        }
    }

    public function test_detail_stock_memakai_badge_persegi(): void
    {
        $blade = file_get_contents(resource_path('views/dashboard.blade.php'));
        $start = strpos($blade, 'dashboardStockVerticalChart(');
        $end   = strpos($blade, '{{-- TAB 3: DELAY DELIVERY');
        $panel = substr($blade, $start, $end - $start);

        $this->assertStringNotContainsString('class="pill', $panel, 'Panel Detail Stock harus memakai .bdg, bukan .pill.');
        $this->assertStringContainsString('bdg', $panel);
    }
```

Bila `$start` atau `$end` bernilai `false` karena komentar penanda berbeda di file kamu, sesuaikan penanda ke komentar yang benar-benar ada, jangan menghapus tesnya.

### 7.2 Verifikasi

```bash
php artisan optimize:clear
npm run build
php artisan test

# Harus kosong (tidak ada simbol dekoratif di dashboard)
grep -n "→\|←\|›\|»\|•\|·" resources/views/dashboard.blade.php

# Harus kosong: tidak ada .pill di dalam panel Detail Stock
awk '/dashboardStockVerticalChart\(\{\{/,/TAB 3: DELAY DELIVERY/' resources/views/dashboard.blade.php | grep -n "class=\"pill"

# Harus ada: komponen baru
grep -n "\.bdg\b\|\.dtg\b\|\.dvl\b\|\.dbk\b" resources/css/app.css
```

Uji manual (semua harus lolos):

1. **Per Material, Live**: tiap item punya satu garis target melintang di seluruh grup batang, angka di atas batang terbaca (tidak tertimpa garis), kode kecil di bawah batang (mis. PIPA, WELD, WIP, FG), status berupa badge persegi `KURANG n` atau `CUKUP`.
2. **Ringkasan item**: tiga baris. Baris 1: kotak tipe, part no, nama, badge perusahaan (abu), `SHARED RM` (biru) bila ada, status di kanan. Baris 2: Material, WIP, Stock FG, garis pemisah, Total, Target, satuan. Tidak ada tulisan `(… Hr)` dan tidak ada panah. Baris 3: chip material dengan nama, jumlah, dan Kurang/Lebih/Pas.
3. **Total**: batang tumpuk dengan celah putih antar lapisan, angka total tebal di atas, garis target ada.
4. **Real Stock** (pilih "RM & Komponen (Real Stock)"): dua batang (Gudang dan WIP), batang Gudang merah bila di bawah target, satu garis target, label bawah `Gudang` dan `WIP`.
5. Pindah Live ke 07:00, ganti perusahaan, ganti tipe, tekan Reset, tekan Excel dan PDF: semuanya berfungsi seperti sebelumnya (tidak ada yang diubah).
6. Klik batang atau label item: modal Informasi Material tetap terbuka.
7. Lebar HP: grafik menggulir ke samping di dalam panelnya, tidak ada scroll horizontal pada halaman.

## 8. Urutan kerja yang disarankan untuk AI

1. Baca `CLAUDE.md`, `resources/css/app.css` (cari `.ty`, `.pill`), dan seluruh `resources/views/dashboard.blade.php`.
2. Catat jumlah hasil `grep -c "x-show\|x-if" resources/views/dashboard.blade.php` **sebelum mengubah apa pun** (untuk perbandingan).
3. Kerjakan bagian 2 (CSS), jalankan `npm run build`.
4. Kerjakan bagian 3 (Alpine), lalu bagian 4.1 sampai 4.5 berurutan, uji manual 1 sampai 4 setelah tiap mode.
5. Kerjakan bagian 5 (simbol), lalu bagian 6 (CLAUDE.md) dan 7 (tes).
6. Laporkan: file yang diubah, hasil `npm run build` dan `php artisan test`, angka grep sebelum dan sesudah, dan hasil tiap uji manual. Jangan menambah fitur di luar daftar ini, jangan mengganti `.pill` di halaman lain, dan jangan mengubah isi header panel Detail Stock.
