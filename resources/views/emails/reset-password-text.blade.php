@php
    $isMultiAccount = (bool) ($isMultiAccount ?? false);
    $accountList    = isset($accounts) && is_array($accounts) && count($accounts) > 0
        ? $accounts
        : [[
            'name'       => $userName ?? 'Pengguna',
            'username'   => '',
            'role_label' => '',
            'url'        => $url ?? '',
        ]];
@endphp
DRC STOCK CONTROL — PT. Dian Raya Cipta
========================================

Halo, {{ $userName }}

@if ($isMultiAccount && count($accountList) > 1)
Alamat email {{ $email }} terhubung ke {{ count($accountList) }} akun aktif di DRC Stock Control.
Buka tautan sesuai akun yang ingin Anda atur ulang password-nya:

@foreach ($accountList as $acc)
- {{ $acc['name'] }}@if (!empty($acc['username'])) ({{ '@' . $acc['username'] }})@endif @if (!empty($acc['role_label']))[{{ strtoupper($acc['role_label']) }}]@endif
  {{ $acc['url'] }}

@endforeach
@else
@php $acc = $accountList[0]; @endphp
Kami menerima permintaan pengaturan ulang password untuk akun DRC Stock Control Anda ({{ $email }}).
@if (!empty($acc['username']) || !empty($acc['role_label']))
Akun: {{ $acc['username'] ? '@' . $acc['username'] : $acc['name'] }}@if (!empty($acc['role_label'])) ({{ strtoupper($acc['role_label']) }})@endif
@endif

Buka tautan berikut di browser Anda untuk membuat password baru:
{{ $acc['url'] }}
@endif

Masa berlaku tautan: {{ $expire }} menit sejak email ini dikirim.

Jika Anda tidak merasa mengajukan permintaan reset password ini, abaikan email ini. Password akun Anda tetap aman dan tidak berubah.

Hormat kami,
Tim PPIC — PT. Dian Raya Cipta

---
Email ini dikirim otomatis oleh sistem DRC Stock Control.
© {{ date('Y') }} PT. Dian Raya Cipta.