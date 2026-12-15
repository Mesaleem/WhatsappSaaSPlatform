<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#103c36">
<title>{{ $headline }} | {{ $brand }}</title>
<meta name="description" content="{{ \Illuminate\Support\Str::limit($body, 155) }}">
<meta property="og:type" content="website">
<meta property="og:title" content="{{ $headline }}">
<meta property="og:site_name" content="{{ $brand }}">
<meta property="og:description" content="{{ \Illuminate\Support\Str::limit($body, 200) }}">
@if($image)<meta property="og:image" content="{{ $image }}">@endif
<style>
*{box-sizing:border-box}
body{margin:0;background:#f7f8f4;color:#142f2d;font:16px/1.65 system-ui,sans-serif;overflow-wrap:anywhere}
.wrap{width:min(1160px,91%);margin:auto}
header,footer,.brand,.actions,.button,.tag{display:flex;align-items:center;gap:12px}
header,footer{justify-content:space-between;padding:22px 0}
.brand{font-weight:730;font-size:1.14rem;letter-spacing:-.025em;min-width:0}
.mark{display:grid;place-items:center;background:#103c36;color:#fff;border-radius:13px;font:600 24px Georgia,serif;flex:none;width:44px;height:44px}
a{color:inherit;text-underline-offset:4px}
.visit{white-space:nowrap;font-size:.87rem;font-weight:600}
main{background:white;border-radius:26px;box-shadow:0 18px 60px #142f2d0a;border:1px solid #dee5df;overflow:hidden}
.hero{display:grid;grid-template-columns:minmax(0,1.06fr) minmax(0,1fr);background:#103c36;color:#fff}
.hero.text{display:block;background:radial-gradient(ellipse at top right,#275e51,transparent 63%),#103c36}
figure{margin:0;display:grid;place-items:center;background:#092c28}
img,video{width:100%;max-height:650px;display:block;object-fit:contain}
.intro{align-self:stretch;min-width:0;padding:clamp(30px,5vw,72px);display:flex;flex-direction:column;justify-content:center;position:relative;overflow:hidden;isolation:isolate}
.intro::after{content:"";position:absolute;border:1px solid #bee4be30;width:340px;height:340px;border-radius:50%;right:-178px;top:-182px;box-shadow:0 0 0 25px #103c3622,0 0 0 26px #bee4be20,0 0 0 51px #103c3622,0 0 0 52px #bee4be20,0 0 0 77px #103c3622,0 0 0 78px #bee4be20;z-index:-1}
.tag{font-size:.76rem;font-weight:650;color:#bbe2cc;letter-spacing:.12em;text-transform:uppercase;line-height:1.45}
.tag::before{content:"";flex:none;width:28px;height:2px;background:#d4ed9d}
h1{font:500 clamp(2rem,3.45vw,3.65rem)/1.09 Georgia,serif;letter-spacing:-.035em;margin:24px 0 34px;text-wrap:balance}
.actions{flex-wrap:wrap}
.button{background:#d5f299;color:#153429;text-decoration:none;font-weight:700;border-radius:999px;padding:14px 23px;justify-content:center;line-height:1.35}
.button:hover{background:#e6ffb5}
.button svg{width:19px;flex:none}
.content{margin:auto;max-width:860px;padding:clamp(28px,5vw,64px)}
h2{font-size:1.42rem;letter-spacing:-.035em;margin:0 0 19px}
.copy{font-size:1.04rem;line-height:1.8;color:#3b504e}
.copy p{white-space:pre-line}
.facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:1px;background:#dae5df;border:1px solid #dae5df;border-radius:14px;overflow:hidden;margin:24px 0}
.facts div{background:#f6f9f5;padding:16px 18px}
dt{font-size:.82rem;color:#496860}dd{font-size:1rem;font-weight:650;line-height:1.45;color:#163e35;margin:4px 0 0}
.end{margin-top:36px;border-top:1px solid #dee5df;padding-top:28px}
.end .button{background:#103c36;color:white}
footer{color:#536760;font-size:.85rem;flex-wrap:wrap;align-items:flex-start}
summary{cursor:pointer;text-decoration:underline;text-underline-offset:4px}
details{max-width:530px}
@media(max-width:760px){
.hero{grid-template-columns:1fr}.intro{padding:28px 22px 32px}.content{padding:28px 22px}
h1{margin:16px 0 24px}.brand{font-size:1rem}.mark{width:36px;height:36px}
.button{width:100%}header{padding:16px 0}.visit{font-size:.77rem}main{border-radius:18px}
img,video{max-height:60vh}}
</style>
</head>
<body>
@php
    $contact = $whatsapp ? 'https://wa.me/'.$whatsapp.'?text='.rawurlencode('Hi, I would like more details about '.$headline) : $facebook;
    $label = $whatsapp ? 'Enquire on WhatsApp' : 'Visit our Facebook Page';
@endphp
<div class="wrap">
<header>
    <div class="brand"><span aria-hidden="true" class="mark">{{ mb_strtoupper(mb_substr($brand, 0, 1)) }}</span><span>{{ $brand }}</span></div>
    <a class="visit" rel="noopener noreferrer" href="{{ $facebook }}">Facebook ↗</a>
</header>
<main>
    @if(($kind ?? null) === 'privacy')
        <article style="max-width:760px;margin:32px auto;padding:clamp(20px,5vw,48px);background:white;border-radius:20px;overflow-wrap:anywhere">
            <h1>{{ $headline }}</h1>
            <div style="white-space:pre-wrap;line-height:1.75;margin-top:24px">{{ $body }}</div>
        </article>
    @else
    <section class="hero {{ !$image && !$video ? 'text' : '' }}">
        @if($image || $video)
        <figure>
            @if($video)
                <video controls playsinline preload="metadata" @if($image) poster="{{ $image }}" @endif src="{{ $video }}" aria-label="{{ $headline }}"></video>
            @else
                <img src="{{ $image }}" alt="{{ $headline }}">
            @endif
        </figure>
        @endif
        <div class="intro">
            <div class="tag">{{ $brand }}</div>
            <h1>{{ $headline }}</h1>
            <div class="actions"><a class="button" rel="noopener noreferrer" href="{{ $contact }}">{{ $label }}
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 19 19 5M5 5h14v14"/></svg>
            </a></div>
        </div>
    </section>
    <section class="content">
        <h2>Details</h2>
        <div class="copy">
            @foreach(preg_split('/\R\h*\R/u', $body, -1, PREG_SPLIT_NO_EMPTY) as $paragraph)
                @php
                    $rows = preg_split('/\R/u', trim($paragraph));
                    $facts = [];
                    foreach ($rows as $row) {
                        if (preg_match('/^([^:]{1,36}):\h+(.{1,120})$/u', $row, $parts)) {
                            $facts[] = [$parts[1], $parts[2]];
                        }
                    }
                @endphp
                @if(count($facts) > 1 && count($facts) === count($rows))
                    <dl class="facts">
                        @foreach($facts as [$key, $value])
                            <div><dt>{{ $key }}</dt><dd>{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                @else
                    <p>{{ $paragraph }}</p>
                @endif
            @endforeach
        </div>
        <div class="actions end"><a class="button" rel="noopener noreferrer" href="{{ $contact }}">{{ $label }} ↗</a></div>
    </section>
    @endif
</main>
<footer>
    <span>© {{ now()->year }} {{ $brand }}</span>
    <details id="privacy"><summary>Privacy &amp; contact</summary>
        <p>This page displays information from {{ $brand }}. There is no form here. Opening a contact link takes you to WhatsApp or Facebook. If you send a message, the business receives the details you share. Contact the business via its <a href="{{ $facebook }}" rel="noopener noreferrer">Facebook Page</a> for privacy requests.</p>
    </details>
</footer>
</div>
</body>
</html>
