<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Lot Tracer"
                       subtitle="Pemantauan progres Lot produksi, durasi, sisa material, WIP, Act FG, dan Top/End Coil.">
            <x-slot name="actions">
                @php
                    $overdueActionCount = (int) ($bulkModalData['overdue_ready_count'] ?? 0)
                        + count($bulkModalData['overdue_wip_lots'] ?? []);
                @endphp
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-lot-tracers')"
                            title="Export Lot Tracer sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Export Excel</span>
                    </button>
                    <button type="button" class="btn btn-primary"
                            @click="$dispatch('open-bulk-finish')"
                            title="Tutup massal Lot WIP = 0 atau pilih Lot Overdue (> {{ $bulkModalData['overdue_days'] ?? 30 }} hari)">
                        <x-icon name="check" />
                        <span>Tutup Massal</span>
                        @if($overdueActionCount > 0)
                            <span class="count-chip"
                                  style="background: rgba(255, 255, 255, 0.22); color: #ffffff;">{{ $overdueActionCount }}</span>
                        @endif
                    </button>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $totalTargetRows = $groupedLots->sum(fn ($g) => $g['rows']->count());
        $overdueDays     = (int) ($bulkModalData['overdue_days'] ?? \App\Models\LotTracer::OVERDUE_DAYS);
        $hpMeta = [
            'period'      => $historyPeriod['period'] ?? '30d',
            'start_date'  => $historyPeriod['start_date'] ?? '',
            'end_date'    => $historyPeriod['end_date'] ?? '',
            'loaded_from' => $historyPeriod['loaded_from'] ?? '',
        ];
    @endphp

    <div class="panel"
         x-data="lotTracerPage({{ Js::from(route('exports.lot_tracers')) }}, {{ Js::from($bulkModalData) }}, {{ Js::from(route('lot_tracers.index')) }}, {{ Js::from($hpMeta) }})"
         @export-lot-tracers.window="exportData()"
         @open-bulk-finish.window="openBulkModal()"
         x-init="recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Pemantauan Lot Produksi</span>
                <span class="count-chip"><span x-text="visibleGroups">{{ $groupedLots->count() }}</span><span>KELOMPOK LOT</span></span>
                <span class="count-chip count-chip-sub"><span x-text="visibleTargets">{{ $totalTargetRows }}</span><span>TARGET WIP</span></span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <select x-model="period" @change="changePeriod()"
                        class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0"
                        title="Lot ON PROGRESS selalu tampil penuh; pilihan ini membatasi riwayat Lot FINISH yang dimuat dari server">
                    <option value="30d">Aktif + 30 Hr</option>
                    <option value="90d">Aktif + 90 Hr</option>
                    <option value="all">Semua Data</option>
                    <option value="custom" x-show="period === 'custom'" x-cloak>Rentang Tanggal</option>
                </select>

                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari No. Lot, Material, Output..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto">
                    <span class="text-[11px] font-semibold text-slate-500">Tgl</span>
                    <input type="date" x-model="startDate"
                           @change="if(endDate && endDate < startDate) endDate = startDate; onDateChange()"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32"
                           title="Filter Tanggal Dibuat Mulai">
                    <span class="text-slate-400">–</span>
                    <input type="date" x-model="endDate" :min="startDate" @change="onDateChange()"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32"
                           title="Filter Tanggal Dibuat Akhir">
                </div>

                <select x-model="fProcess" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Proses</option>
                    @foreach($processes as $proc)
                        <option value="{{ $proc->id }}">{{ $proc->process_name }}</option>
                    @endforeach
                </select>

                <select x-model="fStatus" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Status</option>
                    <option value="ON PROGRESS">ON PROGRESS</option>
                    <option value="FINISH">FINISH</option>
                </select>

                <select x-model="fWipState" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Kondisi WIP">
                    <option value="">Semua Kondisi WIP</option>
                    <option value="ready_zero">WIP = 0 (Siap Tutup)</option>
                    <option value="wip_positive">WIP &gt; 0 (Semua Masih Ada WIP)</option>
                    <option value="wip_progress">WIP &gt; 0 · Sedang Berjalan (&gt; 0%)</option>
                    <option value="wip_zero_prod">WIP &gt; 0 · Belum Produksi (0%)</option>
                </select>

                <select x-model="fAgeGroup" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0" title="Filter Durasi Lot">
                    <option value="">Semua Durasi</option>
                    <option value="normal">≤ {{ $overdueDays }} Hari (Normal)</option>
                    <option value="overdue">&gt; {{ $overdueDays }} Hari (Overdue)</option>
                </select>

                <button type="button"
                        x-show="q || startDate || endDate || fProcess || fStatus || fWipState || fAgeGroup || period === 'custom'" x-cloak
                        @click="resetFilter()"
                        class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[4%] text-center">No</th>
                        <th class="w-[9%]">No. Lot &amp; Waktu</th>
                        <th class="w-[9%]">Proses</th>
                        <th class="w-[18%]">Material &amp; Pendamping</th>
                        <th class="num w-[6%]">Mat. Out</th>
                        <th class="num w-[7%]">Material Saat Ini</th>
                        <th class="num w-[6%]">Mat. Return</th>
                        <th class="num w-[6%]">Top/End Coil</th>
                        <th class="w-[13%]">Target Output</th>
                        <th class="num w-[5%]">Target Est</th>
                        <th class="num w-[5%]">Act Prod</th>
                        <th class="num w-[4%]">NG</th>
                        <th class="num w-[5%]">Act FG</th>
                        <th class="num w-[5%]">WIP</th>
                        <th class="w-[9%]">Progres</th>
                        <th class="w-[7%] text-center">Status &amp; Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($groupedLots as $gIdx => $grp)
                        @php
                            $first      = $grp['first'];
                            $matItem    = $first->materialItem;
                            $matUom     = $matItem->uom ?? '';
                            $companions = $first->companion_details ?? [];
                            $rows       = $grp['rows'];
                            $matSaatIni = $grp['material_saat_ini'];
                            $topEndVal  = $grp['top_end_coil'];
                            $ageDays    = $grp['age_days'];
                        @endphp
                        <tr x-ref="grp_{{ $gIdx }}"
                            data-process="{{ $grp['process_id'] }}"
                            data-status="{{ $grp['status_lot'] }}"
                            data-created-date="{{ $grp['created_date'] }}"
                            data-wip-cat="{{ $grp['wip_category'] }}"
                            data-age-days="{{ $ageDays !== null ? $ageDays : '' }}"
                            data-overdue="{{ $grp['is_overdue'] ? '1' : '0' }}"
                            data-search="{{ $grp['search_index'] }}"
                            data-targets="{{ $rows->count() }}"
                            x-show="matchGroup($el)">

                            {{-- 1. NO KELOMPOK --}}
                            <td class="text-center num text-slate-500 font-semibold" data-col-no>{{ $gIdx + 1 }}</td>

                            {{-- 2. NO. LOT, TIPE BOM, TANGGAL DIBUAT, & DURASI --}}
                            <td>
                                <div class="num font-bold text-accent text-[13px]">{{ $grp['lot_number'] }}</div>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span class="pill pill-info">{{ $grp['bom_type'] }}</span>
                                    @if($first->is_coil)
                                        <span class="text-[10.5px] font-semibold uppercase tracking-wide text-slate-500">· COIL</span>
                                    @endif
                                </div>
                                <div class="mt-1.5 num text-[10.5px] text-slate-500 whitespace-nowrap">
                                    Dibuat: {{ $grp['created_fmt'] }}
                                </div>
                                @if($grp['status_lot'] === 'ON PROGRESS')
                                    <div class="mt-1 flex flex-wrap items-center gap-1">
                                        @if($grp['is_overdue'])
                                            <span class="pill pill-crit num" title="Melebihi {{ $overdueDays }} hari sejak dibuat">
                                                OVERDUE · {{ $ageDays }} Hr
                                            </span>
                                        @elseif($ageDays !== null)
                                            <span class="num text-[10.5px] font-semibold text-slate-600">
                                                Durasi: {{ $ageDays }} Hr
                                            </span>
                                        @endif

                                        @if($grp['is_ready_to_close'])
                                            <span class="pill pill-good" title="Seluruh target WIP sudah 0, aman ditutup">SIAP TUTUP</span>
                                        @elseif($grp['is_overdue'] && $grp['wip_category'] === 'wip_zero_prod')
                                            <span class="pill pill-warn" title="Belum ada hasil produksi (0%), wajib cek fisik manual">0% PROD</span>
                                        @endif
                                    </div>
                                @endif
                            </td>

                            {{-- 3. PROSES --}}
                            <td>
                                <span class="font-semibold text-xs text-slate-800">{{ $grp['process_name'] }}</span>
                            </td>

                            {{-- 4. MATERIAL & PENDAMPING --}}
                            <td class="!p-0">
                                <div class="divide-y divide-slate-200">
                                    <div class="subrow justify-between gap-2">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <span class="pill pill-good w-[78px] justify-center flex-none">TRIGGER</span>
                                            <div class="min-w-0">
                                                @if(!empty($matItem?->part_no))
                                                    <div class="num text-[11px] font-bold text-accent truncate">{{ $matItem->part_no }}</div>
                                                @endif
                                                <div class="font-semibold text-slate-900 text-xs truncate">{{ $matItem->part_name ?? '-' }}</div>
                                            </div>
                                        </div>
                                        <span class="ty ty-{{ ($matItem->type ?? 'RM') === 'FG/KOMPONEN' ? 'FGK' : ($matItem->type ?? 'RM') }} flex-none">
                                            {{ $matItem->type ?? 'RM' }}
                                        </span>
                                    </div>

                                    @foreach($companions as $comp)
                                        @php
                                            $compType = $comp['type'] ?? 'RM';
                                        @endphp
                                        <div class="subrow justify-between gap-2 bg-slate-50/50">
                                            <div class="flex items-center gap-2 min-w-0">
                                                <span class="pill pill-neu w-[78px] justify-center flex-none">PENDAMPING</span>
                                                <div class="min-w-0">
                                                    @if(!empty($comp['part_no']) && $comp['part_no'] !== '-')
                                                        <div class="num text-[11px] font-bold text-accent truncate">{{ $comp['part_no'] }}</div>
                                                    @endif
                                                    <div class="font-medium text-slate-800 text-xs truncate">{{ $comp['part_name'] }}</div>
                                                </div>
                                            </div>
                                            <span class="ty ty-{{ $compType === 'FG/KOMPONEN' ? 'FGK' : $compType }} flex-none">
                                                {{ $compType }}
                                            </span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 5. MAT. OUT --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    <div class="subrow-qty">
                                        <span class="font-bold text-slate-900">{{ floatval($first->qty_material_out) }}</span>
                                        <span class="text-[11px] text-slate-500">{{ $matUom }}</span>
                                    </div>
                                    @foreach($companions as $comp)
                                        <div class="subrow-qty bg-slate-50/50">
                                            <span class="font-semibold text-slate-700">{{ floatval($comp['qty_out']) }}</span>
                                            <span class="text-[11px] text-slate-500">{{ $comp['uom'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 6. MATERIAL SAAT INI --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    <div class="subrow-qty">
                                        <span class="font-bold {{ $matSaatIni > 0 ? 'text-accent' : 'text-slate-400' }}">
                                            {{ floatval($matSaatIni) }}
                                        </span>
                                        <span class="text-[11px] text-slate-500">{{ $matUom }}</span>
                                    </div>
                                    @foreach($companions as $comp)
                                        <div class="subrow-qty bg-slate-50/50">
                                            <span class="font-semibold {{ $comp['qty_saat_ini'] > 0 ? 'text-accent' : 'text-slate-400' }}">
                                                {{ floatval($comp['qty_saat_ini']) }}
                                            </span>
                                            <span class="text-[11px] text-slate-500">{{ $comp['uom'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 7. MAT. RETURN --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    <div class="subrow-qty">
                                        <span class="font-semibold {{ $first->qty_material_return > 0 ? 'text-emerald-700' : 'text-slate-400' }}">
                                            {{ floatval($first->qty_material_return) }}
                                        </span>
                                        <span class="text-[11px] text-slate-500">{{ $matUom }}</span>
                                    </div>
                                    @foreach($companions as $comp)
                                        <div class="subrow-qty bg-slate-50/50">
                                            <span class="font-semibold {{ $comp['qty_return'] > 0 ? 'text-emerald-700' : 'text-slate-400' }}">
                                                {{ floatval($comp['qty_return']) }}
                                            </span>
                                            <span class="text-[11px] text-slate-500">{{ $comp['uom'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 8. TOP/END COIL --}}
                            <td class="num whitespace-nowrap">
                                @if($topEndVal !== null)
                                    <div class="inline-flex items-baseline justify-end gap-1">
                                        <span class="font-bold {{ $topEndVal > 0 ? 'text-amber-700' : 'text-slate-500' }}">
                                            {{ floatval($topEndVal) }}
                                        </span>
                                        <span class="text-[11px] text-slate-500">KG</span>
                                    </div>
                                @else
                                    <span class="text-slate-400">-</span>
                                @endif
                            </td>

                            {{-- 9. TARGET OUTPUT --}}
                            <td class="!p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php
                                            $tItem = $r->targetItem;
                                            $tType = $tItem->type ?? 'FG';
                                        @endphp
                                        <div class="subrow justify-between gap-2">
                                            <div class="min-w-0">
                                                @if(!empty($tItem?->part_no))
                                                    <div class="num text-[11px] font-bold text-accent truncate">{{ $tItem->part_no }}</div>
                                                @endif
                                                <div class="font-semibold text-slate-900 text-xs truncate">{{ $tItem->part_name ?? '-' }}</div>
                                            </div>
                                            <span class="ty ty-{{ $tType === 'FG/KOMPONEN' ? 'FGK' : $tType }} flex-none">{{ $tType }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 10. TARGET EST --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php $outUom = $r->targetItem->uom ?? 'PCS'; @endphp
                                        <div class="subrow-qty">
                                            <span class="font-semibold text-slate-800">{{ floatval($r->target_qty_estimasi) }}</span>
                                            <span class="text-[11px] text-slate-500">{{ $outUom }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 11. ACT PROD --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php $outUom = $r->targetItem->uom ?? 'PCS'; @endphp
                                        <div class="subrow-qty">
                                            <span class="font-bold text-slate-900">{{ floatval($r->actual_qty_prod) }}</span>
                                            <span class="text-[11px] text-slate-500">{{ $outUom }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 12. NG --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php $outUom = $r->targetItem->uom ?? 'PCS'; @endphp
                                        <div class="subrow-qty">
                                            <span class="{{ (float) $r->qty_ng > 0 ? 'font-bold text-rose-700' : 'font-semibold text-slate-400' }}">
                                                {{ floatval($r->qty_ng) }}
                                            </span>
                                            <span class="text-[11px] text-slate-500">{{ $outUom }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 13. ACT FG --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php $outUom = $r->targetItem->uom ?? 'PCS'; @endphp
                                        <div class="subrow-qty">
                                            <span class="font-bold text-emerald-700">{{ floatval($r->act_fg) }}</span>
                                            <span class="text-[11px] text-slate-500">{{ $outUom }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 14. WIP --}}
                            <td class="num !p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php $outUom = $r->targetItem->uom ?? 'PCS'; @endphp
                                        <div class="subrow-qty">
                                            <span class="font-bold {{ (float) $r->qty_wip > 0 ? 'text-amber-700' : 'text-slate-400' }}">
                                                {{ floatval($r->qty_wip) }}
                                            </span>
                                            <span class="text-[11px] text-slate-500">{{ $outUom }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 15. PROGRES --}}
                            <td class="!p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($rows as $r)
                                        @php
                                            $pct = (float) $r->target_qty_estimasi > 0
                                                ? min(100, round(((float) $r->actual_qty_prod / (float) $r->target_qty_estimasi) * 100))
                                                : 0;
                                        @endphp
                                        <div class="subrow">
                                            <div class="inline-flex items-center gap-2" style="width: 160px;">
                                                <span class="track"><i style="width:{{ $pct }}%"></i></span>
                                                <span class="num text-xs font-semibold text-slate-700" style="width: 34px; text-align: right; flex: 0 0 34px;">{{ $pct }}%</span>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            {{-- 16. STATUS & AKSI --}}
                            <td class="text-center whitespace-nowrap">
                                @php
                                    $closeMsg = "Tutup seluruh Lot {$grp['lot_number']} menjadi FINISH? Semua sisa WIP pada Lot ini akan dianggap 0"
                                        . ($first->is_coil ? " dan sisa berat Coil akan dicatat sebagai Top/End Coil." : ".");
                                @endphp
                                @if($grp['status_lot'] === 'ON PROGRESS')
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <span class="pill pill-good">ON PROGRESS</span>
                                        <form id="fin-lot-{{ $first->id }}"
                                              action="{{ route('lot_tracers.set_finish', $first->id) }}"
                                              method="POST"
                                              class="inline"
                                              data-confirm-title="Tutup Lot Produksi"
                                              data-confirm-msg="{{ $closeMsg }}"
                                              @submit.prevent="$dispatch('open-confirm', { form: $el, title: $el.dataset.confirmTitle, message: $el.dataset.confirmMsg })">
                                            @csrf
                                            @method('PATCH')
                                            <button type="submit"
                                                    class="act-btn"
                                                    title="Tutup Lot (Set FINISH)">
                                                <x-icon name="check" />
                                            </button>
                                        </form>
                                    </div>
                                @else
                                    <div class="flex flex-col items-center gap-0.5">
                                        <span class="pill pill-neu">FINISH</span>
                                        @if($grp['finished_fmt'] !== '-')
                                            <span class="num text-[10.5px] text-slate-500 mt-0.5">
                                                {{ $grp['finished_fmt'] }}
                                            </span>
                                        @endif
                                        @if($ageDays !== null)
                                            <span class="num text-[10px] font-semibold text-slate-500">
                                                Durasi: {{ $ageDays }} Hr
                                            </span>
                                        @endif
                                        @if(($grp['finished_by_name'] ?? '-') !== '-')
                                            <span class="text-[10px] text-slate-500 truncate"
                                                  style="max-width: 132px;"
                                                  title="Ditutup oleh {{ $grp['finished_by_name'] }}">
                                                Oleh: {{ $grp['finished_by_name'] }}
                                            </span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="16">
                                <div class="empty">Belum ada data Lot Tracer pada periode ini.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL TUTUP MASSAL LOT PRODUKSI --}}
        <div x-show="bulkOpen" x-cloak class="modal-backdrop" @click.self="bulkOpen = false" @keydown.escape.window="bulkOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Tutup Massal Lot Produksi">
                <div class="panel-head">
                    <h3 class="panel-title">Tutup Massal Lot Produksi</h3>
                    <button type="button" class="act-btn" @click="bulkOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <div class="px-4 sm:px-5 pt-2.5 border-b border-slate-200 bg-slate-50/70">
                    <div class="ptabs" role="tablist" aria-label="Mode tutup massal">
                        <button type="button" role="tab"
                                :aria-selected="bulkTab === 'ready'"
                                @click="bulkTab = 'ready'; bulkError = ''">
                            <span>Siap Tutup (WIP = 0)</span>
                            <span class="count-chip" x-text="bulk.all_ready_count"></span>
                        </button>
                        <button type="button" role="tab"
                                :aria-selected="bulkTab === 'overdue_wip'"
                                @click="bulkTab = 'overdue_wip'; bulkError = ''">
                            <span>Overdue ber-WIP (&gt; <span x-text="bulk.overdue_days"></span> Hr)</span>
                            <span class="count-chip"
                                  :style="bulk.overdue_wip_lots.length > 0 ? 'background: var(--crit-bg); color: var(--crit);' : ''"
                                  x-text="bulk.overdue_wip_lots.length"></span>
                        </button>
                    </div>
                </div>

                {{-- TAB 1: TUTUP MASSAL LOT WIP = 0 --}}
                <form x-show="bulkTab === 'ready'"
                      action="{{ route('lot_tracers.bulk_finish') }}"
                      method="POST"
                      @submit.prevent="submitBulkReady($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="mode" value="ready">

                    <div class="panel-body space-y-3.5 overflow-y-auto">
                        <div x-show="bulkError" x-cloak class="alert alert-crit text-xs" role="alert">
                            <x-icon name="alert" />
                            <span x-text="bulkError"></span>
                        </div>

                        <div class="space-y-2.5">
                            <div class="lbl">Cakupan Lot (WIP = 0)</div>

                            <label class="flex items-start justify-between gap-3 p-3 rounded border cursor-pointer transition-colors"
                                   :class="bulkScope === 'overdue_ready' ? 'border-[#0B5CAD] bg-[#E4EEF8]/40' : 'border-slate-200 bg-white hover:bg-slate-50'">
                                <div class="flex items-start gap-2.5">
                                    <input type="radio" name="scope" value="overdue_ready" x-model="bulkScope" class="mt-0.5">
                                    <div>
                                        <div class="text-xs font-bold text-slate-900">
                                            Overdue (&gt; <span x-text="bulk.overdue_days"></span> Hari) · WIP = 0
                                        </div>
                                        <div class="text-[11px] text-slate-600 mt-0.5">
                                            Lot lama dengan target produksi tercapai 100%.
                                        </div>
                                    </div>
                                </div>
                                <span class="pill num flex-none"
                                      :class="bulk.overdue_ready_count > 0 ? 'pill-good' : 'pill-neu'"
                                      x-text="bulk.overdue_ready_count + ' LOT'"></span>
                            </label>

                            <label class="flex items-start justify-between gap-3 p-3 rounded border cursor-pointer transition-colors"
                                   :class="bulkScope === 'all_ready' ? 'border-[#0B5CAD] bg-[#E4EEF8]/40' : 'border-slate-200 bg-white hover:bg-slate-50'">
                                <div class="flex items-start gap-2.5">
                                    <input type="radio" name="scope" value="all_ready" x-model="bulkScope" class="mt-0.5">
                                    <div>
                                        <div class="text-xs font-bold text-slate-900">
                                            Semua Lot Aktif · WIP = 0
                                        </div>
                                        <div class="text-[11px] text-slate-600 mt-0.5">
                                            Seluruh Lot ON PROGRESS tanpa sisa WIP.
                                        </div>
                                    </div>
                                </div>
                                <span class="pill num flex-none"
                                      :class="bulk.all_ready_count > 0 ? 'pill-good' : 'pill-neu'"
                                      x-text="bulk.all_ready_count + ' LOT'"></span>
                            </label>
                        </div>

                        <p class="hint" style="margin: 0">
                            Sisa berat material <b>Coil</b> (jika ada) otomatis dicatat sebagai <b>Top/End Coil</b>.
                        </p>

                        <div x-show="bulk.overdue_wip_lots.length > 0 || bulk.overdue_unstarted_count > 0"
                             class="p-3 rounded bg-slate-50 border border-slate-200 text-xs space-y-1 text-slate-700">
                            <div class="font-bold text-slate-900">Lot Overdue di Luar Tab Ini</div>
                            <div x-show="bulk.overdue_wip_lots.length > 0">
                                <b class="num text-amber-700" x-text="bulk.overdue_wip_lots.length"></b> Lot masih ber-WIP (&gt; 0%) — tinjau di tab <b>Overdue ber-WIP</b>.
                            </div>
                            <div x-show="bulk.overdue_unstarted_count > 0">
                                <b class="num text-rose-700" x-text="bulk.overdue_unstarted_count"></b> Lot belum produksi (<b>0%</b>) — dikecualikan untuk cek fisik manual.
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="bulkOpen = false">Batal</button>
                        <button type="submit"
                                class="btn btn-primary"
                                :disabled="isBulkSubmitting || readyTargetCount === 0">
                            <span x-text="isBulkSubmitting ? 'Memproses...' : ('Tutup ' + readyTargetCount + ' Lot')"></span>
                        </button>
                    </div>
                </form>

                {{-- TAB 2: CHECKLIST LOT OVERDUE MASIH ADA WIP --}}
                <form x-show="bulkTab === 'overdue_wip'" x-cloak
                      action="{{ route('lot_tracers.bulk_finish') }}"
                      method="POST"
                      @submit.prevent="submitBulkOverdueWip($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="mode" value="overdue_wip">

                    <div class="panel-body space-y-3 overflow-y-auto">
                        <div x-show="bulkError" x-cloak class="alert alert-crit text-xs" role="alert">
                            <x-icon name="alert" />
                            <span x-text="bulkError"></span>
                        </div>

                        <div class="alert alert-warn text-xs">
                            <x-icon name="alert" />
                            <div>Pilih hanya Lot yang secara fisik telah selesai. Sisa WIP akan dinolkan dan sisa Coil dicatat sebagai <b>Top/End Coil</b>.</div>
                        </div>

                        <div x-show="bulk.overdue_unstarted_count > 0" class="text-[11.5px] text-rose-700 font-medium px-1">
                            <b class="num" x-text="bulk.overdue_unstarted_count"></b> Lot Overdue 0% produksi tidak ditampilkan dan wajib ditutup manual.
                        </div>

                        <template x-if="bulk.overdue_wip_lots.length === 0">
                            <div class="empty">
                                Tidak ada Lot Overdue (&gt; <span x-text="bulk.overdue_days"></span> hari) dengan sisa WIP.
                            </div>
                        </template>

                        <template x-if="bulk.overdue_wip_lots.length > 0">
                            <div class="space-y-2">
                                <div class="flex flex-wrap items-center justify-between gap-2 text-xs px-1">
                                    <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer">
                                        <input type="checkbox"
                                               :checked="selectedOverdueLots.length > 0 && selectedOverdueLots.length === bulk.overdue_wip_lots.length"
                                               @change="toggleAllOverdue($event.target.checked)">
                                        <span>Pilih Semua (<span class="num" x-text="bulk.overdue_wip_lots.length"></span> Lot)</span>
                                    </label>
                                    <span class="num text-slate-600">
                                        Terpilih: <b class="text-accent" x-text="selectedOverdueLots.length"></b> / <span x-text="bulk.overdue_wip_lots.length"></span> Lot
                                    </span>
                                </div>

                                <div class="border border-slate-200 rounded divide-y divide-slate-200 max-h-72 overflow-y-auto bg-white">
                                    <template x-for="lt in bulk.overdue_wip_lots" :key="'ov-' + lt.lot_number">
                                        <label class="flex items-start gap-3 p-3 hover:bg-slate-50 cursor-pointer text-xs">
                                            <input type="checkbox"
                                                   name="lot_numbers[]"
                                                   :value="lt.lot_number"
                                                   x-model="selectedOverdueLots"
                                                   class="mt-0.5">
                                            <div class="min-w-0 flex-1">
                                                <div class="flex items-center gap-1.5 flex-wrap">
                                                    <span class="num font-bold text-accent" x-text="lt.lot_number"></span>
                                                    <span class="pill pill-crit num" x-text="'Durasi ' + lt.age_days + ' Hr'"></span>
                                                    <span class="text-[11px] font-semibold text-slate-600" x-text="lt.process_name"></span>
                                                    <span class="pill pill-warn" x-show="lt.is_coil">TOP/END COIL</span>
                                                    <span class="num text-[10.5px] text-slate-400" x-text="'· Dibuat ' + lt.created_fmt"></span>
                                                </div>
                                                <div class="text-[11px] text-slate-800 font-medium mt-1 break-words" x-text="lt.targets_summary"></div>
                                                <div class="text-[10.5px] text-slate-500 mt-0.5 num">
                                                    Material: <b class="text-slate-700" x-text="lt.mat_name"></b>
                                                    · Sisa Mesin: <b class="text-accent" x-text="lt.material_saat_ini + ' ' + lt.mat_uom"></b>
                                                </div>
                                            </div>
                                            <div class="text-right whitespace-nowrap flex-none">
                                                <div class="text-[10px] text-slate-500 uppercase font-semibold">Sisa WIP</div>
                                                <div class="num text-xs font-bold text-amber-700" x-text="lt.total_wip + ' ' + lt.out_uom"></div>
                                            </div>
                                        </label>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="bulkOpen = false">Batal</button>
                        <button type="submit"
                                class="btn btn-primary"
                                :disabled="isBulkSubmitting || selectedOverdueLots.length === 0">
                            <span x-text="isBulkSubmitting ? 'Memproses...' : ('Tutup ' + selectedOverdueLots.length + ' Lot Terpilih')"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function lotTracerPage(exportBase, bulkModalData, indexBase, historyPeriod) {
            const bulkData = bulkModalData || {
                overdue_days: 30,
                overdue_ready_count: 0,
                all_ready_count: 0,
                overdue_unstarted_count: 0,
                overdue_wip_lots: []
            };
            const hp = historyPeriod || {};
            return {
                period: hp.period || '30d',
                loadedFrom: hp.loaded_from || '',
                initialEndDate: hp.end_date || '',
                indexBase: indexBase,
                q: '',
                startDate: hp.start_date || '',
                endDate: hp.end_date || '',
                fProcess: '',
                fStatus: '',
                fWipState: '',
                fAgeGroup: '',
                exportBase: exportBase,
                bulk: bulkData,
                overdueDays: Number(bulkData.overdue_days || 30),
                visibleGroups: {{ $groupedLots->count() }},
                visibleTargets: {{ $totalTargetRows }},

                bulkOpen: false,
                bulkTab: 'ready',
                bulkScope: 'overdue_ready',
                selectedOverdueLots: [],
                bulkError: '',
                isBulkSubmitting: false,

                changePeriod() {
                    if (this.period === 'custom') return;
                    if (this.period === '30d') {
                        window.location.href = this.indexBase;
                        return;
                    }
                    window.location.href = `${this.indexBase}?period=${encodeURIComponent(this.period)}`;
                },
                onDateChange() {
                    const needReload =
                        (this.period !== 'all' && this.startDate && this.loadedFrom && this.startDate < this.loadedFrom)
                        || (this.period === 'custom' && (!this.startDate || (this.initialEndDate && (!this.endDate || this.endDate > this.initialEndDate))));

                    if (needReload) {
                        const params = new URLSearchParams();
                        if (this.startDate) params.set('start_date', this.startDate);
                        if (this.endDate) params.set('end_date', this.endDate);
                        const qs = params.toString();
                        window.location.href = qs ? `${this.indexBase}?${qs}` : this.indexBase;
                        return;
                    }
                    this.recalc();
                },
                get readyTargetCount() {
                    return this.bulkScope === 'all_ready'
                        ? Number(this.bulk.all_ready_count || 0)
                        : Number(this.bulk.overdue_ready_count || 0);
                },
                openBulkModal() {
                    this.bulkError = '';
                    this.isBulkSubmitting = false;
                    this.selectedOverdueLots = [];
                    this.bulkScope = Number(this.bulk.overdue_ready_count || 0) > 0 ? 'overdue_ready' : 'all_ready';
                    if (Number(this.bulk.all_ready_count || 0) === 0 && Array.isArray(this.bulk.overdue_wip_lots) && this.bulk.overdue_wip_lots.length > 0) {
                        this.bulkTab = 'overdue_wip';
                    } else {
                        this.bulkTab = 'ready';
                    }
                    this.bulkOpen = true;
                },
                toggleAllOverdue(checked) {
                    if (checked) {
                        this.selectedOverdueLots = (this.bulk.overdue_wip_lots || []).map(l => String(l.lot_number));
                    } else {
                        this.selectedOverdueLots = [];
                    }
                },
                submitBulkReady(formEl) {
                    if (this.isBulkSubmitting) return;
                    this.bulkError = '';
                    if (this.readyTargetCount <= 0) {
                        this.bulkError = 'Tidak ada Lot dengan WIP = 0 pada cakupan yang dipilih.';
                        return;
                    }
                    this.isBulkSubmitting = true;
                    formEl.submit();
                },
                submitBulkOverdueWip(formEl) {
                    if (this.isBulkSubmitting) return;
                    this.bulkError = '';
                    if (!Array.isArray(this.selectedOverdueLots) || this.selectedOverdueLots.length === 0) {
                        this.bulkError = 'Centang minimal 1 Lot Overdue terlebih dahulu.';
                        return;
                    }
                    this.isBulkSubmitting = true;
                    formEl.submit();
                },
                exportData() {
                    const params = new URLSearchParams();
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (this.startDate) params.set('start_date', this.startDate);
                    if (this.endDate) params.set('end_date', this.endDate);
                    if (this.fProcess) params.set('process_id', this.fProcess);
                    if (this.fStatus) params.set('status', this.fStatus);
                    if (this.fWipState) params.set('wip_state', this.fWipState);
                    if (this.fAgeGroup) params.set('age_group', this.fAgeGroup);
                    const qs = params.toString();
                    window.location.href = qs ? `${this.exportBase}?${qs}` : this.exportBase;
                },
                matchGroup(el) {
                    if (this.fProcess && String(el.dataset.process) !== String(this.fProcess)) {
                        return false;
                    }
                    if (this.fStatus && String(el.dataset.status) !== String(this.fStatus)) {
                        return false;
                    }

                    const cDate = String(el.dataset.createdDate || '');
                    if (this.startDate && (!cDate || cDate < this.startDate)) {
                        return false;
                    }
                    if (this.endDate && (!cDate || cDate > this.endDate)) {
                        return false;
                    }

                    const wipCat = String(el.dataset.wipCat || '');
                    if (this.fWipState === 'ready_zero' && wipCat !== 'ready_zero') {
                        return false;
                    } else if (this.fWipState === 'wip_positive' && wipCat !== 'wip_progress' && wipCat !== 'wip_zero_prod') {
                        return false;
                    } else if (this.fWipState === 'wip_progress' && wipCat !== 'wip_progress') {
                        return false;
                    } else if (this.fWipState === 'wip_zero_prod' && wipCat !== 'wip_zero_prod') {
                        return false;
                    }

                    if (this.fAgeGroup === 'overdue') {
                        if (el.dataset.overdue !== '1') {
                            return false;
                        }
                    } else if (this.fAgeGroup === 'normal') {
                        const rawAge = el.dataset.ageDays;
                        if (rawAge === '' || rawAge === undefined || Number(rawAge) > this.overdueDays) {
                            return false;
                        }
                    }

                    if (this.q.trim() !== '') {
                        const hay = String(el.dataset.search || '').toLowerCase();
                        if (!hay.includes(this.q.trim().toLowerCase())) {
                            return false;
                        }
                    }
                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        let gCount = 0;
                        let tCount = 0;
                        const rows = root.querySelectorAll('tbody tr[data-search]');
                        rows.forEach(tr => {
                            if (this.matchGroup(tr)) {
                                gCount++;
                                tCount += parseInt(tr.dataset.targets || '1', 10);
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = gCount;
                            }
                        });
                        this.visibleGroups = gCount;
                        this.visibleTargets = tCount;
                    });
                },
                resetFilter() {
                    if (this.period === 'custom') {
                        window.location.href = this.indexBase;
                        return;
                    }
                    this.q = '';
                    this.startDate = '';
                    this.endDate = '';
                    this.fProcess = '';
                    this.fStatus = '';
                    this.fWipState = '';
                    this.fAgeGroup = '';
                    this.recalc();
                }
            };
        }
    </script>
</x-app-layout>