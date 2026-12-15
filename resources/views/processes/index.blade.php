<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Manufacture Process"
                       subtitle="Master tahapan proses manufaktur dan kode huruf Nomor Lot.">
            <x-slot name="actions">
                <button type="button" class="btn btn-primary" @click="$dispatch('open-add-process')">
                    <x-icon name="plus" />
                    <span>Input Proses</span>
                </button>
            </x-slot>
        </x-page-header>
    </x-slot>

    <x-flash />

    @php
        $processesJs = $processes->map(fn ($p) => [
            'id'        => $p->id,
            'name'      => strtoupper(trim((string) $p->process_name)),
            'code'      => strtoupper(trim((string) ($p->process_code ?? ''))),
            'lot_count' => (int) ($p->lot_tracers_count ?? 0),
        ])->values();

        $reopenAdd  = ($errors->any() || session('error')) && old('_modal') === 'add';
        $oldAddName = $reopenAdd ? strtoupper((string) old('process_name', '')) : '';
        $oldAddCode = $reopenAdd ? strtoupper((string) old('process_code', '')) : '';
    @endphp

    <div class="panel"
         x-data="processPage({{ $processes->count() }}, {{ Js::from($processesJs) }}, {{ $reopenAdd ? 'true' : 'false' }}, {{ Js::from($oldAddName) }}, {{ Js::from($oldAddCode) }})"
         @open-add-process.window="addOpen = true; addError = ''"
         x-init="recalc()"
         @table-refreshed.window="recalc()">

        <div class="panel-head">
            <div class="panel-title">
                <span>Daftar Proses Manufaktur</span>
                <span class="count-chip"><span x-text="visibleCount"></span><span>PROSES</span></span>
            </div>

            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <input type="text" x-model="q" @input="recalc()"
                       placeholder="Cari Nama / Kode Proses..."
                       class="h-8 text-xs px-2.5 w-full sm:w-48">

                <button type="button" x-show="q" x-cloak
                        @click="q=''; recalc()" class="btn btn-sm">
                    Reset
                </button>
            </div>
        </div>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="w-[8%] text-center">No</th>
                        <th class="w-[14%] text-center">Kode Lot</th>
                        <th class="w-[62%] text-left">Nama Proses Manufaktur</th>
                        <th class="w-[16%] text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($processes as $idx => $proc)
                        <tr data-proc-row
                            data-search="{{ strtolower(($proc->process_code ?? '') . ' ' . $proc->process_name) }}"
                            x-show="matchRow($el)">
                            <td class="text-center num font-semibold text-slate-500" data-col-no>{{ $idx + 1 }}</td>
                            <td class="text-center">
                                @if(!empty($proc->process_code))
                                    <span class="pill pill-info num font-bold">{{ $proc->process_code }}</span>
                                @else
                                    <span class="pill pill-crit">BELUM DIISI</span>
                                @endif
                            </td>
                            <td class="text-left font-bold text-slate-900">{{ $proc->process_name }}</td>
                            <td class="text-center">
                                <div class="inline-flex items-center justify-center gap-1">
                                    <button type="button" class="act-btn" title="Edit Proses"
                                            @click="openEditModal({{ $proc->id }}, {{ Js::from($proc->process_name) }}, {{ Js::from($proc->process_code ?? '') }}, {{ (int) ($proc->lot_tracers_count ?? 0) }})">
                                        <x-icon name="edit" />
                                    </button>
                                    <form action="{{ route('processes.destroy', $proc->id) }}" method="POST" class="inline"
                                          @submit.prevent="$dispatch('open-confirm', { form: $el, title: 'Hapus Proses Manufaktur', message: {{ Js::from('Hapus proses ' . $proc->process_name . '?') }} })">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="act-btn danger" title="Hapus Proses">
                                            <x-icon name="trash" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4"><div class="empty">Belum ada data proses manufaktur.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- POP-UP MODAL INPUT PROSES (dua panel, panel kiri abu) --}}
        <div x-show="addOpen" x-cloak class="modal-backdrop" @click.self="addOpen = false" @keydown.escape.window="addOpen = false">
            <div class="panel dlg w-full max-w-2xl" role="dialog" aria-label="Input Proses Manufaktur">
                <div class="panel-head">
                    <h3 class="panel-title">Input Proses Manufaktur</h3>
                    <button type="button" class="act-btn" @click="addOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form action="{{ route('processes.store') }}" method="POST" novalidate
                      @submit.prevent="submitAdd($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    <input type="hidden" name="_modal" value="add">
                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Proses terdaftar ({{ $processes->count() }})</div>
                            <div class="plist">
                                @foreach($processes as $p)
                                    <span>{{ ($p->process_code ?: '?') . ' · ' . $p->process_name }}</span>
                                @endforeach
                                <span class="new" x-show="addName || addCode" x-cloak x-text="(addCode || '?') + ' · ' + (addName || '...')"></span>
                            </div>
                            <p class="hint" style="margin: 0">Nama proses dan kode 1 huruf harus unik.</p>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="addError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="addError"></span>
                            </div>

                            <div>
                                <label class="lbl" for="add_proc_name">Nama Proses</label>
                                <input id="add_proc_name" type="text" name="process_name" x-model="addName" required
                                       placeholder="Contoh: STAMPING"
                                       oninput="this.value = this.value.toUpperCase()"
                                       class="uppercase w-full h-9 font-semibold">
                            </div>

                            <div>
                                <label class="lbl" for="add_proc_code">Kode Lot (1 Huruf A–Z)</label>
                                <input id="add_proc_code" type="text" name="process_code" x-model="addCode" required
                                       maxlength="1" placeholder="Contoh: S"
                                       @input="addCode = addCode.replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 1)"
                                       class="num uppercase w-24 h-9 text-center font-bold tracking-wider">
                                <p class="hint">Karakter ke-4 Nomor Lot (contoh: <b>26A<span class="text-accent" x-text="addCode || 'S'"></span>0001</b>).</p>
                            </div>
                        </div>
                    </div>

                    <div class="panel-foot">
                        <button type="button" class="btn" @click="addOpen = false">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Proses</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- POP-UP MODAL EDIT PROSES (dua panel, panel kiri abu) --}}
        <div x-show="editOpen" x-cloak class="modal-backdrop" @click.self="editOpen = false" @keydown.escape.window="editOpen = false">
            <div class="panel dlg w-full max-w-2xl" role="dialog" aria-label="Edit Proses Manufaktur">
                <div class="panel-head">
                    <h3 class="panel-title">Edit Proses Manufaktur</h3>
                    <button type="button" class="act-btn" @click="editOpen = false" aria-label="Tutup">
                        <x-icon name="x" />
                    </button>
                </div>

                <form :action="'{{ url('processes') }}/' + editId" method="POST" novalidate
                      @submit.prevent="submitEdit($el)"
                      class="flex flex-col min-h-0 flex-1">
                    @csrf
                    @method('PUT')
                    <template x-if="editHasLot">
                        <input type="hidden" name="process_code" :value="editCode">
                    </template>

                    <div class="dlg-split">
                        <aside class="dlg-side hide-sm">
                            <div class="dlg-k">Proses terdaftar ({{ $processes->count() }})</div>
                            <div class="plist">
                                @foreach($processes as $p)
                                    <span x-show="editId !== {{ $p->id }}">{{ ($p->process_code ?: '?') . ' · ' . $p->process_name }}</span>
                                @endforeach
                                <span class="new" x-show="editName || editCode" x-cloak x-text="(editCode || '?') + ' · ' + (editName || '...')"></span>
                            </div>
                            <p class="hint" style="margin: 0">Nama proses dan kode 1 huruf harus unik.</p>
                        </aside>

                        <div class="dlg-main">
                            <div x-show="editError" x-cloak class="alert alert-crit text-xs" role="alert">
                                <x-icon name="alert" />
                                <span x-text="editError"></span>
                            </div>

                            <div>
                                <label class="lbl" for="edit_proc_name">Nama Proses</label>
                                <input id="edit_proc_name" type="text" name="process_name" x-model="editName" required
                                       oninput="this.value = this.value.toUpperCase()"
                                       class="uppercase w-full h-9 font-semibold">
                            </div>

                            <div>
                                <label class="lbl" for="edit_proc_code">Kode Lot (1 Huruf A–Z)</label>
                                <input id="edit_proc_code" type="text" name="process_code" x-model="editCode" required
                                       :disabled="editHasLot"
                                       maxlength="1" placeholder="Contoh: S"
                                       @input="editCode = editCode.replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 1)"
                                       class="num uppercase w-24 h-9 text-center font-bold tracking-wider">
                                <p class="hint" x-show="!editHasLot">Karakter ke-4 Nomor Lot (contoh: <b>26A<span class="text-accent" x-text="editCode || 'S'"></span>0001</b>).</p>
                                <p class="hint text-amber-700" x-show="editHasLot" x-cloak>Kode proses terkunci karena sudah digunakan pada riwayat Lot Tracer.</p>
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
        function processPage(initialCount, existingProcesses, openInitially, oldAddName, oldAddCode) {
            return {
                q: '',
                existingProcesses: existingProcesses || [],
                addOpen: openInitially,
                addName: oldAddName || '',
                addCode: oldAddCode || '',
                addError: '',
                editOpen: false,
                editId: null,
                editName: '',
                editCode: '',
                editHasLot: false,
                editError: '',
                visibleCount: initialCount,
                openEditModal(id, name, code, lotCount = 0) {
                    this.editId = id;
                    this.editName = name;
                    this.editCode = (code || '').toUpperCase();
                    this.editHasLot = Number(lotCount || 0) > 0;
                    this.editError = '';
                    this.editOpen = true;
                },
                submitAdd(formEl) {
                    this.addError = '';
                    const name = (this.addName || '').trim().toUpperCase();
                    const code = (this.addCode || '').trim().toUpperCase();
                    if (!name) {
                        this.addError = 'Nama proses wajib diisi.';
                        return;
                    }
                    if (!/^[A-Z]$/.test(code)) {
                        this.addError = 'Kode proses wajib tepat 1 huruf kapital (A–Z).';
                        return;
                    }
                    if (this.existingProcesses.some(p => p.name === name)) {
                        this.addError = 'Nama proses ' + name + ' sudah terdaftar.';
                        return;
                    }
                    if (this.existingProcesses.some(p => p.code === code)) {
                        this.addError = 'Kode proses ' + code + ' sudah digunakan oleh proses lain.';
                        return;
                    }
                    formEl.submit();
                },
                submitEdit(formEl) {
                    this.editError = '';
                    const name = (this.editName || '').trim().toUpperCase();
                    const code = (this.editCode || '').trim().toUpperCase();
                    if (!name) {
                        this.editError = 'Nama proses wajib diisi.';
                        return;
                    }
                    if (!/^[A-Z]$/.test(code)) {
                        this.editError = 'Kode proses wajib tepat 1 huruf kapital (A–Z).';
                        return;
                    }
                    if (this.existingProcesses.some(p => String(p.id) !== String(this.editId) && p.name === name)) {
                        this.editError = 'Nama proses ' + name + ' sudah terdaftar.';
                        return;
                    }
                    if (this.existingProcesses.some(p => String(p.id) !== String(this.editId) && p.code === code)) {
                        this.editError = 'Kode proses ' + code + ' sudah digunakan oleh proses lain.';
                        return;
                    }
                    formEl.submit();
                },
                matchRow(el) {
                    const s = (el.dataset.search || '').toLowerCase();
                    if (this.q && !s.includes(this.q.toLowerCase())) return false;
                    return true;
                },
                recalc() {
                    const root = this.$root;
                    this.$nextTick(() => {
                        let c = 0;
                        root.querySelectorAll('tbody tr[data-proc-row]').forEach(tr => {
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