# Aturan UI & Rekayasa DRC Stock Control (Navy Console)

Berlaku pada setiap pembuatan, perubahan, maupun audit kode PHP, Blade, CSS, dan Alpine.js di proyek DRC Stock Control.

---

## 0. Batasan Sistem (*System Scope*) & Peta Kesiapan Produksi

### Batasan Sistem (Keputusan Desain Inti — Jangan Disimpangkan)
- **Fokus Utama — Akurasi Stok & Kontrol Produksi PPIC:** Sistem ini dirancang untuk akurasi saldo stok gudang, kontrol WIP lantai produksi, dan pelacakan rantai kebutuhan material secara *real-time* (bukan modul Purchasing, Finance, atau ERP penuh).
- **Batasan PO & Goods Receipt (GR):** Parameter `qty_po` dan fitur `Import PO & WD` murni berfungsi sebagai dasar hitung standar stok harian (`Std Day 1 / 2 / 3`) dan ketahanan hari. Transaksi `Inbound` mencatat penerimaan fisik barang masuk ke saldo gudang, bukan *Goods Receipt* pemotong dokumen/nomor PO supplier.
- **Batasan Nomor Lot (Level 1 — Process WIP & Stock Control):** Nomor Lot melacak proses produksi aktif (`Material Out` -> `Production` / `Material Return` / `Form NG` -> `FINISH`) agar WIP di mesin dan saldo gudang akurat. Setelah hasil produksi masuk gudang, saldonya menyatu sebagai stok agregat per Part (mengikuti FIFO fisik di rak). Sistem **tidak** memaksakan *Full Lot-to-Lot Genealogy* lintas proses karena akan membebani operator lapangan mengetik/scan banyak nomor lot sumber dan justru menurunkan akurasi stok.

### Peta *Full-Stack Production Reality* (Skala Internal Pabrik — 1 Server/Subdomain + HP Scanner)
1. **Frontend & Rendering:** Blade + Alpine.js + Tailwind lokal (font lokal tanpa CDN eksternal), paginasi grafik & rentang waktu terkelola agar DOM tetap ringan saat data ribuan baris.
2. **APIs & Backend Logic:** Transaksi atomik (`DB::transaction` dengan retry deadlock), `lockForUpdate` urut ID, rumus BOM/kalkulator/07:00 tunggal, dan bebas N+1 / loop `O(N×M)`.
3. **Database & Storage:** MySQL dengan indeks performa & integritas skema, anti file yatim pada `storage/app/public/items/`, dan `DB::prohibitDestructiveCommands()` aktif di produksi.
4. **Auth, RBAC, & Permissions:** Isolasi ketat 4 role (`PPIC`, `STAFF_MATERIAL`, `STAFF_FG`, `STAFF_QC`), privasi `Qty PO`, dan auto-logout instan akun `INACTIVE`.
5. **Hosting & Subdomain Deployment:** Document Root mengarah ke `/public`, SSL/HTTPS aktif (wajib untuk kamera QR HP), `APP_TIMEZONE=Asia/Jakarta`, `QUEUE_CONNECTION=sync` untuk email reset sandi SMTP/Gmail, serta `TRUSTED_PROXIES` terkelola via `config/security.php`.
6. **Git & Version Control:** Pembaruan ditarik via Git (`git pull`) + `php artisan migrate --force` + `php artisan optimize`; aset Vite (`public/build`) di-build sebelum deploy bila server hosting tidak menyediakan Node.js.
7. **Security Headers & Input Hardening:** `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy: camera=(self)`, HSTS (khusus HTTPS produksi), validasi ketat MIME/ukuran upload, dan CSRF aktif.
8. **Rate Limiting:** Throttle terukur pada auth (`login`, `register`, reset password), AJAX `lookup`/`info`, mutasi transaksi `POST`, upload preview Excel, dan export laporan berat.
9. **Caching & Optimasi:** `config:cache`, `route:cache`, `view:cache`, cache ringan badge pending user; saldo stok **tidak** di-cache jangka panjang agar bebas risiko data stok basi (*stale stock*).
10. **Error Tracking & Logs:** Rotasi log `daily` (retensi 30 hari, `LOG_LEVEL=warning`), blok `catch (\Throwable)` dengan `Log::error` terstruktur (`user_id`, `error`), `APP_DEBUG=false`, dan halaman error kustom (`403`/`404`/`419`/`500`/`503`).
11. **Availability & Recovery:** Snapshot Master Bersih sebelum mulai transaksi lapangan, command backup database harian terkompresi (`app:backup-database`), serta cadangan berkala folder `storage/app/public/items/`.

---

## 1. Struktur & Komponen UI (Navy Console)

### Struktur Halaman
- Halaman desktop: `<x-app-layout>` + `<x-slot name="header"><x-page-header ...>`. Jangan membungkus isi dengan `py-6` atau `max-w-7xl`.
- Halaman HP scanner: `<x-scanner-layout>`. Auth: `<x-guest-layout>`.
- Menu sidebar hanya diubah di `config/plantline_menu.php`.
- Pesan sukses/error halaman: `<x-flash />`.

### Komponen Baku (`resources/css/app.css` — jangan ditulis ulang dengan utility)
`panel`, `panel-head`, `panel-title`, `panel-body`, `panel-foot`, `btn`, `btn-primary`, `btn-danger`, `btn-crit`, `btn-sm`, `btn-lg`, `btn-group`, `link-act`, `act-btn`, `lbl`, `hint`, `seg`, `tbl-wrap`, `tbl`, `num`, `empty`, `pill` (`pill-good/warn/crit/info/neu/empty`), `ty` (`ty-RM/FG/KOMPONEN/TRANSIT/FGK`), `count-chip`, `count-chip-sub`, `dlg`, `dlg-split`, `dlg-split-wide`, `dlg-side`, `dlg-main`, `dlg-k`, `dlg-list`, `opt-chips`, `sbar`, `rel`, `flow`, `fbar`, `tl-*`, `alert` (`alert-good/warn/crit/info`), `kpis`/`kpi`, `track`, `sumc`, `cons`, `plist`, `mono-tile`, `flow3`, `flow3-links`, `fcol`, `fh3`, `fmid`, `nodec`, `pnode`, `rr`, `trg`, `hasil`, `inp-calc`, `inp-calc-ic`, `calc-preview`, `calc-err`, `bom-grp-box`, `ptabs`, `ptab-n`, `bdg` (`bdg-neu/info/good/warn/crit`, `bdg-sm`), `dsw` (`dsw-mat/short/crit/wip/fg/komp/fg-emb/tgt`), `dvl`, `dbk`, `dtg`.

### Aturan Tampilan, Simetri, & Standar Bahasa Profesional Industri
- **Header aksi & `.btn-group`:** Dua atau lebih aksi bersebelahan di header halaman dibungkus `<span class="btn-group">`: aksi biasa di kiri, satu `btn-primary` di kanan. `.page-head` dan `page-header.blade.php` selalu `align-items: center`.
- **Simetri tombol, badge, & notifikasi:** Jangan menimpa `height`, `line-height`, atau `padding` vertikal pada `.btn`, `.count-chip`, `.pill`, `.ty`, `.bdg`, atau `.alert` menggunakan utility Tailwind di template. Badge `.ty`, `.bdg`, `.pill`, dan `.count-chip` memakai `padding: 0 7px` (`0 6px` untuk `.bdg-sm`) dengan `line-height: 1` agar teks tepat di tengah vertikal. Komponen `.alert` mengunci `line-height: 1.5` di `resources/css/app.css`.
- **Responsivitas Mobile / POV HP (`360px–430px`):**
  - Dilarang terjadi *horizontal overflow* di level halaman pada seluruh tampilan (Scanner HP, Portal, Kartu Item, Auth, maupun halaman Desktop saat dibuka di ponsel). Tabel lebar wajib *scroll* terisolasi di dalam `.tbl-wrap`.
  - `.page-head`, `.panel-head`, `.btn-group`, dan bar filter wajib turun baris (*wrap*) rapi pada layar sempit tanpa memotong tombol, input tanggal, atau dropdown.
  - Modal (`dlg` / `dlg-split`) di layar HP wajib tampil proporsional (1 kolom penuh, isi dapat di-*scroll* vertikal, tombol footer tidak terpotong).
  - Elemen interaktif di mode scanner (tombol kamera, input kalkulator, pilihan Lot, kartu riwayat, dan tombol aksi bawah) wajib nyaman ditekan satu tangan tanpa teks/badge bertumpuk.
  - Pita `.kpis`, tab `.ptabs`, dan grafik *Detail Stock* / *Total Sebaran Material* di layar kecil wajib tetap terbaca bersih tanpa label bertabrakan.
- **Bahasa profesional industri & anti-teks berlebih:**
  - Tampilan data dan form harus ringkas, tegas, dan langsung dipahami tanpa paragraf pengantar panjang bergaya penjelasan AI.
  - Gunakan istilah standar operasional industri/manufaktur (mis. *Terapkan Perubahan*, *Arsip*, *Posisi Stok 07:00*, *Pratinjau*, *Selisih*), bukan jargon teknis programmer (*commit*, *token*, *soft-deleted*, *snapshot*, *override*) pada teks layar pengguna.
  - Hindari penulisan tanda kurung berulang seperti `80 (2 Hr)` dalam satu baris; gunakan 2 baris lurus (baris atas Qty, baris bawah Hari).
  - Penjelasan tambahan hanya ditampilkan maksimal 1 baris singkat bila benar-benar krusial (mis. syarat format upload), selebihnya taruh di `title`/tooltip.
- **Kontrol berbasis ikon (anti-tombol teks bertele-tele):**
  - Jangan memakai tombol teks panjang untuk aksi buka/tutup atau navigasi sekunder seperti `Tutup Penjelasan`, `Tutup Informasi`, atau `Sembunyikan Daftar`.
  - Ganti dengan tombol ikon rapi (`act-btn` / `btn-sm`) memakai ikon `x`, `chevron-down`/`chevron-up`, `archive`, atau ikon aksi standar lainnya, dilengkapi atribut `title` dan `aria-label` yang jelas.
  - Perapian teks, responsivitas mobile, & tombol berbasis ikon **dilarang mengubah fungsi, route, nama field, maupun standar layout Navy Console**.
- **Penamaan tombol utama:** Portal scanner memakai teks `Scan` dengan ikon `scan`; tombol tambah form memakai awalan `Input ...` (`Input Item`, `Input BOM`, `Input Perusahaan`, `Input Proses`, `Input Adjustment`, `Input NG`, `Input Delay`).
- **Modal dua panel abu:** Form tambah/edit/input utama memakai `<div class="panel dlg w-full max-w-3xl">` berisi `dlg-split` dengan `dlg-side` (abu, pratinjau hidup) dan `dlg-main` (field), bebas scrollbar horizontal (`overflow-x: hidden`).
- **Modal Input BOM (`flow3`):** Material Input (`nodec inp` abu) ke Proses (`pnode`) ke Target Output (`nodec out`), dengan garis SVG yang digambar ulang melalui `drawLinks()`.
- **Dialog Nonaktifkan / Hapus Permanen:** Master Item dan Kelompok BOM memakai dialog dua panel abu (punya riwayat memakai `btn-primary` Nonaktifkan; belum punya riwayat memakai `btn-crit` Hapus Permanen; kiri `sumc` + `dlg-list`, kanan pesan + `cons`). Hapus lain (Perusahaan, Proses, Log Delay), Aktifkan Kembali, dan Tutup Lot memakai konfirmasi global `open-confirm`.
- **Pill tipe perusahaan:** `SUPPLIER` = `pill-info`, `INTERNAL` = `pill-warn`, `CUSTOMER` = `pill-good`.
- **Input kalkulator:** Field yang mendukung ekspresi `+`, `-`, `*`, `/` dibungkus `.inp-calc` dengan `<span class="inp-calc-ic"><x-icon name="calc" /></span>`, `.calc-preview`, dan `.calc-err`.
- **Indikator & Tipografi:** `.count-chip`, `.pill`, `.ty`, dan `.bdg` selalu huruf kapital (`uppercase`). Font utama dan angka memakai `Inter` dengan `tabular-nums`. Indikator jumlah pada tombol header memakai `.count-chip` (kotak tumpul), bukan lingkaran.
- **Badge persegi (panel Detail Stock & Total Sebaran Material):** Penanda perusahaan, `SHARED RM`, `SHARED`, dan status `KURANG n`/`CUKUP` memakai `.bdg` (persegi, `border-radius: var(--pill)`, tinggi dan tipografi seragam dengan `.ty`), bukan `.pill`. Jangan menimpa `height`/`padding` `.bdg` dengan utility Tailwind.
- **Tanpa simbol karakter dekoratif:** Dilarang memakai `→ ← › » • · ✓ ✗ ▲ ▼` sebagai ornamen di `dashboard.blade.php`, teks Alpine, atau tooltip. Gunakan ikon SVG, garis pemisah, atau jarak. Pengecualian: `—` di dalam teks `<option>`. Dijaga tes di `StabilizationRegressionTest`.
- **Grafik Detail Stock & Total Sebaran Material (Tab Stock Dashboard):**
  - **Detail Stock (`Per Item` & `Potensi`):** Mendukung switch `Live | 07:00`, filter `Semua | Kurang`, skala `Qty | Hari`, paginasi grafik (`8 / 12 / 20` item dengan auto-scale sumbu Y per halaman), serta export Excel & PDF bergrafik (`exports/pdf/detail-stock.blade.php`). Mode `Per Item` menampilkan real stock material (abu `#CBD5E1` atau merah muda `#FECDD3` + border `#E11D48` bila di bawah Target 2 Hari), `WIP` (`#F59E0B`), `Stock FG` (`#0B5CAD`), dan garis target `.dtg`. Mode `Potensi` menampilkan batang bertumpuk 3 lapis (`Stock FG` + `WIP` + kapasitas *bottleneck* material).
  - **Total Sebaran Material (`RM & KOMPONEN`):** Menampilkan 4 lapisan fisik (`Gudang Asal`, `WIP di Mesin`, `Terpasang di Komponen`, `Terpasang di FG`), kartu rincian 2 kolom termasuk `Rantai BOM` dengan penamaan gudang per proses pembuat & baris WIP *expandable* per No Lot, switch `Live | 07:00`, filter `Semua | Kurang`, skala `Qty | Hari`, paginasi (`10 / 15 / 25`), serta export Excel 2-sheet & PDF bergrafik (`exports/pdf/material-distribution.blade.php`).
  - **Salin Ringkasan Pagi 07:00 (WhatsApp):** Tombol `Salin WA 07:00` di header Dashboard dan `Salin WA` di panel Prioritas Stock menyalin ringkasan berformat WhatsApp sesuai filter aktif dengan mekanisme `navigator.clipboard`, *fallback* `execCommand`, dan kotak teks manual.
  - **Anti-bug segmen grafik Alpine:** Dilarang menggabungkan `x-show` dengan `:style="'...'"` (format string) pada segmen batang grafik karena evaluasi `:style` akan menimpa `display: none`. Wajib gunakan `<template x-if="...">` atau array segmen yang hanya berisi nilai `> 0`.
  - **Legenda & estetika kanvas:** Tanpa kotak legenda abu; garis target legenda `.dsw-tgt` selebar `28px` agar terbaca jelas sebagai garis putus-putus. Garis bantu solid tipis (`border-slate-100`). Header panel (filter sampai Excel/PDF) wajib sinkron dengan `ExportController`.
- **Dashboard & Grafik Delay:** Bagian besar dibagi tab `.ptabs` memakai `x-show` (bukan `x-if`) dengan hash URL. KPI selalu satu pita `.kpis` di luar tab. Grafik batang bulanan memakai satu ramp warna biru (`monthColor`), angka di atas batang memakai `text-slate-700`, dan pengelompokan bulan lintas tahun wajib memakai kunci `YYYY-MM` (`month_key`).
- **Nomor Lot Material Out:** Prefix 4 karakter (`[YY][A–L][Kode Proses]`) dikunci otomatis berdasarkan waktu server dan proses BOM baik di UI scanner maupun validasi backend `MaterialOutController::store()`; koreksi `verifyBatch` untuk Lot bulan sebelumnya tetap diizinkan.
- **Lot Tracer:** Istilah umur lot diseragamkan menjadi **Durasi** (`Durasi: n Hr`, filter `Semua Durasi`, kolom Excel `Durasi (Hr)`). Penutupan lot (satuan maupun `Tutup Massal` 2 tab) wajib mencatat `finished_at` dan `finished_by` (`Ditutup Oleh`); lot `0%` belum produksi diblokir dari tutup massal.
- **Stock Adjustment & Akurasi STO:** Rumus akurasi terpusat di `StockAdjustment::calculateAccuracyPct()` (khusus kategori `STOCK OPNAME`, selisih `0` diizinkan tersimpan sebagai akurasi `100%`, non-STO bernilai `-`). Kolom akurasi tampil sebagai angka polos tanpa badge; chip `RATA STO`, filter `Akurasi < (%)`, dan pengurutan (`Terbaru`, `Akurasi Terendah`, `Akurasi Tertinggi`) wajib sinkron ke Export Excel & PDF. Form input wajib membawa `expected_qty_system` untuk mencegah bentrok saldo antar-transaksi bersamaan.
- **Foto Visual Part & Cetak Label QR (`qr-print.blade.php`):**
  - Foto part dikompres otomatis maksimal sisi 600px (JPEG 75%) di `storage/app/public/items/` dan wajib dibersihkan saat ganti foto atau hapus permanen item.
  - Bingkai foto pada Label Rak (`STORE ...` 98×50 mm) wajib dikunci tinggi & lebarnya (`object-fit: contain`) agar tidak merusak posisi `QTY / BOX`.
  - Tabel cetak Product Label (98×60 mm) & Material Label (98×80 mm) wajib memakai `border-collapse: separate; border-spacing: 0` dengan ketebalan `1pt` dan latar sel header transparan agar kebal bug hilangnya garis cetak Skia Chromium. Grup cetak 6 cm vs 8 cm otomatis dipisah halaman saat print A4 Portrait.
  - QR dirender memakai `<img :src="data:image/svg+xml,...">` ter-cache (1 node DOM per QR, ringan saat Print Preview) mengarah ke URL permanen `/item-card/{id}`.

---

## 2. Aturan Wajib Minimalisir Bug & Standar Produksi (Engineering Guardrails)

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

### C. Validasi Lintas Modul, RBAC 4 Role, & Sadar `SoftDeletes`
- **Matriks RBAC 4 Role:**
  - `PPIC`: Akses penuh desktop, koreksi (`verifyBatch`), Master Data, Manajemen User, Stock Adjustment, Delay Delivery, Cetak QR, Import PO & WD, Export Excel/PDF, dan seluruh modul Portal Scanner.
  - `STAFF_MATERIAL`: Khusus mode scanner (`?mode=scanner`) untuk `Cek Info Stok`, `Inbound`, `Material Out`, `Material Return`, dan `Return to Supplier`.
  - `STAFF_FG`: Khusus mode scanner (`?mode=scanner`) untuk `Cek Info Stok`, `Production`, dan `Delivery`.
  - `STAFF_QC`: Khusus mode scanner (`?mode=scanner`) untuk `Cek Info Stok` dan `Form NG`.
  - Privasi data: Parameter `Qty PO` dan tombol cetak QR wajib tersembunyi dari seluruh role non-PPIC.
- Setiap aturan master (tipe item, tipe perusahaan, stok minimum, status Lot) wajib diverifikasi simetris sepanjang rantai: **Master (`index`/`store`/`update`) -> `lookup()` -> `store()` -> `verifyBatch()` -> `Export`**.
- **Aturan `SoftDeletes` (`Item` & `Bom`):**
  - Transaksi baru (`store`, `lookup`, dropdown aktif, refresh `InventoryStock`): wajib hanya menerima item & BOM aktif (`whereNull('deleted_at')`), termasuk memeriksa seluruh saudara output (`MO-`/`CB-`) dan komponen pendamping.
  - Histori, Lot lama/berjalan, koreksi, dan Export histori: wajib memakai `withTrashed()` dengan urutan prioritas `orderByRaw('deleted_at IS NULL DESC')->orderBy('id', 'asc')` agar BOM aktif selalu diutamakan di atas BOM arsip.
- **Anti-Deadlock & Anti-N+1:** Kunci beberapa stok dengan `lockForUpdate()` wajib diurutkan `sort($ids, SORT_NUMERIC)` lebih dulu; transaksi mutasi stok memakai `DB::transaction(..., 3)`; koleksi `LotTracer` pada loop wajib menggunakan `LotTracer::preloadForCollection()`.

### D. Keamanan, Rate Limiting, Storage, & Logging Produksi
- **Keamanan Input & Output:** Validasi ketat semua input (termasuk MIME & ukuran upload Excel/foto), hindari `{!! !!}` pada data mentah user, pastikan proteksi CSRF aktif di semua form mutasi, dan auto-logout instan berlaku untuk akun berstatus `INACTIVE`.
- **Rate Limiting:** Endpoint auth (`login`, `register`, lupa password, kirim tautan reset), AJAX `lookup`/`info`, mutasi transaksi `POST`, upload preview Excel, dan export laporan berat wajib memiliki batas *throttle* yang wajar agar tahan *brute-force* dan spam klik tanpa mengganggu kecepatan kerja operator.
- **Kebersihan Storage:** Setiap kegagalan transaksi setelah unggah file wajib menghapus file yang terlanjur disimpan (anti file yatim di `storage/app/public/items` dan file sementara upload).
- **Error Tracking & Logging:** Blok `catch (\Throwable)` pada operasi kritis (`store`, `verifyBatch`, `commit`) wajib mencatat `Log::error` dengan konteks terstruktur (`user_id`, `error`) tanpa membocorkan *stack trace* mentah ke layar; produksi menggunakan channel log `daily` dan halaman error kustom (`403`, `404`, `419`, `500`, `503`).

### E. Checklist Pra-Go-Live & Pemulihan Data (Backup/Recovery)
- **Lingkungan Produksi:** `APP_ENV=production`, `APP_DEBUG=false`, `APP_TIMEZONE=Asia/Jakarta`, `QUEUE_CONNECTION=sync`, `SESSION_LIFETIME=480`, `SESSION_SECURE_COOKIE=true`, `APP_URL` domain permanen pabrik dengan HTTPS/SSL aktif (wajib untuk izin kamera scanner HP), jalankan `php artisan storage:link` dan `php artisan optimize`.
- **Migrasi Aman:** Gunakan `php artisan migrate --force` untuk setiap pembaruan skema; `DB::prohibitDestructiveCommands()` memblokir `migrate:fresh`/`db:wipe` pada lingkungan produksi.
- **Backup & Recovery:** Buat **Snapshot Master Bersih** (`.sql` berisi `users`, `companies`, `processes`, `items`, `boms`) tepat sebelum mulai transaksi lapangan agar ID permanen stiker QR terjaga. Jalankan backup harian via `php artisan app:backup-database` (terkompresi `.sql.gz`) bersama folder `storage/app/public/items/`.

### F. Regression Test & Guardrail Wajib Setiap Perbaikan
- Setiap bug yang ditemukan saat audit atau uji lapangan wajib dikunci dengan tes baru di `tests/Feature/StabilizationRegressionTest.php` agar tidak pernah kambuh.
- Perubahan kode belum dianggap selesai sebelum seluruh checklist berikut lulus:
  1. `php artisan optimize:clear`
  2. `npm run build` (bila ada perubahan CSS/JS atau penambahan utility Tailwind di Blade)
  3. `php artisan test` lulus 100% (termasuk pemindaian statis Blade anti-`this.$el`, anti-`Function()`, anti-simbol dekoratif Dashboard, anti-`x-show`+`:style` grafik, dan verifikasi `.bdg` Detail Stock).

---

## 3. Protokol Alur Kerja Revisi & Fitur Baru (Wajib Sebelum Coding)

1. **Baca File Terkini (Ingest / Source) Terlebih Dahulu:** Sebelum mengerjakan revisi, perbaikan bug, atau penambahan fitur, wajib membaca kondisi file saat ini (dari file lokal atau hasil GitIngest terbaru) untuk seluruh file yang akan diubah beserta file terkaitnya (`routes`, `Model`, `Controller`, `Service`, `Migration`, `View`, `CSS`, `Test`). Dilarang mengira-ngira nama kolom, method, route, atau struktur markup dari ingatan lama.
2. **Checkpoint `git push` Sebelum Ingest:** Jika revisi menggunakan GitIngest, pastikan perubahan lokal yang sudah lolos test telah di-`commit` dan `push` ke GitHub terlebih dahulu agar file ingest 100% mencerminkan kondisi terbaru dan tidak menimpa revisi sebelumnya.
3. **Audit Dampak Lintas Layer (Impact Checklist):** Sebelum menulis kode, petakan seluruh layer yang terpengaruh agar perubahan tidak pincang:
   - Perubahan skema database -> perbarui `Migration`, `Model` (`$fillable`, `$casts`, relasi), `Controller`, `View`, `ExportController`, `Seeder` uji, dan `Test`.
   - Perubahan filter atau kolom tampilan -> pastikan sinkron dengan `ExportController` (Excel & PDF).
   - Penambahan class CSS atau utility Tailwind baru di Blade -> wajib tutup dengan `npm run build`.
4. **Konfirmasi Desain & Aturan Bisnis yang Ambigu:** Jika ada perubahan logika hitung (mis. BOM, konversi satuan, status stok, hak akses) atau perubahan layout besar, diskusikan dan kunci pilihannya dulu sebelum menulis kode.
5. **WAJIB Kirim File Utuh 100% (Dilarang Potongan / Find & Replace):**
   - **Tanpa Pengecualian:** Setiap file yang diubah (meskipun hanya 1 baris) **WAJIB dikirim ulang secara utuh dari baris pertama sampai baris terakhir** agar pengguna cukup *Select All -> Paste* tanpa risiko salah tempel atau kode terpotong.
   - **Dilarang Keras:** Jangan pernah mengirim instruksi potongan parsial seperti *"Ubah baris X menjadi Y"*, *"Bagian A / Bagian B"*, *diff*, atau placeholder seperti `// ... kode lama tetap ...`.
   - **Manajemen Batch:** Pertahankan seluruh fungsi, route, dan endpoint lain yang tidak termasuk cakupan revisi agar tetap utuh. Jika total file utuh dalam satu respons berisiko terlalu panjang/terpotong, wajib pecah pengiriman ke beberapa batch lebih kecil (mis. 2–4 file utuh per batch), **bukan** meringkas isi file menjadi potongan.
6. **Aturan Pemecahan & Format Plain Text GitIngest (Anti-Terpotong & Siap Copy-Paste):**
   - **Pecah Paket Ingest:** Jangan menggabungkan terlalu banyak file dalam satu kali GitIngest. Batasi maksimal **15–20 file** per paket (atau bagi menjadi Paket 1, Paket 2, dst.), serta pisahkan file berukuran besar (`resources/css/app.css`, `dashboard.blade.php`, `StabilizationRegressionTest.php`) agar isi lampiran tidak pernah terpotong di tengah jalan.
   - **Wajib Format Plain Text Siap Tempel:** Setiap kali meminta file proyek (baik paket awal maupun file susulan meskipun hanya 1–3 file), daftar path wajib diberikan langsung dalam blok kode *plain text* (dipisah koma sesuai format kolom *Include* GitIngest) agar pengguna tinggal *copy-paste* tanpa mengetik ulang dari paragraf teks.

---

## 4. Prompt Standar Audit Menyeluruh (Full-Stack Production & UX Audit)

Gunakan protokol berikut setiap kali melakukan audit menyeluruh per gelombang batch pada DRC Stock Control (mengacu pada seluruh aturan di Bagian 0–3). Jangan menebak isi file yang belum dibaca dan jangan langsung mengubah kode sebelum daftar temuan disepakati.

### Prinsip Audit
1. **Berbasis Bukti Kode Aktual:** Setiap temuan wajib mencantumkan nama file, baris/method terkait, dan dampak nyatanya pada operasional pabrik.
2. **Rapikan Tanpa Ubah Fungsi:** Perbaikan tampilan, responsivitas mobile, simetri, bahasa, dan tombol ikon tidak boleh mengubah fungsi, route, nama field input, kontrak Export, maupun karakter desain Navy Console yang sudah ada.
3. **Standar Profesional Industri:** Sesuaikan bahasa layar dengan standar operasional manufaktur yang ringkas dan jelas; pangkas penjelasan bertele-tele bergaya AI dan ganti tombol teks buka/tutup dengan ikon rapi ber-tooltip.
4. **Skala Realistis:** Fokus pada keandalan aplikasi internal pabrik (Laravel + MySQL + 1 server/subdomain + HP scanner).

### 9 Dimensi Pemeriksaan Wajib
1. **APIs & Logika Bisnis (Backend):** Transaksi atomik (`DB::transaction`, `lockForUpdate` urut ID), anti stok minus, konsistensi rumus BOM/kalkulator/akumulasi/akurasi STO, aturan `SoftDeletes`, dan sinkronisasi filter layar vs `ExportController`.
2. **Auth, RBAC (4 Role), & Keamanan:** Isolasi akses `PPIC`, `STAFF_MATERIAL`, `STAFF_FG`, `STAFF_QC` di semua route/AJAX/export/print; privasi `Qty PO`; validasi input & file upload (MIME/ukuran/ekstensi); anti XSS (`{!! !!}`), SQLi, CSRF, mass-assignment, dan IDOR.
3. **Rate Limiting:** Kecukupan throttle pada login, register, lupa password, kirim link reset, AJAX `lookup`/`info`, mutasi transaksi, upload preview Excel, dan export berat.
4. **Database, Storage, & Performa:** Deteksi query N+1, query berulang dalam 1 request, kelengkapan indeks DB, anti file yatim di `storage`, efisiensi render Alpine/DOM (anti-lag), serta ketergantungan aset eksternal (font/CDN).
5. **Error Tracking & Logs:** Blok `try/catch` yang aman (tidak membocorkan error mentah ke user), pencatatan `Log::error` terstruktur, konfigurasi rotasi log `daily`, serta konsistensi halaman error kustom (`403`/`404`/`419`/`500`/`503`).
6. **Frontend Desktop & Simetri Navy Console:** Kepatuhan terhadap class baku `resources/css/app.css`, simetri filter bar/tombol/badge/tabel, bebas simbol dekoratif terlarang, dan bebas scrollbar horizontal di modal.
7. **Responsivitas Mobile / POV HP (`360px–430px`):** Periksa tampilan pada layar ponsel untuk seluruh halaman (Desktop yang diakses lewat HP, Dashboard, Modal, Auth, Portal Scanner, Kartu Item, dan seluruh halaman Scanner transaksi) — pastikan bebas *overflow* horizontal, tombol & filter tidak terpotong/bertumpuk, tabel *scroll* bersih di `.tbl-wrap`, modal muat vertikal, dan kontrol nyaman disentuh di lapangan.
8. **Copywriting & Ergonomi Kontrol:** Identifikasi halaman/modal yang terlalu ramai teks, penjelasan panjang, istilah programmer, atau tombol teks buka/tutup (seperti `Tutup Penjelasan` / `Sembunyikan Daftar`) yang lebih profesional bila diganti ikon dengan `title`/`aria-label`. Sertakan perbandingan ringkas `Sebelum -> Sesudah`.
9. **Kesiapan Deployment & Recovery:** Evaluasi `.env.example`, `config/*`, `session`, `filesystems`, `database`, `logging`, backup otomatis, dan cakupan automated test (`tests/Feature/*`).

### Format Output Audit Wajib
Kelompokkan temuan ke dalam 4 prioritas:
- **[KRITIS — Wajib Perbaiki]:** Bug logika/stok, celah keamanan/RBAC, potensi data korup, atau error fatal.
- **[PENTING — Stabilitas & Performa]:** Query N+1, missing rate limit, potensi lag, file yatim, atau error handling kurang rapi.
- **[UI, MOBILE POV, & COPYWRITING — Rapikan Tanpa Ubah Fungsi]:** Tampilan HP berantakan/overflow, teks bertele-tele/bergaya AI, tombol teks yang lebih pas jadi ikon, atau tata letak kurang simetris (wajib sertakan `Sebelum -> Sesudah`).
- **[PRA-GO-LIVE CHECKLIST]:** Item konfigurasi server/`.env`/backup yang cukup diterapkan saat deployment.

Akhiri setiap gelombang audit dengan ringkasan file yang telah diperiksa dan daftar usulan perubahan, lalu tunggu persetujuan sebelum menulis batch perbaikan.