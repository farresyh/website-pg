@props(['url' => null, 'storeName' => 'PekanGame', 'logoUrl' => null])
<tr>
<td class="header">
@if ($url)
<a href="{{ $url }}" style="display: inline-block;">
@endif
@if ($logoUrl)
{{-- The alt is the brand's name alone: mail clients read it into the inbox preview, and a screen reader says the brand. --}}
<img src="{{ $logoUrl }}" class="logo" alt="{{ $storeName }}" height="72">
@else
{{ $storeName }}
@endif
@if ($url)
</a>
@endif
</td>
</tr>
