<x-mail::message>
# Your portal password was changed

The partner portal password for **{{ $business }}** has just been changed, and every open sign-in was closed.

@if ($isAffiliate)
For your safety, your payout bank details can be changed again from **{{ $until }}** (Malaysia time).
Your store and your orders work as usual.
@else
For your safety, portal orders, new or changed API keys and webhook changes open again on **{{ $until }}** (Malaysia time).
Your existing API keys and the WhatsApp bot work as usual.
@endif

**If this wasn't you,** message us on WhatsApp now.

Thanks,<br>
PekanGame
</x-mail::message>
