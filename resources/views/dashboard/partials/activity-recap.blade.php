<div x-data="dashboardActivityRecap(
        {{ Js::from($activityModules) }},
        {{ Js::from($activityYears) }},
        {{ Js::from($allCompaniesList) }},
        {{ Js::from(route('dashboard.activity_recap')) }},
        {{ Js::from(route('exports.activity_recap')) }}
     )"
     @activity-recap-open.window="onTabActivated()"
     class="space-y-[18px]">

    {{-- PANEL FILTER & RINGKASAN TAHUNAN --}}
    <section class="panel">
        <div class="panel-head" style="position: static;">
            <div class="panel-title">
                <span>Rekap Aktivitas</span>
                <span class="count-chip" x-show="loaded" x-cloak>
                    <span x-text="formatInt(yearSummary.scans)"></span>
                    <span>SCAN</span>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <select x-ref="recapModuleSelect" x-model="fModule" @change="onModuleChange()"
                        class="h-8 text-xs py-0 pl-2 pr-7 w-full sm:w-auto max-w-full min-w-0"
                        title="Pilih Modul Transaksi">
                    <template x-for="m in modules" :key="'mod-' + m.key">
                        <option :value="m.key"
                                :selected="m.key === fModule"
                                x-text="m.label"></option>
                    </template>
                </select>

                <select x-ref="recapYearSelect" x-model="fYear" @change="onYearChange()"
                        class="h-8 text-xs py-0 pl-2 pr-7 w-full sm:w-auto max-w-full min-w-0"
                        title="Pilih Tahun">
                    <template x-for="yr in availableYears" :key="'yr-' + yr">
                        <option :value="String(yr)"
                                :selected="String(yr) === String(fYear)"
                                x-text="'Tahun ' + yr"></option>
                    </template>
                </select>

                <select x-ref="recapCompanySelect" x-model="fCompany" @change="onFilterChange()"
                        class="h-8 text-xs py-0 pl-2 pr-7 w-full sm:w-auto max-w-full min-w-0"
                        title="Filter Perusahaan">
                    <option value="">Semua Perusahaan</option>
                    <template x-for="c in filteredCompanies" :key="'rc-' + c.id">
                        <option :value="String(c.id)"
                                :selected="String(c.id) === String(fCompany)"
                                x-text="c.code + ' — ' + c.name"></option>
                    </template>
                </select>

                <input type="text"
                       x-model="q"
                       @input="onSearchInput()"
                       @keydown.enter.prevent="fetchRecap()"
                       placeholder="Cari Part No / Part Name..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <button type="button"
                        x-show="hasActiveFilter" x-cloak
                        @click="resetAll()"
                        class="btn btn-sm">
                    Reset
                </button>

                <button type="button"
                        class="btn btn-sm btn-primary"
                        @click="exportExcel()"
                        title="Export Excel 3 Sheet (Bulanan, Mingguan & Harian, Detail Scan) sesuai filter aktif">
                    <x-icon name="download" />
                    <span>Excel</span>
                </button>
            </div>
        </div>

        <div class="panel-body space-y-3">
            {{-- BAR PEMILIH SATUAN UOM (HANYA TAMPIL OTOMATIS JIKA DATA BERISI >1 SATUAN) --}}
            <div class="flex flex-wrap items-center justify-between gap-2"
                 x-show="meta.available_uoms && meta.available_uoms.length > 1" x-cloak>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="font-semibold text-slate-600">Satuan:</span>
                    <span class="btn-group" role="group" aria-label="Filter satuan UOM">
                        <button type="button" class="btn btn-sm"
                                :class="fUom === '' ? 'btn-primary' : ''"
                                @click="selectUom('')">
                            <span>Semua (Scan)</span>
                        </button>
                        <template x-for="u in meta.available_uoms" :key="'uom-' + u">
                            <button type="button" class="btn btn-sm"
                                    :class="fUom === u ? 'btn-primary' : ''"
                                    @click="selectUom(u)">
                                <span x-text="u"></span>
                            </button>
                        </template>
                    </span>
                </div>
                <span class="text-xs text-slate-500" x-show="meta.is_mixed_uom">
                    Satuan campuran ditampilkan berdasarkan jumlah transaksi scan.
                </span>
            </div>

            {{-- ALERT ERROR AJAX --}}
            <div x-show="errorMsg !== ''" x-cloak class="alert alert-crit text-xs" role="alert">
                <x-icon name="alert" />
                <span x-text="errorMsg"></span>
            </div>

            {{-- RINGKASAN TAHUN TERPILIH --}}
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
                <div class="rounded border border-slate-200 bg-slate-50 px-3 py-2.5">
                    <div class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Total Transaksi</div>
                    <div class="num text-lg font-bold text-slate-900 mt-0.5">
                        <span x-text="formatInt(yearSummary.scans)"></span>
                        <span class="text-xs font-medium text-slate-500">scan</span>
                    </div>
                </div>

                <div class="rounded border border-slate-200 bg-slate-50 px-3 py-2.5">
                    <div class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500"
                         x-text="meta.is_mixed_uom ? 'Rincian per Satuan' : (meta.metric_unit ? ('Total Qty (' + meta.metric_unit + ')') : 'Total Qty')"></div>
                    <template x-if="!meta.is_mixed_uom">
                        <div class="num text-lg font-bold text-accent mt-0.5">
                            <span x-text="formatQty(yearSummary.qty)"></span>
                            <span class="text-xs font-medium text-slate-500" x-show="meta.metric_unit" x-text="meta.metric_unit"></span>
                        </div>
                    </template>
                    <template x-if="meta.is_mixed_uom">
                        <div class="num text-xs font-bold text-accent mt-1 leading-snug"
                             x-text="yearSummary.uom_summary_text || '-'"></div>
                    </template>
                </div>

                <div class="rounded border border-slate-200 bg-slate-50 px-3 py-2.5">
                    <div class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Part Terlibat</div>
                    <div class="num text-lg font-bold text-slate-900 mt-0.5">
                        <span x-text="formatInt(yearSummary.unique_parts)"></span>
                        <span class="text-xs font-medium text-slate-500">part</span>
                    </div>
                </div>

                <div class="rounded border border-slate-200 bg-slate-50 px-3 py-2.5">
                    <div class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">Bulan Aktif</div>
                    <div class="num text-lg font-bold text-slate-900 mt-0.5">
                        <span x-text="formatInt(yearSummary.active_months)"></span>
                        <span class="text-xs font-medium text-slate-500">/ 12 bln</span>
                    </div>
                </div>
            </div>

            {{-- TINGKAT 1: GRAFIK BULANAN (JANUARI - DESEMBER, SKALA 160PX PRESISI) --}}
            <div class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="font-semibold text-slate-700">
                        <span x-text="(meta.module_label || 'Production') + ' Tahun ' + fYear"></span>
                        <span class="text-slate-400 font-normal ml-1.5">Klik batang bulan untuk membuka rincian mingguan</span>
                    </div>
                    <span class="text-xs text-slate-500" x-show="loading" x-cloak>Memuat data...</span>
                </div>

                <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto">
                    <div class="min-w-[660px]">
                        <div class="relative border-b border-l border-slate-300 ml-16 mr-2 flex items-end justify-around gap-2 px-3 pt-6"
                             style="height: 215px;">
                            <template x-for="tk in monthAxis.ticks" :key="'mtk-' + tk.value">
                                <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                     :style="'bottom:' + Math.round(tk.ratio * 160) + 'px'">
                                    <span class="num text-[10.5px] text-slate-400 absolute -left-16 -top-2 w-14 text-right whitespace-nowrap"
                                          x-text="formatNiceAxisNumber(tk.value)"></span>
                                </div>
                            </template>
                            <span class="num text-[10.5px] text-slate-400 absolute -left-16 -bottom-2 w-14 text-right">0</span>

                            <template x-for="m in months" :key="'mbar-' + m.month">
                                <button type="button"
                                        @click="selectMonth(m.month)"
                                        class="relative flex flex-col items-center justify-end flex-1 rounded-t transition-colors focus:outline-none"
                                        :class="selectedMonth === m.month ? 'bg-blue-50/70' : 'hover:bg-slate-50'"
                                        style="height: 185px; min-width: 44px; padding: 0 3px;"
                                        :title="monthTooltip(m)">
                                    <div class="relative flex flex-col items-center justify-end w-full" style="height: 185px;">
                                        <span class="num text-[11px] font-semibold mb-1 whitespace-nowrap"
                                              :class="selectedMonth === m.month ? 'text-accent' : (m.plot_val > 0 ? 'text-slate-700' : 'text-slate-400')"
                                              x-text="formatQty(m.plot_val)"></span>

                                        <template x-if="m.plot_val > 0">
                                            <div class="w-8 rounded-t-[2px] transition-all duration-200"
                                                 :style="'height:' + Math.max(4, barPx(m.plot_val, monthAxis.max, 160)) + 'px; background:' + monthBarBg(m.month) + ';'"></div>
                                        </template>
                                        <template x-if="m.plot_val <= 0">
                                            <div class="w-8" style="height: 2px; background: #CBD5E1;"></div>
                                        </template>
                                    </div>
                                </button>
                            </template>
                        </div>

                        <div class="ml-16 mr-2 flex items-start justify-around gap-2 px-3 pt-2">
                            <template x-for="m in months" :key="'mlbl-' + m.month">
                                <button type="button"
                                        @click="selectMonth(m.month)"
                                        class="flex-1 text-center cursor-pointer rounded py-0.5 transition-colors"
                                        :class="selectedMonth === m.month ? 'bg-blue-50 text-accent font-bold' : 'text-slate-600 hover:text-slate-900'"
                                        style="min-width: 44px;">
                                    <div class="text-xs font-semibold" x-text="m.short"></div>
                                    <div class="num text-[10px] text-slate-400" x-text="m.scans + 'x'"></div>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- TINGKAT 2: GRAFIK MINGGUAN (MUNCUL SAAT BULAN DIPILIH, SKALA 140PX PRESISI) --}}
    <section class="panel" x-show="selectedMonth !== null" x-cloak>
        <div class="panel-head" style="position: static;">
            <div class="panel-title">
                <span x-text="'Rincian Mingguan - ' + (selectedMonthObj ? (selectedMonthObj.full + ' ' + fYear) : '')"></span>
                <span class="count-chip" x-show="selectedMonthObj">
                    <span x-text="selectedMonthObj ? formatInt(selectedMonthObj.scans) : 0"></span>
                    <span>SCAN</span>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button"
                        class="btn btn-sm"
                        :class="selectedWeek === 'all' ? 'btn-primary' : ''"
                        @click="selectAllDaysInMonth()">
                    <span>Semua Hari</span>
                </button>
                <button type="button"
                        class="act-btn"
                        @click="clearMonth()"
                        title="Tutup rincian bulanan"
                        aria-label="Tutup rincian bulanan">
                    <x-icon name="x" />
                </button>
            </div>
        </div>

        <div class="panel-body space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <div>
                    <span class="font-semibold text-slate-800"
                          x-text="meta.is_mixed_uom ? ('Rincian: ' + (selectedMonthObj?.uom_summary_text || '-')) : ('Total: ' + formatQty(selectedMonthObj?.qty || 0) + (meta.metric_unit ? (' ' + meta.metric_unit) : ''))"></span>
                    <span class="text-slate-400 ml-2">Klik minggu untuk melihat grafik harian</span>
                </div>
                <span class="text-[11px] text-slate-500">Pembagian blok tanggal tetap (1-7, 8-14, 15-21, 22-28, 29-31)</span>
            </div>

            <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto">
                <div class="min-w-[460px]">
                    <div class="relative border-b border-l border-slate-300 ml-16 mr-2 flex items-end justify-around gap-4 px-4 pt-6"
                         style="height: 195px;">
                        <template x-for="tk in weekAxis.ticks" :key="'wtk-' + tk.value">
                            <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                 :style="'bottom:' + Math.round(tk.ratio * 140) + 'px'">
                                <span class="num text-[10.5px] text-slate-400 absolute -left-16 -top-2 w-14 text-right whitespace-nowrap"
                                      x-text="formatNiceAxisNumber(tk.value)"></span>
                            </div>
                        </template>
                        <span class="num text-[10.5px] text-slate-400 absolute -left-16 -bottom-2 w-14 text-right">0</span>

                        <template x-for="w in weeks" :key="'wbar-' + w.week">
                            <button type="button"
                                    @click="selectWeek(w.week)"
                                    class="relative flex flex-col items-center justify-end flex-1 rounded-t transition-colors focus:outline-none"
                                    :class="selectedWeek === w.week ? 'bg-blue-50/70' : 'hover:bg-slate-50'"
                                    style="height: 165px; min-width: 72px; max-width: 140px; padding: 0 6px;"
                                    :title="weekTooltip(w)">
                                <div class="relative flex flex-col items-center justify-end w-full" style="height: 165px;">
                                    <span class="num text-[11px] font-semibold mb-1 whitespace-nowrap"
                                          :class="selectedWeek === w.week ? 'text-accent' : (w.plot_val > 0 ? 'text-slate-700' : 'text-slate-400')"
                                          x-text="formatQty(w.plot_val)"></span>

                                    <template x-if="w.plot_val > 0">
                                        <div class="w-11 rounded-t-[2px] transition-all duration-200"
                                             :style="'height:' + Math.max(4, barPx(w.plot_val, weekAxis.max, 140)) + 'px; background:' + weekBarBg(w.week) + ';'"></div>
                                    </template>
                                    <template x-if="w.plot_val <= 0">
                                        <div class="w-11" style="height: 2px; background: #CBD5E1;"></div>
                                    </template>
                                </div>
                            </button>
                        </template>
                    </div>

                    <div class="ml-16 mr-2 flex items-start justify-around gap-4 px-4 pt-2">
                        <template x-for="w in weeks" :key="'wlbl-' + w.week">
                            <button type="button"
                                    @click="selectWeek(w.week)"
                                    class="flex-1 text-center cursor-pointer rounded py-1 transition-colors"
                                    :class="selectedWeek === w.week ? 'bg-blue-50 text-accent font-bold' : 'text-slate-600 hover:text-slate-900'"
                                    style="min-width: 72px; max-width: 140px;">
                                <div class="text-xs font-semibold" x-text="w.label"></div>
                                <div class="num text-[10.5px] text-slate-500" x-text="w.range_label"></div>
                                <div class="num text-[10px] text-slate-400" x-text="w.scans + ' scan'"></div>
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- TINGKAT 3: GRAFIK HARIAN (MUNCUL SAAT MINGGU ATAU SEMUA HARI DIPILIH, SKALA 140PX PRESISI) --}}
    <section class="panel" x-show="selectedMonth !== null && selectedWeek !== null" x-cloak>
        <div class="panel-head" style="position: static;">
            <div class="panel-title">
                <span x-text="dailyPanelTitle"></span>
                <span class="count-chip">
                    <span x-text="visibleDaysSummary.scans"></span>
                    <span>SCAN</span>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button"
                        class="act-btn"
                        @click="clearWeek()"
                        title="Tutup rincian harian"
                        aria-label="Tutup rincian harian">
                    <x-icon name="x" />
                </button>
            </div>
        </div>

        <div class="panel-body space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span class="text-slate-500">Klik tanggal untuk membuka tabel detail data scan</span>
                <span class="num font-semibold text-slate-800"
                      x-show="!meta.is_mixed_uom"
                      x-text="'Subtotal: ' + formatQty(visibleDaysSummary.qty) + (meta.metric_unit ? (' ' + meta.metric_unit) : '')"></span>
            </div>

            <div class="border border-slate-200 rounded bg-white p-4 overflow-x-auto">
                <div :style="'min-width:' + Math.max(460, visibleDays.length * 44) + 'px;'">
                    <div class="relative border-b border-l border-slate-300 ml-16 mr-2 flex items-end justify-around gap-1.5 px-3 pt-6"
                         style="height: 195px;">
                        <template x-for="tk in dayAxis.ticks" :key="'dtk-' + tk.value">
                            <div class="absolute left-0 right-0 border-t border-slate-100 pointer-events-none"
                                 :style="'bottom:' + Math.round(tk.ratio * 140) + 'px'">
                                <span class="num text-[10.5px] text-slate-400 absolute -left-16 -top-2 w-14 text-right whitespace-nowrap"
                                      x-text="formatNiceAxisNumber(tk.value)"></span>
                            </div>
                        </template>
                        <span class="num text-[10.5px] text-slate-400 absolute -left-16 -bottom-2 w-14 text-right">0</span>

                        <template x-for="d in visibleDays" :key="'dbar-' + d.date">
                            <button type="button"
                                    @click="selectDate(d.date)"
                                    class="relative flex flex-col items-center justify-end flex-1 rounded-t transition-colors focus:outline-none"
                                    :class="selectedDate === d.date ? 'bg-blue-50/70' : 'hover:bg-slate-50'"
                                    style="height: 165px; min-width: 34px; padding: 0 2px;"
                                    :title="dayTooltip(d)">
                                <div class="relative flex flex-col items-center justify-end w-full" style="height: 165px;">
                                    <span class="num text-[10.5px] font-semibold mb-1 whitespace-nowrap"
                                          :class="selectedDate === d.date ? 'text-accent' : (d.plot_val > 0 ? 'text-slate-700' : 'text-slate-400')"
                                          x-text="formatQty(d.plot_val)"></span>

                                    <template x-if="d.plot_val > 0">
                                        <div class="w-7 rounded-t-[2px] transition-all duration-200"
                                             :style="'height:' + Math.max(4, barPx(d.plot_val, dayAxis.max, 140)) + 'px; background:' + dayBarBg(d.date) + ';'"></div>
                                    </template>
                                    <template x-if="d.plot_val <= 0">
                                        <div class="w-7" style="height: 2px; background: #CBD5E1;"></div>
                                    </template>
                                </div>
                            </button>
                        </template>
                    </div>

                    <div class="ml-16 mr-2 flex items-start justify-around gap-1.5 px-3 pt-2">
                        <template x-for="d in visibleDays" :key="'dlbl-' + d.date">
                            <button type="button"
                                    @click="selectDate(d.date)"
                                    class="flex-1 text-center cursor-pointer rounded py-0.5 transition-colors"
                                    :class="selectedDate === d.date ? 'bg-blue-50 text-accent font-bold' : 'text-slate-600 hover:text-slate-900'"
                                    style="min-width: 34px;">
                                <div class="num text-xs font-semibold" x-text="d.day"></div>
                                <div class="text-[10px] text-slate-400" x-text="d.day_short"></div>
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- TINGKAT 4: TABEL DETAIL DATA SCAN PER TANGGAL --}}
    <section class="panel" x-show="selectedDate !== null" x-cloak>
        <div class="panel-head" style="position: static;">
            <div class="panel-title">
                <span x-text="'Detail Data Scan - ' + (detailDateLabel || selectedDate || '')"></span>
                <span class="count-chip">
                    <span x-text="detailScans.length"></span>
                    <span>DATA</span>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold text-slate-700 num"
                      x-show="detailSummary && detailSummary.uom_summary_text && detailSummary.uom_summary_text !== '-'"
                      x-text="detailSummary ? detailSummary.uom_summary_text : ''"></span>
                <button type="button"
                        class="act-btn"
                        @click="clearDate()"
                        title="Tutup detail scan"
                        aria-label="Tutup detail scan">
                    <x-icon name="x" />
                </button>
            </div>
        </div>

        <div class="tbl-wrap tbl-no-freeze" style="max-height: 440px;">
            <div x-show="detailLoading" class="empty">Memuat detail data scan...</div>

            <table class="tbl" x-show="!detailLoading">
                <thead>
                    <tr>
                        <th class="w-[5%] text-center">No</th>
                        <th class="w-[8%] text-center">Jam</th>
                        <th class="w-[26%]">Part No &amp; Part Name</th>
                        <th class="w-[10%] text-center">Tipe</th>
                        <th class="w-[11%]">Perusahaan</th>
                        <th class="w-[11%] text-center" x-show="meta.has_lot">Nomor Lot</th>
                        <th class="w-[16%]" x-show="meta.extra_col_label" x-text="meta.extra_col_label"></th>
                        <th class="num w-[11%]">Qty</th>
                        <th class="w-[12%]">Petugas</th>
                        <th class="w-[10%] text-center">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(sc, idx) in detailScans" :key="'sc-' + sc.id + '-' + idx">
                        <tr>
                            <td class="text-center num text-slate-500" x-text="idx + 1"></td>
                            <td class="text-center num font-semibold text-slate-700" x-text="sc.time"></td>
                            <td>
                                <div class="flex items-center justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="num text-xs font-bold text-accent"
                                             x-show="sc.part_no && sc.part_no !== '-'"
                                             x-text="sc.part_no"></div>
                                        <div class="font-semibold text-slate-900 truncate" x-text="sc.part_name"></div>
                                    </div>
                                    <button type="button"
                                            x-show="sc.item_id > 0"
                                            class="act-btn flex-none"
                                            title="Informasi Item"
                                            aria-label="Informasi Item"
                                            @click="$dispatch('open-material-info', { id: sc.item_id, part_no: sc.part_no, part_name: sc.part_name })">
                                        <x-icon name="info" />
                                    </button>
                                </div>
                            </td>
                            <td class="text-center">
                                <span class="ty" :class="tyClass(sc.item_type)" x-text="sc.item_type"></span>
                            </td>
                            <td>
                                <span class="font-bold text-xs text-slate-800" x-text="sc.company_code"></span>
                            </td>
                            <td class="text-center num font-semibold text-accent whitespace-nowrap"
                                x-show="meta.has_lot"
                                x-text="sc.lot_number"></td>
                            <td class="text-xs text-slate-700"
                                x-show="meta.extra_col_label"
                                x-text="sc.extra_info"></td>
                            <td class="num whitespace-nowrap">
                                <span class="font-bold text-slate-900" x-text="sc.qty_formatted"></span>
                                <span class="text-[11px] text-slate-500 ml-0.5" x-text="sc.uom"></span>
                            </td>
                            <td class="text-xs text-slate-700" x-text="sc.user_name"></td>
                            <td class="text-center">
                                <span class="pill"
                                      :class="sc.qty_check === 'DIKOREKSI' ? 'pill-warn' : 'pill-good'"
                                      :title="sc.correction_notes || ''"
                                      x-text="sc.qty_check"></span>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="detailScans.length === 0">
                        <td :colspan="detailColSpan">
                            <div class="empty">Tidak ada transaksi scan pada tanggal ini.</div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</div>

<script>
    function dashboardActivityRecap(modules, initialYears, companies, endpointUrl, exportBaseUrl) {
        const defaultYear = String((initialYears && initialYears.length > 0) ? initialYears[0] : new Date().getFullYear());

        return {
            modules: modules || [],
            companies: companies || [],
            endpointUrl: endpointUrl,
            exportBaseUrl: exportBaseUrl,
            defaultYear: defaultYear,

            fModule: 'production',
            fYear: defaultYear,
            fCompany: '',
            q: '',
            fUom: '',

            availableYears: (initialYears && initialYears.length > 0) ? initialYears : [Number(defaultYear)],
            loaded: false,
            loading: false,
            detailLoading: false,
            errorMsg: '',
            searchTimer: null,
            abortCtrl: null,
            detailAbortCtrl: null,

            meta: {
                module: 'production',
                module_label: 'Production',
                has_lot: true,
                extra_col_label: null,
                available_uoms: [],
                active_uom: '',
                is_mixed_uom: false,
                metric_mode: 'qty',
                metric_unit: ''
            },
            yearSummary: {
                scans: 0,
                qty: 0,
                unique_parts: 0,
                active_months: 0,
                uom_summary_text: '-'
            },
            months: [],
            weeks: [],
            days: [],

            selectedMonth: null,
            selectedWeek: null,
            selectedDate: null,
            detailDateLabel: '',
            detailScans: [],
            detailSummary: null,

            init() {
                this.syncSelectRefs();
                if (location.hash === '#aktivitas') {
                    this.fetchRecap();
                }
            },
            syncSelectRefs() {
                this.$nextTick(() => {
                    if (this.$refs.recapModuleSelect) this.$refs.recapModuleSelect.value = String(this.fModule || 'production');
                    if (this.$refs.recapYearSelect) this.$refs.recapYearSelect.value = String(this.fYear || this.defaultYear);
                    if (this.$refs.recapCompanySelect) this.$refs.recapCompanySelect.value = String(this.fCompany || '');
                });
            },
            onTabActivated() {
                this.syncSelectRefs();
                if (!this.loaded && !this.loading) {
                    this.fetchRecap();
                }
            },
            get activeModuleObj() {
                return this.modules.find(m => m.key === this.fModule) || this.modules[0] || null;
            },
            get filteredCompanies() {
                const mod = this.activeModuleObj;
                if (!mod || !Array.isArray(mod.company_types) || mod.company_types.length === 0) {
                    return this.companies;
                }
                return this.companies.filter(c => mod.company_types.includes(c.type));
            },
            get hasActiveFilter() {
                return this.fModule !== 'production'
                    || String(this.fYear) !== String(this.defaultYear)
                    || this.fCompany !== ''
                    || this.q.trim() !== ''
                    || this.fUom !== ''
                    || this.selectedMonth !== null;
            },
            get selectedMonthObj() {
                if (this.selectedMonth === null) return null;
                return this.months.find(m => Number(m.month) === Number(this.selectedMonth)) || null;
            },
            get visibleDays() {
                if (this.selectedMonth === null || this.selectedWeek === null) return [];
                if (this.selectedWeek === 'all') return this.days;
                return this.days.filter(d => Number(d.week) === Number(this.selectedWeek));
            },
            get visibleDaysSummary() {
                const list = this.visibleDays;
                let scans = 0;
                let qty = 0;
                for (let i = 0; i < list.length; i++) {
                    scans += Number(list[i].scans || 0);
                    qty += Number(list[i].qty || 0);
                }
                return { scans, qty: Math.round(qty * 100) / 100 };
            },
            get dailyPanelTitle() {
                const mName = this.selectedMonthObj ? (this.selectedMonthObj.full + ' ' + this.fYear) : '';
                if (this.selectedWeek === 'all') {
                    return 'Rincian Harian - Semua Hari ' + mName;
                }
                const wk = this.weeks.find(w => Number(w.week) === Number(this.selectedWeek));
                if (wk) {
                    return 'Rincian Harian - ' + wk.label + ' (' + wk.range_label + ')';
                }
                return 'Rincian Harian - ' + mName;
            },
            get detailColSpan() {
                let cols = 8;
                if (this.meta.has_lot) cols++;
                if (this.meta.extra_col_label) cols++;
                return cols;
            },
            get monthAxis() {
                let maxVal = 0;
                for (let i = 0; i < this.months.length; i++) {
                    const v = Number(this.months[i].plot_val || 0);
                    if (v > maxVal) maxVal = v;
                }
                return computeNiceAxis(maxVal, {
                    integerOnly: this.meta.metric_mode === 'scans' || maxVal <= 0 || maxVal >= 4,
                    fallbackMax: 4
                });
            },
            get weekAxis() {
                let maxVal = 0;
                for (let i = 0; i < this.weeks.length; i++) {
                    const v = Number(this.weeks[i].plot_val || 0);
                    if (v > maxVal) maxVal = v;
                }
                return computeNiceAxis(maxVal, {
                    integerOnly: this.meta.metric_mode === 'scans' || maxVal <= 0 || maxVal >= 4,
                    fallbackMax: 4
                });
            },
            get dayAxis() {
                const list = this.visibleDays;
                let maxVal = 0;
                for (let i = 0; i < list.length; i++) {
                    const v = Number(list[i].plot_val || 0);
                    if (v > maxVal) maxVal = v;
                }
                return computeNiceAxis(maxVal, {
                    integerOnly: this.meta.metric_mode === 'scans' || maxVal <= 0 || maxVal >= 4,
                    fallbackMax: 4
                });
            },
            onModuleChange() {
                this.fUom = '';
                this.selectedMonth = null;
                this.selectedWeek = null;
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;

                if (this.fCompany !== '' && !this.filteredCompanies.some(c => String(c.id) === String(this.fCompany))) {
                    this.fCompany = '';
                }
                this.syncSelectRefs();
                this.fetchRecap();
            },
            onYearChange() {
                this.fUom = '';
                this.selectedMonth = null;
                this.selectedWeek = null;
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;
                this.fetchRecap();
            },
            onFilterChange() {
                this.fUom = '';
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;
                this.fetchRecap();
            },
            onSearchInput() {
                clearTimeout(this.searchTimer);
                this.searchTimer = setTimeout(() => {
                    this.selectedDate = null;
                    this.detailScans = [];
                    this.detailSummary = null;
                    this.fetchRecap();
                }, 300);
            },
            selectUom(u) {
                if (this.fUom === u) return;
                this.fUom = u;
                this.fetchRecap();
            },
            selectMonth(mNum) {
                if (Number(this.selectedMonth) === Number(mNum)) {
                    this.clearMonth();
                    return;
                }
                this.selectedMonth = Number(mNum);
                this.selectedWeek = null;
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;
                this.fetchRecap();
            },
            selectWeek(wNum) {
                if (this.selectedWeek === wNum) {
                    this.clearWeek();
                    return;
                }
                this.selectedWeek = wNum;
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;
            },
            selectAllDaysInMonth() {
                this.selectedWeek = 'all';
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;
            },
            selectDate(dateStr) {
                if (this.selectedDate === dateStr) {
                    this.clearDate();
                    return;
                }
                this.selectedDate = dateStr;
                this.fetchDateDetail(dateStr);
            },
            clearMonth() {
                this.selectedMonth = null;
                this.selectedWeek = null;
                this.selectedDate = null;
                this.weeks = [];
                this.days = [];
                this.detailScans = [];
                this.detailSummary = null;
            },
            clearWeek() {
                this.selectedWeek = null;
                this.selectedDate = null;
                this.detailScans = [];
                this.detailSummary = null;
            },
            clearDate() {
                this.selectedDate = null;
                this.detailDateLabel = '';
                this.detailScans = [];
                this.detailSummary = null;
            },
            resetAll() {
                clearTimeout(this.searchTimer);
                this.fModule = 'production';
                this.fYear = this.defaultYear;
                this.fCompany = '';
                this.q = '';
                this.fUom = '';
                this.selectedMonth = null;
                this.selectedWeek = null;
                this.selectedDate = null;
                this.weeks = [];
                this.days = [];
                this.detailScans = [];
                this.detailSummary = null;
                this.syncSelectRefs();
                this.fetchRecap();
            },
            buildQueryParams(extra = {}) {
                const params = new URLSearchParams();
                params.set('module', this.fModule);
                params.set('year', String(this.fYear));
                if (this.fCompany) params.set('company_id', String(this.fCompany));
                if (this.q.trim()) params.set('q', this.q.trim());
                if (this.fUom) params.set('uom', this.fUom);
                if (this.selectedMonth !== null) params.set('month', String(this.selectedMonth));
                if (this.selectedWeek !== null) params.set('week', String(this.selectedWeek));
                if (this.selectedDate !== null) params.set('date', String(this.selectedDate));
                Object.keys(extra).forEach(k => {
                    if (extra[k] !== null && extra[k] !== undefined && extra[k] !== '') {
                        params.set(k, String(extra[k]));
                    }
                });
                return params;
            },
            async fetchRecap() {
                if (this.abortCtrl) this.abortCtrl.abort();
                this.abortCtrl = new AbortController();
                this.loading = true;
                this.errorMsg = '';

                try {
                    const params = this.buildQueryParams();
                    const res = await fetch(`${this.endpointUrl}?${params.toString()}`, {
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        signal: this.abortCtrl.signal
                    });

                    if (res.redirected || res.status === 401 || res.status === 419) {
                        throw new Error('Sesi habis, silakan muat ulang halaman untuk masuk kembali.');
                    }

                    const json = await res.json().catch(() => null);
                    if (!res.ok) {
                        throw new Error((json && json.message) ? json.message : 'Gagal memuat data rekap aktivitas.');
                    }
                    if (!json || !json.ok || !json.data) {
                        throw new Error('Respons server tidak valid.');
                    }

                    const d = json.data;
                    this.meta = d.meta || this.meta;
                    this.fUom = this.meta.active_uom || '';
                    if (Array.isArray(this.meta.available_years) && this.meta.available_years.length > 0) {
                        this.availableYears = this.meta.available_years;
                    }
                    this.yearSummary = d.year_summary || this.yearSummary;
                    this.months = Array.isArray(d.months) ? d.months : [];
                    this.weeks = Array.isArray(d.weeks) ? d.weeks : [];
                    this.days = Array.isArray(d.days) ? d.days : [];
                    this.detailScans = Array.isArray(d.detail_scans) ? d.detail_scans : [];
                    this.detailSummary = d.detail_summary || null;
                    this.detailDateLabel = this.meta.date_label || '';
                    this.loaded = true;

                    this.syncSelectRefs();
                } catch (e) {
                    if (e && e.name === 'AbortError') return;
                    this.errorMsg = e && e.message ? e.message : 'Gagal memuat rekap aktivitas.';
                } finally {
                    this.loading = false;
                }
            },
            async fetchDateDetail(dateStr) {
                if (this.detailAbortCtrl) this.detailAbortCtrl.abort();
                this.detailAbortCtrl = new AbortController();
                this.detailLoading = true;
                this.errorMsg = '';

                try {
                    const params = this.buildQueryParams({ detail_only: '1', date: dateStr });
                    const res = await fetch(`${this.endpointUrl}?${params.toString()}`, {
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        signal: this.detailAbortCtrl.signal
                    });

                    if (res.redirected || res.status === 401 || res.status === 419) {
                        throw new Error('Sesi habis, silakan muat ulang halaman untuk masuk kembali.');
                    }

                    const json = await res.json().catch(() => null);
                    if (!res.ok) {
                        throw new Error((json && json.message) ? json.message : 'Gagal memuat detail data scan.');
                    }
                    if (!json || !json.ok || !json.data) {
                        throw new Error('Respons detail scan tidak valid.');
                    }

                    this.detailDateLabel = json.data.date_label || dateStr;
                    this.detailScans = Array.isArray(json.data.scans) ? json.data.scans : [];
                    this.detailSummary = json.data.summary || null;
                } catch (e) {
                    if (e && e.name === 'AbortError') return;
                    this.errorMsg = e && e.message ? e.message : 'Gagal memuat detail data scan.';
                } finally {
                    this.detailLoading = false;
                }
            },
            exportExcel() {
                const params = this.buildQueryParams();
                window.location.href = `${this.exportBaseUrl}?${params.toString()}`;
            },
            barPx(val, axisMax, maxPx) {
                const v = Number(val || 0);
                const m = Number(axisMax || 0);
                if (v <= 0 || m <= 0) return 0;
                return Math.min(maxPx, Math.round((v / m) * maxPx));
            },
            monthBarBg(mNum) {
                if (this.selectedMonth === null) return '#0B5CAD';
                return Number(this.selectedMonth) === Number(mNum) ? '#0B5CAD' : '#93C5FD';
            },
            weekBarBg(wNum) {
                if (this.selectedWeek === null || this.selectedWeek === 'all') return '#0B5CAD';
                return Number(this.selectedWeek) === Number(wNum) ? '#0B5CAD' : '#93C5FD';
            },
            dayBarBg(dateStr) {
                if (this.selectedDate === null) return '#0B5CAD';
                return this.selectedDate === dateStr ? '#0B5CAD' : '#93C5FD';
            },
            monthTooltip(m) {
                const qtyTxt = m.uom_summary_text && m.uom_summary_text !== '-' ? m.uom_summary_text : '0';
                return `${m.full} ${this.fYear}: ${m.scans} scan | ${qtyTxt}`;
            },
            weekTooltip(w) {
                const qtyTxt = w.uom_summary_text && w.uom_summary_text !== '-' ? w.uom_summary_text : '0';
                return `${w.label} (${w.range_label}): ${w.scans} scan | ${qtyTxt}`;
            },
            dayTooltip(d) {
                const qtyTxt = d.uom_summary_text && d.uom_summary_text !== '-' ? d.uom_summary_text : '0';
                return `${d.date_label}: ${d.scans} scan | ${qtyTxt}`;
            },
            tyClass(t) {
                return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : t);
            },
            formatInt(v) {
                return Math.round(Number(v || 0)).toLocaleString('id-ID');
            },
            formatQty(v) {
                const n = Number(v || 0);
                if (!Number.isFinite(n)) return '0';
                if (Math.abs(n - Math.round(n)) < 1e-6) {
                    return Math.round(n).toLocaleString('id-ID');
                }
                return Number(n.toFixed(2)).toLocaleString('id-ID', { maximumFractionDigits: 2 });
            }
        };
    }
</script>