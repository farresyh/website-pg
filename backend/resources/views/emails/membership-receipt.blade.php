@props(['tier', 'opening', 'amountLine', 'expires', 'whatsappUrl' => null, 'whatsappPhone' => null, 'whatsappText' => null, 'storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null, 'links' => false, 'membershipUrl' => null])
<x-mail::message :storeName="$storeName" :logoUrl="$logoUrl" :storeUrl="$storeUrl" :links="$links">
# {{ $tier }} Membership Receipt

{{ $opening }}

**{{ $amountLine }}**  
Active through: **{{ $expires }}**

@if ($links && $membershipUrl)
<x-mail::button :url="$membershipUrl">
Manage membership
</x-mail::button>
@else
To manage your membership, open the {{ $storeName }} website and go to Membership.
@endif

@include('emails.partials.membership-whatsapp-opt-in')

Thanks,<br>
{{ $storeName }}
</x-mail::message>
