<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Opening your wallet…</title>
<style>
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; background: #f5f5f5; color: #222; text-align: center; padding: 24px; box-sizing: border-box; }
  a { display: inline-block; margin-top: 16px; padding: 12px 24px; border-radius: 8px; background: #222; color: #fff; font-size: 16px; text-decoration: none; }
</style>
</head>
<body>
{{-- ADR-022 2026-12-19 Fiuu addendum, decision 5: our own markup and script only; the fields never execute. --}}
<script type="application/json" id="handoff-data">{!! $data !!}</script>
<div id="opening"><p>Opening your wallet…</p><noscript><p>Please turn on JavaScript to pay with this wallet.</p><a href="{{ $back }}">Back to your order</a></noscript></div>
<div id="failed" hidden><p>This payment method is unavailable right now. Please go back and choose another one.</p><a href="{{ $back }}">Back to your order</a></div>
<script>{!! $script !!}</script>
</body>
</html>
