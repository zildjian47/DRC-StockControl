@php
    $resolvedUsername = old('username', $request->query('username', $targetAccount['username'] ?? ''));
@endphp
<x-guest-layout>
    <div class="mb-4">
        <h2 class="panel-title">Atur Ulang Password</h2>
        <p class="page-sub">Masukkan password baru untuk akun Anda.</p>
    </div>

    @if (!empty($targetAccount))
        <div class="mb-4 p-3 rounded bg-slate-50 border border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
            <div class="min-w-0 leading-tight">
                <div class="font-semibold text-slate-900 truncate">{{ $targetAccount['name'] }}</div>
                @if (!empty($targetAccount['username']))
                    <div class="num text-slate-500 mt-0.5">{{ '@' . $targetAccount['username'] }}</div>
                @endif
            </div>
            @if (!empty($targetAccount['role_label']))
                <span class="pill pill-info flex-none">{{ strtoupper($targetAccount['role_label']) }}</span>
            @endif
        </div>
    @endif

    <form method="POST" action="{{ route('password.store') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        @if ($resolvedUsername !== '')
            <input type="hidden" name="username" value="{{ $resolvedUsername }}">
        @endif

        <div>
            <x-input-label for="email" value="Email" />
            <x-text-input id="email" class="block w-full" type="email" name="email" :value="old('email', $request->email)" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
        </div>

        <div x-data="{ show: false }">
            <x-input-label for="password" value="Password Baru" />
            <div class="relative">
                <input id="password" class="block w-full pr-11" :type="show ? 'text' : 'password'" name="password" required autocomplete="new-password" />
                <button type="button" @click="show = !show" class="absolute inset-y-0 right-0 w-10 grid place-items-center" style="color:var(--mut)" aria-label="Tampilkan atau sembunyikan password baru">
                    <x-icon x-show="!show" name="eye" />
                    <x-icon x-show="show" x-cloak name="eye-off" />
                </button>
            </div>
            <x-input-error :messages="$errors->get('password')" class="mt-1.5" />
        </div>

        <div x-data="{ show: false }">
            <x-input-label for="password_confirmation" value="Konfirmasi Password Baru" />
            <div class="relative">
                <input id="password_confirmation" class="block w-full pr-11" :type="show ? 'text' : 'password'" name="password_confirmation" required autocomplete="new-password" />
                <button type="button" @click="show = !show" class="absolute inset-y-0 right-0 w-10 grid place-items-center" style="color:var(--mut)" aria-label="Tampilkan atau sembunyikan konfirmasi password baru">
                    <x-icon x-show="!show" name="eye" />
                    <x-icon x-show="show" x-cloak name="eye-off" />
                </button>
            </div>
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-1.5" />
        </div>

        <div class="flex items-center justify-end pt-2">
            <x-primary-button>Simpan Password</x-primary-button>
        </div>
    </form>
</x-guest-layout>