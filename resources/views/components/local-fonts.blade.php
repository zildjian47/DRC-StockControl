@props(['extraBold' => false])
<link rel="preload" href="{{ asset('vendor/fonts/inter-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="{{ asset('vendor/fonts/inter-latin-500-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="{{ asset('vendor/fonts/inter-latin-600-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="{{ asset('vendor/fonts/inter-latin-700-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
@if ($extraBold)
<link rel="preload" href="{{ asset('vendor/fonts/inter-latin-800-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
@endif
<link rel="stylesheet" href="{{ asset('vendor/fonts/inter.css') }}">