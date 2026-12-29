<x-mail::message>
# Your partner portal code

Hi {{ $name }}, use this code to {{ $isAffiliate ? 'change your payout bank details' : 'place your order, or to change your API key or webhook' }}:

<x-mail::panel>
<div style="font-size: 24px; text-align: center; letter-spacing: 4px; font-weight: bold;">
{{ $code }}
</div>
</x-mail::panel>

It expires in {{ $minutes }} minutes and works once. PekanGame staff will never ask you for it.
If you didn't ask for this, someone may know your password: change it with "Forgot your password?" on the sign-in page.

Thanks,<br>
PekanGame
</x-mail::message>
