@props(['openUrl' => null, 'unsubscribeUrl', 'storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null, 'links' => false])
<x-mail::message :storeName="$storeName" :logoUrl="$logoUrl" :storeUrl="$storeUrl" :links="$links">
# Night Market is open

Your four cards for this weekend are ready. Open them before Sunday 11:59 pm.

@if ($openUrl)
<x-mail::button :url="$openUrl">
Open my cards
</x-mail::button>
@else
Open the {{ $storeName }} website and go to Night Market.
@endif

Thanks,<br>
{{ $storeName }}

<small>You asked to hear when Night Market opens on {{ $storeName }}. [Unsubscribe]({{ $unsubscribeUrl }})</small>
</x-mail::message>
