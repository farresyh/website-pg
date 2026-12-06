@props(['url', 'storeName' => 'PekanGame', 'logoUrl' => null])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if ($logoUrl)
{{-- The alt is the brand's name alone: mail clients read it into the inbox preview, and a screen reader says the brand. --}}
<img src="{{ $logoUrl }}" class="logo" alt="{{ $storeName }}" height="72">
@else
{{ $storeName }}
@endif
</a>
</td>
</tr>
