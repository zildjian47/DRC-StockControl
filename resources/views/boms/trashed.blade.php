<x-app-layout>
    <x-slot name="header">
        <x-page-header title="BOM Nonaktif (Arsip)"
                       subtitle="Arsip kelompok BOM nonaktif untuk menjaga histori dan Lot lama.">
            <x-slot name="actions">
                <a href="{{ route('boms.index') }}" class="btn">
                    <x-icon name="chevron-left" />
                    <span>Daftar BOM</span>
                </a>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    <div class="panel"
         x-data="trashedBomPage({{ $groupedBoms->count() }}, {{ $boms->count() }})"
         x-init="recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Kelompok BOM Nonaktif</span>
                <span class="count-chip"><span x-text="visibleGroups"></span><span>KELOMPOK</span></span>
                <span class="count-chip count-chip-sub"><span x-text="visibleRows">{{ $boms->count() }}</span><span>BARIS</span></span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari Input / Output / BOM ID..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <select x-model="fProcess" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Proses</option>
                    @foreach($processes as $proc)
                        <option value="{{ $proc->id }}">{{ $proc->process_name }}</option>
                    @endforeach
                </select>

                <select x-model="fBomType" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Tipe BOM</option>
                    <option value="SINGLE">SINGLE</option>
                    <option value="MULTI-INPUT">MULTI-INPUT</option>
                    <option value="MULTI-OUTPUT">MULTI-OUTPUT</option>
                    <option value="KOMBINASI">KOMBINASI</option>
                </select>

                <button type="button" x-show="q || fProcess || fBomType" x-cloak
                        @click="q=''; fProcess=''; fBomType=''; recalc()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-12 text-center">No</th>
                        <th class="w-48">Proses &amp; Tipe BOM</th>
                        <th>Material Pembentuk (Trigger &amp; Pendamping)</th>
                        <th>Target Output &amp; Rasio Pemakaian</th>
                        <th class="w-36 col-time">Dinonaktifkan</th>
                        <th class="w-20 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($groupedBoms as $idx => $grp)
                        @php
                            $bType         = $grp['bom_type'];
                            $inactiveItems = $grp['inactive_items'] ?? [];
                        @endphp
                        <tr data-bom-row
                            data-search="{{ $grp['search_index'] }}"
                            data-process="{{ $grp['process_id'] }}"
                            data-bomtype="{{ $bType }}"
                            data-rows="{{ $grp['rows']->count() }}"
                            x-show="matchRow($el)">
                            <td class="text-center num font-semibold text-slate-500" data-col-no>{{ $idx + 1 }}</td>
                            <td>
                                <div class="font-semibold text-slate-900">{{ $grp['process_name'] }}</div>
                                <div class="mt-1 flex items-center gap-1.5 flex-wrap">
                                    @if($bType === 'SINGLE')
                                        <span class="pill pill-neu">SINGLE</span>
                                    @elseif($bType === 'MULTI-INPUT')
                                        <span class="pill pill-info">MULTI-INPUT</span>
                                    @elseif($bType === 'MULTI-OUTPUT')
                                        <span class="pill pill-warn">MULTI-OUTPUT</span>
                                    @else
                                        <span class="pill pill-good">KOMBINASI</span>
                                    @endif
                                    <span class="count-chip count-chip-sub num">{{ $grp['group_key'] }}</span>
                                </div>
                                @if(!empty($inactiveItems))
                                    <div class="mt-1.5 text-[11px] font-semibold text-amber-700 leading-snug">
                                        Item nonaktif: {{ implode(', ', $inactiveItems) }}
                                    </div>
                                @endif
                            </td>

                            <td class="p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($grp['inputs'] as $inRow)
                                        @php
                                            $inIt = $inRow['item'];
                                            $inTy = $inIt ? ('ty-' . ($inIt->type === 'FG/KOMPONEN' ? 'FGK' : $inIt->type)) : 'ty-RM';
                                        @endphp
                                        <div class="px-3 py-2.5 flex items-center justify-between gap-2 {{ $inRow['is_trigger'] ? '' : 'bg-slate-50/60' }}">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                @if($inRow['is_trigger'])
                                                    <span class="pill pill-good w-[88px] justify-center flex-none">TRIGGER</span>
                                                @else
                                                    <span class="pill pill-neu w-[88px] justify-center flex-none">PENDAMPING</span>
                                                @endif
                                                <div class="min-w-0 leading-tight">
                                                    <div class="flex items-center gap-1.5">
                                                        @if($inIt)
                                                            <span class="ty {{ $inTy }}">{{ $inIt->type }}</span>
                                                        @endif
                                                        <span class="num text-[11.5px] font-bold text-accent truncate">{{ $inIt?->part_no ?: '-' }}</span>
                                                    </div>
                                                    <div class="text-xs font-semibold text-slate-900 truncate mt-0.5">{{ $inIt?->part_name ?? '-' }}</div>
                                                </div>
                                            </div>
                                            <span class="num text-[11px] font-semibold text-slate-500 flex-none">{{ $inIt?->uom ?? '' }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            <td class="p-0">
                                <div class="divide-y divide-slate-200">
                                    @foreach($grp['outputs'] as $outRow)
                                        @php
                                            $outIt = $outRow['item'];
                                            $outTy = $outIt ? ('ty-' . ($outIt->type === 'FG/KOMPONEN' ? 'FGK' : $outIt->type)) : 'ty-FG';
                                        @endphp
                                        <div class="px-3 py-2.5">
                                            <div class="flex items-center justify-between gap-2">
                                                <div class="flex items-center gap-1.5 min-w-0">
                                                    @if($outIt)
                                                        <span class="ty {{ $outTy }}">{{ $outIt->type }}</span>
                                                    @endif
                                                    <span class="num text-xs font-bold text-accent">{{ $outIt?->part_no ?: '-' }}</span>
                                                    <span class="font-semibold text-slate-900 text-xs truncate">{{ $outIt?->part_name ?? '-' }}</span>
                                                </div>
                                                <span class="count-chip count-chip-sub">OUTPUT: 1 {{ $outIt?->uom ?? 'PCS' }}</span>
                                            </div>
                                            <div class="mt-1.5 flex flex-wrap gap-1.5">
                                                @foreach($outRow['inputs'] as $u)
                                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] border {{ $u['is_trigger'] ? 'bg-blue-50/70 border-blue-200 text-blue-900 font-semibold' : 'bg-slate-50 border-slate-200 text-slate-700' }}">
                                                        <span>{{ $u['input_part_name'] }}:</span>
                                                        <b class="num">{{ $u['qty_usage_display'] }} {{ $u['input_uom'] }}</b>
                                                    </span>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </td>

                            <td class="num col-time text-left text-xs text-slate-500 whitespace-nowrap">
                                {{ $grp['deleted_at'] ? $grp['deleted_at']->format('d M Y, H:i') : '-' }}
                            </td>

                            <td class="text-center">
                                <form id="restore-bom-{{ $grp['first_id'] }}" action="{{ route('boms.restore', $grp['first_id']) }}" method="POST" class="inline">
                                    @csrf
                                    <button type="button" class="act-btn" title="Aktifkan Kembali Kelompok BOM (Restore)"
                                            @click="$dispatch('open-confirm', {
                                                title: 'Aktifkan Kembali Kelompok BOM',
                                                message: {{ Js::from('Aktifkan kembali seluruh resep BOM pada kelompok ' . $grp['group_key'] . ' (' . $grp['process_name'] . ')?') }},
                                                formId: 'restore-bom-{{ $grp['first_id'] }}'
                                            })">
                                        <x-icon name="restore" />
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><div class="empty">Tidak ada kelompok BOM yang berstatus nonaktif.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <script>
        function trashedBomPage(initialGroups, initialRows) {
            return {
                q: '',
                fProcess: '',
                fBomType: '',
                visibleGroups: initialGroups,
                visibleRows: initialRows,

                matchRow(el) {
                    const s = (el.dataset.search || '').toLowerCase();
                    const p = el.dataset.process || '';
                    const bt = el.dataset.bomtype || '';
                    if (this.q && !s.includes(this.q.toLowerCase())) return false;
                    if (this.fProcess && p !== String(this.fProcess)) return false;
                    if (this.fBomType && bt !== this.fBomType) return false;
                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        let gCount = 0;
                        let rCount = 0;
                        root.querySelectorAll('tbody tr[data-bom-row]').forEach(tr => {
                            if (this.matchRow(tr)) {
                                gCount++;
                                rCount += parseInt(tr.dataset.rows || '0', 10);
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = gCount;
                            }
                        });
                        this.visibleGroups = gCount;
                        this.visibleRows = rCount;
                    });
                }
            };
        }
    </script>
</x-app-layout>