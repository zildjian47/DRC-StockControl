@extends('errors._layout')

@section('code', '419')
@section('tone', 'tone-warn')
@section('title', 'Sesi Halaman Kedaluwarsa')
@section('message', 'Halaman ini sudah terlalu lama dibiarkan terbuka sehingga sesi halaman telah habis.')
@section('tip')
    Data stok aman dan tidak berubah. Tekan tombol <strong>Muat Ulang Halaman</strong> di bawah untuk memuat ulang form secara bersih, lalu ulangi input atau scan Anda.
@endsection
@section('home_btn_class', '')
@section('actions')
    <button type="button" onclick="drcRefreshPageGet()" class="btn btn-primary">
        Muat Ulang Halaman
    </button>
    <script>
        function drcRefreshPageGet() {
            var fallback = {{ Js::from(url('/')) }};
            try {
                var ref = document.referrer || '';
                if (ref) {
                    var parsed = new URL(ref);
                    if (parsed.origin === window.location.origin) {
                        window.location.replace(parsed.origin + parsed.pathname + parsed.search);
                        return;
                    }
                }
            } catch (e) {}
            window.location.replace(fallback);
        }
    </script>
@endsection