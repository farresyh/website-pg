<x-mail::message>
# {{ $copy['heading'] }}

{{ $copy['greeting'] }} {{ $name }},

{{ $copy['body'] }}

<x-mail::button :url="$url" color="primary">
{{ $copy['button'] }}
</x-mail::button>

{{ $copy['expiry'] }}
{{ $copy['ignore'] }}

PekanClip
</x-mail::message>
