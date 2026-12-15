<x-guest-layout>
    <div class="mb-4">
        <h2 class="panel-title">Verifikasi Email</h2>
        <p class="page-sub">Verifikasi email Anda melalui tautan yang telah dikirimkan.</p>
    </div>

    @if (session('status') == 'verification-link-sent')
        <div class="alert alert-good mb-4">
            Tautan verifikasi baru telah dikirim ke alamat email Anda.
        </div>
    @endif

    <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <x-primary-button>Kirim Ulang Email Verifikasi</x-primary-button>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="link-act">Keluar</button>
        </form>
    </div>
</x-guest-layout>   