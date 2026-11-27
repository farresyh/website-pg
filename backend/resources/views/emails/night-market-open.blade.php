@props(['openUrl', 'unsubscribeUrl', 'storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null])
<x-mail::message :storeName="$storeName" :logoUrl="$logoUrl" :storeUrl="$storeUrl">
# Night Market is open

Your four cards for this weekend are ready. Open them before Sunday 11:59 pm.

<x-mail::button :url="$openUrl">
Open my cards
</x-mail::button>

Thanks,<br>
{{ $storeName }}

<small>You asked to hear when Night Market opens on {{ $storeName }}. [Unsubscribe]({{ $unsubscribeUrl }})</small>
</x-mail::message>
