@props(['tier', 'before', 'endsOn', 'fee', 'renewUrl' => null, 'whatsappUrl' => null, 'whatsappPhone' => null, 'whatsappText' => null, 'storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null, 'links' => false])
<x-mail::message :storeName="$storeName" :logoUrl="$logoUrl" :storeUrl="$storeUrl" :links="$links">
@if ($before)
# Your {{ $tier }} membership ends soon

Your {{ $tier }} membership ends on **{{ $endsOn }}**. Renew before then to keep your member prices without a break.
@else
# Your {{ $tier }} membership has ended

Your {{ $tier }} membership ended on **{{ $endsOn }}**. Renew to get your member prices back.
@endif

Renewal: **{{ $fee }}** for 30 days, plus the payment provider's fee shown at checkout.

@if ($renewUrl)
<x-mail::button :url="$renewUrl">
Renew membership
</x-mail::button>
@else
To renew, open the {{ $storeName }} website and go to Membership.
@endif

@include('emails.partials.membership-whatsapp-opt-in')

Thanks,<br>
{{ $storeName }}
</x-mail::message>
