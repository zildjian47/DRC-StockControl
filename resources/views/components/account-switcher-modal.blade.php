@props(['linkedAccounts' => null])
@php
    $currentUser   = Auth::user();
    $accounts      = $linkedAccounts instanceof \Illuminate\Support\Collection
        ? $linkedAccounts
        : collect($currentUser ? [$currentUser] : []);
    $otherAccounts = $currentUser
        ? $accounts->reject(fn ($a) => (int) $a->id === (int) $currentUser->id)->values()
        : collect();

    $addBag      = $errors->getBag('addAccount');
    $hasAddError = $addBag->any();
    $initMode    = $hasAddError ? 'add' : 'list';

    $rolePillClass = static function ($acc): string {
        return match ($acc->role) {
            \App\Models\User::ROLE_PPIC           => 'pill-info',
            \App\Models\User::ROLE_STAFF_MATERIAL => 'pill-warn',
            \App\Models\User::ROLE_STAFF_QC       => 'pill-neu',
            default                               => 'pill-good',
        };
    };

    $initialsFor = static function (string $name): string {
        $words = preg_split('/\s+/', trim($name));
        return count($words) >= 2
            ? strtoupper(substr($words[0], 0, 1) . substr($words[1], 0, 1))
            : strtoupper(substr($name, 0, 2));
    };
@endphp

@if ($currentUser)
<div x-data="{
        open: {{ $hasAddError ? 'true' : 'false' }},
        mode: {{ Js::from($initMode) }},
        showPass: false,
        openModal(detail) {
            this.mode = (detail && detail.mode === 'add') ? 'add' : 'list';
            this.open = true;
            if (this.mode === 'add') {
                this.$nextTick(() => {
                    if (this.$refs.loginInput) this.$refs.loginInput.focus();
                });
            }
        }
     }"
     @open-account-switcher.window="openModal($event.detail)"
     @keydown.escape.window="open = false"
     @click.self="open = false"
     x-show="open"
     x-cloak
     class="modal-backdrop"
     style="z-index: 80;">

    <div class="panel dlg w-full max-w-md" role="dialog" aria-label="Ganti atau Tautkan Akun">
        <div class="panel-head">
            <h3 class="panel-title">
                <x-icon name="switch" />
                <span x-text="mode === 'add' ? 'Tautkan Akun Lain' : 'Ganti Akun'"></span>
            </h3>
            <button type="button" class="act-btn" @click="open = false" aria-label="Tutup" title="Tutup">
                <x-icon name="x" />
            </button>
        </div>

        <div class="panel-body space-y-3.5 overflow-y-auto">
            {{-- MODE 1: DAFTAR AKUN TERTAUT --}}
            <div x-show="mode === 'list'" class="space-y-3">
                <div class="space-y-2">
                    <div class="dlg-k">Akun Aktif Saat Ini</div>
                    <div class="p-2.5 rounded border border-[#C5D9EE] bg-[#F5F9FE] flex items-center justify-between gap-2.5">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="avatar">{{ $initialsFor($currentUser->name) }}</span>
                            <div class="min-w-0 leading-tight">
                                <div class="text-xs font-semibold text-slate-900 truncate">{{ $currentUser->name }}</div>
                                <div class="text-[11px] text-slate-600 truncate mt-0.5 num">
                                    {{ $currentUser->username ? '@' . $currentUser->username : $currentUser->email }}
                                </div>
                            </div>
                        </div>
                        <div class="flex flex-col items-end gap-1 flex-none">
                            <span class="pill {{ $rolePillClass($currentUser) }}">{{ strtoupper($currentUser->role_label) }}</span>
                            <span class="text-[10px] font-semibold text-emerald-700 uppercase">AKTIF</span>
                        </div>
                    </div>
                </div>

                @if ($otherAccounts->isNotEmpty())
                    <div class="space-y-2">
                        <div class="dlg-k">Akun Tertaut Lainnya</div>
                        <div class="space-y-1.5">
                            @foreach ($otherAccounts as $acc)
                                <div class="p-2 rounded border border-slate-200 bg-white flex items-center justify-between gap-2">
                                    <form method="POST" action="{{ route('accounts.switch', $acc->id) }}" class="flex-1 min-w-0">
                                        @csrf
                                        <button type="submit"
                                                class="w-full flex items-center gap-2.5 text-left rounded p-1 hover:bg-slate-50 transition-colors">
                                            <span class="avatar">{{ $initialsFor($acc->name) }}</span>
                                            <span class="min-w-0 flex-1 leading-tight">
                                                <span class="block text-xs font-semibold text-slate-900 truncate">{{ $acc->name }}</span>
                                                <span class="flex items-center gap-1.5 flex-wrap mt-0.5">
                                                    <span class="text-[11px] text-slate-500 truncate num">
                                                        {{ $acc->username ? '@' . $acc->username : $acc->email }}
                                                    </span>
                                                    <span class="pill {{ $rolePillClass($acc) }}">{{ strtoupper($acc->role_label) }}</span>
                                                </span>
                                            </span>
                                        </button>
                                    </form>

                                    <form method="POST" action="{{ route('accounts.remove', $acc->id) }}" class="flex-none">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit"
                                                class="act-btn danger"
                                                title="Lepaskan akun dari perangkat ini"
                                                aria-label="Lepaskan akun {{ $acc->name }}">
                                            <x-icon name="x" />
                                        </button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @else
                    <div class="p-3 rounded border border-dashed border-slate-300 bg-slate-50 text-xs text-slate-600">
                        Belum ada akun lain yang ditautkan di perangkat ini. Tautkan akun divisi lain untuk berpindah cepat tanpa keluar.
                    </div>
                @endif

                <button type="button"
                        @click="mode = 'add'; $nextTick(() => { if ($refs.loginInput) $refs.loginInput.focus(); })"
                        class="btn btn-primary w-full">
                    <x-icon name="user-plus" />
                    <span>Tautkan Akun Lain</span>
                </button>
            </div>

            {{-- MODE 2: FORM VERIFIKASI TAMBAH AKUN --}}
            <form x-show="mode === 'add'"
                  method="POST"
                  action="{{ route('accounts.add') }}"
                  class="space-y-3.5"
                  autocomplete="off">
                @csrf

                @if ($hasAddError)
                    <div class="alert alert-crit text-xs" role="alert">
                        <x-icon name="alert" />
                        <span>{{ $addBag->first() }}</span>
                    </div>
                @endif

                <div>
                    <label for="switch_add_login" class="lbl">Username atau Email</label>
                    <input id="switch_add_login"
                           x-ref="loginInput"
                           type="text"
                           name="login"
                           value="{{ old('login') }}"
                           placeholder="Contoh: budi.fg"
                           class="w-full h-9 text-xs"
                           required>
                    <p class="hint">Gunakan Username bila alamat email dipakai lebih dari satu akun.</p>
                </div>

                <div>
                    <label for="switch_add_password" class="lbl">Password</label>
                    <div class="relative">
                        <input id="switch_add_password"
                               :type="showPass ? 'text' : 'password'"
                               name="password"
                               class="w-full h-9 text-xs pr-10"
                               required
                               autocomplete="current-password">
                        <button type="button"
                                @click="showPass = !showPass"
                                class="absolute inset-y-0 right-0 w-9 grid place-items-center"
                                style="color:var(--mut)"
                                aria-label="Tampilkan atau sembunyikan password">
                            <x-icon x-show="!showPass" name="eye" />
                            <x-icon x-show="showPass" x-cloak name="eye-off" />
                        </button>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 pt-1">
                    <button type="button" class="btn" @click="mode = 'list'">Kembali</button>
                    <button type="submit" class="btn btn-primary">Tautkan &amp; Beralih</button>
                </div>
            </form>
        </div>

        <div class="panel-foot justify-between items-center flex-wrap gap-2" x-show="mode === 'list'">
            @if ($otherAccounts->isNotEmpty())
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <input type="hidden" name="scope" value="single">
                    <button type="submit" class="btn btn-sm">
                        <x-icon name="logout" />
                        <span>Keluar Akun Ini</span>
                    </button>
                </form>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <input type="hidden" name="scope" value="all">
                    <button type="submit" class="btn btn-sm btn-danger">
                        <span>Keluar Semua</span>
                    </button>
                </form>
            @else
                <form method="POST" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <input type="hidden" name="scope" value="all">
                    <button type="submit" class="btn btn-sm btn-danger w-full">
                        <x-icon name="logout" />
                        <span>Keluar</span>
                    </button>
                </form>
            @endif
        </div>
    </div>
</div>
@endif