@props(['tier', 'opening', 'amountLine', 'expires', 'whatsappUrl' => null, 'storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null])
<x-mail::message :storeName="$storeName" :logoUrl="$logoUrl" :storeUrl="$storeUrl">
# {{ $tier }} Membership Receipt

{{ $opening }}

**{{ $amountLine }}**  
Active through: **{{ $expires }}**

<x-mail::button :url="$storeUrl.'/membership'">
Manage membership
</x-mail::button>

@if ($whatsappUrl)
Want a reminder on WhatsApp the day before it ends? Tap below and send the message that opens.

<x-mail::button :url="$whatsappUrl" color="success">
Remind me on WhatsApp
</x-mail::button>
@endif

Thanks,<br>
{{ $storeName }}
</x-mail::message>
