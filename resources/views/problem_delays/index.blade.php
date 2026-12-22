<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Delay Delivery"
                       subtitle="Pencatatan kendala pengiriman per tanggal kejadian, perusahaan, dan penyebab.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-delays', 'xlsx')"
                            title="Export data Delay Delivery sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Excel</span>
                    </button>
                    <button type="button" class="btn" @click="$dispatch('export-delays', 'pdf')"
                            title="Export laporan Delay Delivery sesuai filter aktif ke PDF">
                        <x-icon name="file-text" />
                        <span>PDF</span>
                    </button>
                    <button type="button" class="btn btn-primary" @click="$dispatch('open-add-delay')">
                        <x-icon name="plus" />
                        <span>Input Delay</span>
                    </button>
                </span>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $companiesJs = $companies->map(fn ($c) => [
            'id'   => $c->id,
            'code' => $c->company_code,
            'name' => $c->company_name,
            'type' => $c->type_company,
        ])->values();

        $itemsJs = $items->map(fn ($i) => [
            'id'         => $i->id,
            'company_id' => $i->company_id,
            'part_no'    => $i->part_no ?: '-',
            'part_name'  => $i->part_name,
            'type'       => $i->type,
            'label'      => ($i->part_no ? $i->part_no . ' — ' : '') . $i->part_name . ' [' . $i->type . ']',
        ])->values();

        $todayStr      = now()->toDateString();
        $defaultReason = $reasons[0] ?? 'MATERIAL';
        $reopenAdd     = ($errors->any() || session('error')) && old('_modal') === 'add';
        $oldAddPayload = [
            'incident_date'  => $reopenAdd ? (string) old('incident_date', $todayStr) : $todayStr,
            'company_id'     => $reopenAdd ? (string) old('company_id', '') : '',
            'item_id'        => $reopenAdd ? (string) old('item_id', '') : '',
            'problem_reason' => $reopenAdd ? (string) old('problem_reason', $defaultReason) : $defaultReason,
        ];

        $hpMeta = [
            'period'      => $historyPeriod['period'] ?? '30d',
            'start_date'  => $historyPeriod['start_date'] ?? '',
            'end_date'    => $historyPeriod['end_date'] ?? '',
            'loaded_from' => $historyPeriod['loaded_from'] ?? '',
            'loaded_to'   => $historyPeriod['loaded_to'] ?? '',
        ];
    @endphp

    <div class="panel"
         x-data="delayPage({{ $delays->count() }}, {{ Js::from($companiesJs) }}, {{ Js::from($itemsJs) }}, '{{ $todayStr }}', {{ Js::from($defaultReason) }}, {{ $reopenAdd ? 'true' : 'false' }}, {{ Js::from($oldAddPayload) }}, {{ Js::from(route('exports.problem_delays')) }}, {{ Js::from(route('problem_delays.index')) }}, {{ Js::from($hpMeta) }})"
         @open-add-delay.window="addOpen = true; addError = ''"
         @export-delays.window="exportData($event.detail)"
         x-init="initOld(); recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Riwayat Delay Delivery</span>
                <span class="count-chip"><span x-text="visibleCount"></span><span>DATA</span></span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <select x-ref="periodSelect" x-model="period" @change="changePeriod()"
                        class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0"
                        title="Rentang data yang dimuat dari server berdasarkan Tanggal Kejadian">
                    <option value="30d">30 Hari</option>
                    <option value="90d">90 Hari</option>
                    <option value="all">Semua Data</option>
                    <option value="custom" x-show="period === 'custom'" x-cloak>Rentang Tanggal</option>
                </select>

                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari Perusahaan / Part / Petugas..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto">
                    <span class="text-[11px] font-semibold text-slate-500">Tgl Kejadian</span>
                    <input type="date" x-model="startDate"
                           @change="onDateChange('start')"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32">
                    <span class="text-slate-400">–</span>
                    <input type="date" x-model="endDate" :min="startDate" @change="onDateChange('end')"
                           class="h-8 text-xs px-2 flex-1 min-w-[115px] sm:flex-none sm:w-32">
                </div>

                <div class="flex flex-wrap items-center gap-1.5 w-full sm:w-auto"
                     title="Filter jam pencatatan harian per shift (mendukung shift malam lintas tengah malam, mis. 22:00–06:00)">
                    <span class="text-[11px] font-semibold text-slate-500">Jam Catat/Hr</span>
                    <input type="time" x-model="startTime" @change="recalc()" class="h-8 text-xs px-2 flex-1 min-w-[85px] sm:flex-none sm:w-24">
                    <span class="text-slate-400">–</span>
                    <input type="time" x-model="endTime" @change="recalc()" class="h-8 text-xs px-2 flex-1 min-w-[85px] sm:flex-none sm:w-24">
                </div>

                <select x-model="fReason" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Problem Reason</option>
                    @foreach($reasons as $r)
                        <option value="{{ $r }}">{{ $r }}</option>
                    @endforeach
                </select>

                <button type="button"
                        x-show="q || startDate || endDate || startTime || endTime || fReason || period === 'custom'" x-cloak
                        @click="resetFilter()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[4%] text-center">No</th>
                        <th class="w-[11%] col-time">Tanggal Kejadian</th>
                        <th class="w-[12%] col-time">Waktu Pencatatan</th>
                        <th class="w-[12%]">Petugas</th>
                        <th class="w-[14%]">Perusahaan</th>
                        <th class="w-[20%]">Part No &amp; Part Name</th>
                        <th class="w-[8%] text-center">Tipe</th>
                        <th class="w-[11%] text-center">Problem Reason</th>
                        <th class="w-[8%] text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($delays as $idx => $d)
                        @php
                            $incDt    = $d->incident_date ? \Carbon\Carbon::parse($d->incident_date) : \Carbon\Carbon::parse($d->date_time);
                            $recDt    = \Carbon\Carbon::parse($d->date_time);
                            $uName    = $d->user?->name ?? 'PPIC';
                            $uRole    = $d->user?->role_label ?? 'PPIC';
                            $compCode = $d->company?->company_code ?? '-';
                            $compName = $d->company?->company_name ?? '-';
                            $compType = $d->company?->type_company ?? 'CUSTOMER';
                            $partNo   = $d->item?->part_no ?: '-';
                            $partName = $d->item?->part_name ?? '-';
                            $itemType = $d->item?->type ?? '-';
                            $tyCls    = 'ty-' . ($itemType === 'FG/KOMPONEN' ? 'FGK' : $itemType);

                            $editPayload = [
                                'id'             => $d->id,
                                'incident_date'  => $incDt->format('Y-m-d'),
                                'company_id'     => $d->company_id,
                                'item_id'        => $d->item_id,
                                'problem_reason' => $d->problem_reason,
                            ];
                        @endphp
                        <tr data-row
                            data-search="{{ strtolower($compCode . ' ' . $compName . ' ' . $partNo . ' ' . $partName . ' ' . $uName . ' ' . $d->problem_reason) }}"
                            data-date="{{ $incDt->format('Y-m-d') }}"
                            data-time="{{ $recDt->format('H:i') }}"
                            data-reason="{{ $d->problem_reason }}"
                            x-show="matchRow($el)">
                            <td class="text-center num font-semibold text-slate-500" data-col-no>{{ $idx + 1 }}</td>
                            <td class="num col-time text-left whitespace-nowrap">
                                <span class="font-bold text-slate-900">{{ $incDt->format('d M Y') }}</span>
                            </td>
                            <td class="num col-time text-left whitespace-nowrap">
                                <div class="font-medium text-slate-700">{{ $recDt->format('d M Y') }}</div>
                                <div class="text-xs text-slate-500">{{ $recDt->format('H:i') }} WIB</div>
                            </td>
                            <td>
                                <div class="font-semibold text-slate-900">{{ $uName }}</div>
                                <div class="text-[11px] text-slate-500">{{ $uRole }}</div>
                            </td>
                            <td>
                                <div class="flex items-center gap-1.5">
                                    <span class="font-bold text-xs text-accent">{{ $compCode }}</span>
                                    @if($compType === 'CUSTOMER')
                                        <span class="pill pill-good">CUSTOMER</span>
                                    @elseif($compType === 'INTERNAL')
                                        <span class="pill pill-warn">INTERNAL</span>
                                    @else
                                        <span class="pill pill-info">SUPPLIER</span>
                                    @endif
                                </div>
                                <div class="text-xs text-slate-600 truncate mt-0.5">{{ $compName }}</div>
                            </td>
                            <td>
                                <div class="num text-xs font-bold text-accent">{{ $partNo }}</div>
                                <div class="font-semibold text-slate-900">{{ $partName }}</div>
                            </td>
                            <td class="text-center">
                                <span class="ty {{ $tyCls }}">{{ $itemType }}</span>
                            </td>
                            <td class="text-center">
                                <span class="pill pill-neu">{{ $d->problem_reason }}</span>
                            </td>
                            <td class="text-center">
                                <div class="inline-flex items-center justify-center gap-1">
                                    <button type="button" class="act-btn" title="Edit Log Delay"
                                            @click="openEdit({{ Js::from($editPayload) }})">
                                        <x-icon name="edit" />
                                    </button>
                                    <form action="{{ route('problem_delays.destroy', $d->id) }}" method="POST" class="inline"
                                          @submit.prevent="$dispatch('open-confirm', { form: $el, title: 'Hapus Log Delay Delivery', message: {{ Js::from('Hapus log delay pengiriman untuk ' . $partName . ' (' . $incDt->format('d M Y') . ')?') }} })">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="act-btn danger" title="Hapus Log Delay">
                                            <x-icon name="trash" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9"><div class="empty">Belum ada data log Delay Delivery pada periode ini.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL INPUT DELAY DELIVERY (dua panel, panel kiri abu) --}}
        <div x-show="addOpen" x-cloak class="modal-backdrop" @click.self="addOpen = false" @keydown.escape.window="addOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Input Delay Delivery">
                <div class="panel-head">
                    <h3 class="panel-title">Input Log Delay Delivery</h3>
                    <button type="button" class="act-btn" @click="addOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('problem_delays.store') }}" method="POST" novalidate
                      @submit.prevent="submitAdd($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="_modal" value="add">
                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Pratinjau Log Delay</div>
                            <div class="sumc">
                                <div class="text-xs font-semibold text-slate-500 num" x-text="'Tgl Kejadian: ' + (incidentDate || '-')"></div>
                                <div class="dlg-code num mt-1" x-text="selectedCompany ? selectedCompany.code : '–'"></div>
                                <div class="dlg-name" x-text="selectedCompany ? selectedCompany.name : 'Pilih Perusahaan'"></div>
                                <div class="mt-1" x-show="selectedCompany">
                                    <span class="pill"
                                          :class="selectedCompany?.type === 'CUSTOMER' ? 'pill-good' : (selectedCompany?.type === 'INTERNAL' ? 'pill-warn' : 'pill-info')"
                                          x-text="selectedCompany?.type"></span>
                                </div>
                            </div>

                            <div class="dlg-list">
                                <div><span>Part</span><b class="num truncate" x-text="selectedItem ? selectedItem.part_name : '-'"></b></div>
                                <div><span>Problem</span><b class="text-rose-700" x-text="selectedReason"></b></div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="addError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="addError"></span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="lbl" for="delay_inc_date">Tanggal Kejadian</label>
                                    <input id="delay_inc_date" type="date" name="incident_date" x-model="incidentDate" required class="w-full h-9 text-xs num">
                                </div>
                                <div>
                                    <label class="lbl" for="delay_comp">Perusahaan / Customer</label>
                                    <select id="delay_comp" name="company_id" x-model="selectedCompanyId" @change="onAddCompanyChange()" required class="w-full h-9 text-xs">
                                        <option value="">-- Pilih Perusahaan --</option>
                                        @foreach($companies as $c)
                                            <option value="{{ $c->id }}">{{ $c->company_code }} — {{ $c->company_name }} ({{ $c->type_company }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div>
                                <label class="lbl" for="delay_item">Item Terdampak</label>
                                <select id="delay_item" x-ref="addItemSelect" name="item_id" x-model="selectedItemId" required class="w-full h-9 text-xs">
                                    <option value="">-- Pilih Item --</option>
                                    <template x-for="it in availableItems" :key="it.id">
                                        <option :value="String(it.id)" :selected="String(it.id) === String(selectedItemId)" x-text="it.label"></option>
                                    </template>
                                </select>
                            </div>

                            <div>
                                <span class="lbl">Problem Reason</span>
                                <div class="opt-chips">
                                    @foreach($reasons as $r)
                                        <label>
                                            <input type="radio" name="problem_reason" value="{{ $r }}" x-model="selectedReason" required>
                                            <span>{{ $r }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="addOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Log Delay</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- POP-UP MODAL EDIT DELAY DELIVERY (dua panel, panel kiri abu) --}}
        <div x-show="editOpen" x-cloak class="modal-backdrop" @click.self="editOpen = false" @keydown.escape.window="editOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Edit Log Delay Delivery">
                <div class="panel-head">
                    <h3 class="panel-title">Edit Log Delay Delivery</h3>
                    <button type="button" class="act-btn" @click="editOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form :action="'{{ url('problem-delays') }}/' + editId" method="POST" novalidate
                      @submit.prevent="submitEdit($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    @method('PUT')
                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Pratinjau Perubahan</div>
                            <div class="sumc">
                                <div class="text-xs font-semibold text-slate-500 num" x-text="'Tgl Kejadian: ' + (editIncidentDate || '-')"></div>
                                <div class="dlg-code num mt-1" x-text="editSelectedCompany ? editSelectedCompany.code : '–'"></div>
                                <div class="dlg-name" x-text="editSelectedCompany ? editSelectedCompany.name : 'Pilih Perusahaan'"></div>
                                <div class="mt-1" x-show="editSelectedCompany">
                                    <span class="pill"
                                          :class="editSelectedCompany?.type === 'CUSTOMER' ? 'pill-good' : (editSelectedCompany?.type === 'INTERNAL' ? 'pill-warn' : 'pill-info')"
                                          x-text="editSelectedCompany?.type"></span>
                                </div>
                            </div>

                            <div class="dlg-list">
                                <div><span>Part</span><b class="num truncate" x-text="editSelectedItem ? editSelectedItem.part_name : '-'"></b></div>
                                <div><span>Problem</span><b class="text-rose-700" x-text="editReason"></b></div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="editError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="editError"></span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="lbl" for="edit_delay_inc_date">Tanggal Kejadian</label>
                                    <input id="edit_delay_inc_date" type="date" name="incident_date" x-model="editIncidentDate" required class="w-full h-9 text-xs num">
                                </div>
                                <div>
                                    <label class="lbl" for="edit_delay_comp">Perusahaan / Customer</label>
                                    <select id="edit_delay_comp" name="company_id" x-model="editCompanyId" @change="onEditCompanyChange()" required class="w-full h-9 text-xs">
                                        <option value="">-- Pilih Perusahaan --</option>
                                        @foreach($companies as $c)
                                            <option value="{{ $c->id }}">{{ $c->company_code }} — {{ $c->company_name }} ({{ $c->type_company }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div>
                                <label class="lbl" for="edit_delay_item">Item Terdampak</label>
                                <select id="edit_delay_item" x-ref="editItemSelect" name="item_id" x-model="editItemId" required class="w-full h-9 text-xs">
                                    <option value="">-- Pilih Item --</option>
                                    <template x-for="it in editAvailableItems" :key="'ed-' + it.id">
                                        <option :value="String(it.id)" :selected="String(it.id) === String(editItemId)" x-text="it.label"></option>
                                    </template>
                                </select>
                            </div>

                            <div>
                                <span class="lbl">Problem Reason</span>
                                <div class="opt-chips">
                                    @foreach($reasons as $r)
                                        <label>
                                            <input type="radio" name="problem_reason" value="{{ $r }}" x-model="editReason" required>
                                            <span>{{ $r }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="editOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function delayPage(initialCount, companiesList, itemsList, todayStr, defaultReason, openInitially, oldAdd, exportBase, indexBase, historyPeriod) {
            const hp = historyPeriod || {};
            return {
                loadedPeriod: hp.period || '30d',
                period: hp.period || '30d',
                loadedFrom: hp.loaded_from || '',
                loadedTo: hp.loaded_to || '',
                indexBase: indexBase,
                q: '',
                startDate: hp.start_date || '',
                endDate: hp.end_date || '',
                startTime: '',
                endTime: '',
                fReason: '',
                exportBase: exportBase,
                visibleCount: initialCount,
                companiesList: companiesList,
                itemsList: itemsList,
                addOpen: openInitially,
                addError: '',
                incidentDate: (oldAdd && oldAdd.incident_date) ? oldAdd.incident_date : todayStr,
                selectedCompanyId: (oldAdd && oldAdd.company_id) ? String(oldAdd.company_id) : '',
                selectedItemId: (oldAdd && oldAdd.item_id) ? String(oldAdd.item_id) : '',
                selectedReason: (oldAdd && oldAdd.problem_reason) ? oldAdd.problem_reason : (defaultReason || 'MATERIAL'),

                editOpen: false,
                editError: '',
                editId: null,
                editIncidentDate: todayStr,
                editCompanyId: '',
                editItemId: '',
                editReason: defaultReason || 'MATERIAL',

                changePeriod() {
                    if (window.DRCFilter) {
                        window.DRCFilter.handlePeriodChange(this);
                        return;
                    }
                    if (this.period === 'custom') return;
                    window.location.href = this.period === '30d' ? this.indexBase : `${this.indexBase}?period=${encodeURIComponent(this.period)}`;
                },
                onDateChange(changedField = 'start') {
                    if (window.DRCFilter) {
                        window.DRCFilter.handleDateChange(this, changedField);
                        return;
                    }
                    this.recalc();
                },
                initOld() {
                    if (oldAdd && oldAdd.item_id) {
                        this.$nextTick(() => {
                            this.selectedItemId = String(oldAdd.item_id);
                            if (this.$refs.addItemSelect) this.$refs.addItemSelect.value = this.selectedItemId;
                        });
                    }
                },
                onAddCompanyChange() {
                    this.selectedItemId = '';
                    this.$nextTick(() => {
                        if (this.$refs.addItemSelect) this.$refs.addItemSelect.value = '';
                    });
                },
                onEditCompanyChange() {
                    this.editItemId = '';
                    this.$nextTick(() => {
                        if (this.$refs.editItemSelect) this.$refs.editItemSelect.value = '';
                    });
                },
                exportData(format) {
                    const params = new URLSearchParams();
                    const effStart = window.DRCFilter
                        ? window.DRCFilter.effectiveExportStartDate(this)
                        : (this.startDate || (this.loadedPeriod !== 'all' ? this.loadedFrom : ''));
                    params.set('format', format || 'xlsx');
                    params.set('source', 'problem_delays');
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (effStart) params.set('start_date', effStart);
                    if (this.endDate) params.set('end_date', this.endDate);
                    if (this.startTime) params.set('start_time', this.startTime);
                    if (this.endTime) params.set('end_time', this.endTime);
                    if (this.fReason) params.set('problem_reason', this.fReason);
                    window.location.href = `${this.exportBase}?${params.toString()}`;
                },
                get selectedCompany() {
                    return this.companiesList.find(c => String(c.id) === String(this.selectedCompanyId)) || null;
                },
                get selectedItem() {
                    return this.itemsList.find(i => String(i.id) === String(this.selectedItemId)) || null;
                },
                get availableItems() {
                    const comp = this.selectedCompany;
                    if (!comp) return [];
                    if (comp.type === 'CUSTOMER') {
                        return this.itemsList.filter(i => String(i.company_id) === String(comp.id) || ['FG/KOMPONEN', 'TRANSIT'].includes(i.type));
                    }
                    return this.itemsList.filter(i => String(i.company_id) === String(comp.id));
                },
                get editSelectedCompany() {
                    return this.companiesList.find(c => String(c.id) === String(this.editCompanyId)) || null;
                },
                get editSelectedItem() {
                    return this.itemsList.find(i => String(i.id) === String(this.editItemId)) || null;
                },
                get editAvailableItems() {
                    const comp = this.editSelectedCompany;
                    if (!comp) return [];
                    if (comp.type === 'CUSTOMER') {
                        return this.itemsList.filter(i => String(i.company_id) === String(comp.id) || ['FG/KOMPONEN', 'TRANSIT'].includes(i.type));
                    }
                    return this.itemsList.filter(i => String(i.company_id) === String(comp.id));
                },
                openEdit(payload) {
                    this.editId = payload.id;
                    this.editIncidentDate = payload.incident_date || todayStr;
                    this.editCompanyId = String(payload.company_id || '');
                    this.editReason = payload.problem_reason || 'MATERIAL';
                    this.editError = '';
                    this.editOpen = true;
                    this.$nextTick(() => {
                        this.editItemId = String(payload.item_id || '');
                        if (this.$refs.editItemSelect) this.$refs.editItemSelect.value = this.editItemId;
                    });
                },
                submitAdd(formEl) {
                    this.addError = '';
                    if (!this.incidentDate) {
                        this.addError = 'Tanggal Kejadian wajib diisi.';
                        return;
                    }
                    if (!this.selectedCompanyId || !this.selectedCompany) {
                        this.addError = 'Perusahaan / Customer wajib dipilih.';
                        return;
                    }
                    if (!this.selectedItemId || !this.availableItems.some(i => String(i.id) === String(this.selectedItemId))) {
                        this.addError = 'Item Terdampak wajib dipilih sesuai perusahaan yang dipilih.';
                        return;
                    }
                    if (!this.selectedReason) {
                        this.addError = 'Problem Reason wajib dipilih.';
                        return;
                    }
                    if (this.$refs.addItemSelect) this.$refs.addItemSelect.value = String(this.selectedItemId);
                    formEl.submit();
                },
                submitEdit(formEl) {
                    this.editError = '';
                    if (!this.editIncidentDate) {
                        this.editError = 'Tanggal Kejadian wajib diisi.';
                        return;
                    }
                    if (!this.editCompanyId || !this.editSelectedCompany) {
                        this.editError = 'Perusahaan / Customer wajib dipilih.';
                        return;
                    }
                    if (!this.editItemId || !this.editAvailableItems.some(i => String(i.id) === String(this.editItemId))) {
                        this.editError = 'Item Terdampak wajib dipilih sesuai perusahaan yang dipilih.';
                        return;
                    }
                    if (!this.editReason) {
                        this.editError = 'Problem Reason wajib dipilih.';
                        return;
                    }
                    if (this.$refs.editItemSelect) this.$refs.editItemSelect.value = String(this.editItemId);
                    formEl.submit();
                },
                resetFilter() {
                    if (this.loadedPeriod === 'custom') {
                        window.location.href = this.indexBase;
                        return;
                    }
                    this.q = '';
                    this.startDate = '';
                    this.endDate = '';
                    this.startTime = '';
                    this.endTime = '';
                    this.fReason = '';
                    this.period = this.loadedPeriod;
                    this.$nextTick(() => {
                        if (this.$refs.periodSelect) this.$refs.periodSelect.value = this.period;
                        this.recalc();
                    });
                },
                matchRow(el) {
                    const s = el.dataset.search || '';
                    const d = el.dataset.date || '';
                    const t = el.dataset.time || '';
                    const r = el.dataset.reason || '';
                    const kw = this.q.trim().toLowerCase();

                    if (kw && !s.includes(kw)) return false;
                    if (this.startDate && d < this.startDate) return false;
                    if (this.endDate && d > this.endDate) return false;
                    if (window.DRCFilter) {
                        if (!window.DRCFilter.matchTimeRange(t, this.startTime, this.endTime)) return false;
                    } else {
                        if (this.startTime && t < this.startTime) return false;
                        if (this.endTime && t > this.endTime) return false;
                    }
                    if (this.fReason && r !== this.fReason) return false;
                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        let c = 0;
                        root.querySelectorAll('tbody tr[data-row]').forEach(tr => {
                            if (this.matchRow(tr)) {
                                c++;
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = c;
                            }
                        });
                        this.visibleCount = c;
                    });
                }
            };
        }
    </script>
</x-app-layout>