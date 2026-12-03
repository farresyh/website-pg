<x-mail::message>
{{ $copy['greeting'] }} {{ $name }},

{{ $copy['body'] }}

<x-mail::button :url="$url" color="primary">
{{ $copy['button'] }}
</x-mail::button>

PekanClip
</x-mail::message>
