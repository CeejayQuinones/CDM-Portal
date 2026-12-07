<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CDM Portal Google Sign-In</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0a4b35;color:#fff;font:16px/1.5 system-ui,sans-serif;text-align:center}
main{padding:32px 24px;max-width:360px}
h1{margin:0 0 8px;font-size:1.3rem}
p{margin:0 0 24px;color:rgba(255,255,255,.78)}
a{display:inline-block;padding:14px 28px;border-radius:999px;background:#d9ad36;color:#15281f;font-weight:800;text-decoration:none}
</style></head>
<body><main>
<h1>{{ $error ? 'Sign-in not completed' : 'Signed in with Google' }}</h1>
<p>{{ $error ?: 'Returning you to the CDM Portal app…' }}</p>
<a href="{{ $returnUrl }}">Back to CDM Portal</a>
</main>
<script>window.location.replace({{ Illuminate\Support\Js::from($returnUrl) }});</script>
</body></html>
