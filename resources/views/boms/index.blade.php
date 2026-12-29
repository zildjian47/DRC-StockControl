<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Bill of Materials (BOM)"
                       subtitle="Struktur resep material dan komponen per proses produksi.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-boms')"
                            title="Export struktur BOM sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Export Excel</span>
                    </button>
                    <a href="{{ route('boms.trashed') }}" class="btn">
                        <x-icon name="ban" />
                        <span>BOM Nonaktif</span>
                        <span class="count-chip">{{ $trashedGroupCount ?? 0 }}</span>
                    </a>
                    <button type="button" class="btn btn-primary" @click="$dispatch('open-add-bom')">
                        <x-icon name="plus" />
                        <span>Input BOM</span>
                    </button>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $groupedBoms = $groupedBoms ?? ($groups ?? collect());
        $inputItemsJs = ($inputItems ?? collect())->map(fn ($i) => [
            'id'    => $i->id,
            'label' => ($i->part_no ? $i->part_no . ' — ' : '') . $i->part_name . ' (' . $i->uom . ')',
            'name'  => $i->part_name,
            'uom'   => $i->uom,
            'type'  => $i->type,
        ])->values();

        $outputItemsJs = ($outputItems ?? collect())->map(fn ($i) => [
            'id'    => $i->id,
            'label' => ($i->part_no ? $i->part_no . ' — ' : '') . $i->part_name . ' (' . $i->uom . ')',
            'name'  => $i->part_name,
            'uom'   => $i->uom,
            'type'  => $i->type,
        ])->values();

        $reopenAdd     = ($errors->any() || session('error')) && old('_modal') === 'add';
        $oldAddPayload = null;

        if ($reopenAdd) {
            $oldInputsRaw  = is_array(old('inputs')) ? old('inputs') : [];
            $oldOutputsRaw = is_array(old('outputs')) ? old('outputs') : [];
            $reqTrigKey    = (string) old('trigger_index', '0');

            $uidSeq          = 0;
            $inKeyToUid      = [];
            $restoredInputs  = [];
            $restoredTrigIdx = 0;

            foreach ($oldInputsRaw as $origKey => $inRow) {
                $uid                           = ++$uidSeq;
                $inKeyToUid[(string) $origKey] = $uid;
                if ((string) $origKey === $reqTrigKey) {
                    $restoredTrigIdx = count($restoredInputs);
                }
                $restoredInputs[] = [
                    '_uid'    => $uid,
                    'item_id' => (string) ($inRow['item_id'] ?? ''),
                ];
            }

            if (empty($restoredInputs)) {
                $uidSeq          = 1;
                $inKeyToUid['0'] = 1;
                $restoredInputs  = [['_uid' => 1, 'item_id' => '']];
            }

            $restoredOutputs = [];
            foreach ($oldOutputsRaw as $outRow) {
                $uid       = ++$uidSeq;
                $usagesMap = [];
                $rawUsages = is_array($outRow['usages'] ?? null) ? $outRow['usages'] : [];
                foreach ($inKeyToUid as $origKey => $inUid) {
                    $usagesMap[$inUid] = array_key_exists($origKey, $rawUsages)
                        ? (string) $rawUsages[$origKey]
                        : '1';
                }
                $restoredOutputs[] = [
                    '_uid'    => $uid,
                    'item_id' => (string) ($outRow['item_id'] ?? ''),
                    'usages'  => $usagesMap,
                ];
            }

            if (empty($restoredOutputs)) {
                $uid       = ++$uidSeq;
                $usagesMap = [];
                foreach ($restoredInputs as $ri) {
                    $usagesMap[$ri['_uid']] = '1';
                }
                $restoredOutputs = [['_uid' => $uid, 'item_id' => '', 'usages' => $usagesMap]];
            }

            $oldAddPayload = [
                'process_id'    => (string) old('process_id', ''),
                'trigger_index' => $restoredTrigIdx,
                'uid_seq'       => $uidSeq,
                'inputs'        => $restoredInputs,
                'outputs'       => $restoredOutputs,
            ];
        }
    @endphp

    <div class="panel"
         x-data="bomPage({{ $groupedBoms->count() }}, {{ $boms->count() }}, {{ Js::from($inputItemsJs) }}, {{ Js::from($outputItemsJs) }}, {{ Js::from($bomChainGroups ?? []) }}, {{ $reopenAdd ? 'true' : 'false' }}, {{ Js::from($oldAddPayload) }}, {{ Js::from(route('exports.boms')) }})"
         @open-add-bom.window="addOpen = true; addError = ''"
         @export-boms.window="exportData()"
         x-init="recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Struktur BOM Aktif</span>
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
                        <th>Target Output &amp; Rasio Pemakaian (Qty Usage)</th>
                        <th class="w-24 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($groupedBoms as $idx => $grp)
                        @php
                            $bType      = $grp['bom_type'];
                            $hasHistory = !empty($grp['has_history']);

                            $delPayload = [
                                'first_id'         => $grp['first_id'],
                                'group_key'        => $grp['group_key'],
                                'bom_type'         => $bType,
                                'process_name'     => $grp['process_name'],
                                'rows_count'       => $grp['rows']->count(),
                                'has_history'      => $hasHistory,
                                'lot_count'        => (int) ($grp['lot_count'] ?? 0),
                                'active_lot_count' => (int) ($grp['active_lot_count'] ?? 0),
                                'inputs_summary'   => $grp['inputs']->map(fn ($r) => $r['item']?->part_name ?? '-')->implode(', '),
                                'outputs_summary'  => $grp['outputs']->map(fn ($r) => $r['item']?->part_name ?? '-')->implode(', '),
                            ];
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

                            <td class="text-center">
                                <div class="inline-flex items-center justify-center gap-1">
                                    <button type="button"
                                            class="act-btn"
                                            title="Detail Rantai BOM"
                                            aria-label="Detail Rantai BOM {{ $grp['group_key'] }}"
                                            @click="openChain({{ Js::from($grp['group_key']) }})">
                                        <x-icon name="route" />
                                    </button>
                                    <button type="button"
                                            class="act-btn {{ $hasHistory ? 'warn' : 'danger' }}"
                                            title="{{ $hasHistory ? 'Nonaktifkan Kelompok BOM' : 'Hapus Permanen Kelompok BOM' }}"
                                            @click="openDelete({{ Js::from($delPayload) }})">
                                        <x-icon :name="$hasHistory ? 'ban' : 'trash'" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><div class="empty">Belum ada data BOM aktif yang terdaftar.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL DETAIL RANTAI BOM (DIAGRAM MULTI-TAHAP HULU -> BOM DIPILIH -> HILIR) --}}
        <div x-show="chainOpen" x-cloak class="modal-backdrop" @click.self="chainOpen = false" @keydown.escape.window="chainOpen = false">
            <div class="panel dlg w-full max-w-6xl" role="dialog" aria-label="Detail Rantai BOM">
                <div class="panel-head">
                    <div class="flex flex-wrap items-center gap-2 min-w-0">
                        <h3 class="panel-title">Rantai BOM</h3>
                        <span class="count-chip num" x-show="chainSelectedGroup" x-text="chainSelectedGroup?.group_key"></span>
                        <span class="pill pill-info" x-show="chainSelectedGroup" x-text="chainSelectedGroup?.bom_type"></span>
                        <span class="count-chip count-chip-sub" x-show="chainData.stageCount > 0">
                            <span x-text="chainData.stageCount"></span><span>TAHAP PROSES</span>
                        </span>
                    </div>
                    <button type="button" class="act-btn flex-none" @click="chainOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <div class="dlg-main flex-1 min-h-0 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="inline-block w-3 h-3 rounded-sm border-2 border-[#0B5CAD] bg-[#E4EEF8]"></span>
                                <b class="text-slate-900">BOM Dipilih</b>
                            </span>
                            <span class="inline-flex items-center gap-1.5" x-show="chainData.hasUpstream" x-cloak>
                                <span class="inline-block w-3 h-3 rounded-sm border border-slate-400 bg-white"></span>
                                <span>Tahap Asal (Hulu)</span>
                            </span>
                            <span class="inline-flex items-center gap-1.5" x-show="chainData.hasDownstream" x-cloak>
                                <span class="inline-block w-3 h-3 rounded-sm border border-slate-400 bg-white"></span>
                                <span>Tahap Lanjutan (Hilir)</span>
                            </span>
                        </div>
                        <span class="text-[11px] text-slate-500" x-show="chainData.stageCount > 1" x-cloak>
                            Klik kotak proses lain pada diagram untuk memindahkan fokus BOM.
                        </span>
                    </div>

                    <div class="bom-chain-scroll" x-ref="chainScroll">
                        <div class="bom-chain-stage" x-ref="chainStage" @resize.window="drawChainLinks()">
                            <svg class="bom-chain-svg" x-ref="chainSvg" aria-hidden="true"></svg>

                            <template x-for="col in chainData.columns" :key="col.key">
                                <div class="bom-chain-col"
                                     :class="col.kind === 'items' ? 'bom-chain-col-items' : 'bom-chain-col-procs'">
                                    <div class="bom-chain-col-head" x-text="col.title"></div>

                                    {{-- KOLOM NODE ITEM --}}
                                    <template x-if="col.kind === 'items'">
                                        <div class="flex flex-col gap-2.5">
                                            <template x-for="it in col.items" :key="'ci-' + it.item_id">
                                                <div class="bom-chain-card"
                                                     :data-chain-item="it.item_id"
                                                     :data-chain-selected="(it.isSelectedInput || it.isSelectedOutput) ? '1' : '0'"
                                                     :class="(it.isSelectedInput || it.isSelectedOutput) ? 'is-selected' : ''">
                                                    <div class="flex items-center justify-between gap-1 flex-wrap">
                                                        <span class="ty" :class="tyClass(it.type)" x-text="it.type"></span>
                                                        <span x-show="it.isSelectedInput && it.selectedRole"
                                                              class="pill"
                                                              :class="it.selectedRole === 'TRIGGER' ? 'pill-good' : 'pill-neu'"
                                                              x-text="it.selectedRole"></span>
                                                        <span x-show="it.isSelectedOutput"
                                                              class="pill pill-info">OUTPUT BOM</span>
                                                    </div>
                                                    <div class="num text-[11px] font-bold text-accent truncate"
                                                         x-show="it.part_no && it.part_no !== '-'"
                                                         x-text="it.part_no"></div>
                                                    <div class="text-xs font-semibold text-slate-900 leading-snug break-words"
                                                         x-text="it.part_name"></div>
                                                    <div class="flex items-center justify-between gap-1 text-[10.5px] text-slate-500 num">
                                                        <span class="truncate" x-text="it.company_code"></span>
                                                        <span class="font-semibold flex-none" x-text="it.uom"></span>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </template>

                                    {{-- KOLOM NODE PROSES (BOM GROUP) --}}
                                    <template x-if="col.kind === 'procs'">
                                        <div class="flex flex-col gap-3">
                                            <template x-for="pr in col.groups" :key="'cp-' + pr.group_key">
                                                <button type="button"
                                                        class="bom-chain-proc"
                                                        :data-chain-proc="pr.group_key"
                                                        :data-chain-selected="pr.isSelected ? '1' : '0'"
                                                        :class="pr.isSelected ? 'is-selected' : ''"
                                                        @click="selectChainGroup(pr.group_key)">
                                                    <div class="flex items-center justify-between gap-1 flex-wrap">
                                                        <span class="pill"
                                                              :class="pr.isSelected ? 'pill-info' : 'pill-neu'"
                                                              x-text="pr.isSelected ? 'BOM DIPILIH' : (pr.direction === 'upstream' ? 'ASAL' : 'LANJUTAN')"></span>
                                                        <span class="pill"
                                                              :class="bomTypePillClass(pr.bom_type)"
                                                              x-text="pr.bom_type"></span>
                                                    </div>
                                                    <div class="text-xs font-bold text-slate-900 leading-snug" x-text="pr.process_name"></div>
                                                    <div class="num text-[10.5px] font-semibold text-accent" x-text="pr.group_key"></div>
                                                    <div class="pt-1.5 border-t border-slate-100 space-y-1">
                                                        <template x-for="(u, uIdx) in pr.usageSummary" :key="pr.group_key + '-u-' + uIdx">
                                                            <div class="text-[10.5px] leading-tight text-slate-600 flex items-baseline justify-between gap-1.5">
                                                                <span class="truncate" :title="u.input_name" x-text="u.input_name"></span>
                                                                <b class="num text-slate-900 whitespace-nowrap flex-none" x-text="u.usage_text"></b>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </button>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                <div class="panel-foot">
                    <button type="button" class="btn" @click="chainOpen = false">Tutup</button>
                </div>
            </div>
        </div>

        {{-- POP-UP MODAL INPUT BOM: ALUR NODE (Input -> Proses -> Output, Rasio Selalu di Kanan) --}}
        <div x-show="addOpen" x-cloak class="modal-backdrop" @click.self="addOpen = false" @keydown.escape.window="addOpen = false">
            <div class="panel dlg w-full max-w-5xl" role="dialog" aria-label="Input Resep BOM Baru">
                <div class="panel-head">
                    <div class="flex flex-wrap items-center gap-2 min-w-0">
                        <h3 class="panel-title">Input Resep BOM Baru</h3>
                        <span class="pill pill-info" x-text="detectedType"></span>
                    </div>
                    <button type="button" class="act-btn flex-none" @click="addOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('boms.store') }}" method="POST" novalidate
                      @submit.prevent="submitAdd($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="_modal" value="add">
                    <input type="hidden" name="trigger_index" :value="triggerIndex">

                    <div class="dlg-main flex-1 min-h-0">
                        <div x-show="addError" x-cloak class="alert alert-crit text-xs" role="alert">
                            <x-icon name="alert" />
                            <span x-text="addError"></span>
                        </div>

                        <div class="flow3" x-ref="flow3"
                             @input="$nextTick(() => drawLinks())"
                             @change="$nextTick(() => drawLinks())"
                             @resize.window="drawLinks()">
                            <svg class="flow3-links" x-ref="links" aria-hidden="true"></svg>

                            {{-- KIRI: MATERIAL PEMBENTUK (INPUT) --}}
                            <div class="fcol">
                                <div class="fh3">
                                    <span>Material Pembentuk (Input)</span>
                                    <button type="button" class="btn btn-sm btn-primary" @click="addInput()">
                                        <x-icon name="plus" />
                                        <span>Input Material</span>
                                    </button>
                                </div>

                                <template x-for="(inp, iIdx) in formInputs" :key="inp._uid">
                                    <div class="nodec inp" data-n="in">
                                        <div class="rr">
                                            <label class="trg">
                                                <input type="radio" name="trigger_radio" :checked="triggerIndex === iIdx" @change="triggerIndex = iIdx">
                                                <span class="pill"
                                                      :class="triggerIndex === iIdx ? 'pill-good' : 'pill-neu'"
                                                      x-text="triggerIndex === iIdx ? 'TRIGGER' : 'PENDAMPING'"></span>
                                            </label>
                                            <button type="button" x-show="formInputs.length > 1" @click="removeInput(iIdx)" class="link-act danger">Hapus</button>
                                        </div>

                                        <select :name="'inputs[' + iIdx + '][item_id]'" x-model="inp.item_id" required class="w-full h-9 text-xs">
                                            <option value="">-- Pilih Material / Komponen Input --</option>
                                            <template x-for="it in inputItemsList" :key="it.id">
                                                <option :value="String(it.id)"
                                                        :selected="String(it.id) === String(inp.item_id)"
                                                        x-text="it.label"></option>
                                            </template>
                                        </select>
                                    </div>
                                </template>
                            </div>

                            {{-- TENGAH: NODE PROSES --}}
                            <div class="fmid">
                                <div class="pnode" data-n="proc">
                                    <div class="dlg-k">Proses Manufaktur</div>
                                    <select name="process_id" x-model="addProcessId" required aria-label="Proses manufaktur" class="w-full h-9 text-xs">
                                        <option value="">-- Pilih Proses --</option>
                                        @foreach($processes as $proc)
                                            <option value="{{ $proc->id }}">{{ $proc->process_name }}</option>
                                        @endforeach
                                    </select>
                                    <span class="pill pill-info" x-text="detectedType"></span>
                                </div>
                            </div>

                            {{-- KANAN: TARGET OUTPUT --}}
                            <div class="fcol">
                                <div class="fh3">
                                    <span>Target Output</span>
                                    <button type="button" class="btn btn-sm btn-primary" @click="addOutput()">
                                        <x-icon name="plus" />
                                        <span>Input Output</span>
                                    </button>
                                </div>

                                <template x-for="(out, oIdx) in formOutputs" :key="out._uid">
                                    <div class="nodec out" data-n="out">
                                        <div class="rr">
                                            <b class="text-xs text-accent uppercase" x-text="'OUTPUT #' + (oIdx + 1)"></b>
                                            <button type="button" x-show="formOutputs.length > 1" @click="removeOutput(oIdx)" class="link-act danger">Hapus</button>
                                        </div>

                                        <select :name="'outputs[' + oIdx + '][item_id]'" x-model="out.item_id" required class="w-full h-9 text-xs">
                                            <option value="">-- Pilih Barang Target Output --</option>
                                            <template x-for="it in outputItemsList" :key="it.id">
                                                <option :value="String(it.id)"
                                                        :selected="String(it.id) === String(out.item_id)"
                                                        x-text="it.label"></option>
                                            </template>
                                        </select>

                                        <div class="grid gap-2 pt-1 border-t border-slate-100">
                                            <div class="hasil"
                                                 x-text="formOutputs.length === 1
                                                    ? ('Rasio pemakaian per 1 ' + (getItemUom(out.item_id, false) || 'Output') + ':')
                                                    : 'Rasio pemakaian output ini (isi 0 bila pendamping tidak dipakai):'"></div>

                                            <template x-for="(inp, iIdx) in formInputs" :key="'u-' + out._uid + '-' + inp._uid">
                                                <div>
                                                    <div class="flex items-center justify-between gap-1 mb-1">
                                                        <span class="hasil font-semibold text-slate-700"
                                                              x-text="getItemName(inp.item_id, true) || ('Material Input #' + (iIdx + 1))"></span>
                                                        <span class="pill"
                                                              :class="triggerIndex === iIdx ? 'pill-good' : 'pill-neu'"
                                                              x-text="triggerIndex === iIdx ? 'TRIGGER' : 'PENDAMPING'"></span>
                                                    </div>
                                                    <div class="inp-calc">
                                                        <input type="text"
                                                               :name="'outputs[' + oIdx + '][usages][' + iIdx + ']'"
                                                               x-model="out.usages[inp._uid]"
                                                               :required="formOutputs.length === 1 || triggerIndex === iIdx"
                                                               aria-label="Rasio pemakaian"
                                                               placeholder="Contoh: 1/3, 0.7, atau 2"
                                                               class="num w-full h-8 text-xs font-semibold">
                                                        <span class="inp-calc-ic" title="Mendukung perhitungan kalkulator (+, -, *, /)">
                                                            <x-icon name="calc" />
                                                        </span>
                                                    </div>
                                                    <div class="calc-preview" x-show="evalFormula(out.usages[inp._uid]) !== null">
                                                        Hasil: <b x-text="evalFormula(out.usages[inp._uid])"></b>
                                                        <span x-text="(getItemUom(inp.item_id, true) ? getItemUom(inp.item_id, true) + ' ' : '') + 'per 1 ' + (getItemUom(out.item_id, false) || 'Output')"></span>
                                                    </div>
                                                    <div class="calc-err" x-show="String(out.usages[inp._uid] || '').trim() !== '' && evalFormula(out.usages[inp._uid]) === null" x-cloak>
                                                        <x-icon name="alert" />
                                                        <span>Format perhitungan tidak valid</span>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="addOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Resep BOM</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- DIALOG NONAKTIFKAN / HAPUS PERMANEN KELOMPOK BOM (dua panel, panel kiri abu) --}}
        <div x-show="delOpen" x-cloak class="modal-backdrop" @click.self="delOpen = false" @keydown.escape.window="delOpen = false">
            <div class="panel dlg w-full max-w-2xl" role="dialog"
                 :aria-label="delData.has_history ? 'Nonaktifkan Kelompok BOM' : 'Hapus Permanen Kelompok BOM'">
                <div class="panel-head">
                    <h3 class="panel-title" x-text="delData.has_history ? 'Nonaktifkan Kelompok BOM' : 'Hapus Permanen Kelompok BOM'"></h3>
                    <button type="button" class="act-btn" @click="delOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form :action="'{{ url('boms') }}/' + delData.first_id" method="POST" class="flex flex-col min-h-0 flex-1">
                    @csrf
                    @method('DELETE')
                    <div class="dlg-split">
                        <aside class="dlg-side">
                            <div class="dlg-k">Kelompok BOM dipilih</div>
                            <div class="sumc">
                                <div class="num" style="font-weight: 600; color: var(--accent)" x-text="delData.group_key || '–'"></div>
                                <div style="font-weight: 600" x-text="delData.process_name"></div>
                                <div class="mt-1">
                                    <span class="pill pill-info" x-text="delData.bom_type"></span>
                                </div>
                            </div>
                            <div class="dlg-list">
                                <div><span>Jumlah Baris</span><b class="num" x-text="delData.rows_count + ' baris'"></b></div>
                                <div><span>Riwayat Lot</span><b class="num" x-text="delData.lot_count + ' Lot'"></b></div>
                                <div x-show="delData.active_lot_count > 0">
                                    <span>Lot ON PROGRESS</span>
                                    <b class="num text-amber-700" x-text="delData.active_lot_count + ' Lot'"></b>
                                </div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <p style="margin: 0; color: var(--ink2); line-height: 1.5">
                                <template x-if="delData.has_history">
                                    <span x-text="'Kelompok BOM ' + delData.group_key + ' sudah pernah digunakan pada riwayat transaksi / Lot sehingga akan dipindahkan ke arsip BOM Nonaktif.'"></span>
                                </template>
                                <template x-if="!delData.has_history">
                                    <span x-text="'Kelompok BOM ' + delData.group_key + ' belum pernah digunakan pada transaksi apa pun dan akan dihapus permanen.'"></span>
                                </template>
                            </p>

                            <div class="sumc text-xs space-y-1">
                                <div><span class="text-slate-500">Input:</span> <b class="text-slate-800" x-text="delData.inputs_summary || '-'"></b></div>
                                <div><span class="text-slate-500">Output:</span> <b class="text-slate-800" x-text="delData.outputs_summary || '-'"></b></div>
                            </div>

                            <div class="dlg-k">Akibatnya</div>

                            <ul class="cons" x-show="delData.has_history">
                                <li class="k"><i></i><span>Histori mutasi, Lot lama, dan Lot ON PROGRESS tetap memakai rasio lama</span></li>
                                <li class="k"><i></i><span>Dapat membuat resep BOM baru untuk item yang sama</span></li>
                                <li class="k"><i></i><span>Bisa diaktifkan kembali dari daftar BOM Nonaktif</span></li>
                                <li class="x"><i></i><span>Tidak muncul di pilihan Material Out baru maupun perhitungan Std Day 1 aktif</span></li>
                            </ul>
                            <ul class="cons" x-show="!delData.has_history" x-cloak>
                                <li class="x"><i></i><span>Seluruh baris resep pada kelompok BOM ini dihapus permanen</span></li>
                                <li class="k"><i></i><span>Tidak ada riwayat transaksi yang terpengaruh</span></li>
                            </ul>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="delOpen = false">Batal</button>
                        <button type="submit" class="btn"
                                :class="delData.has_history ? 'btn-primary' : 'btn-crit'"
                                x-text="delData.has_history ? 'Nonaktifkan BOM' : 'Hapus Permanen'"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function bomPage(initialGroups, initialRows, inputItemsList, outputItemsList, chainGroupsList, openInitially, oldAdd, exportBase) {
            const MAX_QTY = 99999999.99;
            const hasOld = Boolean(oldAdd && Array.isArray(oldAdd.inputs) && Array.isArray(oldAdd.outputs));
            return {
                q: '',
                fProcess: '',
                fBomType: '',
                exportBase: exportBase,
                addOpen: openInitially,
                addProcessId: hasOld ? String(oldAdd.process_id || '') : '',
                addError: '',
                visibleGroups: initialGroups,
                visibleRows: initialRows,
                inputItemsList: inputItemsList || [],
                outputItemsList: outputItemsList || [],
                chainGroups: chainGroupsList || [],
                triggerIndex: hasOld ? Number(oldAdd.trigger_index || 0) : 0,
                _uidSeq: hasOld ? Number(oldAdd.uid_seq || 2) : 2,
                formInputs: hasOld ? oldAdd.inputs : [{ _uid: 1, item_id: '' }],
                formOutputs: hasOld ? oldAdd.outputs : [{ _uid: 2, item_id: '', usages: { 1: '1' } }],

                chainOpen: false,
                chainSelectedKey: '',
                chainData: {
                    columns: [],
                    links: [],
                    stageCount: 0,
                    hasUpstream: false,
                    hasDownstream: false
                },

                delOpen: false,
                delData: {
                    first_id: null,
                    group_key: '',
                    bom_type: 'SINGLE',
                    process_name: '',
                    rows_count: 0,
                    has_history: false,
                    lot_count: 0,
                    active_lot_count: 0,
                    inputs_summary: '',
                    outputs_summary: ''
                },

                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : (t || 'RM'));
                },
                bomTypePillClass(bt) {
                    if (bt === 'MULTI-INPUT') return 'pill-info';
                    if (bt === 'MULTI-OUTPUT') return 'pill-warn';
                    if (bt === 'KOMBINASI') return 'pill-good';
                    return 'pill-neu';
                },
                get chainSelectedGroup() {
                    return this.chainGroups.find(g => g.group_key === this.chainSelectedKey) || null;
                },
                openChain(groupKey) {
                    this.selectChainGroup(groupKey);
                    this.chainOpen = true;
                    this.$nextTick(() => {
                        requestAnimationFrame(() => {
                            this.drawChainLinks();
                            this.scrollSelectedChainIntoView();
                        });
                    });
                },
                selectChainGroup(groupKey) {
                    this.chainSelectedKey = String(groupKey || '');
                    this.chainData = this.buildBomChain(this.chainSelectedKey);
                    if (this.chainOpen) {
                        this.$nextTick(() => {
                            requestAnimationFrame(() => this.drawChainLinks());
                        });
                    }
                },
                scrollSelectedChainIntoView() {
                    const wrap = this.$refs.chainScroll;
                    const stage = this.$refs.chainStage;
                    if (!wrap || !stage) return;
                    const selEl = stage.querySelector('[data-chain-proc][data-chain-selected="1"]');
                    if (selEl && typeof selEl.scrollIntoView === 'function') {
                        selEl.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
                    }
                },
                buildBomChain(selectedKey) {
                    const groupByKey = {};
                    const producersByItem = {};
                    const consumersByItem = {};

                    this.chainGroups.forEach(g => {
                        groupByKey[g.group_key] = g;
                        (g.outputs || []).forEach(o => {
                            if (!o.item_id) return;
                            if (!producersByItem[o.item_id]) producersByItem[o.item_id] = [];
                            if (!producersByItem[o.item_id].includes(g.group_key)) {
                                producersByItem[o.item_id].push(g.group_key);
                            }
                        });
                        (g.inputs || []).forEach(i => {
                            if (!i.item_id) return;
                            if (!consumersByItem[i.item_id]) consumersByItem[i.item_id] = [];
                            if (!consumersByItem[i.item_id].includes(g.group_key)) {
                                consumersByItem[i.item_id].push(g.group_key);
                            }
                        });
                    });

                    const rootGrp = groupByKey[selectedKey];
                    if (!rootGrp) {
                        return { columns: [], links: [], stageCount: 0, hasUpstream: false, hasDownstream: false };
                    }

                    const MAX_DEPTH = 6;
                    const relDepth = { [selectedKey]: 0 };
                    const direction = { [selectedKey]: 'selected' };

                    // Telusuri hulu (asal pembentuk material input)
                    const upQueue = [selectedKey];
                    while (upQueue.length > 0) {
                        const gk = upQueue.shift();
                        const d = relDepth[gk];
                        if (d <= -MAX_DEPTH) continue;
                        const g = groupByKey[gk];
                        (g.inputs || []).forEach(inp => {
                            const prods = producersByItem[inp.item_id] || [];
                            prods.forEach(pgk => {
                                if (pgk === selectedKey) return;
                                if (!(pgk in relDepth)) {
                                    relDepth[pgk] = d - 1;
                                    direction[pgk] = 'upstream';
                                    upQueue.push(pgk);
                                } else if (direction[pgk] === 'upstream' && relDepth[pgk] > d - 1) {
                                    relDepth[pgk] = d - 1;
                                }
                            });
                        });
                    }

                    // Telusuri hilir (proses lanjutan yang memakai output)
                    const downQueue = [selectedKey];
                    while (downQueue.length > 0) {
                        const gk = downQueue.shift();
                        const d = relDepth[gk];
                        if (d >= MAX_DEPTH) continue;
                        const g = groupByKey[gk];
                        (g.outputs || []).forEach(out => {
                            const cons = consumersByItem[out.item_id] || [];
                            cons.forEach(cgk => {
                                if (cgk === selectedKey) return;
                                if (!(cgk in relDepth)) {
                                    relDepth[cgk] = d + 1;
                                    direction[cgk] = 'downstream';
                                    downQueue.push(cgk);
                                } else if (direction[cgk] === 'downstream' && relDepth[cgk] < d + 1) {
                                    relDepth[cgk] = d + 1;
                                }
                            });
                        });
                    }

                    const includedKeys = Object.keys(relDepth);
                    const depths = includedKeys.map(k => relDepth[k]);
                    const minDepth = Math.min(...depths);
                    const maxDepth = Math.max(...depths);
                    const stageCount = maxDepth - minDepth + 1;

                    const stageOfGroup = {};
                    const groupsByStage = {};
                    let hasUpstream = false;
                    let hasDownstream = false;

                    includedKeys.forEach(gk => {
                        const st = relDepth[gk] - minDepth;
                        stageOfGroup[gk] = st;
                        if (!groupsByStage[st]) groupsByStage[st] = [];
                        if (direction[gk] === 'upstream') hasUpstream = true;
                        if (direction[gk] === 'downstream') hasDownstream = true;

                        const rawG = groupByKey[gk];
                        const inputNameById = {};
                        (rawG.inputs || []).forEach(i => { inputNameById[i.item_id] = i.part_name; });

                        const usageSummary = [];
                        const seenUsage = {};
                        (rawG.edges || []).forEach(e => {
                            const uk = `${e.input_item_id}|${e.qty_usage_display}|${e.input_uom}`;
                            if (seenUsage[uk]) return;
                            seenUsage[uk] = true;
                            usageSummary.push({
                                input_name: inputNameById[e.input_item_id] || '-',
                                usage_text: `${e.qty_usage_display} ${e.input_uom}`.trim()
                            });
                        });

                        groupsByStage[st].push({
                            ...rawG,
                            isSelected: gk === selectedKey,
                            direction: direction[gk],
                            usageSummary
                        });
                    });

                    // Kumpulkan seluruh item unik dalam rantai & tentukan kolom item masing-masing
                    const itemMap = {};
                    const prodStagesByItem = {};
                    const consStagesByItem = {};

                    includedKeys.forEach(gk => {
                        const g = groupByKey[gk];
                        const st = stageOfGroup[gk];
                        (g.inputs || []).forEach(inp => {
                            if (!itemMap[inp.item_id]) itemMap[inp.item_id] = { ...inp };
                            if (!consStagesByItem[inp.item_id]) consStagesByItem[inp.item_id] = [];
                            consStagesByItem[inp.item_id].push(st);
                        });
                        (g.outputs || []).forEach(out => {
                            if (!itemMap[out.item_id]) itemMap[out.item_id] = { ...out };
                            if (!prodStagesByItem[out.item_id]) prodStagesByItem[out.item_id] = [];
                            prodStagesByItem[out.item_id].push(st);
                        });
                    });

                    const selInputRole = {};
                    (rootGrp.inputs || []).forEach(i => {
                        selInputRole[i.item_id] = i.is_trigger ? 'TRIGGER' : 'PENDAMPING';
                    });
                    const selOutputSet = new Set((rootGrp.outputs || []).map(o => Number(o.item_id)));

                    const itemsByCol = {};
                    Object.values(itemMap).forEach(it => {
                        const iid = Number(it.item_id);
                        const pSt = prodStagesByItem[iid] || [];
                        const cSt = consStagesByItem[iid] || [];
                        let colIdx = pSt.length > 0 ? (Math.max(...pSt) + 1) : Math.min(...cSt);
                        colIdx = Math.max(0, Math.min(stageCount, colIdx));
                        if (!itemsByCol[colIdx]) itemsByCol[colIdx] = [];

                        const isSelIn = Object.prototype.hasOwnProperty.call(selInputRole, iid);
                        const isSelOut = selOutputSet.has(iid);

                        itemsByCol[colIdx].push({
                            ...it,
                            isSelectedInput: isSelIn,
                            isSelectedOutput: isSelOut,
                            selectedRole: isSelIn ? selInputRole[iid] : ''
                        });
                    });

                    // Susun kolom berselang-seling: Item[0] -> Proses[0] -> Item[1] -> ... -> Item[stageCount]
                    const columns = [];
                    for (let c = 0; c <= stageCount; c++) {
                        const colItems = (itemsByCol[c] || []).sort((a, b) => {
                            const selA = (a.isSelectedInput || a.isSelectedOutput) ? 0 : 1;
                            const selB = (b.isSelectedInput || b.isSelectedOutput) ? 0 : 1;
                            if (selA !== selB) return selA - selB;
                            if (a.isSelectedInput && b.isSelectedInput) {
                                const trA = a.selectedRole === 'TRIGGER' ? 0 : 1;
                                const trB = b.selectedRole === 'TRIGGER' ? 0 : 1;
                                if (trA !== trB) return trA - trB;
                            }
                            return String(a.part_name).localeCompare(String(b.part_name));
                        });

                        if (colItems.length > 0) {
                            const title = c === 0
                                ? 'Material Awal'
                                : (c === stageCount ? 'Output Akhir' : `Tahap ${c} · Item`);
                            columns.push({
                                key: `icol-${c}`,
                                kind: 'items',
                                title,
                                items: colItems
                            });
                        }

                        if (c < stageCount && groupsByStage[c] && groupsByStage[c].length > 0) {
                            const colGroups = groupsByStage[c].sort((a, b) => {
                                if (a.isSelected !== b.isSelected) return a.isSelected ? -1 : 1;
                                return String(a.process_name).localeCompare(String(b.process_name));
                            });
                            columns.push({
                                key: `pcol-${c}`,
                                kind: 'procs',
                                title: stageCount === 1 ? 'Proses' : `Proses ${c + 1}`,
                                groups: colGroups
                            });
                        }
                    }

                    // Bangun daftar sambungan garis SVG
                    const links = [];
                    includedKeys.forEach(gk => {
                        const g = groupByKey[gk];
                        const isSel = gk === selectedKey;
                        (g.inputs || []).forEach(inp => {
                            links.push({
                                fromType: 'item',
                                fromId: String(inp.item_id),
                                toType: 'proc',
                                toId: gk,
                                isSelected: isSel,
                                isTrigger: Boolean(inp.is_trigger)
                            });
                        });
                        (g.outputs || []).forEach(out => {
                            links.push({
                                fromType: 'proc',
                                fromId: gk,
                                toType: 'item',
                                toId: String(out.item_id),
                                isSelected: isSel,
                                isTrigger: true
                            });
                        });
                    });

                    return {
                        columns,
                        links,
                        stageCount,
                        hasUpstream,
                        hasDownstream
                    };
                },
                drawChainLinks() {
                    const stage = this.$refs.chainStage;
                    const svg = this.$refs.chainSvg;
                    if (!stage || !svg || stage.offsetParent === null) return;

                    const sr = stage.getBoundingClientRect();
                    const width = Math.max(stage.scrollWidth, sr.width);
                    const height = Math.max(stage.scrollHeight, sr.height);
                    svg.setAttribute('width', width);
                    svg.setAttribute('height', height);
                    svg.replaceChildren();

                    const NS = 'http://www.w3.org/2000/svg';
                    const relRect = (el) => {
                        const r = el.getBoundingClientRect();
                        return {
                            left: r.left - sr.left,
                            right: r.right - sr.left,
                            top: r.top - sr.top,
                            bottom: r.bottom - sr.top,
                            width: r.width,
                            height: r.height
                        };
                    };

                    // 1. Gambar kotak sorotan biru di belakang seluruh node milik BOM yang sedang dibuka
                    const selNodes = Array.from(stage.querySelectorAll('[data-chain-selected="1"]'));
                    if (selNodes.length > 0) {
                        const selRects = selNodes.map(relRect);
                        let minL = Math.min(...selRects.map(r => r.left)) - 10;
                        let maxR = Math.max(...selRects.map(r => r.right)) + 10;
                        let minT = Math.min(...selRects.map(r => r.top)) - 22;
                        let maxB = Math.max(...selRects.map(r => r.bottom)) + 10;

                        // Pastikan tidak menabrak node lain yang bukan bagian BOM dipilih
                        const otherNodes = Array.from(stage.querySelectorAll('[data-chain-selected="0"]'));
                        const overlapsOther = otherNodes.some(el => {
                            const r = relRect(el);
                            return !(r.right <= minL || r.left >= maxR || r.bottom <= minT || r.top >= maxB);
                        });

                        if (overlapsOther) {
                            const selProc = stage.querySelector('[data-chain-proc][data-chain-selected="1"]');
                            if (selProc) {
                                const pr = relRect(selProc);
                                minL = pr.left - 8;
                                maxR = pr.right + 8;
                                minT = pr.top - 22;
                                maxB = pr.bottom + 8;
                            }
                        }

                        const box = document.createElementNS(NS, 'rect');
                        box.setAttribute('x', Math.max(2, minL));
                        box.setAttribute('y', Math.max(2, minT));
                        box.setAttribute('width', Math.max(20, maxR - Math.max(2, minL)));
                        box.setAttribute('height', Math.max(20, maxB - Math.max(2, minT)));
                        box.setAttribute('rx', '6');
                        box.setAttribute('fill', 'rgba(11, 92, 173, 0.055)');
                        box.setAttribute('stroke', '#0B5CAD');
                        box.setAttribute('stroke-width', '1.6');
                        box.setAttribute('stroke-dasharray', '6 4');
                        svg.appendChild(box);

                        const lbl = document.createElementNS(NS, 'text');
                        lbl.setAttribute('x', Math.max(10, minL + 8));
                        lbl.setAttribute('y', Math.max(14, minT + 13));
                        lbl.setAttribute('fill', '#0B5CAD');
                        lbl.setAttribute('font-size', '10');
                        lbl.setAttribute('font-weight', '700');
                        lbl.setAttribute('font-family', 'Inter, sans-serif');
                        lbl.textContent = 'POSISI BOM DIPILIH (' + this.chainSelectedKey + ')';
                        svg.appendChild(lbl);
                    }

                    // 2. Gambar kurva Bezier penghubung antar node (non-selected dulu, lalu selected di atas)
                    const orderedLinks = [...(this.chainData.links || [])].sort((a, b) => Number(a.isSelected) - Number(b.isSelected));
                    orderedLinks.forEach(lk => {
                        const fromSel = lk.fromType === 'item'
                            ? `[data-chain-item="${CSS.escape(lk.fromId)}"]`
                            : `[data-chain-proc="${CSS.escape(lk.fromId)}"]`;
                        const toSel = lk.toType === 'item'
                            ? `[data-chain-item="${CSS.escape(lk.toId)}"]`
                            : `[data-chain-proc="${CSS.escape(lk.toId)}"]`;
                        const fromEl = stage.querySelector(fromSel);
                        const toEl = stage.querySelector(toSel);
                        if (!fromEl || !toEl) return;

                        const fr = relRect(fromEl);
                        const tr = relRect(toEl);
                        const x1 = fr.right;
                        const y1 = fr.top + fr.height / 2;
                        const x2 = tr.left;
                        const y2 = tr.top + tr.height / 2;
                        const dx = Math.max(24, Math.abs(x2 - x1) * 0.48);

                        const path = document.createElementNS(NS, 'path');
                        path.setAttribute('d', `M${x1} ${y1} C ${x1 + dx} ${y1}, ${x2 - dx} ${y2}, ${x2} ${y2}`);
                        path.setAttribute('fill', 'none');
                        path.setAttribute('stroke', lk.isSelected ? '#0B5CAD' : '#94A3B8');
                        path.setAttribute('stroke-width', lk.isSelected ? '2.2' : '1.5');
                        if (!lk.isTrigger) {
                            path.setAttribute('stroke-dasharray', '4 3');
                        }
                        svg.appendChild(path);
                    });
                },
                exportData() {
                    const params = new URLSearchParams();
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (this.fProcess) params.set('process_id', this.fProcess);
                    if (this.fBomType) params.set('group_type', this.fBomType);
                    const qs = params.toString();
                    window.location.href = qs ? `${this.exportBase}?${qs}` : this.exportBase;
                },
                openDelete(d) {
                    this.delData = Object.assign({}, d);
                    this.delOpen = true;
                },
                init() {
                    this.$watch('addOpen', (open) => {
                        if (open) this.$nextTick(() => this.drawLinks());
                    });
                    this.$watch('addError', () => this.$nextTick(() => this.drawLinks()));
                    this.$watch('formInputs', () => this.$nextTick(() => this.drawLinks()));
                    this.$watch('formOutputs', () => this.$nextTick(() => this.drawLinks()));
                    if (this.addOpen) {
                        this.$nextTick(() => this.drawLinks());
                    }
                    if (window.ResizeObserver) {
                        if (this.$refs.flow3) {
                            new ResizeObserver(() => this.drawLinks()).observe(this.$refs.flow3);
                        }
                        if (this.$refs.chainStage) {
                            new ResizeObserver(() => {
                                if (this.chainOpen) this.drawChainLinks();
                            }).observe(this.$refs.chainStage);
                        }
                    }
                },
                drawLinks() {
                    const f = this.$refs.flow3;
                    const svg = this.$refs.links;
                    if (!f || !svg || f.offsetParent === null) return;
                    if (getComputedStyle(svg).display === 'none') return;

                    const fr = f.getBoundingClientRect();
                    svg.setAttribute('width', fr.width);
                    svg.setAttribute('height', fr.height);
                    svg.replaceChildren();

                    const proc = f.querySelector('[data-n="proc"]');
                    if (!proc) return;
                    const P = proc.getBoundingClientRect();
                    const py = P.top - fr.top + P.height / 2;
                    const pl = P.left - fr.left;
                    const pr = P.right - fr.left;
                    const NS = 'http://www.w3.org/2000/svg';
                    const add = (d) => {
                        const p = document.createElementNS(NS, 'path');
                        p.setAttribute('d', d);
                        svg.appendChild(p);
                    };

                    f.querySelectorAll('[data-n="in"]').forEach((el) => {
                        const r = el.getBoundingClientRect();
                        const x = r.right - fr.left;
                        const y = r.top - fr.top + Math.min(26, r.height / 2);
                        add(`M${x} ${y} C ${x + 30} ${y}, ${pl - 30} ${py}, ${pl} ${py}`);
                    });
                    f.querySelectorAll('[data-n="out"]').forEach((el) => {
                        const r = el.getBoundingClientRect();
                        const x = r.left - fr.left;
                        const y = r.top - fr.top + Math.min(26, r.height / 2);
                        add(`M${pr} ${py} C ${pr + 30} ${py}, ${x - 30} ${y}, ${x} ${y}`);
                    });
                },
                get detectedType() {
                    const i = this.formInputs.length;
                    const o = this.formOutputs.length;
                    if (i === 1 && o === 1) return 'SINGLE (1:1)';
                    if (i > 1 && o === 1) return 'MULTI-INPUT';
                    if (i === 1 && o > 1) return 'MULTI-OUTPUT';
                    return 'KOMBINASI';
                },
                addInput() {
                    const uid = ++this._uidSeq;
                    this.formInputs.push({ _uid: uid, item_id: '' });
                    this.formOutputs.forEach(o => {
                        if (!o.usages) o.usages = {};
                        if (o.usages[uid] === undefined) o.usages[uid] = '1';
                    });
                    this.$nextTick(() => this.drawLinks());
                },
                removeInput(idx) {
                    if (this.formInputs.length <= 1) return;
                    const removed = this.formInputs[idx];
                    this.formInputs.splice(idx, 1);
                    if (removed) {
                        this.formOutputs.forEach(o => {
                            if (o.usages && Object.prototype.hasOwnProperty.call(o.usages, removed._uid)) {
                                delete o.usages[removed._uid];
                            }
                        });
                    }
                    if (this.triggerIndex === idx) {
                        this.triggerIndex = 0;
                    } else if (this.triggerIndex > idx) {
                        this.triggerIndex--;
                    }
                    if (this.triggerIndex >= this.formInputs.length) {
                        this.triggerIndex = 0;
                    }
                    this.$nextTick(() => this.drawLinks());
                },
                addOutput() {
                    const firstUsages = (this.formOutputs[0] && this.formOutputs[0].usages) ? this.formOutputs[0].usages : {};
                    const usageInit = {};
                    this.formInputs.forEach((inp) => {
                        usageInit[inp._uid] = (firstUsages[inp._uid] !== undefined && String(firstUsages[inp._uid]).trim() !== '')
                            ? String(firstUsages[inp._uid])
                            : '1';
                    });
                    this.formOutputs.push({ _uid: ++this._uidSeq, item_id: '', usages: usageInit });
                    this.$nextTick(() => this.drawLinks());
                },
                removeOutput(idx) {
                    if (this.formOutputs.length <= 1) return;
                    this.formOutputs.splice(idx, 1);
                    this.$nextTick(() => this.drawLinks());
                },
                getItemName(id, isInput) {
                    const list = isInput ? this.inputItemsList : this.outputItemsList;
                    const f = list.find(x => String(x.id) === String(id));
                    return f ? f.name : '';
                },
                getItemUom(id, isInput) {
                    const list = isInput ? this.inputItemsList : this.outputItemsList;
                    const f = list.find(x => String(x.id) === String(id));
                    return f ? f.uom : '';
                },
                evalFormula(val) {
                    return window.DRCCalc ? window.DRCCalc.evalNonNegative(val, 8) : null;
                },
                submitAdd(formEl) {
                    this.addError = '';
                    if (!this.addProcessId) {
                        this.addError = 'Proses Manufaktur wajib dipilih.';
                        return;
                    }

                    const inIds = this.formInputs.map(i => String(i.item_id || '').trim());
                    const outIds = this.formOutputs.map(o => String(o.item_id || '').trim());

                    if (inIds.some(id => !id)) {
                        this.addError = 'Semua baris Material Pembentuk (Input) wajib dipilih.';
                        return;
                    }
                    if (outIds.some(id => !id)) {
                        this.addError = 'Semua baris Target Output wajib dipilih.';
                        return;
                    }
                    if (new Set(inIds).size !== inIds.length) {
                        this.addError = 'Terdapat Material Input yang dipilih ganda dalam 1 resep.';
                        return;
                    }
                    if (new Set(outIds).size !== outIds.length) {
                        this.addError = 'Terdapat Target Output yang dipilih ganda dalam 1 resep.';
                        return;
                    }
                    if (inIds.some(id => outIds.includes(id))) {
                        this.addError = 'Material Input dan Target Output tidak boleh item yang sama.';
                        return;
                    }

                    if (this.formOutputs.length === 1) {
                        const out = this.formOutputs[0];
                        for (let iIdx = 0; iIdx < this.formInputs.length; iIdx++) {
                            const inp = this.formInputs[iIdx];
                            const raw = out.usages ? out.usages[inp._uid] : '';
                            const val = this.evalFormula(raw);
                            if (val === null || val <= 0) {
                                this.addError = 'Qty Usage pada setiap Material Input wajib berformat valid dan lebih besar dari 0.';
                                return;
                            }
                            if (val > MAX_QTY) {
                                this.addError = 'Qty Usage melebihi batas maksimal 99.999.999,99.';
                                return;
                            }
                        }
                    } else {
                        for (let oIdx = 0; oIdx < this.formOutputs.length; oIdx++) {
                            const out = this.formOutputs[oIdx];
                            for (let iIdx = 0; iIdx < this.formInputs.length; iIdx++) {
                                const inp = this.formInputs[iIdx];
                                const raw = out.usages ? out.usages[inp._uid] : '';
                                const isTrig = (iIdx === this.triggerIndex);
                                if (isTrig) {
                                    const val = this.evalFormula(raw);
                                    if (val === null || val <= 0) {
                                        this.addError = 'Qty Usage untuk Material Trigger wajib valid dan lebih besar dari 0 pada setiap Target Output.';
                                        return;
                                    }
                                    if (val > MAX_QTY) {
                                        this.addError = 'Qty Usage Material Trigger melebihi batas maksimal 99.999.999,99.';
                                        return;
                                    }
                                } else if (String(raw ?? '').trim() !== '') {
                                    const val = this.evalFormula(raw);
                                    if (val === null || val < 0) {
                                        this.addError = 'Format Qty Usage pada Material Pendamping tidak valid.';
                                        return;
                                    }
                                    if (val > MAX_QTY) {
                                        this.addError = 'Qty Usage Material Pendamping melebihi batas maksimal 99.999.999,99.';
                                        return;
                                    }
                                }
                            }
                        }
                    }

                    formEl.submit();
                },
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