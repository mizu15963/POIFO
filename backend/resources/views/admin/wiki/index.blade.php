@extends('admin.layouts.app')
@section('title', '仕様 wiki')
@section('content')
<h1>仕様 wiki</h1>
@include('admin.wiki.search')
@if ($query !== '')
    <h2>「{{ $query }}」の検索結果 {{ count($results) }}件</h2>
    @forelse ($results as $result)
        <div class="card">
            <div class="muted">{{ $documents[$result['document']]['title'] }}{{ $result['title'] === $result['chapterTitle'] ? '' : ' ＞ '.$result['chapterTitle'] }}</div>
            <a href="{{ route('admin.wiki.show', [$result['document'], $result['chapter']]) }}{{ $result['slug'] === '' ? '' : '#'.$result['slug'] }}"><strong>{{ $result['title'] }}</strong></a>
            <div style="font-size:.9rem">{{ $result['excerpt'] }}</div>
        </div>
    @empty
        <p>見つかりませんでした。言葉を短くするか、別の言い方で探してください。</p>
    @endforelse
    <p><a href="{{ route('admin.wiki.index') }}">目次に戻る</a></p>
@else
    <p class="muted">サイトの仕様書です。ここでは見るだけで、内容は開発側が仕様を変えるときに更新します。</p>
    <div class="grid2">
        @forelse ($documents as $key => $document)
            <div class="card">
                <h2>{{ $document['title'] }}</h2>
                <p class="muted" style="margin:0 0 8px">{{ $document['description'] }}</p>
                <ul style="margin:0;padding-left:1.2em">
                    @foreach ($wiki->chapters($key) as $chapter)
                        <li><a href="{{ route('admin.wiki.show', [$key, $chapter['key']]) }}">{{ $chapter['title'] }}</a></li>
                    @endforeach
                </ul>
            </div>
        @empty
            <p>仕様書のファイルが見つかりません。</p>
        @endforelse
    </div>
@endif
@endsection
