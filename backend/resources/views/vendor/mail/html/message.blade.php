@props(['storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null, 'preheader' => null, 'links' => true])
<x-mail::layout>
{{-- The inbox preview line (ADR-116 2026-12-06 fourth addendum): hidden in the email; the spacers keep the text after it out of the preview. --}}
@if ($preheader)
<x-slot:preheader>
<div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; font-size: 1px; line-height: 1px; color: transparent; opacity: 0;">{{ $preheader }}{!! str_repeat('&#847;&zwnj;&nbsp;', 90) !!}</div>
</x-slot:preheader>
@endif
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="$links ? ($storeUrl ?? config('app.url')) : null" :storeName="$storeName" :logoUrl="$logoUrl">
{{ $storeName }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ now(\App\Support\MalaysiaTime::TIMEZONE)->year }} {{ $storeName }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
