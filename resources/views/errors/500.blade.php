@extends('errors._layout')

@section('code', '500')
@section('tone', 'tone-crit')
@section('title', 'Terjadi Kesalahan Server')
@section('message', 'Sistem mengalami kendala tak terduga saat memproses permintaan Anda.')
@section('tip')
    Data stok tetap aman. Kembali ke halaman sebelumnya lalu coba lagi, atau hubungi bagian <strong>PPIC</strong> jika kendala berulang.
@endsection
@section('home_btn_class', '')
@section('actions')
    <button type="button" onclick="drcGoBackSafe()" class="btn btn-primary">
        Kembali ke Halaman Sebelumnya
    </button>
    <script>
        function drcGoBackSafe() {
            var fallback = {{ Js::from(url('/')) }};
            try {
                var ref = document.referrer || '';
                if (window.history.length > 1 && ref && new URL(ref).origin === window.location.origin) {
                    window.history.back();
                    return;
                }
            } catch (e) {}
            window.location.replace(fallback);
        }
    </script>
@endsection