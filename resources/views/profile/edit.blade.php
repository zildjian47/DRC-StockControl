@php
    $isPpic   = Auth::user()->isPpic();
    $rolePill = $user->isStaffMaterial()
        ? 'pill-warn'
        : ($user->isStaffQc() ? 'pill-neu' : 'pill-good');
@endphp

@if ($isPpic)
    <x-app-layout>
        <x-slot name="header">
            <x-page-header title="Profil Pengguna"
                           subtitle="Kelola identitas petugas, email login, dan keamanan password." />
        </x-slot>

        <div class="grid grid-cols-1 xl:grid-cols-2 gap-[18px] items-start">
            <section class="panel">
                <div class="panel-body space-y-4">
                    <div class="p-3 rounded bg-slate-50 border border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div>
                            <span class="text-slate-500">Username:</span>
                            <b class="num text-slate-900 ml-1">{{ $user->username ?: '-' }}</b>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <span class="pill pill-info">{{ $user->role_label }}</span>
                            <span class="pill pill-good">{{ $user->status ?? 'ACTIVE' }}</span>
                        </div>
                    </div>

                    <div class="max-w-xl">
                        @include('profile.partials.update-profile-information-form')
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-body">
                    <div class="max-w-xl">
                        @include('profile.partials.update-password-form')
                    </div>
                </div>
            </section>

            <div class="alert alert-info text-xs xl:col-span-2">
                <x-icon name="info" />
                <div>Penghapusan akun mandiri dinonaktifkan demi jejak audit. Nonaktifkan akun melalui menu <b>Manajemen User</b>.</div>
            </div>
        </div>
    </x-app-layout>
@else
    <x-scanner-layout :backUrl="route('scanner.portal')">
        <x-slot name="header">Profil &amp; Password</x-slot>

        <section class="panel">
            <div class="panel-head">
                <div class="panel-title">Informasi Akun</div>
                <span class="pill {{ $rolePill }}">{{ strtoupper($user->role_label) }}</span>
            </div>
            <div class="panel-body space-y-4">
                <div class="p-3 rounded bg-slate-50 border border-slate-200 flex items-center justify-between gap-2 text-xs">
                    <span class="text-slate-500">Username Login</span>
                    <b class="num text-slate-900">{{ $user->username ?: '-' }}</b>
                </div>

                @include('profile.partials.update-profile-information-form')
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <div class="panel-title">Keamanan Password</div>
            </div>
            <div class="panel-body">
                @include('profile.partials.update-password-form')
            </div>
        </section>

        <p class="hint px-1">Perubahan role atau penonaktifan akun dilakukan oleh bagian PPIC.</p>
    </x-scanner-layout>
@endif