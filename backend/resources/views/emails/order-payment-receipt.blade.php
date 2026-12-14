@props(['orderNumber', 'paidAt', 'product', 'player', 'lines', 'total', 'opening', 'method', 'reviewNote' => null, 'preheader' => null, 'links' => false, 'trackUrl' => null, 'supportUrl' => null, 'supportPhone' => null, 'promoLine' => null, 'seller' => null, 'collectorLine' => null, 'storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => null])
<x-mail::message :storeName="$storeName" :logoUrl="$logoUrl" :storeUrl="$storeUrl" :preheader="$preheader" :links="$links">
# Payment received

Thanks for your order. {!! $opening !!}

@if ($reviewNote)
<x-mail::panel>
{{ $reviewNote }}
</x-mail::panel>
@endif

**Order** {{ $orderNumber }}\
**Paid** {{ $paidAt }}\
**Payment method** {{ $method }}

<x-mail::table>
| {!! $product !!} | |
|:--|--:|
| {!! $player !!} | |
@foreach ($lines as [$label, $amount])
| {{ $label }} | {{ $amount }} |
@endforeach
| **Total paid** | **{{ $total }}** |
</x-mail::table>

@if ($trackUrl)
<x-mail::button :url="$trackUrl">
Track your order
</x-mail::button>
@else
To check your order, open the {{ $storeName }} website, go to Track Order and enter {{ $orderNumber }}.
@endif

@if ($promoLine)
<x-mail::panel>
**{{ $promoLine['title'] }}**

{{ $promoLine['text'] }}

[See {{ $promoLine['title'] }} on {{ parse_url($promoLine['url'], PHP_URL_HOST) }} →]({{ $promoLine['url'] }})
</x-mail::panel>

@endif
@if ($supportUrl)
Need help? [Chat with us on WhatsApp]({{ $supportUrl }}) and quote your order number.
@elseif ($supportPhone)
Need help? WhatsApp us at {{ $supportPhone }} and quote your order number.
@endif

<x-slot:subcopy>
@if ($seller)
{{ $seller['name'] }}@if ($seller['reg_no']) ({{ $seller['reg_no'] }})@endif<br>
@if ($seller['address']){{ $seller['address'] }}<br>@endif
@elseif ($collectorLine)
{{ $collectorLine }}<br>
@endif
This is a receipt for a payment you made at {{ $storeName }}. Keep it for your records.
</x-slot:subcopy>
</x-mail::message>
