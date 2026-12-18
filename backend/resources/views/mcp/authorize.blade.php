{{-- ADR-155: the Allow page. Inline styles on the admin's ADR-104 tokens (light theme); no script, no external asset. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Allow {{ $client->name }} — PekanGame Admin</title>
<style>
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f6f4f0; color: #1b1a17; font: 14px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
  .card { width: 100%; max-width: 420px; margin: 16px; background: #fff; border: 1px solid #e7e2da; border-radius: 12px; padding: 28px; }
  h1 { font-size: 18px; margin: 0 0 8px; }
  p { margin: 0 0 12px; color: #56514a; }
  .who { font-size: 13px; color: #716b62; }
  .who strong { color: #1b1a17; }
  ul { margin: 0 0 16px; padding-left: 18px; color: #56514a; }
  label { display: block; font-weight: 600; margin-bottom: 6px; }
  input[type=text] { box-sizing: border-box; width: 100%; padding: 10px 12px; border: 1px solid #8f887d; border-radius: 8px; font-size: 16px; letter-spacing: 2px; }
  input[type=text]:focus { outline: 2px solid #0b7285; outline-offset: 1px; }
  .error { background: #fcebea; color: #b42318; padding: 8px 12px; border-radius: 8px; margin-bottom: 12px; }
  .actions { display: flex; gap: 8px; margin-top: 16px; }
  button { flex: 1; padding: 10px 12px; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; }
  .allow { background: #0a6374; color: #fff; border: 1px solid #0a6374; }
  .deny { background: #fff; color: #1b1a17; border: 1px solid #d9d3c9; }
</style>
</head>
<body>
<main class="card">
  <h1>Allow {{ $client->name }}?</h1>
  <p class="who">Signed in as <strong>{{ $user->email }}</strong> (super admin)</p>
  <p>{{ $client->name }} will get <strong>read-only</strong> access to PekanGame admin data:</p>
  <ul>
    <li>sales, orders, suppliers, payments, accounting and system health</li>
    <li>customer email and phone are always masked</li>
    <li>it can't change anything</li>
  </ul>
  <p class="who">Every call is logged. Revoke it any time in Admin → Settings → Connected agents.</p>

  @if ($errors->any())
    <div class="error" role="alert">{{ $errors->first() }}</div>
  @endif

  <form method="post" action="{{ route('passport.authorizations.approve') }}">
    @csrf
    <input type="hidden" name="state" value="{{ $request->state }}">
    <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
    <label for="code">Code from your authenticator app</label>
    <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required autofocus>
    <div class="actions">
      <button type="submit" class="allow">Allow</button>
      <button type="submit" class="deny" form="deny">Deny</button>
    </div>
  </form>
  <form id="deny" method="post" action="{{ route('passport.authorizations.deny') }}">
    @csrf
    @method('DELETE')
    <input type="hidden" name="state" value="{{ $request->state }}">
    <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
  </form>
</main>
</body>
</html>
