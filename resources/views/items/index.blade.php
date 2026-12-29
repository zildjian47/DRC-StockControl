<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Master Item"
                       subtitle="Daftar barang aktif, parameter PO/Kanban, dan standar stok harian.">
            <x-slot name="actions">
                <span class="btn-group">
                    <button type="button" class="btn" @click="$dispatch('export-items')"
                            title="Export Master Item sesuai filter aktif ke Excel (.xlsx)">
                        <x-icon name="download" />
                        <span>Export Excel</span>
                    </button>
                    <a href="{{ route('items.po_import.index') }}" class="btn"
                       title="Import update Qty PO & Working Days (WD) bulanan via Excel (.xlsx)">
                        <x-icon name="upload" />
                        <span>Import PO &amp; WD</span>
                    </a>
                    <button type="button" class="btn" @click="$dispatch('print-qr-smart')"
                            title="Cetak label QR item yang dicentang (atau seluruh item tampil jika belum ada yang dicentang)">
                        <x-icon name="qr" />
                        <span>Cetak QR</span>
                    </button>
                    <button type="button" class="btn" @click="$dispatch('open-box-types')"
                            title="Kelola daftar master Tipe Box (box, pallet, trolley)">
                        <x-icon name="box" />
                        <span>Tipe Box</span>
                        <span class="count-chip"
                              x-data="{ cnt: {{ $boxTypes->count() }} }"
                              @box-types-count.window="cnt = $event.detail"
                              x-text="cnt">{{ $boxTypes->count() }}</span>
                    </button>
                    <a href="{{ route('items.trashed') }}" class="btn">
                        <x-icon name="ban" />
                        <span>Item Nonaktif</span>
                        <span class="count-chip">{{ $trashedCount }}</span>
                    </a>
                    <button type="button" class="btn btn-primary" @click="$dispatch('open-add-item')">
                        <x-icon name="plus" />
                        <span>Input Item</span>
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

        $boxTypesJs = $boxTypes->map(fn ($bt) => [
            'id'          => (int) $bt->id,
            'name'        => $bt->name,
            'items_count' => (int) ($bt->items_count ?? 0),
        ])->values();

        $defaultUom = collect($uoms)->first() ?? 'PCS';
        $reopenAdd  = ($errors->any() || session('error')) && old('_modal') === 'add';
        $oldAddPayload = [
            'part_no'      => $reopenAdd ? strtoupper((string) old('part_no', '')) : '',
            'part_name'    => $reopenAdd ? strtoupper((string) old('part_name', '')) : '',
            'type'         => $reopenAdd ? (string) old('type', 'FG') : 'FG',
            'uom'          => $reopenAdd ? (string) old('uom', $defaultUom) : $defaultUom,
            'company_id'   => $reopenAdd ? (string) old('company_id', '') : '',
            'box_type_id'  => $reopenAdd ? (string) old('box_type_id', '') : '',
            'qty_po'       => $reopenAdd ? (string) old('qty_po', '') : '',
            'working_days' => $reopenAdd ? (string) old('working_days', '') : '',
            'qty_kanban'   => $reopenAdd ? (string) old('qty_kanban', '') : '',
        ];
    @endphp

    <div class="panel"
         x-data="masterItemPage({{ $items->count() }}, {{ Js::from($companiesJs) }}, {{ Js::from($boxTypesJs) }}, {{ $reopenAdd ? 'true' : 'false' }}, {{ Js::from($oldAddPayload) }}, {{ Js::from(route('items.qr_print')) }}, {{ Js::from(route('exports.items')) }}, {{ Js::from(route('box_types.store')) }})"
         @open-add-item.window="openAddModal()"
         @open-box-types.window="openBoxModal()"
         @print-qr-smart.window="openQrPrint('smart')"
         @export-items.window="exportData()"
         x-init="syncAddCompany(); syncAddBoxType(); recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Master Item Aktif</span>
                <span class="count-chip"><span x-text="visibleCount"></span><span>ITEM</span></span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari Part No / Part Name / Box..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <select x-model="fType" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Tipe Item</option>
                    @foreach($types as $t)
                        <option value="{{ $t }}">{{ $t }}</option>
                    @endforeach
                </select>

                <select x-model="fCompType" @change="recalc()" class="h-8 text-xs py-0 pl-2 pr-7 max-w-full min-w-0">
                    <option value="">Semua Tipe Perusahaan</option>
                    <option value="SUPPLIER">SUPPLIER</option>
                    <option value="INTERNAL">INTERNAL</option>
                    <option value="CUSTOMER">CUSTOMER</option>
                </select>

                <button type="button" x-show="q || fType || fCompType" x-cloak
                        @click="q=''; fType=''; fCompType=''; recalc()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        {{-- BAR AKSI MASSAL CETAK QR (MUNCUL SAAT ADA ITEM DICENTANG) --}}
        <div x-show="selectedIds.length > 0" x-cloak
             class="px-3 sm:px-4 py-2 bg-blue-50/80 border-b border-blue-200 flex flex-wrap items-center justify-between gap-2 text-xs">
            <span class="pill pill-info num" x-text="selectedIds.length + ' TERPILIH'"></span>
            <div class="flex items-center gap-1.5">
                <button type="button" class="btn btn-sm btn-primary" @click="openQrPrint('selected')">
                    <x-icon name="printer" />
                    <span>Cetak QR (<span class="num" x-text="selectedIds.length"></span>)</span>
                </button>
                <button type="button" class="act-btn" @click="clearSelection()" title="Batalkan pilihan" aria-label="Batalkan pilihan">
                    <x-icon name="x" />
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[3%] text-center">
                            <input type="checkbox"
                                   :checked="allVisibleSelected"
                                   :disabled="visibleIds.length === 0"
                                   @change="toggleSelectAllVisible()"
                                   title="Pilih semua item yang tampil"
                                   aria-label="Pilih semua item yang tampil"
                                   class="cursor-pointer">
                        </th>
                        <th class="w-[3%] text-center">No</th>
                        <th class="w-[20%]">Part No &amp; Part Name</th>
                        <th class="w-[9%] text-center">Tipe &amp; UOM</th>
                        <th class="w-[10%]">Perusahaan</th>
                        <th class="num w-[7%]">Qty PO</th>
                        <th class="num w-[5%]">WD</th>
                        <th class="num w-[7%]">Kanban</th>
                        <th class="num w-[8%]">Std Day 1</th>
                        <th class="num w-[8%]">Std Day 2</th>
                        <th class="num w-[8%]">Std Day 3</th>
                        <th class="w-[12%] text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $idx => $item)
                        @php
                            $std1        = $item->calculated_std_day_1;
                            $std2        = $item->std_day_2;
                            $std3        = $item->std_day_3;
                            $hasHist     = $item->hasTransactionHistory();
                            $compCode    = $item->company?->company_code ?? 'INTERNAL';
                            $compType    = $item->company?->type_company ?? 'INTERNAL';
                            $boxTypeName = $item->boxType?->name ?? '';
                            $tyCls       = 'ty-' . ($item->type === 'FG/KOMPONEN' ? 'FGK' : $item->type);

                            $editPayload = [
                                'id'            => $item->id,
                                'part_no'       => $item->part_no ?? '',
                                'part_name'     => $item->part_name,
                                'image_url'     => $item->image_url ?? '',
                                'box_type_id'   => $item->box_type_id !== null ? (string) $item->box_type_id : '',
                                'box_type_name' => $boxTypeName,
                                'type'          => $item->type,
                                'uom'           => $item->uom,
                                'company_id'    => $item->company_id !== null ? (string) $item->company_id : '',
                                'qty_po'        => floatval($item->qty_po),
                                'working_days'  => intval($item->working_days),
                                'qty_kanban'    => floatval($item->qty_kanban),
                                'has_history'   => $hasHist,
                            ];

                            $txCount = (int) ($item->inbounds_count ?? 0)
                                + (int) ($item->material_outs_as_material_count ?? 0)
                                + (int) ($item->material_outs_as_target_count ?? 0)
                                + (int) ($item->material_returns_as_material_count ?? 0)
                                + (int) ($item->material_returns_as_target_count ?? 0)
                                + (int) ($item->productions_count ?? 0)
                                + (int) ($item->production_ngs_count ?? 0)
                                + (int) ($item->deliveries_count ?? 0)
                                + (int) ($item->return_to_suppliers_count ?? 0)
                                + (int) ($item->stock_adjustments_count ?? 0)
                                + (int) ($item->problem_delays_count ?? 0)
                                + (int) ($item->lot_tracers_as_material_count ?? 0)
                                + (int) ($item->lot_tracers_as_target_count ?? 0);

                            $bomCount = (int) ($item->boms_as_output_all_count ?? $item->boms_as_output_count ?? 0)
                                + (int) ($item->boms_as_input_all_count ?? $item->boms_as_input_count ?? 0);

                            $delPayload = [
                                'id'          => $item->id,
                                'part_no'     => $item->part_no ?? '',
                                'part_name'   => $item->part_name,
                                'type'        => $item->type,
                                'uom'         => $item->uom,
                                'company'     => $compCode,
                                'stock'       => floatval($item->inventoryStock?->current_stock ?? 0),
                                'history'     => $txCount,
                                'bom'         => $bomCount,
                                'has_history' => $hasHist,
                            ];
                        @endphp
                        <tr data-item-row
                            data-item-id="{{ $item->id }}"
                            data-search="{{ strtolower(($item->part_no ?? '') . ' ' . $item->part_name . ' ' . $compCode . ' ' . $boxTypeName) }}"
                            data-type="{{ $item->type }}"
                            data-comptype="{{ $compType }}"
                            x-show="matchRow($el)">
                            <td class="text-center">
                                <input type="checkbox"
                                       :checked="isSelected({{ $item->id }})"
                                       @change="toggleSelect({{ $item->id }})"
                                       aria-label="Pilih {{ $item->part_name }} untuk cetak QR"
                                       class="cursor-pointer">
                            </td>
                            <td class="text-center num font-semibold text-slate-500" data-col-no>{{ $idx + 1 }}</td>
                            <td>
                                <div class="num text-xs font-bold text-accent">{{ $item->part_no ?: '-' }}</div>
                                <div class="font-semibold text-slate-900">{{ $item->part_name }}</div>
                            </td>
                            <td class="text-center">
                                <span class="ty {{ $tyCls }}">{{ $item->type }}</span>
                                <div class="mt-0.5 text-[11px] font-semibold text-slate-500">{{ $item->uom }}</div>
                            </td>
                            <td>
                                <div class="font-bold text-xs text-accent">{{ $compCode }}</div>
                                <div class="mt-0.5">
                                    @if($compType === 'SUPPLIER')
                                        <span class="pill pill-info">SUPPLIER</span>
                                    @elseif($compType === 'INTERNAL')
                                        <span class="pill pill-warn">INTERNAL</span>
                                    @else
                                        <span class="pill pill-good">CUSTOMER</span>
                                    @endif
                                </div>
                            </td>
                            <td class="num text-slate-700">{{ floatval($item->qty_po) }}</td>
                            <td class="num text-slate-700">{{ $item->working_days }}</td>
                            <td class="num text-slate-700">
                                <div>{{ floatval($item->qty_kanban) }}</div>
                                @if($boxTypeName !== '')
                                    <div class="text-[10.5px] font-semibold text-slate-500 truncate max-w-[110px] ml-auto"
                                         title="Tipe Box: {{ $boxTypeName }}">{{ $boxTypeName }}</div>
                                @endif
                            </td>
                            <td class="num font-bold text-slate-900">{{ floatval($std1) }}</td>
                            <td class="num text-slate-700">{{ floatval($std2) }}</td>
                            <td class="num text-slate-700">{{ floatval($std3) }}</td>
                            <td class="text-center">
                                <div class="inline-flex items-center justify-center gap-1">
                                    <button type="button" class="act-btn" title="Informasi Material & BOM"
                                            @click="$dispatch('open-material-info', {{ Js::from(['id' => $item->id, 'part_no' => $item->part_no ?: '-', 'part_name' => $item->part_name]) }})">
                                        <x-icon name="info" />
                                    </button>
                                    <a href="{{ route('items.qr_print', ['item_id' => $item->id]) }}"
                                       target="_blank"
                                       rel="noopener noreferrer"
                                       class="act-btn"
                                       title="Cetak Label QR">
                                        <x-icon name="qr" />
                                    </a>
                                    <button type="button" class="act-btn" title="Edit Item"
                                            @click="openEdit({{ Js::from($editPayload) }})">
                                        <x-icon name="edit" />
                                    </button>
                                    <button type="button" class="act-btn {{ $hasHist ? 'warn' : 'danger' }}"
                                            title="{{ $hasHist ? 'Nonaktifkan Item' : 'Hapus Permanen' }}"
                                            @click="openDelete({{ Js::from($delPayload) }})">
                                        <x-icon :name="$hasHist ? 'ban' : 'trash'" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="12"><div class="empty">Belum ada data Master Item.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL INPUT MASTER ITEM BARU (dua panel, panel kiri abu) --}}
        <div x-show="addOpen" x-cloak class="modal-backdrop" @click.self="addOpen = false" @keydown.escape.window="addOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Input Master Item Baru">
                <div class="panel-head">
                    <h3 class="panel-title">Input Master Item Baru</h3>
                    <button type="button" class="act-btn" @click="addOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('items.store') }}" method="POST" enctype="multipart/form-data" novalidate
                      @submit.prevent="submitAdd($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="_modal" value="add">
                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Pratinjau Item</div>
                            <div class="sumc">
                                <div x-show="addImagePreview" x-cloak class="mb-2 rounded border border-slate-200 bg-white overflow-hidden flex items-center justify-center" style="height: 112px;">
                                    <img :src="addImagePreview" alt="Pratinjau foto part" class="max-h-full max-w-full object-contain">
                                </div>
                                <div class="dlg-code num" x-text="addPartNo || '–'"></div>
                                <div class="dlg-name uppercase" x-text="addPartName || 'NAMA PART'"></div>
                                <div class="flex items-center gap-2 mt-1 flex-wrap">
                                    <span class="ty" :class="tyClass(addType)" x-text="addType"></span>
                                    <span class="num text-xs font-semibold text-slate-600" x-text="addUom"></span>
                                </div>
                                <div x-show="boxTypeNameById(addBoxTypeId)" x-cloak class="text-[11px] text-slate-600 mt-1">
                                    Tipe Box: <b class="text-slate-800" x-text="boxTypeNameById(addBoxTypeId)"></b>
                                </div>
                            </div>
                            <div>
                                <div class="dlg-k" style="margin-bottom: 8px">Standar Buffer</div>
                                <template x-if="allowsPo(addType)">
                                    <div class="dlg-list">
                                        <div><span>Std Day 1</span><b class="num" x-text="stdPreview(addPo, addWd, addKb)[0]"></b></div>
                                        <div><span>Std Day 2 (Min)</span><b class="num" x-text="stdPreview(addPo, addWd, addKb)[1]"></b></div>
                                        <div><span>Std Day 3 (Max)</span><b class="num" x-text="stdPreview(addPo, addWd, addKb)[2]"></b></div>
                                    </div>
                                </template>
                                <template x-if="!allowsPo(addType)">
                                    <div class="sumc text-xs text-slate-600 leading-relaxed">
                                        Mengikuti akumulasi resep BOM.
                                    </div>
                                </template>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="addError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="addError"></span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="lbl" for="add_part_no">
                                        Part No <span style="font-weight:400;color:var(--mut)" x-text="addType === 'RM' ? '(Opsional)' : '(Wajib)'"></span>
                                    </label>
                                    <input id="add_part_no" type="text" name="part_no" x-model="addPartNo"
                                           :required="addType !== 'RM'"
                                           placeholder="Contoh: FG-BKT-001"
                                           oninput="this.value = this.value.toUpperCase()"
                                           class="num uppercase w-full h-9">
                                </div>
                                <div>
                                    <label class="lbl" for="add_part_name">Part Name</label>
                                    <input id="add_part_name" type="text" name="part_name" x-model="addPartName" required
                                           placeholder="Contoh: BRACKET MUFFLER ASSY"
                                           oninput="this.value = this.value.toUpperCase()"
                                           class="uppercase w-full h-9">
                                </div>
                            </div>

                            <div>
                                <span class="lbl">Tipe Item</span>
                                <div class="opt-chips">
                                    @foreach($types as $t)
                                        <label>
                                            <input type="radio" name="type" value="{{ $t }}" x-model="addType" @change="syncAddCompany()" required>
                                            <span>{{ $t }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-[120px_minmax(0,1fr)] gap-4 items-start">
                                <div>
                                    <label class="lbl" for="add_uom">Satuan (UOM)</label>
                                    <select id="add_uom" name="uom" x-model="addUom" required class="w-full h-9">
                                        @foreach($uoms as $u)
                                            <option value="{{ $u }}">{{ $u }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="min-w-0">
                                    <label class="lbl" for="add_company">Perusahaan</label>
                                    <select id="add_company" x-ref="addCompanySelect" name="company_id" x-model="addCompanyId" required class="w-full h-9">
                                        <option value="">-- Pilih Perusahaan --</option>
                                        <template x-for="c in allowedCompanies(addType)" :key="c.id">
                                            <option :value="String(c.id)"
                                                    :selected="String(c.id) === String(addCompanyId)"
                                                    x-text="c.code + ' — ' + c.name + ' (' + c.type + ')'"></option>
                                        </template>
                                    </select>
                                    <p class="hint" x-text="companyGuide(addType)"></p>
                                </div>
                            </div>

                            {{-- FOTO VISUAL PART (HITBOX RINGKAS) & TIPE BOX (OPSIONAL) --}}
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start pt-1 border-t border-slate-100">
                                <div class="min-w-0">
                                    <span class="lbl">
                                        Foto Visual Part <span style="font-weight:400;color:var(--mut)">(Opsional)</span>
                                    </span>
                                    <input id="add_image" x-ref="addImageInput" type="file" name="image"
                                           accept="image/jpeg,image/png,image/webp"
                                           @change="onAddImageChange($event)"
                                           class="sr-only">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <label for="add_image" class="btn btn-sm flex-none">
                                            <x-icon name="upload" />
                                            <span>Pilih Foto</span>
                                        </label>
                                        <span class="text-xs text-slate-500 truncate min-w-0 flex-1"
                                              :title="addImageName || 'Belum ada file dipilih'"
                                              x-text="addImageName || 'Belum dipilih'"></span>
                                        <button type="button" x-show="addImagePreview" x-cloak @click="clearAddImage()"
                                                class="act-btn flex-none" title="Hapus pilihan foto" aria-label="Hapus pilihan foto">
                                            <x-icon name="x" />
                                        </button>
                                    </div>
                                    <p class="hint">JPG, PNG, atau WebP (maks. 5 MB).</p>
                                </div>

                                <div class="min-w-0">
                                    <label class="lbl" for="add_box_type">
                                        Tipe Box <span style="font-weight:400;color:var(--mut)">(Opsional)</span>
                                    </label>
                                    <div class="flex items-center gap-1.5">
                                        <select id="add_box_type" x-ref="addBoxTypeSelect" name="box_type_id" x-model="addBoxTypeId" class="flex-1 min-w-0 h-9">
                                            <option value="">-- Tanpa Tipe Box --</option>
                                            <template x-for="bt in boxTypesList" :key="'abt-' + bt.id">
                                                <option :value="String(bt.id)"
                                                        :selected="String(bt.id) === String(addBoxTypeId)"
                                                        x-text="bt.name"></option>
                                            </template>
                                        </select>
                                        <button type="button" @click="toggleQuickBox('add')"
                                                class="btn flex-none px-2.5" style="height: 36px; min-height: 36px;"
                                                title="Tambah Tipe Box baru" aria-label="Tambah Tipe Box baru">
                                            <x-icon name="plus" />
                                        </button>
                                    </div>

                                    <div x-show="quickBoxTarget === 'add'" x-cloak class="mt-2 flex items-center gap-1.5">
                                        <input type="text" x-ref="quickBoxAddInput" x-model="quickBoxName"
                                               @keydown.enter.prevent="submitQuickBox()"
                                               placeholder="Contoh: BOX BIRU M / PALLET"
                                               maxlength="100"
                                               oninput="this.value = this.value.toUpperCase()"
                                               class="uppercase flex-1 min-w-0 h-8 text-xs px-2">
                                        <button type="button" @click="submitQuickBox()" :disabled="quickBoxSaving" class="btn btn-sm btn-primary flex-none">
                                            <span x-text="quickBoxSaving ? '...' : 'Simpan'"></span>
                                        </button>
                                        <button type="button" @click="closeQuickBox()" class="act-btn flex-none" title="Batal" aria-label="Batal">
                                            <x-icon name="x" />
                                        </button>
                                    </div>
                                    <p x-show="quickBoxTarget === 'add' && quickBoxError" x-cloak class="text-[11px] font-semibold text-rose-700 mt-1" x-text="quickBoxError"></p>
                                </div>
                            </div>

                            <div x-show="allowsKanban(addType)" class="space-y-2 pt-1 border-t border-slate-100">
                                <div class="dlg-k">
                                    <span x-text="allowsPo(addType) ? 'Parameter PO & Buffer' : 'Parameter Label & Kanban'"></span>
                                    <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--mut)">(Opsional)</span>
                                </div>
                                <div class="grid grid-cols-1 gap-4 items-end"
                                     :class="allowsPo(addType) ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
                                    <div x-show="allowsPo(addType)">
                                        <label class="lbl" for="add_po">Qty PO Sebulan</label>
                                        <input id="add_po" type="number" step="0.01" min="0" max="99999999.99" name="qty_po" x-model="addPo"
                                               :disabled="!allowsPo(addType)" placeholder="0" class="num w-full h-9">
                                    </div>
                                    <div x-show="allowsPo(addType)">
                                        <label class="lbl" for="add_wd">Working Days (WD)</label>
                                        <input id="add_wd" type="number" min="0" max="366" name="working_days" x-model="addWd"
                                               :disabled="!allowsPo(addType)" placeholder="0" class="num w-full h-9">
                                    </div>
                                    <div>
                                        <label class="lbl" for="add_kb">Qty per Kanban</label>
                                        <input id="add_kb" type="number" step="0.01" min="0" max="99999999.99" name="qty_kanban" x-model="addKb"
                                               :disabled="!allowsKanban(addType)" placeholder="0" class="num w-full h-9">
                                    </div>
                                </div>
                                <p class="hint" x-show="!allowsPo(addType)" x-cloak
                                   x-text="addType === 'RM'
                                       ? 'Digunakan untuk tampilan QTY/BOX pada Label Rak.'
                                       : 'Digunakan untuk tampilan QTY/KBN pada Product Label dan QTY/BOX pada Label Rak.'"></p>
                            </div>

                            <div x-show="!allowsPo(addType)" x-cloak class="alert alert-info text-xs">
                                <x-icon name="info" />
                                <div>Std Day 1/2/3 untuk tipe <b class="font-bold" x-text="addType"></b> dihitung otomatis dari resep BOM.</div>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="addOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Master Item</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- POP-UP MODAL EDIT MASTER ITEM (dua panel, panel kiri abu) --}}
        <div x-show="editOpen" x-cloak class="modal-backdrop" @click.self="editOpen = false" @keydown.escape.window="editOpen = false">
            <div class="panel dlg w-full max-w-3xl" role="dialog" aria-label="Edit Master Item">
                <div class="panel-head">
                    <h3 class="panel-title">Edit Master Item</h3>
                    <button type="button" class="act-btn" @click="editOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form :action="'{{ url('items') }}/' + editData.id" method="POST" enctype="multipart/form-data" novalidate
                      @submit.prevent="submitEdit($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="remove_image" :value="editRemoveImage ? '1' : '0'">
                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Pratinjau Item</div>
                            <div class="sumc">
                                <div x-show="editImagePreview" x-cloak class="mb-2 rounded border border-slate-200 bg-white overflow-hidden flex items-center justify-center" style="height: 112px;">
                                    <img :src="editImagePreview" alt="Pratinjau foto part" class="max-h-full max-w-full object-contain">
                                </div>
                                <div x-show="!editImagePreview && editRemoveImage" x-cloak class="mb-2 rounded border border-dashed border-rose-300 bg-rose-50 px-2 py-3 text-center text-[11px] font-semibold text-rose-700">
                                    Foto akan dihapus saat disimpan
                                </div>
                                <div class="dlg-code num" x-text="editData.part_no || '–'"></div>
                                <div class="dlg-name uppercase" x-text="editData.part_name || 'NAMA PART'"></div>
                                <div class="flex items-center gap-2 mt-1 flex-wrap">
                                    <span class="ty" :class="tyClass(editData.type)" x-text="editData.type"></span>
                                    <span class="num text-xs font-semibold text-slate-600" x-text="editData.uom"></span>
                                </div>
                                <div x-show="boxTypeNameById(editData.box_type_id)" x-cloak class="text-[11px] text-slate-600 mt-1">
                                    Tipe Box: <b class="text-slate-800" x-text="boxTypeNameById(editData.box_type_id)"></b>
                                </div>
                            </div>
                            <div>
                                <div class="dlg-k" style="margin-bottom: 8px">Standar Buffer</div>
                                <template x-if="allowsPo(editData.type)">
                                    <div class="dlg-list">
                                        <div><span>Std Day 1</span><b class="num" x-text="stdPreview(editData.qty_po, editData.working_days, editData.qty_kanban)[0]"></b></div>
                                        <div><span>Std Day 2 (Min)</span><b class="num" x-text="stdPreview(editData.qty_po, editData.working_days, editData.qty_kanban)[1]"></b></div>
                                        <div><span>Std Day 3 (Max)</span><b class="num" x-text="stdPreview(editData.qty_po, editData.working_days, editData.qty_kanban)[2]"></b></div>
                                    </div>
                                </template>
                                <template x-if="!allowsPo(editData.type)">
                                    <div class="sumc text-xs text-slate-600 leading-relaxed">
                                        Mengikuti akumulasi resep BOM.
                                    </div>
                                </template>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="editError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="editError"></span>
                            </div>

                            <template x-if="editData.has_history">
                                <div class="alert alert-crit text-xs">
                                    <x-icon name="alert" />
                                    <div x-text="allowsPo(editData.type)
                                        ? 'Identitas utama terkunci karena sudah berriwayat. Foto part, Tipe Box, parameter PO, dan Kanban tetap dapat diperbarui.'
                                        : 'Identitas utama terkunci karena sudah berriwayat. Foto part, Tipe Box, dan Qty per Kanban tetap dapat diperbarui.'"></div>
                                </div>
                            </template>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="lbl" for="edit_part_no">
                                        Part No <span style="font-weight:400;color:var(--mut)" x-text="editData.type === 'RM' ? '(Opsional)' : '(Wajib)'"></span>
                                    </label>
                                    <input id="edit_part_no" type="text" name="part_no" x-model="editData.part_no"
                                           :disabled="editData.has_history"
                                           :required="!editData.has_history && editData.type !== 'RM'"
                                           oninput="this.value = this.value.toUpperCase()"
                                           class="num uppercase w-full h-9">
                                </div>
                                <div>
                                    <label class="lbl" for="edit_part_name">Part Name</label>
                                    <input id="edit_part_name" type="text" name="part_name" x-model="editData.part_name"
                                           :disabled="editData.has_history" required
                                           oninput="this.value = this.value.toUpperCase()"
                                           class="uppercase w-full h-9">
                                </div>
                            </div>

                            <div>
                                <span class="lbl">Tipe Item</span>
                                <div class="opt-chips">
                                    @foreach($types as $t)
                                        <label>
                                            <input type="radio" name="type" value="{{ $t }}" x-model="editData.type" @change="syncEditCompany()" :disabled="editData.has_history">
                                            <span>{{ $t }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-[120px_minmax(0,1fr)] gap-4 items-start">
                                <div>
                                    <label class="lbl" for="edit_uom">Satuan (UOM)</label>
                                    <select id="edit_uom" name="uom" x-model="editData.uom" :disabled="editData.has_history" class="w-full h-9">
                                        @foreach($uoms as $u)
                                            <option value="{{ $u }}">{{ $u }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="min-w-0">
                                    <label class="lbl" for="edit_company">Perusahaan</label>
                                    <select id="edit_company" x-ref="editCompanySelect" name="company_id" x-model="editData.company_id" :disabled="editData.has_history" class="w-full h-9">
                                        <template x-for="c in allowedCompanies(editData.type)" :key="c.id">
                                            <option :value="String(c.id)"
                                                    :selected="String(c.id) === String(editData.company_id)"
                                                    x-text="c.code + ' — ' + c.name + ' (' + c.type + ')'"></option>
                                        </template>
                                    </select>
                                    <p class="hint" x-show="!editData.has_history" x-text="companyGuide(editData.type)"></p>
                                </div>
                            </div>

                            {{-- FOTO VISUAL PART (HITBOX RINGKAS) & TIPE BOX (OPSIONAL) --}}
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start pt-1 border-t border-slate-100">
                                <div class="min-w-0">
                                    <span class="lbl">
                                        Foto Visual Part <span style="font-weight:400;color:var(--mut)">(Opsional)</span>
                                    </span>
                                    <input id="edit_image" x-ref="editImageInput" type="file" name="image"
                                           accept="image/jpeg,image/png,image/webp"
                                           @change="onEditImageChange($event)"
                                           class="sr-only">
                                    <div class="flex flex-wrap items-center gap-2 min-w-0">
                                        <label for="edit_image" class="btn btn-sm flex-none">
                                            <x-icon name="upload" />
                                            <span>Pilih Foto</span>
                                        </label>
                                        <span class="text-xs text-slate-500 truncate min-w-0 flex-1"
                                              :title="editImageLabel"
                                              x-text="editImageLabel"></span>
                                        <button type="button" x-show="editNewFile" x-cloak @click="cancelNewEditImage()"
                                                class="act-btn flex-none" title="Batal pilih foto" aria-label="Batal pilih foto">
                                            <x-icon name="x" />
                                        </button>
                                        <button type="button" x-show="editData.image_url && !editNewFile && !editRemoveImage" x-cloak
                                                @click="markRemoveEditImage()" class="act-btn danger flex-none"
                                                title="Hapus foto part" aria-label="Hapus foto part">
                                            <x-icon name="trash" />
                                        </button>
                                        <button type="button" x-show="editRemoveImage && !editNewFile" x-cloak
                                                @click="undoRemoveEditImage()" class="act-btn flex-none"
                                                title="Urungkan hapus foto" aria-label="Urungkan hapus foto">
                                            <x-icon name="restore" />
                                        </button>
                                    </div>
                                    <p class="hint">JPG, PNG, atau WebP (maks. 5 MB).</p>
                                </div>

                                <div class="min-w-0">
                                    <label class="lbl" for="edit_box_type">
                                        Tipe Box <span style="font-weight:400;color:var(--mut)">(Opsional)</span>
                                    </label>
                                    <div class="flex items-center gap-1.5">
                                        <select id="edit_box_type" x-ref="editBoxTypeSelect" name="box_type_id" x-model="editData.box_type_id" class="flex-1 min-w-0 h-9">
                                            <option value="">-- Tanpa Tipe Box --</option>
                                            <template x-for="bt in boxTypesList" :key="'ebt-' + bt.id">
                                                <option :value="String(bt.id)"
                                                        :selected="String(bt.id) === String(editData.box_type_id)"
                                                        x-text="bt.name"></option>
                                            </template>
                                        </select>
                                        <button type="button" @click="toggleQuickBox('edit')"
                                                class="btn flex-none px-2.5" style="height: 36px; min-height: 36px;"
                                                title="Tambah Tipe Box baru" aria-label="Tambah Tipe Box baru">
                                            <x-icon name="plus" />
                                        </button>
                                    </div>

                                    <div x-show="quickBoxTarget === 'edit'" x-cloak class="mt-2 flex items-center gap-1.5">
                                        <input type="text" x-ref="quickBoxEditInput" x-model="quickBoxName"
                                               @keydown.enter.prevent="submitQuickBox()"
                                               placeholder="Contoh: BOX BIRU M / PALLET"
                                               maxlength="100"
                                               oninput="this.value = this.value.toUpperCase()"
                                               class="uppercase flex-1 min-w-0 h-8 text-xs px-2">
                                        <button type="button" @click="submitQuickBox()" :disabled="quickBoxSaving" class="btn btn-sm btn-primary flex-none">
                                            <span x-text="quickBoxSaving ? '...' : 'Simpan'"></span>
                                        </button>
                                        <button type="button" @click="closeQuickBox()" class="act-btn flex-none" title="Batal" aria-label="Batal">
                                            <x-icon name="x" />
                                        </button>
                                    </div>
                                    <p x-show="quickBoxTarget === 'edit' && quickBoxError" x-cloak class="text-[11px] font-semibold text-rose-700 mt-1" x-text="quickBoxError"></p>
                                </div>
                            </div>

                            <div x-show="allowsKanban(editData.type)" class="space-y-2 pt-1 border-t border-slate-100">
                                <div class="dlg-k">
                                    <span x-text="allowsPo(editData.type) ? 'Parameter PO & Buffer' : 'Parameter Label & Kanban'"></span>
                                    <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--mut)">(Opsional)</span>
                                </div>
                                <div class="grid grid-cols-1 gap-4 items-end"
                                     :class="allowsPo(editData.type) ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
                                    <div x-show="allowsPo(editData.type)">
                                        <label class="lbl" for="edit_po">Qty PO Sebulan</label>
                                        <input id="edit_po" type="number" step="0.01" min="0" max="99999999.99" name="qty_po" x-model="editData.qty_po"
                                               :disabled="!allowsPo(editData.type)" placeholder="0" class="num w-full h-9">
                                    </div>
                                    <div x-show="allowsPo(editData.type)">
                                        <label class="lbl" for="edit_wd">Working Days (WD)</label>
                                        <input id="edit_wd" type="number" min="0" max="366" name="working_days" x-model="editData.working_days"
                                               :disabled="!allowsPo(editData.type)" placeholder="0" class="num w-full h-9">
                                    </div>
                                    <div>
                                        <label class="lbl" for="edit_kb">Qty per Kanban</label>
                                        <input id="edit_kb" type="number" step="0.01" min="0" max="99999999.99" name="qty_kanban" x-model="editData.qty_kanban"
                                               :disabled="!allowsKanban(editData.type)" placeholder="0" class="num w-full h-9">
                                    </div>
                                </div>
                                <p class="hint" x-show="!allowsPo(editData.type)" x-cloak
                                   x-text="editData.type === 'RM'
                                       ? 'Digunakan untuk tampilan QTY/BOX pada Label Rak.'
                                       : 'Digunakan untuk tampilan QTY/KBN pada Product Label dan QTY/BOX pada Label Rak.'"></p>
                            </div>

                            <div x-show="!allowsPo(editData.type)" x-cloak class="alert alert-info text-xs">
                                <x-icon name="info" />
                                <div>Std Day 1/2/3 untuk tipe <b class="font-bold" x-text="editData.type"></b> dihitung otomatis dari resep BOM.</div>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="editOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">
                            Simpan Perubahan
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- POP-UP MODAL KELOLA MASTER TIPE BOX --}}
        <div x-show="boxModalOpen" x-cloak class="modal-backdrop" @click.self="boxModalOpen = false" @keydown.escape.window="boxModalOpen = false">
            <div class="panel dlg w-full max-w-xl" role="dialog" aria-label="Kelola Master Tipe Box">
                <div class="panel-head">
                    <div class="panel-title">
                        <span>Kelola Tipe Box</span>
                        <span class="count-chip"><span x-text="boxTypesList.length"></span><span>TIPE</span></span>
                    </div>
                    <button type="button" class="act-btn" @click="boxModalOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <div class="dlg-main space-y-4">
                    <form action="{{ route('box_types.store') }}" method="POST" class="flex items-end gap-2">
                        @csrf
                        <div class="flex-1 min-w-0">
                            <label class="lbl" for="new_box_type_name">Tambah Tipe Box Baru</label>
                            <input id="new_box_type_name" type="text" name="name" required maxlength="100"
                                   placeholder="Contoh: BOX BIRU M, PALLET KAYU, TROLLEY GANTUNG"
                                   oninput="this.value = this.value.toUpperCase()"
                                   class="uppercase w-full h-9 text-xs">
                        </div>
                        <button type="submit" class="btn btn-primary flex-none" style="height: 36px; min-height: 36px;">
                            <x-icon name="plus" />
                            <span>Tambah</span>
                        </button>
                    </form>

                    <div class="border border-slate-200 rounded overflow-hidden">
                        <div class="max-h-72 overflow-y-auto divide-y divide-slate-200 bg-white">
                            <template x-for="bt in boxTypesList" :key="'mbt-' + bt.id">
                                <div class="px-3 py-2.5 flex items-center justify-between gap-2 text-xs hover:bg-slate-50">
                                    <template x-if="editingBoxId !== bt.id">
                                        <div class="flex items-center gap-2 min-w-0 flex-1">
                                            <span class="font-semibold text-slate-900 truncate" x-text="bt.name"></span>
                                            <span class="count-chip count-chip-sub flex-none">
                                                <span x-text="bt.items_count"></span><span>ITEM</span>
                                            </span>
                                        </div>
                                    </template>

                                    <template x-if="editingBoxId === bt.id">
                                        <form :action="'{{ url('box-types') }}/' + bt.id" method="POST" class="flex items-center gap-1.5 flex-1 min-w-0">
                                            @csrf
                                            @method('PUT')
                                            <input type="text" name="name" x-model="editingBoxName" required maxlength="100"
                                                   oninput="this.value = this.value.toUpperCase()"
                                                   class="uppercase flex-1 min-w-0 h-8 text-xs px-2">
                                            <button type="submit" class="btn btn-sm btn-primary flex-none">Simpan</button>
                                            <button type="button" @click="editingBoxId = null; editingBoxName = ''" class="act-btn flex-none" title="Batal" aria-label="Batal">
                                                <x-icon name="x" />
                                            </button>
                                        </form>
                                    </template>

                                    <div x-show="editingBoxId !== bt.id" class="inline-flex items-center gap-1 flex-none">
                                        <button type="button" class="act-btn"
                                                @click="editingBoxId = bt.id; editingBoxName = bt.name"
                                                title="Ubah nama Tipe Box" aria-label="Ubah nama Tipe Box">
                                            <x-icon name="edit" />
                                        </button>
                                        <form :action="'{{ url('box-types') }}/' + bt.id" method="POST" class="inline"
                                              @submit.prevent="$dispatch('open-confirm', {
                                                  form: $el,
                                                  title: 'Hapus Tipe Box',
                                                  message: bt.items_count > 0
                                                      ? ('Hapus Tipe Box ' + bt.name + '? Tipe Box pada ' + bt.items_count + ' item aktif akan otomatis dikosongkan (data item dan stok tetap aman).')
                                                      : ('Hapus Tipe Box ' + bt.name + '?')
                                              })">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="act-btn danger" title="Hapus Tipe Box" aria-label="Hapus Tipe Box">
                                                <x-icon name="trash" />
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </template>

                            <div x-show="boxTypesList.length === 0" class="p-6 text-center text-xs text-slate-500">
                                Belum ada Tipe Box terdaftar. Tambahkan tipe box, pallet, atau trolley di atas.
                            </div>
                        </div>
                    </div>
                </div>

                <div class="panel-foot">
                    <button type="button" class="btn" @click="boxModalOpen = false">Tutup</button>
                </div>
            </div>
        </div>

        {{-- DIALOG HAPUS / NONAKTIFKAN MASTER ITEM (dua panel, panel kiri abu) --}}
        <div x-show="delOpen" x-cloak class="modal-backdrop" @click.self="delOpen = false" @keydown.escape.window="delOpen = false">
            <div class="panel dlg w-full max-w-2xl" role="dialog"
                 :aria-label="delData.has_history ? 'Nonaktifkan Master Item' : 'Hapus Permanen Master Item'">
                <div class="panel-head">
                    <h3 class="panel-title" x-text="delData.has_history ? 'Nonaktifkan Master Item' : 'Hapus Permanen Master Item'"></h3>
                    <button type="button" class="act-btn" @click="delOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form :action="'{{ url('items') }}/' + delData.id" method="POST" class="flex flex-col min-h-0 flex-1">
                    @csrf
                    @method('DELETE')
                    <div class="dlg-split">
                        <aside class="dlg-side">
                            <div class="dlg-k">Item yang dipilih</div>
                            <div class="sumc">
                                <div class="num" style="font-weight: 600; color: var(--accent)" x-text="delData.part_no || '–'"></div>
                                <div style="font-weight: 500" x-text="delData.part_name"></div>
                                <div class="flex items-center gap-2" style="margin-top: 2px">
                                    <span class="ty" :class="tyClass(delData.type)" x-text="delData.type"></span>
                                    <span class="hint" style="margin: 0" x-text="delData.uom + ' · ' + delData.company"></span>
                                </div>
                            </div>
                            <div class="dlg-list">
                                <div><span>Stok</span><b class="num" x-text="delData.stock + ' ' + delData.uom"></b></div>
                                <div><span>Riwayat</span><b class="num" x-text="delData.history + ' transaksi'"></b></div>
                                <div><span>Dipakai di BOM</span><b class="num" x-text="delData.bom"></b></div>
                            </div>
                        </aside>

                        <div class="dlg-main">
                            <p style="margin: 0; color: var(--ink2); line-height: 1.5">
                                <template x-if="delData.has_history">
                                    <span x-text="'Item ' + delData.part_name + ' sudah memiliki riwayat transaksi/BOM sehingga akan dipindahkan ke daftar Item Nonaktif.'"></span>
                                </template>
                                <template x-if="!delData.has_history">
                                    <span x-text="'Item ' + delData.part_name + ' belum memiliki riwayat transaksi dan akan dihapus permanen.'"></span>
                                </template>
                            </p>

                            <div class="dlg-k">Akibatnya</div>

                            <ul class="cons" x-show="delData.has_history">
                                <li class="k"><i></i><span>Riwayat transaksi dan BOM tetap tersimpan</span></li>
                                <li class="k"><i></i><span>Bisa diaktifkan kembali dari daftar Item Nonaktif</span></li>
                                <li class="x"><i></i><span>Tidak muncul lagi di scan dan pilihan item</span></li>
                            </ul>
                            <ul class="cons" x-show="!delData.has_history" x-cloak>
                                <li class="x"><i></i><span>Data item dihapus dan tidak bisa dikembalikan</span></li>
                                <li class="k"><i></i><span>Tidak ada riwayat yang ikut hilang</span></li>
                            </ul>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="delOpen = false">Batal</button>
                        <button type="submit" class="btn"
                                :class="delData.has_history ? 'btn-primary' : 'btn-crit'"
                                x-text="delData.has_history ? 'Nonaktifkan' : 'Hapus Permanen'"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <x-material-info-modal />

    <script>
        function masterItemPage(initialCount, companiesList, boxTypesList, openInitially, oldAdd, qrPrintBase, exportBase, boxStoreUrl) {
            const MAX_QTY = 99999999.99;
            const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
            const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

            return {
                q: '',
                fType: '',
                fCompType: '',
                visibleCount: initialCount,
                visibleIds: [],
                selectedIds: [],
                qrPrintBase: qrPrintBase,
                exportBase: exportBase,
                boxStoreUrl: boxStoreUrl,
                companiesList: companiesList || [],
                boxTypesList: boxTypesList || [],

                boxModalOpen: false,
                editingBoxId: null,
                editingBoxName: '',
                quickBoxTarget: '',
                quickBoxName: '',
                quickBoxError: '',
                quickBoxSaving: false,

                addOpen: openInitially,
                addType: (oldAdd && oldAdd.type) ? oldAdd.type : 'FG',
                addCompanyId: (oldAdd && oldAdd.company_id) ? String(oldAdd.company_id) : '',
                addBoxTypeId: (oldAdd && oldAdd.box_type_id) ? String(oldAdd.box_type_id) : '',
                addPartNo: (oldAdd && oldAdd.part_no) ? oldAdd.part_no : '',
                addPartName: (oldAdd && oldAdd.part_name) ? oldAdd.part_name : '',
                addUom: (oldAdd && oldAdd.uom) ? oldAdd.uom : {{ Js::from($defaultUom) }},
                addPo: (oldAdd && oldAdd.qty_po !== undefined) ? oldAdd.qty_po : '',
                addWd: (oldAdd && oldAdd.working_days !== undefined) ? oldAdd.working_days : '',
                addKb: (oldAdd && oldAdd.qty_kanban !== undefined) ? oldAdd.qty_kanban : '',
                addImageName: '',
                addImagePreview: '',
                addObjectUrl: '',
                addError: '',

                editOpen: false,
                editError: '',
                editImageName: '',
                editImagePreview: '',
                editObjectUrl: '',
                editNewFile: false,
                editRemoveImage: false,
                editData: {
                    id: null,
                    part_no: '',
                    part_name: '',
                    image_url: '',
                    box_type_id: '',
                    type: 'FG',
                    uom: 'PCS',
                    company_id: '',
                    qty_po: 0,
                    working_days: 0,
                    qty_kanban: 0,
                    has_history: false
                },
                delOpen: false,
                delData: {
                    id: null,
                    part_no: '',
                    part_name: '',
                    type: '',
                    uom: '',
                    company: '',
                    stock: 0,
                    history: 0,
                    bom: 0,
                    has_history: false
                },

                get editImageLabel() {
                    if (this.editNewFile && this.editImageName) return this.editImageName;
                    if (this.editRemoveImage) return 'Foto akan dihapus';
                    if (this.editData.image_url) return 'Foto tersimpan';
                    return 'Belum dipilih';
                },
                boxTypeNameById(id) {
                    if (!id) return '';
                    const found = this.boxTypesList.find(b => String(b.id) === String(id));
                    return found ? found.name : '';
                },
                openBoxModal() {
                    this.editingBoxId = null;
                    this.editingBoxName = '';
                    this.boxModalOpen = true;
                },
                toggleQuickBox(target) {
                    if (this.quickBoxTarget === target) {
                        this.closeQuickBox();
                        return;
                    }
                    this.quickBoxTarget = target;
                    this.quickBoxName = '';
                    this.quickBoxError = '';
                    this.$nextTick(() => {
                        const refEl = target === 'add' ? this.$refs.quickBoxAddInput : this.$refs.quickBoxEditInput;
                        if (refEl) refEl.focus();
                    });
                },
                closeQuickBox() {
                    this.quickBoxTarget = '';
                    this.quickBoxName = '';
                    this.quickBoxError = '';
                },
                async submitQuickBox() {
                    if (this.quickBoxSaving) return;
                    const name = String(this.quickBoxName || '').trim().toUpperCase();
                    if (!name) {
                        this.quickBoxError = 'Nama Tipe Box wajib diisi.';
                        return;
                    }

                    this.quickBoxSaving = true;
                    this.quickBoxError = '';
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

                    try {
                        const res = await fetch(this.boxStoreUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrf,
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: JSON.stringify({ name })
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok || !data.ok || !data.box_type) {
                            const firstErr = data?.errors?.name?.[0] || data?.message || 'Gagal menambah Tipe Box.';
                            this.quickBoxError = firstErr;
                            return;
                        }

                        const created = data.box_type;
                        const exists = this.boxTypesList.some(b => String(b.id) === String(created.id));
                        if (!exists) {
                            this.boxTypesList = [...this.boxTypesList, created].sort((a, b) =>
                                String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' })
                            );
                            window.dispatchEvent(new CustomEvent('box-types-count', { detail: this.boxTypesList.length }));
                        }

                        const target = this.quickBoxTarget;
                        if (target === 'add') {
                            this.addBoxTypeId = String(created.id);
                            this.syncAddBoxType();
                        } else if (target === 'edit') {
                            this.editData.box_type_id = String(created.id);
                            this.syncEditBoxType();
                        }
                        this.closeQuickBox();
                    } catch (err) {
                        this.quickBoxError = 'Gagal menghubungi server. Periksa koneksi jaringan.';
                    } finally {
                        this.quickBoxSaving = false;
                    }
                },
                syncAddBoxType() {
                    this.$nextTick(() => {
                        if (this.$refs.addBoxTypeSelect) {
                            this.$refs.addBoxTypeSelect.value = String(this.addBoxTypeId || '');
                        }
                    });
                },
                syncEditBoxType() {
                    this.$nextTick(() => {
                        if (this.$refs.editBoxTypeSelect) {
                            this.$refs.editBoxTypeSelect.value = String(this.editData.box_type_id || '');
                        }
                    });
                },
                openAddModal() {
                    this.addOpen = true;
                    this.addError = '';
                    this.closeQuickBox();
                    this.clearAddImage();
                    this.syncAddCompany();
                    this.syncAddBoxType();
                },
                validateImageFile(file) {
                    if (!file) return '';
                    if (file.type && !ALLOWED_IMAGE_TYPES.includes(file.type)) {
                        return 'Format foto part yang didukung hanya JPG, PNG, atau WebP.';
                    }
                    if (file.size > MAX_IMAGE_BYTES) {
                        return 'Ukuran file foto part maksimal 5 MB.';
                    }
                    return '';
                },
                onAddImageChange(e) {
                    const file = e.target.files && e.target.files[0] ? e.target.files[0] : null;
                    this.addError = '';
                    if (this.addObjectUrl) {
                        URL.revokeObjectURL(this.addObjectUrl);
                        this.addObjectUrl = '';
                    }
                    if (!file) {
                        this.addImageName = '';
                        this.addImagePreview = '';
                        return;
                    }
                    const err = this.validateImageFile(file);
                    if (err) {
                        this.addError = err;
                        this.addImageName = '';
                        this.addImagePreview = '';
                        e.target.value = '';
                        return;
                    }
                    this.addImageName = file.name || 'Foto dipilih';
                    this.addObjectUrl = URL.createObjectURL(file);
                    this.addImagePreview = this.addObjectUrl;
                },
                clearAddImage() {
                    if (this.addObjectUrl) {
                        URL.revokeObjectURL(this.addObjectUrl);
                        this.addObjectUrl = '';
                    }
                    this.addImageName = '';
                    this.addImagePreview = '';
                    if (this.$refs.addImageInput) {
                        this.$refs.addImageInput.value = '';
                    }
                },
                onEditImageChange(e) {
                    const file = e.target.files && e.target.files[0] ? e.target.files[0] : null;
                    this.editError = '';
                    if (this.editObjectUrl) {
                        URL.revokeObjectURL(this.editObjectUrl);
                        this.editObjectUrl = '';
                    }
                    if (!file) {
                        this.editNewFile = false;
                        this.editImageName = '';
                        this.editImagePreview = this.editRemoveImage ? '' : (this.editData.image_url || '');
                        return;
                    }
                    const err = this.validateImageFile(file);
                    if (err) {
                        this.editError = err;
                        this.editNewFile = false;
                        this.editImageName = '';
                        this.editImagePreview = this.editRemoveImage ? '' : (this.editData.image_url || '');
                        e.target.value = '';
                        return;
                    }
                    this.editRemoveImage = false;
                    this.editNewFile = true;
                    this.editImageName = file.name || 'Foto baru';
                    this.editObjectUrl = URL.createObjectURL(file);
                    this.editImagePreview = this.editObjectUrl;
                },
                cancelNewEditImage() {
                    if (this.editObjectUrl) {
                        URL.revokeObjectURL(this.editObjectUrl);
                        this.editObjectUrl = '';
                    }
                    this.editNewFile = false;
                    this.editImageName = '';
                    this.editImagePreview = this.editRemoveImage ? '' : (this.editData.image_url || '');
                    if (this.$refs.editImageInput) {
                        this.$refs.editImageInput.value = '';
                    }
                },
                markRemoveEditImage() {
                    this.cancelNewEditImage();
                    this.editRemoveImage = true;
                    this.editImagePreview = '';
                },
                undoRemoveEditImage() {
                    this.editRemoveImage = false;
                    this.editImagePreview = this.editData.image_url || '';
                },
                exportData() {
                    const params = new URLSearchParams();
                    if (this.q.trim()) params.set('q', this.q.trim());
                    if (this.fType) params.set('type', this.fType);
                    if (this.fCompType) params.set('company_type', this.fCompType);
                    const qs = params.toString();
                    window.location.href = qs ? `${this.exportBase}?${qs}` : this.exportBase;
                },
                isSelected(id) {
                    return this.selectedIds.includes(Number(id));
                },
                toggleSelect(id) {
                    const num = Number(id);
                    if (this.selectedIds.includes(num)) {
                        this.selectedIds = this.selectedIds.filter(x => x !== num);
                    } else {
                        this.selectedIds = [...this.selectedIds, num];
                    }
                },
                get allVisibleSelected() {
                    return this.visibleIds.length > 0
                        && this.visibleIds.every(id => this.selectedIds.includes(id));
                },
                toggleSelectAllVisible() {
                    if (this.allVisibleSelected) {
                        const visSet = new Set(this.visibleIds);
                        this.selectedIds = this.selectedIds.filter(id => !visSet.has(id));
                    } else {
                        const merged = new Set([...this.selectedIds, ...this.visibleIds]);
                        this.selectedIds = Array.from(merged);
                    }
                },
                clearSelection() {
                    this.selectedIds = [];
                },
                openQrPrint(mode = 'smart') {
                    if (mode === 'selected' || (mode === 'smart' && this.selectedIds.length > 0)) {
                        if (this.selectedIds.length === 0) return;
                        window.open(`${this.qrPrintBase}?ids=${this.selectedIds.join(',')}`, '_blank', 'noopener,noreferrer');
                        return;
                    }

                    const hasFilter = Boolean(this.q || this.fType || this.fCompType);
                    if (hasFilter) {
                        if (this.visibleIds.length === 0) return;
                        window.open(`${this.qrPrintBase}?ids=${this.visibleIds.join(',')}`, '_blank', 'noopener,noreferrer');
                        return;
                    }

                    window.open(`${this.qrPrintBase}?all=1`, '_blank', 'noopener,noreferrer');
                },

                tyClass(t) {
                    return 'ty-' + (t === 'FG/KOMPONEN' ? 'FGK' : t);
                },
                stdPreview(po, wd, kb = 0) {
                    const p = parseFloat(po) || 0;
                    const w = parseInt(wd, 10) || 0;
                    const k = parseFloat(kb) || 0;
                    if (w <= 0 || p <= 0) return ['0', '0', '0'];
                    const poWd = Math.round((p / w) * 100) / 100;
                    const s1 = k > 0
                        ? Math.ceil(Math.round((poWd / k) * 1e6) / 1e6) * k
                        : Math.ceil(Math.round(poWd * 1e6) / 1e6);
                    return [s1, s1 * 2, s1 * 3].map(v => (Math.round(v * 100) / 100).toLocaleString('id-ID'));
                },
                allowsPo(t) {
                    return ['FG', 'FG/KOMPONEN', 'TRANSIT'].includes(t);
                },
                allowsKanban(t) {
                    return ['FG', 'FG/KOMPONEN', 'TRANSIT', 'KOMPONEN', 'RM'].includes(t);
                },
                allowedCompanies(itemType) {
                    const map = {
                        'RM': ['SUPPLIER'],
                        'KOMPONEN': ['SUPPLIER', 'INTERNAL'],
                        'FG/KOMPONEN': ['INTERNAL'],
                        'TRANSIT': ['SUPPLIER'],
                        'FG': ['CUSTOMER']
                    };
                    const allowed = map[itemType] || ['SUPPLIER', 'INTERNAL', 'CUSTOMER'];
                    return this.companiesList.filter(c => allowed.includes(c.type));
                },
                companyGuide(itemType) {
                    const guides = {
                        'RM': 'Supplier pemasok bahan baku (RM).',
                        'KOMPONEN': 'SUPPLIER (beli vendor) atau INTERNAL (produksi sendiri).',
                        'FG/KOMPONEN': 'Perusahaan INTERNAL.',
                        'TRANSIT': 'Supplier asal barang Transit.',
                        'FG': 'Customer tujuan pengiriman FG.'
                    };
                    return guides[itemType] || '';
                },
                syncAddCompany() {
                    const list = this.allowedCompanies(this.addType);
                    if (list.length > 0 && !list.some(c => String(c.id) === String(this.addCompanyId))) {
                        this.addCompanyId = String(list[0].id);
                    } else if (list.length === 0) {
                        this.addCompanyId = '';
                    } else {
                        this.addCompanyId = String(this.addCompanyId);
                    }
                    this.$nextTick(() => {
                        if (this.$refs.addCompanySelect) {
                            this.$refs.addCompanySelect.value = String(this.addCompanyId || '');
                        }
                    });
                },
                syncEditCompany() {
                    if (this.editData.has_history) return;
                    const list = this.allowedCompanies(this.editData.type);
                    if (list.length > 0 && !list.some(c => String(c.id) === String(this.editData.company_id))) {
                        this.editData.company_id = String(list[0].id);
                    } else if (list.length === 0) {
                        this.editData.company_id = '';
                    } else {
                        this.editData.company_id = String(this.editData.company_id);
                    }
                    this.$nextTick(() => {
                        if (this.$refs.editCompanySelect) {
                            this.$refs.editCompanySelect.value = String(this.editData.company_id || '');
                        }
                    });
                },
                validateKanbanParam(kb) {
                    if (kb !== '' && kb !== null && (isNaN(Number(kb)) || Number(kb) < 0)) {
                        return 'Qty per Kanban tidak boleh minus.';
                    }
                    if (kb !== '' && kb !== null && Number(kb) > MAX_QTY) {
                        return 'Qty per Kanban melebihi batas maksimal 99.999.999,99.';
                    }
                    return '';
                },
                validatePoParams(po, wd, kb) {
                    if (po !== '' && po !== null && (isNaN(Number(po)) || Number(po) < 0)) {
                        return 'Qty PO Sebulan tidak boleh minus.';
                    }
                    if (po !== '' && po !== null && Number(po) > MAX_QTY) {
                        return 'Qty PO Sebulan melebihi batas maksimal 99.999.999,99.';
                    }
                    if (wd !== '' && wd !== null && (isNaN(Number(wd)) || Number(wd) < 0 || !Number.isInteger(Number(wd)))) {
                        return 'Working Days (WD) wajib bilangan bulat minimal 0.';
                    }
                    if (wd !== '' && wd !== null && Number(wd) > 366) {
                        return 'Working Days (WD) maksimal 366 hari.';
                    }
                    return this.validateKanbanParam(kb);
                },
                submitAdd(formEl) {
                    this.addError = '';
                    if (this.addType !== 'RM' && !(this.addPartNo || '').trim()) {
                        this.addError = 'Part No wajib diisi untuk tipe item ' + this.addType + '.';
                        return;
                    }
                    if (!(this.addPartName || '').trim()) {
                        this.addError = 'Part Name wajib diisi.';
                        return;
                    }
                    if (!this.addType) {
                        this.addError = 'Tipe Item wajib dipilih.';
                        return;
                    }
                    if (!this.addUom) {
                        this.addError = 'Satuan (UOM) wajib dipilih.';
                        return;
                    }
                    const allowed = this.allowedCompanies(this.addType);
                    if (!this.addCompanyId || !allowed.some(c => String(c.id) === String(this.addCompanyId))) {
                        this.addError = 'Perusahaan wajib dipilih dan sesuai dengan tipe item ' + this.addType + '.';
                        return;
                    }
                    if (this.allowsPo(this.addType)) {
                        const poErr = this.validatePoParams(this.addPo, this.addWd, this.addKb);
                        if (poErr) {
                            this.addError = poErr;
                            return;
                        }
                    } else if (this.allowsKanban(this.addType)) {
                        const kbErr = this.validateKanbanParam(this.addKb);
                        if (kbErr) {
                            this.addError = kbErr;
                            return;
                        }
                    }
                    if (this.$refs.addCompanySelect) {
                        this.$refs.addCompanySelect.value = String(this.addCompanyId);
                    }
                    if (this.$refs.addBoxTypeSelect) {
                        this.$refs.addBoxTypeSelect.value = String(this.addBoxTypeId || '');
                    }
                    formEl.submit();
                },
                submitEdit(formEl) {
                    this.editError = '';
                    if (this.editData.has_history) {
                        if (this.allowsPo(this.editData.type)) {
                            const poErr = this.validatePoParams(this.editData.qty_po, this.editData.working_days, this.editData.qty_kanban);
                            if (poErr) {
                                this.editError = poErr;
                                return;
                            }
                        } else if (this.allowsKanban(this.editData.type)) {
                            const kbErr = this.validateKanbanParam(this.editData.qty_kanban);
                            if (kbErr) {
                                this.editError = kbErr;
                                return;
                            }
                        }
                        if (this.$refs.editBoxTypeSelect) {
                            this.$refs.editBoxTypeSelect.value = String(this.editData.box_type_id || '');
                        }
                        formEl.submit();
                        return;
                    }

                    if (this.editData.type !== 'RM' && !(this.editData.part_no || '').trim()) {
                        this.editError = 'Part No wajib diisi untuk tipe item ' + this.editData.type + '.';
                        return;
                    }
                    if (!(this.editData.part_name || '').trim()) {
                        this.editError = 'Part Name wajib diisi.';
                        return;
                    }
                    if (!this.editData.type) {
                        this.editError = 'Tipe Item wajib dipilih.';
                        return;
                    }
                    if (!this.editData.uom) {
                        this.editError = 'Satuan (UOM) wajib dipilih.';
                        return;
                    }
                    const allowed = this.allowedCompanies(this.editData.type);
                    if (!this.editData.company_id || !allowed.some(c => String(c.id) === String(this.editData.company_id))) {
                        this.editError = 'Perusahaan wajib dipilih dan sesuai dengan tipe item ' + this.editData.type + '.';
                        return;
                    }
                    if (this.allowsPo(this.editData.type)) {
                        const poErr = this.validatePoParams(this.editData.qty_po, this.editData.working_days, this.editData.qty_kanban);
                        if (poErr) {
                            this.editError = poErr;
                            return;
                        }
                    } else if (this.allowsKanban(this.editData.type)) {
                        const kbErr = this.validateKanbanParam(this.editData.qty_kanban);
                        if (kbErr) {
                            this.editError = kbErr;
                            return;
                        }
                    }
                    if (this.$refs.editCompanySelect) {
                        this.$refs.editCompanySelect.value = String(this.editData.company_id);
                    }
                    if (this.$refs.editBoxTypeSelect) {
                        this.$refs.editBoxTypeSelect.value = String(this.editData.box_type_id || '');
                    }
                    formEl.submit();
                },
                openEdit(payload) {
                    if (this.editObjectUrl) {
                        URL.revokeObjectURL(this.editObjectUrl);
                        this.editObjectUrl = '';
                    }
                    this.closeQuickBox();
                    this.editData = Object.assign({}, payload, {
                        image_url: payload.image_url || '',
                        box_type_id: payload.box_type_id !== null && payload.box_type_id !== undefined ? String(payload.box_type_id) : '',
                        company_id: payload.company_id !== null && payload.company_id !== undefined ? String(payload.company_id) : ''
                    });
                    this.editImageName = '';
                    this.editImagePreview = this.editData.image_url;
                    this.editNewFile = false;
                    this.editRemoveImage = false;
                    this.editError = '';
                    this.editOpen = true;
                    this.$nextTick(() => {
                        if (this.$refs.editImageInput) {
                            this.$refs.editImageInput.value = '';
                        }
                        if (this.$refs.editCompanySelect) {
                            this.$refs.editCompanySelect.value = String(this.editData.company_id || '');
                        }
                        if (this.$refs.editBoxTypeSelect) {
                            this.$refs.editBoxTypeSelect.value = String(this.editData.box_type_id || '');
                        }
                    });
                },
                openDelete(d) {
                    this.delData = Object.assign({}, d);
                    this.delOpen = true;
                },
                matchRow(el) {
                    const s = (el.dataset.search || '').toLowerCase();
                    const t = el.dataset.type || '';
                    const ct = el.dataset.comptype || '';
                    if (this.q && !s.includes(this.q.toLowerCase())) return false;
                    if (this.fType && t !== this.fType) return false;
                    if (this.fCompType && ct !== this.fCompType) return false;
                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        let c = 0;
                        const vis = [];
                        const allIds = new Set();
                        root.querySelectorAll('tbody tr[data-item-row]').forEach(tr => {
                            const rowId = Number(tr.dataset.itemId || 0);
                            if (rowId > 0) allIds.add(rowId);
                            if (this.matchRow(tr)) {
                                c++;
                                const noCell = tr.querySelector('[data-col-no]');
                                if (noCell) noCell.textContent = c;
                                if (rowId > 0) vis.push(rowId);
                            }
                        });
                        this.visibleCount = c;
                        this.visibleIds = vis;
                        if (this.selectedIds.length > 0) {
                            this.selectedIds = this.selectedIds.filter(id => allIds.has(id));
                        }
                    });
                }
            };
        }
    </script>
</x-app-layout>