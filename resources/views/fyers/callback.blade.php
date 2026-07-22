{{-- Fyers OAuth redirect landing. Everything here is escaped: the values come straight off the
     query string, so they are treated as untrusted input, not markup. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Fyers authorisation</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;
               font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
               background:#f6f7f9; color:#111; padding:1.5rem; }
        @media (prefers-color-scheme: dark) { body { background:#0d1117; color:#e6edf3; } }
        .card { width:100%; max-width:640px; background:#fff; border:1px solid #e5e7eb; border-radius:14px;
                padding:1.5rem 1.5rem 1.25rem; box-shadow:0 6px 24px rgba(0,0,0,.06); }
        @media (prefers-color-scheme: dark) { .card { background:#161b22; border-color:#30363d; box-shadow:none; } }
        h1 { font-size:1.05rem; margin:0 0 .35rem; }
        p  { margin:.35rem 0; font-size:.875rem; color:#556; }
        @media (prefers-color-scheme: dark) { p { color:#9aa7b4; } }
        .dot { display:inline-block; width:.55rem; height:.55rem; border-radius:99px; margin-right:.45rem; vertical-align:middle; }
        .ok   { background:#16a34a; } .bad { background:#dc2626; }
        code { display:block; margin-top:.9rem; padding:.75rem; border-radius:9px; font-size:.72rem;
               line-height:1.45; word-break:break-all; background:#f3f4f6; border:1px solid #e5e7eb; }
        @media (prefers-color-scheme: dark) { code { background:#0d1117; border-color:#30363d; } }
        button { margin-top:.75rem; padding:.5rem .9rem; font-size:.8rem; font-weight:600; cursor:pointer;
                 border-radius:8px; border:1px solid #d1d5db; background:#fff; color:#111; }
        @media (prefers-color-scheme: dark) { button { background:#21262d; border-color:#30363d; color:#e6edf3; } }
        .meta { margin-top:.9rem; font-size:.72rem; color:#8a94a0; }
    </style>
</head>
<body>
    <div class="card">
        @if ($ok)
            <h1><span class="dot ok"></span>Authorisation received</h1>
            <p>Fyers returned an auth code. It has been stored privately on the server and is shown
               below so it can be copied for the token exchange.</p>

            <code id="code">{{ $authCode }}</code>
            <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('code').textContent.trim()).then(()=>{this.textContent='Copied';})">Copy auth code</button>

            <p class="meta">
                Received {{ $storedAt }} IST @if ($state !== '') · state <strong>{{ $state }}</strong> @endif<br>
                Auth codes are short-lived — exchange it promptly.
            </p>
        @else
            <h1><span class="dot bad"></span>No auth code in the callback</h1>
            <p>Fyers redirected here without an <code style="display:inline;padding:.1rem .3rem">auth_code</code>.
               Nothing has been stored.</p>
            @if ($status !== '' || $message !== '')
                <p class="meta">
                    @if ($status !== '')status <strong>{{ $status }}</strong>@endif
                    @if ($message !== '') · {{ $message }}@endif
                </p>
            @endif
        @endif
    </div>
</body>
</html>
