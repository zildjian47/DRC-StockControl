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
`panel`, `panel-head`, `panel-title`, `panel-body`, `panel-foot`, `btn`, `btn-primary`, `btn-danger`, `btn-crit`, `btn-sm`, `btn-lg`, `btn-group`, `link-act`, `act-btn`, `lbl`, `hint`, `seg`, `tbl-wrap`, `tbl`, `num`, `empty`, `pill` (`pill-good/warn/crit/info/neu/empty`), `ty` (`ty-RM/FG/KOMPONEN/TRANSIT/FGK`), `count-chip`, `count-chip-sub`, `dlg`, `dlg-split`, `dlg-split-wide`, `dlg-side`, `dlg-main`, `dlg-k`, `dlg-list`, `opt-chips`, `sbar`, `rel`, `flow`, `fbar`, `tl-*`, `alert` (`alert-good/warn/crit/info`), `kpis`/`kpi`, `track`, `sumc`, `cons`, `plist`, `mono-tile`, `flow3`, `flow3-links`, `fcol`, `fh3`, `fmid`, `nodec`, `pnode`, `rr`, `trg`, `hasil`, `inp-calc`, `inp-calc-ic`, `calc-preview`, `calc-err`, `bom-grp-box`, `ptabs`, `ptab-n`.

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