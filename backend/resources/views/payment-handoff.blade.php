<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Opening your wallet…</title>
<style>
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; background: #f5f5f5; color: #222; text-align: center; }
  button { margin-top: 16px; padding: 12px 24px; border: 0; border-radius: 8px; background: #222; color: #fff; font-size: 16px; }
</style>
</head>
<body>
{{-- ADR-022 2026-12-11 Curlec addendum, decision 8: our own markup only; never the gateway's HTML or scripts. --}}
<form id="handoff" method="post" action="{{ $action }}">
  @foreach ($fields as $name => $value)
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
  @endforeach
  <p>Opening your wallet…</p>
  <noscript><button type="submit">Continue to pay</button></noscript>
</form>
<script>{!! $script !!}</script>
</body>
</html>
