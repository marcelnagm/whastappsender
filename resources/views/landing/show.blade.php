<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $p->headline }} · {{ $company }}</title><meta name="description" content="{{ \Illuminate\Support\Str::limit($p->subheadline ?: $p->headline, 150) }}">
<style>:root{--a:{{ $accent }}}*{box-sizing:border-box}body{margin:0;font:17px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1d2733;background:#f6f8fa}
.hero{background:var(--a);color:#fff;padding:56px 20px;text-align:center}.hero h1{margin:0 auto 12px;max-width:760px;font-size:2.1rem;line-height:1.2}.hero p{margin:0 auto;max-width:640px;opacity:.92;font-size:1.1rem}
.wrap{max-width:960px;margin:-28px auto 40px;padding:0 16px;display:grid;grid-template-columns:1.2fr 1fr;gap:20px}@media(max-width:760px){.wrap{grid-template-columns:1fr}}
.card{background:#fff;border-radius:14px;padding:24px;box-shadow:0 2px 14px rgba(20,30,50,.08)}.card img{max-width:100%;border-radius:10px;margin-bottom:14px}.card ul{padding-left:20px}.card li{margin:6px 0}
.foot{text-align:center;color:#6b7785;font-size:.85rem;padding:0 0 28px}</style></head><body>
<header class="hero"><h1>{{ $p->headline }}</h1>@if ($p->subheadline)<p>{{ $p->subheadline }}</p>@endif</header>
<main class="wrap">
  <section class="card">@if ($p->image_url)<img src="{{ $p->image_url }}" alt="" loading="lazy" referrerpolicy="no-referrer">@endif
    @php($items = [])@php($paras = [])
    @foreach (preg_split('/\R/', (string) $p->body) as $line)
      @if (preg_match('/^\s*[-*]\s+(.+)$/', $line, $m))@php($items[] = $m[1])@elseif (trim($line) !== '')@php($paras[] = trim($line))@endif
    @endforeach
    @foreach ($paras as $t)<p>{{ $t }}</p>@endforeach
    @if ($items)<ul>@foreach ($items as $t)<li>{{ $t }}</li>@endforeach</ul>@endif
  </section>
  <aside class="card"><div data-sama-form="{{ $form->public_key }}"></div><script src="{{ route('forms.script', $form->public_key) }}" async></script></aside>
</main>
<div class="foot">{{ $company }}</div>
</body></html>
