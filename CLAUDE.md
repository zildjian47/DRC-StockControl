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
`panel`, `panel-head`, `panel-title`, `panel-body`, `panel-foot`, `btn`, `btn-primary`, `btn-danger`, `btn-crit`, `btn-sm`, `btn-lg`, `btn-group`, `link-act`, `act-btn`, `lbl`, `hint`, `seg`, `tbl-wrap`, `tbl`, `num`, `empty`, `pill` (`pill-good/warn/crit/info/neu/empty`), `ty` (`ty-RM/FG/KOMPONEN/TRANSIT/FGK`), `count-chip`, `count-chip-sub`, `dlg`, `dlg-split`, `dlg-split-wide`, `dlg-side`, `dlg-main`, `dlg-k`, `dlg-list`, `opt-chips`, `sbar`, `rel`, `flow`, `fbar`, `tl-*`, `alert` (`alert-good/warn/crit/info`), `kpis`/`kpi`, `track`, `sumc`, `cons`, `plist`, `mono-tile`, `flow3`, `flow3-links`, `fcol`, `fh3`, `fmid`, `nodec`, `pnode`, `rr`, `trg`, `hasil`, `inp-calc`, `inp-calc-ic`, `calc-preview`, `calc-err`, `bom-grp-box`, `ptabs`, `ptab-n`, `bdg` (`bdg-neu/info/good/warn/crit`, `bdg-sm`), `dsw` (`dsw-mat/short/crit/wip/fg/tgt`), `dvl`, `dbk`, `dtg`.

### Aturan Tampilan & Simetri
- **Header aksi & `.btn-group`:** Dua atau lebih aksi bersebelahan di header halaman dibungkus `<span class="btn-group">`: aksi biasa di kiri, satu `btn-primary` di kanan. `.page-head` dan `page-header.blade.php` selalu `align-items: center`.
- **Simetri tombol, badge, & notifikasi:** Jangan menimpa `height`, `line-height`, atau `padding` vertikal pada `.btn`, `.count-chip`, `.pill`, `.ty`, `.bdg`, atau `.alert` menggunakan utility Tailwind di template. Badge `.ty`, `.bdg`, `.pill`, dan `.count-chip` memakai `padding: 0 7px` (`0 6px` untuk `.bdg-sm`) dengan `line-height: 1` agar teks tepat di tengah vertikal. Komponen `.alert` mengunci `line-height: 1.5` di `resources/css/app.css`.
- **Penamaan tombol:** Portal scanner memakai teks `Scan` dengan ikon `scan`; tombol tambah form memakai awalan `Input ...` (`Input Item`, `Input BOM`, `Input Perusahaan`, `Input Proses`, `Input Adjustment`, `Input NG`, `Input Delay`).
- **Modal dua panel abu:** Form tambah/edit/input utama memakai `<div class="panel dlg w-full max-w-3xl">` berisi `dlg-split` dengan `dlg-side` (abu, pratinjau hidup) dan `dlg-main` (field), bebas scrollbar horizontal (`overflow-x: hidden`).
- **Modal Input BOM (`flow3`):** Material Input (`nodec inp` abu) ke Proses (`pnode`) ke Target Output (`nodec out`), dengan garis SVG yang digambar ulang melalui `drawLinks()`.
- **Dialog Nonaktifkan / Hapus Permanen:** Master Item dan Kelompok BOM memakai dialog dua panel abu (punya riwayat memakai `btn-primary` Nonaktifkan; belum punya riwayat memakai `btn-crit` Hapus Permanen; kiri `sumc` + `dlg-list`, kanan pesan + `cons`). Hapus lain (Perusahaan, Proses, Log Delay), Aktifkan Kembali, dan Tutup Lot memakai konfirmasi global `open-confirm`.
- **Pill tipe perusahaan:** `SUPPLIER` = `pill-info`, `INTERNAL` = `pill-warn`, `CUSTOMER` = `pill-good`.
- **Input kalkulator:** Field yang mendukung ekspresi `+`, `-`, `*`, `/` dibungkus `.inp-calc` dengan `<span class="inp-calc-ic"><x-icon name="calc" /></span>`, `.calc-preview`, dan `.calc-err`.
- **Indikator & Tipografi:** `.count-chip`, `.pill`, `.ty`, dan `.bdg` selalu huruf kapital (`uppercase`). Font utama dan angka memakai `Inter` dengan `tabular-nums`. Indikator jumlah pada tombol header memakai `.count-chip` (kotak tumpul), bukan lingkaran.
- **Badge persegi (panel Detail Stock):** Penanda perusahaan, `SHARED RM`, `SHARED`, dan status `KURANG n`/`CUKUP` memakai `.bdg` (persegi, `border-radius: var(--pill)`, tinggi dan tipografi seragam dengan `.ty`), bukan `.pill`. Jangan menimpa `height`/`padding` `.bdg` dengan utility Tailwind.
- **Teks seminimal mungkin:** Tampilan data tidak diisi kalimat penjelasan atau subjudul pengantar yang tidak perlu. Hindari penulisan tanda kurung berulang seperti `80 (2 Hr)` dalam satu baris; gunakan 2 baris lurus (baris atas Qty, baris bawah Hari). Penjelasan tambahan cukup lewat `title`/tooltip.
- **Tanpa simbol karakter dekoratif:** Dilarang memakai `→ ← › » • · ✓ ✗ ▲ ▼` sebagai ornamen di `dashboard.blade.php`, teks Alpine, atau tooltip. Gunakan ikon SVG, garis pemisah, atau jarak. Pengecualian: `—` di dalam teks `<option>`. Dijaga tes di `StabilizationRegressionTest`.
- **Grafik Detail Stock (Vertikal bersih — Real Stock per Material & Kesiapan Produk):**
  - **Mode Produk (`Per Material`):** Batang material menampilkan murni **real stock lapangan tanpa konversi BOM** (satu batang 28px per komponen; abu `#CBD5E1` bila cukup atau merah muda `#FECDD3` + border `#E11D48` bila di bawah Target 2 Hari material tersebut), diikuti `WIP` (kuning `#F59E0B`) dan `Stock FG` (biru `#0B5CAD`). Garis target `.dtg` dipasang pada setiap batang material (sesuai `std_day_2` material) dan batang `Stock FG` (sesuai `std_day_2` produk). Angka `.dvl` diangkat otomatis bila berdekatan dengan garis target agar tidak menabrak. Tanpa label kode pendek di bawah batang; di bawah `Part No` & `Part Name` tampil badge status (`KURANG n` / `CUKUP`) serta badge `SHARED` bila memakai bahan baku *shared*.
  - **Mode Produk (`Total`):** Batang tumpuk 3 lapis dalam satuan produk (`Stock FG` + `WIP` + kapasitas *bottleneck* `Material` hasil konversi PCS) dengan 1 garis target `.dtg`, selaras dengan kolom `Total` pada ringkasan atas.
  - **Ringkasan item terpilih (2 kolom kiri-kanan berbasis `<table>` sejajar):** Baris atas identitas + status. Kolom kiri (`Kesiapan Produk`) memakai tabel 2 baris lurus (baris atas `Qty`, baris bawah `Hari`) untuk `Material`, `WIP`, `Stock FG`, `Total`, dan `Target`. Kolom kanan (`Material`) memakai tabel 4 kolom sejajar (`Nama Material`, `Stock`, `Target`, `Status`) yang menampilkan stok real & target dalam satuan asli + hari, status `KURANG`/`LEBIH`/`PAS`, dan badge `SHARED` (saldo *shared* tetap berdiri sendiri, tidak dibagi).
  - **Mode `RM & Komponen (Real Stock)`:** Menampilkan 2 batang real stock dalam satuan asli bahan baku (`Stock Gudang` biru `#0B5CAD` atau merah `#E11D48` bila di bawah Target 2 Hari + garis `.dtg`, dan `WIP` kuning `#F59E0B`), dengan ringkasan tabel 2 baris lurus (`Qty` & `Hari`).
  - **Legenda & estetika kanvas:** Tanpa kotak legenda abu; garis target legenda `.dsw-tgt` selebar `28px` agar terbaca jelas sebagai garis putus-putus. Garis bantu solid tipis (`border-slate-100`). Header panel (filter sampai Excel/PDF) tetap sinkron dengan `ExportController`.
- **Dashboard & Grafik:** Bagian besar dibagi tab `.ptabs` memakai `x-show` (bukan `x-if`) dengan hash URL. KPI selalu satu pita `.kpis` di luar tab. Grafik batang bulanan memakai satu ramp warna biru (`monthColor`), angka di atas batang memakai `text-slate-700`, dan pengelompokan bulan lintas tahun wajib memakai kunci `YYYY-MM` (`month_key`).
- **Lot Tracer:** Istilah umur lot diseragamkan menjadi **Durasi** (`Durasi: n Hr`, filter `Semua Durasi`, kolom Excel `Durasi (Hr)`). Penutupan lot (satuan maupun `Tutup Massal` 2 tab) wajib mencatat `finished_at` dan `finished_by` (`Ditutup Oleh`); lot `0%` belum produksi diblokir dari tutup massal.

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
- Setiap aturan master (tipe item, tipe perusahaan, stok minimum, status Lot) wajib diverifikasi simetris sepanjang rantai: **Master (`index`/`store`/`update`) -> `lookup()` -> `store()` -> `verifyBatch()` -> `Export`**.
- **Aturan `SoftDeletes` (`Item` & `Bom`):**
  - Transaksi baru (`store`, `lookup`, dropdown aktif, refresh `InventoryStock`): wajib hanya menerima item & BOM aktif (`whereNull('deleted_at')`), termasuk memeriksa seluruh saudara output (`MO-`/`CB-`) dan komponen pendamping.
  - Histori, Lot lama/berjalan, koreksi, dan Export histori: wajib memakai `withTrashed()` dengan urutan prioritas `orderByRaw('deleted_at IS NULL DESC')->orderBy('id', 'asc')` agar BOM aktif selalu diutamakan di atas BOM arsip.
- **Anti-Deadlock & Anti-N+1:** Kunci beberapa stok dengan `lockForUpdate()` wajib diurutkan `sort($ids, SORT_NUMERIC)` lebih dulu; koleksi `LotTracer` pada loop wajib menggunakan `LotTracer::preloadForCollection()`.

### D. Regression Test & Guardrail Wajib Setiap Perbaikan
- Setiap bug yang ditemukan saat audit atau uji lapangan wajib dikunci dengan tes baru di `tests/Feature/StabilizationRegressionTest.php` agar tidak pernah kambuh.
- Perubahan kode belum dianggap selesai sebelum seluruh checklist berikut lulus:
  1. `php artisan optimize:clear`
  2. `npm run build` (bila ada perubahan CSS/JS atau penambahan utility Tailwind di Blade)
  3. `php artisan test` lulus 100% (termasuk pemindaian statis Blade anti-`this.$el`, anti-`Function()`, anti-simbol dekoratif Dashboard, dan verifikasi `.bdg` Detail Stock).

---

## 3. Protokol Alur Kerja Revisi & Fitur Baru (Wajib Sebelum Coding)

1. **Baca File Terkini (Ingest / Source) Terlebih Dahulu:** Sebelum mengerjakan revisi, perbaikan bug, atau penambahan fitur, wajib membaca kondisi file saat ini (dari file lokal atau hasil GitIngest terbaru) untuk seluruh file yang akan diubah beserta file terkaitnya (`routes`, `Model`, `Controller`, `Service`, `Migration`, `View`, `CSS`, `Test`). Dilarang mengira-ngira nama kolom, method, route, atau struktur markup dari ingatan lama.
2. **Checkpoint `git push` Sebelum Ingest:** Jika revisi menggunakan GitIngest, pastikan perubahan lokal yang sudah lolos test telah di-`commit` dan `push` ke GitHub terlebih dahulu agar file ingest 100% mencerminkan kondisi terbaru dan tidak menimpa revisi sebelumnya.
3. **Audit Dampak Lintas Layer (Impact Checklist):** Sebelum menulis kode, petakan seluruh layer yang terpengaruh agar perubahan tidak pincang:
   - Perubahan skema database -> perbarui `Migration`, `Model` (`$fillable`, `$casts`, relasi), `Controller`, `View`, `ExportController`, `Seeder` uji, dan `Test`.
   - Perubahan filter atau kolom tampilan -> pastikan sinkron dengan `ExportController` (Excel & PDF).
   - Penambahan class CSS atau utility Tailwind baru di Blade -> wajib tutup dengan `npm run build`.
4. **Konfirmasi Desain & Aturan Bisnis yang Ambigu:** Jika ada perubahan logika hitung (mis. BOM, konversi satuan, status stok, hak akses) atau perubahan layout besar, diskusikan dan kunci pilihannya dulu sebelum menulis kode.
5. **Kirim File Utuh, Terstruktur per Batch, Tanpa Merusak Fitur Lain:** Saat menulis ulang file, pertahankan fungsi, route, dan endpoint lain yang tidak termasuk cakupan revisi agar tetap utuh; bagi pengiriman ke beberapa batch jika perubahan menyentuh banyak file besar supaya tidak terpotong.