<x-guest-layout>
    <div class="mb-4">
        <h2 class="panel-title">Lupa Password</h2>
        <p class="page-sub">Masukkan email akun Anda. Jika email dipakai lebih dari satu akun aktif, semua tautan reset dikirim dalam satu email.</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <x-input-label for="email" value="Email" />
            <x-text-input id="email" class="block w-full" type="email" name="email" :value="old('email')" required autofocus />
            <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
            <a href="{{ route('login') }}" class="link-act">Kembali ke Login</a>
            <x-primary-button>Kirim Link Reset</x-primary-button>
        </div>
    </form>
</x-guest-layout>