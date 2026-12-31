@php
    $words = preg_split('/\s+/', trim((string) $user->name));
    $initials = count($words) >= 2
        ? strtoupper(substr($words[0], 0, 1) . substr($words[1], 0, 1))
        : strtoupper(substr((string) $user->name, 0, 2));

    $linkedList    = isset($linkedAccounts) && $linkedAccounts instanceof \Illuminate\Support\Collection
        ? $linkedAccounts
        : collect([$user]);
    $otherAccounts = $linkedList->reject(fn ($a) => (int) $a->id === (int) $user->id)->values();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Portal Scanner · DRC Stock Control</title>

    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <x-local-fonts />

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        body {
            font-family: var(--font-body);
            background: var(--bg);
            color: var(--ink);
            touch-action: manipulation;
        }
        .portal-header {
            position: sticky;
            top: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            height: 54px;
            padding: 0 12px;
            background: var(--side);
            color: #fff;
            border-bottom: 2px solid var(--accent);
        }
        .portal-card {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: var(--r);
            transition: border-color 0.14s ease, box-shadow 0.14s ease, transform 0.1s ease;
        }
        .portal-card:hover {
            border-color: var(--accent);
            box-shadow: 0 4px 12px -4px rgba(15, 30, 51, 0.14);
        }
        .portal-card:active {
            transform: scale(0.99);
        }
        .portal-ic {
            width: 42px;
            height: 42px;
            flex: 0 0 42px;
            border-radius: var(--r);
            background: var(--info-bg);
            color: var(--accent);
            border: 1px solid #C5D9EE;
            display: grid;
            place-items: center;
        }
        .portal-ic > .ic {
            width: 20px;
            height: 20px;
        }
    </style>
</head>
<body class="min-h-screen pb-10">
    <header class="portal-header">
        <div class="flex items-center gap-2.5 min-w-0">
            <span class="sb-mark">D</span>
            <div class="leading-tight min-w-0">
                <div class="text-[13.5px] font-semibold text-white truncate">Portal Scanner</div>
                <div class="text-[10.5px] text-slate-300 truncate">PT. Dian Raya Cipta</div>
            </div>
        </div>

        <div class="flex items-center gap-1.5 flex-none">
            @if ($user->isPpic())
                <a href="{{ route('dashboard') }}"
                   class="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-1.5 rounded bg-white/10 text-white hover:bg-white/20 whitespace-nowrap">
                    <x-icon name="grid" />
                    <span>Desktop</span>
                </a>
            @endif
            <button type="button"
                    onclick="window.dispatchEvent(new CustomEvent('open-account-switcher'))"
                    class="inline-flex items-center gap-1.5 text-xs font-semibold px-2.5 py-1.5 rounded bg-white/10 text-slate-100 hover:bg-white/20 whitespace-nowrap"
                    title="Ganti atau Tautkan Akun"
                    aria-label="Ganti atau Tautkan Akun">
                <x-icon name="switch" />
                <span>Akun</span>
            </button>
            <a href="{{ route('profile.edit') }}"
               class="inline-flex items-center justify-center w-8 h-8 rounded bg-white/10 text-slate-100 hover:bg-white/20"
               title="Profil & Ganti Password"
               aria-label="Profil & Ganti Password">
                <x-icon name="user" />
            </a>
        </div>
    </header>

    <main class="max-w-lg mx-auto p-3 sm:p-3.5 space-y-3.5">
        <x-flash />

        {{-- KARTU IDENTITAS PETUGAS & PINDAH AKUN CEPAT --}}
        <section class="panel overflow-hidden">
            <div class="panel-body flex items-center justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <span class="avatar" style="width:38px;height:38px;font-size:13px">{{ $initials }}</span>
                    <div class="min-w-0 leading-tight">
                        <div class="text-sm font-bold text-slate-900 truncate">{{ $user->name }}</div>
                        <div class="text-xs text-slate-500 truncate mt-0.5">
                            @if ($user->username)
                                <span class="num font-semibold text-slate-700">{{ '@' . $user->username }}</span> ·
                            @endif
                            <span>{{ $user->email }}</span>
                        </div>
                    </div>
                </div>
                <div class="flex flex-col items-end gap-1 flex-none">
                    @if ($user->isPpic())
                        <span class="pill pill-info">PPIC</span>
                    @elseif ($user->isStaffMaterial())
                        <span class="pill pill-warn">STAFF MATERIAL</span>
                    @elseif ($user->isStaffQc())
                        <span class="pill pill-neu">STAFF QC</span>
                    @else
                        <span class="pill pill-good">STAFF FG</span>
                    @endif
                    <span class="text-[10.5px] font-semibold text-emerald-700">AKTIF</span>
                </div>
            </div>

            {{-- STRIP PINDAH AKUN 1-KETUK --}}
            <div class="px-3.5 py-2.5 bg-slate-50 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
                @if ($otherAccounts->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-1.5 min-w-0 flex-1">
                        @foreach ($otherAccounts as $acc)
                            <form method="POST" action="{{ route('accounts.switch', $acc->id) }}" class="max-w-full">
                                @csrf
                                <button type="submit" class="btn btn-sm max-w-full" title="Beralih ke {{ $acc->name }}">
                                    <x-icon name="switch" />
                                    <span class="truncate">{{ $acc->role_label }}@if ($acc->username) ({{ '@' . $acc->username }})@endif</span>
                                </button>
                            </form>
                        @endforeach
                    </div>
                    <button type="button"
                            onclick="window.dispatchEvent(new CustomEvent('open-account-switcher', { detail: { mode: 'add' } }))"
                            class="act-btn flex-none"
                            title="Tautkan Akun Lain"
                            aria-label="Tautkan Akun Lain">
                        <x-icon name="user-plus" />
                    </button>
                @else
                    <span class="text-xs text-slate-600">Punya dua akun divisi di HP ini?</span>
                    <button type="button"
                            onclick="window.dispatchEvent(new CustomEvent('open-account-switcher', { detail: { mode: 'add' } }))"
                            class="btn btn-sm">
                        <x-icon name="user-plus" />
                        <span>Tautkan Akun</span>
                    </button>
                @endif
            </div>
        </section>

        {{-- DAFTAR MODUL SCANNER SESUAI ROLE --}}
        <section class="space-y-2.5">
            <div class="flex items-center justify-between px-0.5">
                <h1 class="text-xs font-bold uppercase tracking-wider text-slate-600">Pilih Modul Scan QR</h1>
                <span class="count-chip"><span>{{ count($modules) }}</span><span>MODUL</span></span>
            </div>

            <div class="grid grid-cols-1 gap-2.5">
                @foreach ($modules as $mod)
                    <a href="{{ $mod['url'] }}" class="portal-card">
                        <span class="portal-ic">
                            <x-icon :name="$mod['icon']" :flip="!empty($mod['flip'])" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="text-sm font-bold text-slate-900">{{ $mod['label'] }}</span>
                                <span class="pill {{ $mod['pill'] }}">{{ $mod['badge'] }}</span>
                            </div>
                            <p class="text-xs text-slate-500 mt-0.5 leading-snug">{{ $mod['desc'] }}</p>
                        </div>
                        <span class="text-slate-400 flex-none">
                            <x-icon name="chevron-right" />
                        </span>
                    </a>
                @endforeach
            </div>
        </section>

        {{-- AKSI KELUAR --}}
        @if ($otherAccounts->isNotEmpty())
            <div class="grid grid-cols-2 gap-2">
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <input type="hidden" name="scope" value="single">
                    <button type="submit" class="btn w-full justify-center">
                        <x-icon name="logout" />
                        <span>Keluar Akun Ini</span>
                    </button>
                </form>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <input type="hidden" name="scope" value="all">
                    <button type="submit" class="btn w-full justify-center" style="color:var(--crit);border-color:#FECACA;background:#FFF5F5">
                        <span>Keluar Semua</span>
                    </button>
                </form>
            </div>
        @else
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <input type="hidden" name="scope" value="all">
                <button type="submit" class="btn w-full justify-center" style="color:var(--crit);border-color:#FECACA;background:#FFF5F5">
                    <x-icon name="logout" />
                    <span>Keluar</span>
                </button>
            </form>
        @endif
    </main>

    {{-- MODAL GANTI / TAUTKAN AKUN --}}
    <x-account-switcher-modal :linkedAccounts="$linkedList" />
</body>
</html>