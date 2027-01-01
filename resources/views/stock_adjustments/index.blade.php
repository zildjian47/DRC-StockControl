<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Stock Adjustment"
                       subtitle="Penyesuaian saldo stok fisik gudang dan akurasi Stock Opname.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-stock-adj', 'xlsx')"
                            title="Export data Stock Adjustment sesuai tampilan & filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Excel</span>
                    </button>
                    <button type="button" class="btn" @click="$dispatch('export-stock-adj', 'pdf')"
                            title="Export Berita Acara Stock Adjustment sesuai tampilan & filter aktif ke PDF">
                        <x-icon name="file-text" />
                        <span>PDF</span>
                    </button>
                    <a href="{{ route('stock_adjustments.index', ['mode' => 'scanner']) }}" class="btn">
                        <x-icon name="scan" />
                        <span>Scan</span>
                    </a>
                    <button type="button" class="btn btn-primary" @click="$dispatch('open-add-adj')">
                        <x-icon name="plus" />
                        <span>Input Adjustment</span>
                    </button>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $itemsJs = $items->map(fn ($it) => [
            'id'           => (int) $it->id,
            'part_no'      => $it->part_no ?: '-',
            'part_name'    => $it->part_name,
            'type'         => $it->type,
            'uom'          => $it->uom,
            'company_id'   => (int) ($it->company_id ?? 0),
            'company_code' => $it->company?->company_code ?? 'INTERNAL',
            'company_name' => $it->company?->company_name ?? 'PT. Dian Raya Cipta',
            'company_type' => strtoupper(trim((string) ($it->company?->type_company ?? 'INTERNAL'))),
            'stock'        => floatval($it->inventoryStock?->current_stock ?? 0),
        ])->values();

        $adjustmentsJs = $adjustments->map(function ($adj) {
            $dt = \Carbon\Carbon::parse($adj->date_time);
            return [
                'id'              => (int) $adj->id,
                'item_id'         => (int) $adj->item_id,
                'date_ymd'        => $dt->format('Y-m-d'),
                'time_hm'         => $dt->format('H:i'),
                'date_fmt'        => $dt->format('d M Y'),
                'ts'              => $dt->timestamp,
                'adjustment_type' => strtoupper(trim((string) $adj->adjustment_type)),
                'qty_system'      => floatval($adj->qty_system),
                'qty_actual'      => floatval($adj->qty_actual),
                'qty_diff'        => floatval($adj->qty_diff),
                'user_name'       => $adj->user?->name ?? 'PPIC',
                'user_role'       => $adj->user?->role_label ?? 'PPIC',
                'notes'           => trim((string) ($adj->notes ?? '')) !== '' ? trim((string) $adj->notes) : '-',
            ];
        })->values();

        $reopenAdd = ($errors->any() || session('error')) && old('_modal') === 'add';
        $oldAddPayload = [
            'item_id'         => $reopenAdd ? (string) old('item_id', '') : '',
            'adjustment_type' => $reopenAdd ? (string) old('adjustment_type', $types[0] ?? 'STOCK OPNAME') : ($types[0] ?? 'STOCK OPNAME'),
            'qty_actual'      => $reopenAdd ? (string) old('qty_actual', '') : '',
            'qty_diff'        => $reopenAdd ? (string) old('qty_diff', '') : '',
            'input_mode'      => $reopenAdd ? (string) old('input_mode', 'actual') : 'actual',
            'notes'           => $reopenAdd ? (string) old('notes', '') : '',
        ];

        $hpMeta = [
            'period'           => $historyPeriod['period'] ?? '30d',
            'start_date'       => $historyPeriod['start_date'] ?? '',
            'end_date'         => $historyPeriod['end_date'] ?? '',
            'loaded_from'      => $historyPeriod['loaded_from'] ?? '',
            'loaded_to'        => $historyPeriod['loaded_to'] ?? '',
            'initial_view'     => $initialView ?? 'history',
            'initial_adj_type' => $initialAdjType ?? '',
        ];
    @endphp

    <div class="panel"
         x-data="stockAdjPage({{ $adjustments->count() }}, {{ Js::from($itemsJs) }}, {{ Js::from($adjustmentsJs) }}, {{ $reopenAdd ? 'true' : 'false' }}, {{ Js::from($oldAddPayload) }}, {{ Js::from(route('exports.stock_adjustments')) }}, {{ Js::from(route('stock_adjustments.index')) }}, {{ Js::from($hpMeta) }})"
         @open-add-adj.window="addOpen = true; addError = ''; isSubmitting = false"
         @pageshow.window="isSubmitting = false"
         @export-stock-adj.window="exportData($event.detail)"
         x-init="initOld(); recalc()"
         @table-refreshed.window="onTableRefreshed()">

        <div class="panel-head">
            <div class="panel-title">
                <span x-text="viewMode === 'recap' ? 'Rekap Stock Adjustment per Item' : 'Daftar Riwayat Stock Adjustment'">Daftar Riwayat Stock Adjustment</span>

                <template x-if="viewMode === 'history'">
                    <span class="inline-flex flex-wrap items-center gap-1.5">
                        <span class="count-chip"><span x-text="visibleCount"></span><span>DATA</span></span>
                        <span class="count-chip count-chip-sub" x-show="visibleStoCount > 0" x-cloak
                              :title="'Rata-rata akurasi dari ' + visibleStoCount + ' data STOCK OPNAME yang tampil'">
                            <span>RATA STO:</span>
                            <span x-text="fmtAccuracyPct(avgStoAccuracy)"></span>
                        </span>
                    </span>
                </template>

                <template x-if="viewMode === 'recap'">
                    <span class="inline-flex flex-wrap items-center gap-1.5">
                        <span class="count-chip"><span x-text="recapTotals.total_items"></span><span>ITEM</span></span>
                        <span class="count-chip count-chip-sub">
                            <span>SUDAH:</span>
                            <span x-text="recapTotals.checked_count"></span>
                        </span>
                        <span class="count-chip count-chip-sub">
                            <span>BELUM:</span>
                            <span x-text="recapTotals.unchecked_count"></span>
                        </span>
                        <span class="count-chip count-chip-sub" x-show="recapTotals.sto_count > 0" x-cloak
                              :title="'Rata-rata akurasi dari ' + recapTotals.sto_count + ' item STOCK OPNAME'">
                            <span>RATA STO:</span>
                            <span x-text="recapTotals.avg_accuracy_label"></span>
                        </span>
                    </span>
                </template>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <span class="btn-group" role="group" aria-label="Mode tampilan Stock Adjustment">
                    <button type="button" class="btn btn-sm"
                            :class="viewMode === 'history' ? 'btn-primary' : ''"
                            @click="setViewMode('history')"
                            title="Tampilkan seluruh log riwayat transaksi Stock Adjustment">
                        <span>Riwayat Transaksi</span>
                    </button>
                    <button type="button" class="btn btn-sm"
                            :class="viewMode === 'recap' ? 'btn-primary' : ''"
                            @click="setViewMode('recap')"
                            title="Tampilkan daftar seluruh item aktif per perusahaan (anti-double)">
                        <span>Rekap per Item</span>
                    </button>
                </span>

                <select x-ref="periodSelect" x-model="period" @change="changePeriod()"
                        class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0"
                        title="Rentang data yang dimuat dari server">
                    <option value="month">Bulan Ini</option>
                    <option value="30d">30 Hari</option>
                    <option value="90d">90 Hari</option>
                    <option value="all">Semua Data</option>
                    <option value="custom" x-show="period === 'custom'" x-cloak>Rentang Tanggal</option>
                </select>

                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari Part / Perusahaan / Petugas..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto">
                    <span class="text-[11px] font-semibold text-slate-500">Tgl</span>
                    <input type="date" x-model="startDate"
                           @change="onDateChange('start')"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32">
                    <span class="text-slate-400">–</span>
                    <input type="date" x-model="endDate" :min="startDate" @change="onDateChange('end')"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32">
                </div>

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto"
                     title="Filter jam harian per shift (mendukung shift malam lintas tengah malam, mis. 22:00–06:00)">
                    <span class="text-[11px] font-semibold text-slate-500">Jam/Hr</span>
                    <input type="time" x-model="startTime" @change="recalc()" class="h-8 text-xs px-2 flex-1 min-w-[85px] sm:flex-none sm:w-24">
                    <span class="text-slate-400">–</span>
                    <input type="time" x-model="endTime" @change="recalc()" class="h-8 text-xs px-2 flex-1 min-w-[85px] sm:flex-none sm:w-24">
                </div>

                <select x-model="fAdjType" @change="autoStoSelected = false; recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Kategori</option>
                    @foreach($types as $t)
                        <option value="{{ $t }}">{{ $t }}</option>
                    @endforeach
                </select>

                <select x-show="viewMode === 'recap'" x-cloak x-model="fStoStatus" @change="recalc()"
                        class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0"
                        aria-label="Filter status pengecekan item">
                    <option value="">Semua Status</option>
                    <option value="checked" x-text="fAdjType === 'STOCK OPNAME' ? 'Sudah STO' : 'Sudah Ada'"></option>
                    <option value="unchecked" x-text="fAdjType === 'STOCK OPNAME' ? 'Belum STO' : 'Belum Ada'"></option>
                </select>

                <div class="inline-flex items-center gap-1.5" title="Tampilkan item STOCK OPNAME dengan akurasi di bawah nilai ini">
                    <span class="text-[11px] font-semibold text-slate-500">Akurasi &lt;</span>
                    <input type="number" x-model="fAccBelow" @input="recalc()"
                           min="0" max="100" step="0.01" placeholder="%"
                           aria-label="Filter akurasi STO di bawah persen"
                           class="num h-8 text-xs px-2 w-16">
                </div>

                <select x-model="sortBy" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" aria-label="Urutkan data">
                    <option value="latest" x-text="viewMode === 'recap' ? 'Urut: Default' : 'Urut: Terbaru'">Urut: Terbaru</option>
                    <option value="accuracy_asc">Urut: Akurasi Terendah</option>
                    <option value="accuracy_desc">Urut: Akurasi Tertinggi</option>
                </select>

                <button type="button"
                        x-show="hasActiveFilter" x-cloak
                        @click="resetFilter()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        {{-- TABEL 1: MODE RIWAYAT TRANSAKSI (LOG MENTAH) --}}
        <div class="tbl-wrap" x-show="viewMode === 'history'">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[4%] text-center">No</th>
                        <th class="w-[12%] col-time">Tanggal &amp; Waktu</th>
                        <th class="w-[11%]">Petugas PPIC</th>
                        <th class="w-[19%]">Part No &amp; Part Name</th>
                        <th class="w-[7%] text-center">Tipe</th>
                        <th class="w-[10%] text-center">Kategori</th>
                        <th class="num w-[7%]">Stock Sistem</th>
                        <th class="num w-[7%]">Stock Aktual</th>
                        <th class="num w-[8%]">Selisih (+/-)</th>
                        <th class="num w-[6%]">Akurasi</th>
                        <th class="w-[9%]">Catatan</th>
                    </tr>
                </thead>
                <tbody x-ref="historyTbody">
                    @forelse($adjustments as $idx => $adj)
                        @php
                            $dt       = \Carbon\Carbon::parse($adj->date_time);
                            $uName    = $adj->user?->name ?? 'PPIC';
                            $uRole    = $adj->user?->role_label ?? 'PPIC';
                            $partNo   = $adj->item?->part_no ?: '-';
                            $partName = $adj->item?->part_name ?? '-';
                            $itemType = $adj->item?->type ?? '-';
                            $uom      = $adj->item?->uom ?? '';
                            $compCode = $adj->item?->company?->company_code ?? 'INTERNAL';
                            $compName = $adj->item?->company?->company_name ?? '';
                            $tyCls    = 'ty-' . ($itemType === 'FG/KOMPONEN' ? 'FGK' : $itemType);
                            $diff     = floatval($adj->qty_diff);
                            $accPct   = $adj->accuracy_pct;
                            $accLabel = $adj->accuracy_label;
                            $noteText = trim((string) ($adj->notes ?? '')) !== '' ? trim((string) $adj->notes) : '-';
                            $catPill  = match ($adj->adjustment_type) {
                                'LOSS'                       => 'pill-crit',
                                'SURPLUS', 'FOUND', 'REPAIR' => 'pill-good',
                                'STOCK OPNAME'               => 'pill-info',
                                default                      => 'pill-neu',
                            };
                        @endphp
                        <tr data-row
                            data-orig-idx="{{ $idx }}"
                            data-id="{{ (int) $adj->id }}"
                            data-item-id="{{ (int) $adj->item_id }}"
                            data-search="{{ strtolower($partNo . ' ' . $partName . ' ' . $compCode . ' ' . $compName . ' ' . $uName . ' ' . $adj->adjustment_type . ' ' . ($adj->notes ?? '')) }}"
                            data-date="{{ $dt->format('Y-m-d') }}"
                            data-time="{{ $dt->format('H:i') }}"
                            data-date-fmt="{{ $dt->format('d M Y') }}"
                            data-ts="{{ $dt->timestamp }}"
                            data-adjtype="{{ $adj->adjustment_type }}"
                            data-qty-sys="{{ floatval($adj->qty_system) }}"
                            data-qty-act="{{ floatval($adj->qty_actual) }}"
                            data-qty-diff="{{ $diff }}"
                            data-user-name="{{ $uName }}"
                            data-user-role="{{ $uRole }}"
                            data-notes="{{ $noteText }}"
                            data-acc="{{ $accPct !== null ? $accPct : '' }}"
                            x-show="matchRow($el)">
                            <td class="text-center num font-semibold text-slate-500" data-col-no>{{ $idx + 1 }}</td>
                            <td class="num col-time text-left whitespace-nowrap">
                                <div class="font-semibold text-slate-900">{{ $dt->format('d M Y') }}</div>
                                <div class="text-xs text-slate-500">{{ $dt->format('H:i') }} WIB</div>
                            </td>
                            <td>
                                <div class="font-semibold text-slate-900">{{ $uName }}</div>
                                <div class="text-[11px] text-slate-500">{{ $uRole }}</div>
                            </td>
                            <td>
                                <div class="num text-xs font-bold text-accent">{{ $partNo }}</div>
                                <div class="font-semibold text-slate-900">{{ $partName }}</div>
                                <div class="text-[11px] text-slate-500">{{ $compCode }}</div>
                            </td>
                            <td class="text-center">
                                <span class="ty {{ $tyCls }}">{{ $itemType }}</span>
                            </td>
                            <td class="text-center">
                                <span class="pill {{ $catPill }}">{{ $adj->adjustment_type }}</span>
                            </td>
                            <td class="num text-slate-600 whitespace-nowrap">
                                {{ floatval($adj->qty_system) }} <span class="text-[11px] text-slate-400">{{ $uom }}</span>
                            </td>
                            <td class="num font-semibold text-slate-900 whitespace-nowrap">
                                {{ floatval($adj->qty_actual) }} <span class="text-[11px] text-slate-500">{{ $uom }}</span>
                            </td>
                            <td class="num whitespace-nowrap">
                                <span class="text-[13.5px] font-bold {{ $diff > 0 ? 'text-emerald-700' : ($diff < 0 ? 'text-rose-700' : 'text-slate-700') }}">
                                    {{ $diff > 0 ? '+' : '' }}{{ $diff }}
                                </span>
                                <span class="text-[11px] text-slate-500">{{ $uom }}</span>
                            </td>
                            <td class="num whitespace-nowrap {{ $accPct !== null ? 'font-semibold text-slate-900' : 'text-slate-400' }}">
                                {{ $accLabel }}
                            </td>
                            <td class="text-xs text-slate-600 break-words">
                                {{ $noteText }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="11"><div class="empty">Belum ada data transaksi Stock Adjustment pada periode ini.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- TABEL 2: MODE REKAP PER ITEM (CUSTOMER -> INTERNAL -> SUPPLIER, ANTI-DOUBLE) --}}
        <div class="tbl-wrap" x-show="viewMode === 'recap'" x-cloak>
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[4%] text-center">No</th>
                        <th class="w-[22%]">Part No &amp; Part Name</th>
                        <th class="w-[7%] text-center">Tipe</th>
                        <th class="w-[12%] text-center" x-text="fAdjType === 'STOCK OPNAME' ? 'Status STO' : 'Status / Kategori'">Status STO</th>
                        <th class="w-[11%] col-time">Tanggal &amp; Waktu</th>
                        <th class="num w-[8%]">Stock Sistem</th>
                        <th class="num w-[8%]">Stock Aktual</th>
                        <th class="num w-[8%]">Selisih (+/-)</th>
                        <th class="num w-[7%]">Akurasi</th>
                        <th class="w-[13%]">Petugas &amp; Catatan</th>
                    </tr>
                </thead>

                <template x-for="grp in recapGroups" :key="grp.group_key">
                    <tbody>
                        {{-- Baris Header Grup Perusahaan --}}
                        <tr style="background: #EFF6FF;">
                            <td colspan="10" class="py-2 px-3 border-t border-slate-200">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="pill" :class="companyPillClass(grp.company_type)" x-text="grp.company_type"></span>
                                        <span class="font-bold text-xs text-slate-900" x-text="grp.company_code"></span>
                                        <span class="text-xs text-slate-600" x-text="grp.company_name"></span>
                                    </div>
                                    <span class="text-[11px] font-semibold text-slate-600 num" x-text="grp.subtotal.summary_text"></span>
                                </div>
                            </td>
                        </tr>

                        {{-- Baris Item per Perusahaan --}}
                        <template x-for="row in grp.rows" :key="row.key">
                            <tr>
                                <td class="text-center num font-semibold text-slate-500" x-text="row.seq_no"></td>
                                <td>
                                    <div class="num text-xs font-bold text-accent" x-text="row.part_no"></div>
                                    <div class="font-semibold text-slate-900" x-text="row.part_name"></div>
                                </td>
                                <td class="text-center">
                                    <span class="ty" :class="'ty-' + (row.item_type === 'FG/KOMPONEN' ? 'FGK' : row.item_type)" x-text="row.item_type"></span>
                                </td>
                                <td class="text-center">
                                    <span class="pill" :class="recapStatusPillClass(row)" x-text="row.status_label"
                                          :title="row.session_count > 1 ? ('Gabungan ' + row.session_count + ' input berantai dalam 1 sesi STO') : ''"></span>
                                </td>
                                <td class="num col-time text-left whitespace-nowrap">
                                    <template x-if="row.has_adjustment">
                                        <div>
                                            <div class="font-semibold text-slate-900" x-text="row.date_fmt"></div>
                                            <div class="text-xs text-slate-500" x-text="row.time_hm + ' WIB'"></div>
                                        </div>
                                    </template>
                                    <template x-if="!row.has_adjustment">
                                        <span class="text-slate-400">-</span>
                                    </template>
                                </td>
                                <td class="num text-slate-600 whitespace-nowrap">
                                    <span x-text="row.qty_system"></span>
                                    <span class="text-[11px] text-slate-400" x-text="row.uom"></span>
                                </td>
                                <td class="num whitespace-nowrap" :class="row.has_adjustment ? 'font-semibold text-slate-900' : 'text-slate-400'">
                                    <template x-if="row.has_adjustment">
                                        <span>
                                            <span x-text="row.qty_actual"></span>
                                            <span class="text-[11px] text-slate-500" x-text="row.uom"></span>
                                        </span>
                                    </template>
                                    <template x-if="!row.has_adjustment">
                                        <span>-</span>
                                    </template>
                                </td>
                                <td class="num whitespace-nowrap">
                                    <template x-if="row.has_adjustment">
                                        <span>
                                            <span class="text-[13.5px] font-bold"
                                                  :class="row.qty_diff > 0 ? 'text-emerald-700' : (row.qty_diff < 0 ? 'text-rose-700' : 'text-slate-700')"
                                                  x-text="(row.qty_diff > 0 ? '+' : '') + row.qty_diff"></span>
                                            <span class="text-[11px] text-slate-500" x-text="row.uom"></span>
                                        </span>
                                    </template>
                                    <template x-if="!row.has_adjustment">
                                        <span class="text-slate-400">-</span>
                                    </template>
                                </td>
                                <td class="num whitespace-nowrap"
                                    :class="row.accuracy_pct !== null ? 'font-semibold text-slate-900' : 'text-slate-400'"
                                    x-text="row.accuracy_label"></td>
                                <td class="text-xs text-slate-600 break-words">
                                    <template x-if="row.has_adjustment">
                                        <div>
                                            <div class="font-semibold text-slate-800" x-text="row.user_name"></div>
                                            <div class="text-[11px] text-slate-500" x-text="row.notes"></div>
                                        </div>
                                    </template>
                                    <template x-if="!row.has_adjustment">
                                        <span class="text-slate-400">-</span>
                                    </template>
                                </td>
                            </tr>
                        </template>

                        {{-- Baris Subtotal per Perusahaan --}}
                        <tr style="background: #F1F5F9;">
                            <td></td>
                            <td colspan="4" class="text-xs font-bold text-slate-900">
                                <span x-text="grp.subtotal.label"></span>
                                <span class="font-normal text-slate-600 ml-2 num" x-text="grp.subtotal.summary_text"></span>
                            </td>
                            <td></td>
                            <td></td>
                            <td class="num font-bold whitespace-nowrap"
                                :class="grp.subtotal.net_diff === null ? 'text-slate-400' : (grp.subtotal.net_diff > 0 ? 'text-emerald-700' : (grp.subtotal.net_diff < 0 ? 'text-rose-700' : 'text-slate-800'))"
                                x-text="grp.subtotal.net_diff === null ? '-' : ((grp.subtotal.net_diff > 0 ? '+' : '') + grp.subtotal.net_diff)"></td>
                            <td class="num font-bold whitespace-nowrap"
                                :class="grp.subtotal.avg_accuracy !== null ? 'text-slate-900' : 'text-slate-400'"
                                x-text="grp.subtotal.avg_accuracy_label"></td>
                            <td></td>
                        </tr>
                    </tbody>
                </template>

                <tbody x-show="recapGroups.length === 0">
                    <tr>
                        <td colspan="10">
                            <div class="empty">Tidak ada item yang sesuai dengan filter.</div>
                        </td>
                    </tr>
                </tbody>

                <tfoot x-show="recapGroups.length > 0">
                    <tr style="background: #E2E8F0;">
                        <td></td>
                        <td colspan="4" class="text-xs font-bold text-slate-900">
                            <span>GRAND TOTAL</span>
                            <span class="font-semibold text-slate-700 ml-2 num" x-text="recapTotals.summary_text"></span>
                        </td>
                        <td></td>
                        <td></td>
                        <td class="num font-bold whitespace-nowrap"
                            :class="recapTotals.net_diff === null ? 'text-slate-400' : (recapTotals.net_diff > 0 ? 'text-emerald-700' : (recapTotals.net_diff < 0 ? 'text-rose-700' : 'text-slate-900'))"
                            x-text="recapTotals.net_diff === null ? '-' : ((recapTotals.net_diff > 0 ? '+' : '') + recapTotals.net_diff)"></td>
                        <td class="num font-bold whitespace-nowrap"
                            :class="recapTotals.avg_accuracy !== null ? 'text-slate-900' : 'text-slate-400'"
                            x-text="recapTotals.avg_accuracy_label"></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        {{-- POP-UP MODAL INPUT STOCK ADJUSTMENT (2 Panel Abu) --}}
        <div x-show="addOpen" x-cloak class="modal-backdrop" @click.self="if (!isSubmitting) addOpen = false" @keydown.escape.window="if (!isSubmitting) addOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Input Stock Adjustment">
                <div class="panel-head">
                    <h3 class="panel-title">Input Stock Adjustment</h3>
                    <button type="button" class="act-btn" :disabled="isSubmitting" @click="addOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('stock_adjustments.store') }}" method="POST" novalidate
                      @submit.prevent="submitAdd($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="_modal" value="add">
                    <input type="hidden" name="input_mode" :value="inputMode">
                    <input type="hidden" name="expected_qty_system" :value="qtySystem">

                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Pratinjau Penyesuaian</div>
                            <template x-if="selectedItem">
                                <div class="sumc">
                                    <div class="dlg-code num" x-text="selectedItem.part_no"></div>
                                    <div class="dlg-name" x-text="selectedItem.part_name"></div>
                                    <div class="flex items-center gap-2 mt-1">
                                        <span class="ty" :class="'ty-' + (selectedItem.type === 'FG/KOMPONEN' ? 'FGK' : selectedItem.type)" x-text="selectedItem.type"></span>
                                        <span class="text-xs font-semibold text-slate-500" x-text="selectedItem.company_code"></span>
                                    </div>
                                </div>
                            </template>
                            <template x-if="!selectedItem">
                                <p class="hint">Pilih item aktif untuk melihat saldo sistem dan simulasi selisih.</p>
                            </template>

                            <div class="dlg-list" x-show="selectedItem">
                                <div><span>Stock Sistem</span><b class="num" x-text="qtySystem + ' ' + (selectedItem?.uom || '')"></b></div>
                                <div><span>Stock Aktual</span><b class="num text-slate-900" x-text="resultActual + ' ' + (selectedItem?.uom || '')"></b></div>
                                <div>
                                    <span>Selisih (+/-)</span>
                                    <b class="num"
                                       :class="resultDiff > 0 ? 'text-emerald-700' : (resultDiff < 0 ? 'text-rose-700' : 'text-slate-700')"
                                       x-text="(resultDiff > 0 ? '+' : '') + resultDiff + ' ' + (selectedItem?.uom || '')"></b>
                                </div>
                                <div x-show="adjType === 'STOCK OPNAME'">
                                    <span>Akurasi STO</span>
                                    <b class="num text-slate-900" x-text="previewAccuracyLabel"></b>
                                </div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="addError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="addError"></span>
                            </div>

                            <div>
                                <label class="lbl" for="adj_item_id">Pilih Item</label>
                                <select id="adj_item_id" name="item_id" x-model="selectedItemId" @change="onItemChange()" required class="w-full h-9 text-xs">
                                    <option value="">-- Pilih Item --</option>
                                    @foreach($items as $it)
                                        <option value="{{ $it->id }}">
                                            {{ $it->part_no ? $it->part_no . ' — ' : '' }}{{ $it->part_name }} [{{ $it->type }} · Stok: {{ floatval($it->inventoryStock?->current_stock ?? 0) }} {{ $it->uom }}]
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <span class="lbl">Kategori Adjustment</span>
                                <div class="opt-chips">
                                    @foreach($types as $t)
                                        <label>
                                            <input type="radio" name="adjustment_type" value="{{ $t }}" x-model="adjType" required>
                                            <span>{{ $t }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="lbl" for="adj_actual">Qty Actual / Fisik</label>
                                    <div class="inp-calc">
                                        <input id="adj_actual" type="text" name="qty_actual" x-model="rawActual" @input="onInputActual()"
                                               placeholder="Contoh: 120 atau 3*40"
                                               class="num w-full h-9 font-semibold">
                                        <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                            <x-icon name="calc" />
                                        </span>
                                    </div>
                                    <div class="calc-preview" x-show="String(rawActual || '').trim() !== '' && evalCalc(rawActual) !== null" x-cloak>
                                        Hasil: <b x-text="evalCalc(rawActual)"></b> <span x-text="selectedItem?.uom || ''"></span>
                                    </div>
                                    <div class="calc-err" x-show="String(rawActual || '').trim() !== '' && evalCalc(rawActual) === null" x-cloak>
                                        <x-icon name="alert" />
                                        <span>Format perhitungan tidak valid</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="lbl" for="adj_diff">Qty Diff / Selisih (+/-)</label>
                                    <div class="inp-calc">
                                        <input id="adj_diff" type="text" name="qty_diff" x-model="rawDiff" @input="onInputDiff()"
                                               placeholder="Contoh: -5 atau +10"
                                               class="num w-full h-9 font-semibold">
                                        <span class="inp-calc-ic" title="Mendukung kalkulator (+, -, *, /)">
                                            <x-icon name="calc" />
                                        </span>
                                    </div>
                                    <div class="calc-preview" x-show="String(rawDiff || '').trim() !== '' && evalCalc(rawDiff) !== null" x-cloak>
                                        Hasil: <b x-text="(evalCalc(rawDiff) > 0 ? '+' : '') + evalCalc(rawDiff)"></b> <span x-text="selectedItem?.uom || ''"></span>
                                    </div>
                                    <div class="calc-err" x-show="String(rawDiff || '').trim() !== '' && evalCalc(rawDiff) === null" x-cloak>
                                        <x-icon name="alert" />
                                        <span>Format perhitungan tidak valid</span>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <label class="lbl" for="adj_notes">Catatan <span style="font-weight:400;color:var(--mut)">(Opsional)</span></label>
                                <input id="adj_notes" type="text" name="notes" x-model="notes"
                                       placeholder="Contoh: Hasil stok opname bulanan gudang"
                                       maxlength="500"
                                       class="w-full h-9 text-xs">
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" :disabled="isSubmitting" @click="addOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary" :disabled="isSubmitting">
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Adjustment'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function stockAdjPage(initialCount, itemsList, adjustmentsList, openInitially, oldAdd, exportBase, indexBase, historyPeriod) {
            const MAX_QTY = 99999999.99;
            const SESSION_CHAIN_SECONDS = 24 * 3600;
            const hp = historyPeriod || {};
            const initView = hp.initial_view === 'recap' ? 'recap' : 'history';
            const initAdjType = hp.initial_adj_type || '';

            return {
                loadedPeriod: hp.period || '30d',
                period: hp.period || '30d',
                loadedFrom: hp.loaded_from || '',
                loadedTo: hp.loaded_to || '',
                indexBase: indexBase,
                viewMode: initView,
                autoStoSelected: initView === 'recap' && initAdjType === 'STOCK OPNAME',
                q: '',
                startDate: hp.start_date || '',
                endDate: hp.end_date || '',
                startTime: '',
                endTime: '',
                fAdjType: initAdjType,
                fStoStatus: '',
                fAccBelow: '',
                sortBy: 'latest',
                exportBase: exportBase,
                visibleCount: initialCount,
                visibleStoCount: 0,
                avgStoAccuracy: null,
                itemsList: itemsList || [],
                adjustmentsList: adjustmentsList || [],
                recapGroups: [],
                recapTotals: {
                    total_items: 0,
                    checked_count: 0,
                    unchecked_count: 0,
                    summary_text: '0 Item · Sudah: 0 · Belum: 0',
                    net_diff: null,
                    sto_count: 0,
                    avg_accuracy: null,
                    avg_accuracy_label: '-'
                },
                addOpen: openInitially,
                addError: '',
                isSubmitting: false,
                selectedItemId: (oldAdd && oldAdd.item_id) ? String(oldAdd.item_id) : '',
                adjType: (oldAdd && oldAdd.adjustment_type) ? oldAdd.adjustment_type : 'STOCK OPNAME',
                qtySystem: 0,
                rawActual: (oldAdd && oldAdd.qty_actual !== undefined) ? String(oldAdd.qty_actual) : '',
                rawDiff: (oldAdd && oldAdd.qty_diff !== undefined) ? String(oldAdd.qty_diff) : '',
                inputMode: (oldAdd && oldAdd.input_mode) ? oldAdd.input_mode : 'actual',
                notes: (oldAdd && oldAdd.notes) ? String(oldAdd.notes) : '',

                get hasActiveFilter() {
                    const defaultAdj = this.viewMode === 'recap' ? 'STOCK OPNAME' : '';
                    return Boolean(
                        this.q
                        || this.startDate
                        || this.endDate
                        || this.startTime
                        || this.endTime
                        || this.fAdjType !== defaultAdj
                        || (this.viewMode === 'recap' && this.fStoStatus !== '')
                        || String(this.fAccBelow).trim() !== ''
                        || this.sortBy !== 'latest'
                        || this.period === 'custom'
                    );
                },
                buildPageUrl(extraParams = {}) {
                    const params = new URLSearchParams();
                    Object.entries(extraParams).forEach(([k, v]) => {
                        if (v !== '' && v !== null && v !== undefined) {
                            params.set(k, String(v));
                        }
                    });
                    if (this.viewMode === 'recap') {
                        params.set('view', 'recap');
                        if (this.fAdjType !== 'STOCK OPNAME') {
                            params.set('adjustment_type', this.fAdjType);
                        }
                    }
                    const qs = params.toString();
                    return qs ? `${this.indexBase}?${qs}` : this.indexBase;
                },
                setViewMode(mode) {
                    const next = mode === 'recap' ? 'recap' : 'history';
                    if (this.viewMode === next) return;
                    this.viewMode = next;
                    if (next === 'recap') {
                        if (this.fAdjType === '') {
                            this.fAdjType = 'STOCK OPNAME';
                            this.autoStoSelected = true;
                        }
                    } else {
                        this.fStoStatus = '';
                        if (this.autoStoSelected && this.fAdjType === 'STOCK OPNAME') {
                            this.fAdjType = '';
                        }
                        this.autoStoSelected = false;
                    }
                    this.recalc();
                },
                changePeriod() {
                    if (this.period === 'custom') return;
                    if (this.period === this.loadedPeriod) {
                        this.startDate = '';
                        this.endDate = '';
                        this.recalc();
                        return;
                    }
                    const p = this.period === '30d' ? {} : { period: this.period };
                    window.location.href = this.buildPageUrl(p);
                },
                onDateChange(changedField = 'start') {
                    if (this.startDate && this.endDate && this.endDate < this.startDate) {
                        if (changedField === 'start') {
                            this.endDate = this.startDate;
                        } else {
                            this.startDate = this.endDate;
                        }
                    }

                    const outOfStart = this.loadedPeriod !== 'all'
                        && this.loadedFrom
                        && ((this.startDate && this.startDate < this.loadedFrom) || (this.endDate && this.endDate < this.loadedFrom));
                    const outOfEnd = this.loadedPeriod !== 'all'
                        && this.loadedTo
                        && ((this.endDate && this.endDate > this.loadedTo) || (this.startDate && this.startDate > this.loadedTo));
                    const needServerFetch = outOfStart || outOfEnd || (this.loadedPeriod === 'custom' && (!this.startDate || !this.endDate));

                    if (needServerFetch) {
                        if (this.startDate || this.endDate) {
                            window.location.href = this.buildPageUrl({
                                start_date: this.startDate || '',
                                end_date: this.endDate || ''
                            });
                        } else {
                            window.location.href = this.buildPageUrl({});
                        }
                        return;
                    }

                    this.period = window.DRCFilter
                        ? window.DRCFilter.resolveDisplayPeriod(this.loadedPeriod, this.startDate, this.endDate)
                        : ((this.startDate || this.endDate) ? 'custom' : this.loadedPeriod);

                    this.$nextTick(() => {
                        if (this.$refs.periodSelect) {
                            this.$refs.periodSelect.value = this.period;
                        }
                        this.recalc();
                    });
                },
                exportData(format) {
                    const params = new URLSearchParams();
                    const effStart = this.startDate || (this.loadedPeriod !== 'all' ? this.loadedFrom : '');
                    const effEnd = this.endDate || (this.loadedPeriod !== 'all' ? this.loadedTo : '');
                    params.set('format', format || 'xlsx');
                    params.set('view', this.viewMode);
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (effStart) params.set('start_date', effStart);
                    if (effEnd) params.set('end_date', effEnd);
                    if (this.startTime) params.set('start_time', this.startTime);
                    if (this.endTime) params.set('end_time', this.endTime);
                    if (this.fAdjType) params.set('adjustment_type', this.fAdjType);
                    if (this.viewMode === 'recap' && this.fStoStatus) params.set('sto_status', this.fStoStatus);
                    if (String(this.fAccBelow).trim() !== '') params.set('accuracy_below', String(this.fAccBelow).trim());
                    if (this.sortBy && this.sortBy !== 'latest') params.set('sort', this.sortBy);
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                companyPillClass(t) {
                    if (t === 'CUSTOMER') return 'pill-good';
                    if (t === 'INTERNAL') return 'pill-warn';
                    return 'pill-info';
                },
                recapStatusPillClass(row) {
                    if (!row || !row.has_adjustment) return 'pill-neu';
                    if (row.adjustment_type === 'STOCK OPNAME') return 'pill-info';
                    if (row.adjustment_type === 'LOSS') return 'pill-crit';
                    if (['SURPLUS', 'FOUND', 'REPAIR'].includes(row.adjustment_type)) return 'pill-good';
                    return 'pill-neu';
                },
                get selectedItem() {
                    return this.itemsList.find(x => String(x.id) === String(this.selectedItemId)) || null;
                },
                initOld() {
                    if (this.selectedItem) {
                        this.qtySystem = Number(this.selectedItem.stock) || 0;
                    }
                    this.$nextTick(() => {
                        if (this.$refs.periodSelect) {
                            this.$refs.periodSelect.value = this.period;
                        }
                    });
                },
                onItemChange() {
                    if (this.selectedItem) {
                        this.qtySystem = Number(this.selectedItem.stock) || 0;
                        this.rawActual = String(this.qtySystem);
                        this.rawDiff = '0';
                        this.inputMode = 'actual';
                    } else {
                        this.qtySystem = 0;
                        this.rawActual = '';
                        this.rawDiff = '';
                    }
                },
                evalCalc(raw) {
                    return window.DRCCalc ? window.DRCCalc.eval(raw, 2) : null;
                },
                round2(v) {
                    const n = Math.round((Number(v) || 0) * 100) / 100;
                    return Math.abs(n) < 0.0001 ? 0 : n;
                },
                calcAccuracyPct(type, sys, act) {
                    if (String(type || '').toUpperCase().trim() !== 'STOCK OPNAME') return null;
                    const s = this.round2(sys);
                    const a = this.round2(act);
                    if (Math.abs(s) < 0.0001) {
                        return Math.abs(a) < 0.0001 ? 100 : 0;
                    }
                    const diff = Math.abs(a - s);
                    const acc = Math.max(0, (1 - (diff / Math.abs(s))) * 100);
                    return Math.round(acc * 100) / 100;
                },
                fmtAccuracyPct(pct) {
                    if (pct === null || pct === undefined || isNaN(pct)) return '-';
                    const rounded = Math.round(Number(pct) * 100) / 100;
                    return String(rounded) + '%';
                },
                get resultActual() {
                    const a = this.evalCalc(this.rawActual);
                    return a === null ? this.qtySystem : a;
                },
                get resultDiff() {
                    const d = this.evalCalc(this.rawDiff);
                    return d === null ? 0 : d;
                },
                get previewAccuracyLabel() {
                    if (!this.selectedItem) return '-';
                    const acc = this.calcAccuracyPct(this.adjType, this.qtySystem, this.resultActual);
                    return this.fmtAccuracyPct(acc);
                },
                onInputActual() {
                    this.inputMode = 'actual';
                    const val = this.evalCalc(this.rawActual);
                    if (val !== null) {
                        const diff = this.round2(val - this.qtySystem);
                        this.rawDiff = (diff > 0 ? '+' : '') + diff;
                    }
                },
                onInputDiff() {
                    this.inputMode = 'diff';
                    const val = this.evalCalc(this.rawDiff);
                    if (val !== null) {
                        const act = this.round2(this.qtySystem + val);
                        this.rawActual = String(act);
                    }
                },
                submitAdd(formEl) {
                    if (this.isSubmitting) return;
                    this.addError = '';
                    if (!this.selectedItemId || !this.selectedItem) {
                        this.addError = 'Item wajib dipilih terlebih dahulu.';
                        return;
                    }
                    if (!this.adjType) {
                        this.addError = 'Kategori adjustment wajib dipilih.';
                        return;
                    }

                    const hasActual = String(this.rawActual || '').trim() !== '';
                    const hasDiff = String(this.rawDiff || '').trim() !== '';
                    if (!hasActual && !hasDiff) {
                        this.addError = 'Qty Actual atau Qty Diff wajib diisi.';
                        return;
                    }

                    const parsedActual = hasActual ? this.evalCalc(this.rawActual) : null;
                    const parsedDiff = hasDiff ? this.evalCalc(this.rawDiff) : null;

                    if (hasActual && parsedActual === null) {
                        this.addError = 'Format perhitungan Qty Actual tidak valid.';
                        return;
                    }
                    if (hasDiff && parsedDiff === null) {
                        this.addError = 'Format perhitungan Qty Diff tidak valid.';
                        return;
                    }

                    let qtyActual, qtyDiff;
                    if (this.inputMode === 'diff' && parsedDiff !== null) {
                        qtyDiff = parsedDiff;
                        qtyActual = this.round2(this.qtySystem + qtyDiff);
                    } else if (parsedActual !== null) {
                        qtyActual = parsedActual;
                        qtyDiff = this.round2(qtyActual - this.qtySystem);
                    } else {
                        qtyDiff = parsedDiff;
                        qtyActual = this.round2(this.qtySystem + qtyDiff);
                    }

                    if (qtyActual < 0) {
                        this.addError = 'Qty Actual tidak boleh minus.';
                        return;
                    }
                    if (qtyActual > MAX_QTY || Math.abs(qtyDiff) > MAX_QTY) {
                        this.addError = 'Nilai Qty Adjustment melebihi batas maksimal 99.999.999,99.';
                        return;
                    }
                    if (this.adjType === 'LOSS' && qtyActual >= this.qtySystem) {
                        this.addError = 'Kategori LOSS: Qty Actual harus lebih kecil dari Qty System (' + this.qtySystem + ').';
                        return;
                    }
                    if (['SURPLUS', 'FOUND', 'REPAIR'].includes(this.adjType) && qtyActual <= this.qtySystem) {
                        this.addError = 'Kategori ' + this.adjType + ': Qty Actual harus lebih besar dari Qty System (' + this.qtySystem + ').';
                        return;
                    }

                    this.isSubmitting = true;
                    formEl.submit();
                },
                resetFilter() {
                    if (this.loadedPeriod === 'custom') {
                        window.location.href = this.buildPageUrl({});
                        return;
                    }
                    this.q = '';
                    this.startDate = '';
                    this.endDate = '';
                    this.startTime = '';
                    this.endTime = '';
                    this.fAdjType = this.viewMode === 'recap' ? 'STOCK OPNAME' : '';
                    this.autoStoSelected = this.viewMode === 'recap';
                    this.fStoStatus = '';
                    this.fAccBelow = '';
                    this.sortBy = 'latest';
                    this.period = this.loadedPeriod;
                    this.$nextTick(() => {
                        if (this.$refs.periodSelect) this.$refs.periodSelect.value = this.period;
                        this.recalc();
                    });
                },
                syncAdjustmentsFromDom() {
                    const tbody = this.$refs.historyTbody;
                    if (!tbody) return;

                    const prevIds = new Set(this.adjustmentsList.map(a => Number(a.id)));
                    const domRows = Array.from(tbody.querySelectorAll('tr[data-row]'));
                    const nextList = domRows.map(tr => ({
                        id: Number(tr.dataset.id || 0),
                        item_id: Number(tr.dataset.itemId || 0),
                        date_ymd: tr.dataset.date || '',
                        time_hm: tr.dataset.time || '',
                        date_fmt: tr.dataset.dateFmt || '-',
                        ts: Number(tr.dataset.ts || 0),
                        adjustment_type: String(tr.dataset.adjtype || '').toUpperCase().trim(),
                        qty_system: parseFloat(tr.dataset.qtySys || '0') || 0,
                        qty_actual: parseFloat(tr.dataset.qtyAct || '0') || 0,
                        qty_diff: parseFloat(tr.dataset.qtyDiff || '0') || 0,
                        user_name: tr.dataset.userName || 'PPIC',
                        user_role: tr.dataset.userRole || 'PPIC',
                        notes: tr.dataset.notes || '-'
                    }));
                    this.adjustmentsList = nextList;

                    // Perbarui saldo stok di itemsList khusus untuk transaksi baru yang masuk saat auto-refresh
                    const latestNewByItem = {};
                    for (let i = 0; i < nextList.length; i++) {
                        const a = nextList[i];
                        if (!a.item_id || prevIds.has(a.id)) continue;
                        const prev = latestNewByItem[a.item_id];
                        if (!prev || a.ts > prev.ts || (a.ts === prev.ts && a.id > prev.id)) {
                            latestNewByItem[a.item_id] = a;
                        }
                    }
                    for (let i = 0; i < this.itemsList.length; i++) {
                        const it = this.itemsList[i];
                        if (latestNewByItem[it.id]) {
                            it.stock = latestNewByItem[it.id].qty_actual;
                        }
                    }
                },
                onTableRefreshed() {
                    this.syncAdjustmentsFromDom();
                    this.recalc();
                },
                matchTime(hm) {
                    if (window.DRCFilter) {
                        return window.DRCFilter.matchTimeRange(hm, this.startTime, this.endTime);
                    }
                    if (this.startTime && hm < this.startTime) return false;
                    if (this.endTime && hm > this.endTime) return false;
                    return true;
                },
                matchRow(el) {
                    const s = el.dataset.search || '';
                    const d = el.dataset.date || '';
                    const t = el.dataset.time || '';
                    const at = el.dataset.adjtype || '';
                    const accRaw = el.dataset.acc || '';
                    const kw = this.q.trim().toLowerCase();

                    if (kw && !s.includes(kw)) return false;
                    if (this.startDate && d < this.startDate) return false;
                    if (this.endDate && d > this.endDate) return false;
                    if (!this.matchTime(t)) return false;
                    if (this.fAdjType && at !== this.fAdjType) return false;

                    if (String(this.fAccBelow).trim() !== '') {
                        const threshold = parseFloat(this.fAccBelow);
                        if (!isNaN(threshold) && threshold >= 0 && threshold <= 100) {
                            if (accRaw === '') return false;
                            const accVal = parseFloat(accRaw);
                            if (isNaN(accVal) || accVal >= threshold) return false;
                        }
                    }

                    return true;
                },
                recomputeRecap() {
                    const isStoMode = this.fAdjType === 'STOCK OPNAME';
                    const kw = this.q.trim().toLowerCase();
                    const accBelowRaw = String(this.fAccBelow || '').trim();
                    const hasAccBelow = accBelowRaw !== '' && !isNaN(parseFloat(accBelowRaw)) && parseFloat(accBelowRaw) >= 0 && parseFloat(accBelowRaw) <= 100;
                    const accThreshold = hasAccBelow ? parseFloat(accBelowRaw) : null;

                    const adjByItem = {};
                    for (let i = 0; i < this.adjustmentsList.length; i++) {
                        const a = this.adjustmentsList[i];
                        if (this.startDate && a.date_ymd < this.startDate) continue;
                        if (this.endDate && a.date_ymd > this.endDate) continue;
                        if (!this.matchTime(a.time_hm)) continue;
                        if (this.fAdjType && a.adjustment_type !== this.fAdjType) continue;
                        if (!adjByItem[a.item_id]) adjByItem[a.item_id] = [];
                        adjByItem[a.item_id].push(a);
                    }

                    Object.values(adjByItem).forEach(arr => {
                        arr.sort((a, b) => (b.ts !== a.ts ? b.ts - a.ts : b.id - a.id));
                    });

                    const typeRank = (t) => (t === 'CUSTOMER' ? 1 : (t === 'INTERNAL' ? 2 : (t === 'SUPPLIER' ? 3 : 4)));
                    const groupedMap = {};

                    for (let i = 0; i < this.itemsList.length; i++) {
                        const it = this.itemsList[i];
                        const cType = ['CUSTOMER', 'INTERNAL', 'SUPPLIER'].includes(it.company_type) ? it.company_type : 'INTERNAL';
                        const cCode = it.company_code || 'INTERNAL';
                        const cName = it.company_name || 'PT. Dian Raya Cipta';
                        const itemAdjs = adjByItem[it.id] || [];
                        const hasAdj = itemAdjs.length > 0;

                        let effType = null;
                        let effSystem = this.round2(it.stock);
                        let effActual = null;
                        let effDiff = null;
                        let accPct = null;
                        let accLabel = '-';
                        let sessionCount = 0;
                        let statusLabel = isStoMode ? 'BELUM STO' : 'BELUM ADA';
                        let dateFmt = '-';
                        let timeHm = '';
                        let userName = '-';
                        let notes = '-';

                        if (hasAdj) {
                            const latest = itemAdjs[0];
                            effType = latest.adjustment_type;
                            effSystem = this.round2(latest.qty_system);
                            effActual = this.round2(latest.qty_actual);
                            sessionCount = 1;
                            const anchorTs = Number(latest.ts) || 0;

                            for (let j = 1; j < itemAdjs.length; j++) {
                                const prev = itemAdjs[j];
                                if (prev.adjustment_type !== effType) break;
                                if (Math.abs(this.round2(prev.qty_actual) - effSystem) >= 0.005) break;
                                if (Math.abs(anchorTs - (Number(prev.ts) || 0)) > SESSION_CHAIN_SECONDS) break;
                                effSystem = this.round2(prev.qty_system);
                                sessionCount++;
                            }

                            effDiff = this.round2(effActual - effSystem);
                            accPct = this.calcAccuracyPct(effType, effSystem, effActual);
                            accLabel = this.fmtAccuracyPct(accPct);
                            statusLabel = effType === 'STOCK OPNAME'
                                ? ('SUDAH STO' + (sessionCount > 1 ? ' (' + sessionCount + 'x)' : ''))
                                : (effType + (sessionCount > 1 ? ' (' + sessionCount + 'x)' : ''));
                            dateFmt = latest.date_fmt;
                            timeHm = latest.time_hm;
                            userName = latest.user_name;
                            notes = latest.notes;
                        }

                        if (this.fStoStatus === 'checked' && !hasAdj) continue;
                        if (this.fStoStatus === 'unchecked' && hasAdj) continue;
                        if (hasAccBelow && (accPct === null || accPct >= accThreshold)) continue;

                        if (kw) {
                            const hay = [
                                it.part_no, it.part_name, it.type,
                                cCode, cName, cType,
                                statusLabel, effType || '', userName, notes
                            ].join(' ').toLowerCase();
                            if (!hay.includes(kw)) continue;
                        }

                        const gKey = `${cType}|${cCode.toUpperCase()}|${it.company_id}`;
                        if (!groupedMap[gKey]) {
                            groupedMap[gKey] = {
                                group_key: gKey,
                                company_id: it.company_id,
                                company_code: cCode,
                                company_name: cName,
                                company_type: cType,
                                rows: []
                            };
                        }

                        groupedMap[gKey].rows.push({
                            key: `${gKey}-${it.id}`,
                            item_id: it.id,
                            part_no: it.part_no,
                            part_name: it.part_name,
                            item_type: it.type,
                            uom: it.uom,
                            has_adjustment: hasAdj,
                            adjustment_type: effType,
                            status_label: statusLabel,
                            session_count: sessionCount,
                            date_fmt: dateFmt,
                            time_hm: timeHm,
                            qty_system: effSystem,
                            qty_actual: effActual,
                            qty_diff: effDiff,
                            accuracy_pct: accPct,
                            accuracy_label: accLabel,
                            user_name: userName,
                            notes: notes
                        });
                    }

                    const groupsList = Object.values(groupedMap).sort((a, b) => {
                        const rA = typeRank(a.company_type);
                        const rB = typeRank(b.company_type);
                        if (rA !== rB) return rA - rB;
                        const cCmp = a.company_code.localeCompare(b.company_code, undefined, { sensitivity: 'base' });
                        if (cCmp !== 0) return cCmp;
                        return a.company_name.localeCompare(b.company_name, undefined, { sensitivity: 'base' });
                    });

                    let seq = 1;
                    let gItems = 0, gChecked = 0, gUnchecked = 0, gNetDiff = 0, gStoCount = 0, gStoSum = 0;

                    for (let i = 0; i < groupsList.length; i++) {
                        const grp = groupsList[i];
                        grp.rows.sort((a, b) => {
                            if (this.sortBy === 'accuracy_asc' || this.sortBy === 'accuracy_desc') {
                                if (a.accuracy_pct === null && b.accuracy_pct !== null) return 1;
                                if (a.accuracy_pct !== null && b.accuracy_pct === null) return -1;
                                if (a.accuracy_pct !== null && b.accuracy_pct !== null && Math.abs(a.accuracy_pct - b.accuracy_pct) > 0.0001) {
                                    return this.sortBy === 'accuracy_asc' ? (a.accuracy_pct - b.accuracy_pct) : (b.accuracy_pct - a.accuracy_pct);
                                }
                            }
                            const nCmp = a.part_name.localeCompare(b.part_name, undefined, { sensitivity: 'base' });
                            if (nCmp !== 0) return nCmp;
                            return a.part_no.localeCompare(b.part_no, undefined, { sensitivity: 'base' });
                        });

                        let sChecked = 0, sUnchecked = 0, sNetDiff = 0, sStoCount = 0, sStoSum = 0;
                        for (let j = 0; j < grp.rows.length; j++) {
                            const r = grp.rows[j];
                            r.seq_no = seq++;
                            if (r.has_adjustment) {
                                sChecked++;
                                sNetDiff = this.round2(sNetDiff + (Number(r.qty_diff) || 0));
                            } else {
                                sUnchecked++;
                            }
                            if (r.accuracy_pct !== null) {
                                sStoCount++;
                                sStoSum += Number(r.accuracy_pct);
                            }
                        }

                        const sTotal = grp.rows.length;
                        const sAvg = sStoCount > 0 ? Math.round((sStoSum / sStoCount) * 100) / 100 : null;
                        grp.subtotal = {
                            label: `SUBTOTAL ${grp.company_code} (${grp.company_type})`,
                            total_items: sTotal,
                            checked_count: sChecked,
                            unchecked_count: sUnchecked,
                            summary_text: `${sTotal} Item · Sudah: ${sChecked} · Belum: ${sUnchecked}`,
                            net_diff: sChecked > 0 ? sNetDiff : null,
                            sto_count: sStoCount,
                            avg_accuracy: sAvg,
                            avg_accuracy_label: this.fmtAccuracyPct(sAvg)
                        };

                        gItems += sTotal;
                        gChecked += sChecked;
                        gUnchecked += sUnchecked;
                        gNetDiff = this.round2(gNetDiff + sNetDiff);
                        gStoCount += sStoCount;
                        gStoSum += sStoSum;
                    }

                    const gAvg = gStoCount > 0 ? Math.round((gStoSum / gStoCount) * 100) / 100 : null;
                    this.recapGroups = groupsList;
                    this.recapTotals = {
                        total_items: gItems,
                        checked_count: gChecked,
                        unchecked_count: gUnchecked,
                        summary_text: `${gItems} Item · Sudah: ${gChecked} · Belum: ${gUnchecked}`,
                        net_diff: gChecked > 0 ? gNetDiff : null,
                        sto_count: gStoCount,
                        avg_accuracy: gAvg,
                        avg_accuracy_label: this.fmtAccuracyPct(gAvg)
                    };
                },
                recalc() {
                    this.recomputeRecap();

                    const root = this.$root;
                    this.$nextTick(() => {
                        const tbody = this.$refs.historyTbody || root.querySelector('tbody');
                        const rows = tbody ? Array.from(tbody.querySelectorAll('tr[data-row]')) : [];

                        if (tbody && rows.length > 1) {
                            rows.sort((a, b) => {
                                const idxA = Number(a.dataset.origIdx || 0);
                                const idxB = Number(b.dataset.origIdx || 0);
                                if (this.sortBy === 'latest') {
                                    return idxA - idxB;
                                }

                                const hasA = (a.dataset.acc || '') !== '';
                                const hasB = (b.dataset.acc || '') !== '';
                                if (!hasA && !hasB) return idxA - idxB;
                                if (!hasA) return 1;
                                if (!hasB) return -1;

                                const valA = parseFloat(a.dataset.acc);
                                const valB = parseFloat(b.dataset.acc);
                                if (valA !== valB) {
                                    return this.sortBy === 'accuracy_asc' ? (valA - valB) : (valB - valA);
                                }
                                return idxA - idxB;
                            });
                            rows.forEach(tr => tbody.appendChild(tr));
                        }

                        let c = 0;
                        let stoCount = 0;
                        let stoSum = 0;
                        rows.forEach(tr => {
                            if (this.matchRow(tr)) {
                                c++;
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = c;
                                if ((tr.dataset.acc || '') !== '') {
                                    const av = parseFloat(tr.dataset.acc);
                                    if (!isNaN(av)) {
                                        stoCount++;
                                        stoSum += av;
                                    }
                                }
                            }
                        });
                        this.visibleCount = c;
                        this.visibleStoCount = stoCount;
                        this.avgStoAccuracy = stoCount > 0 ? Math.round((stoSum / stoCount) * 100) / 100 : null;
                    });
                }
            };
        }
    </script>
</x-app-layout>