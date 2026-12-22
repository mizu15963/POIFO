@extends('admin.layouts.app')
@section('title', $chapter['title'].' - '.$title)
@section('content')
<style>
    .wiki { display: flex; gap: 24px; align-items: flex-start; }
    .wiki-toc { flex: 0 0 220px; position: sticky; top: 16px; max-height: calc(100vh - 32px); overflow-y: auto; font-size: .88rem; }
    .wiki-toc a { display: block; padding: 3px 8px; color: var(--text); text-decoration: none; border-radius: 4px; }
    .wiki-toc a:hover, .wiki-toc a.active { background: var(--brand-bg); }
    .wiki-toc a.active { font-weight: 600; }
    .wiki-toc a.sub { padding-left: 20px; color: var(--muted); }
    .wiki-main { flex: 1; min-width: 0; }
    .wiki-body h2 { font-size: 1.25rem; }
    .wiki-body h3 { font-size: 1.08rem; margin: 32px 0 8px; padding-bottom: 4px; border-bottom: 2px solid var(--brand); }
    .wiki-body h4 { margin: 20px 0 4px; }
    .wiki-body h2, .wiki-body h3, .wiki-body h4 { scroll-margin-top: 12px; }
    .wiki-body :target { background: var(--warn-bg); }
    .wiki-body table { display: block; overflow-x: auto; margin: 12px 0; }
    .wiki-body td { min-width: 6em; }
    .wiki-body a { overflow-wrap: anywhere; }
    .wiki-body pre code { background: none; padding: 0; word-break: normal; }
    .wiki-nav { display: flex; justify-content: space-between; gap: 16px; }
    @media (max-width: 1000px) {
        .wiki { display: block; }
        .wiki-toc { position: static; max-height: 40vh; }
    }
</style>
<p class="muted" style="margin:0 0 4px"><a href="{{ route('admin.wiki.index') }}">仕様 wiki</a></p>
<h1>{{ $title }}</h1>
@include('admin.wiki.search')
<div class="wiki">
    <nav class="wiki-toc card" aria-label="{{ $title }}の目次">
        @foreach ($chapters as $item)
            <a href="{{ route('admin.wiki.show', [$document, $item['key']]) }}" @class(['active' => $item['key'] === $chapter['key']])>{{ $item['title'] }}</a>
            @if ($item['key'] === $chapter['key'])
                @foreach ($item['headings'] as $heading)
                    @if ($heading['level'] === 3)<a class="sub" href="#{{ $heading['slug'] }}">{{ $heading['title'] }}</a>@endif
                @endforeach
            @endif
        @endforeach
    </nav>
    <div class="wiki-main">
        <article class="wiki-body card">{{ $content }}</article>
        <div class="wiki-nav">
            <span>@if ($previous)<a href="{{ route('admin.wiki.show', [$document, $previous['key']]) }}">前へ: {{ $previous['title'] }}</a>@endif</span>
            <span>@if ($next)<a href="{{ route('admin.wiki.show', [$document, $next['key']]) }}">次へ: {{ $next['title'] }}</a>@endif</span>
        </div>
    </div>
</div>
@if (str_contains($content, 'language-mermaid'))
{{-- 図（Mermaid）のあるページだけで読み込む。読めないときは図の元の文字がそのまま出る --}}
<script src="https://cdn.jsdelivr.net/npm/mermaid@13.0.0/dist/mermaid.min.js" integrity="sha384-TxQHtmX41zT7+Usuq2Lc2q3Scx8O5jnvSSzQp9Gc4i6ikEsihcZ8gi3eLehP3b5F" crossorigin="anonymous"></script>
<script>
    if (window.mermaid) {
        document.querySelectorAll('code.language-mermaid').forEach(function (code) {
            var pre = code.parentElement;
            pre.className = 'mermaid';
            pre.textContent = code.textContent;
        });
        mermaid.initialize({ startOnLoad: false, securityLevel: 'strict' });
        mermaid.run();
    }
</script>
@endif
@endsection
