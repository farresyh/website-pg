@if ($whatsappUrl)
Want a reminder on WhatsApp the day before it ends? Tap below and send the message that opens.

<x-mail::button :url="$whatsappUrl" color="success">
Remind me on WhatsApp
</x-mail::button>
@elseif ($whatsappText)
Want a reminder on WhatsApp the day before it ends? WhatsApp {{ $whatsappPhone }} with this message: **{{ $whatsappText }}**
@endif
