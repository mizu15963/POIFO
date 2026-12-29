@extends('admin.layouts.app')
@section('title', '案件の CSV 取り込み')
@section('content')
<h1>案件の CSV 取り込み</h1>
<div class="card">
    <p class="muted">AD.TRACK・afb・自社の案件をまとめて登録・更新します。文字コードは UTF-8（Excel では「CSV UTF-8（コンマ区切り）」で保存）、1行目は見出しです。今の案件は <a href="{{ route('admin.campaigns.export') }}">CSV で書き出し</a>て、直して取り込み直せます。</p>
    <ul class="muted">
        <li>列: {{ implode('・', $columns) }}</li>
        <li>ポイフォ案件ID があればその案件を更新します（ASP は変えられません）。空なら「ASP＋広告ID」で探して、あれば更新、なければ新しく登録します</li>
        <li>ASP: {{ collect($providers)->map(fn ($p, $code) => $code.'（'.$p['name'].'）')->implode('・') }}。報酬の種類: 定額／定率。報酬額: 定額は円、定率は %（税抜。自社は会員に付けるポイント）。インセンティブ率: %（空なら ASP 共通の率。列ごとなくてもよい）。掲載状態: 掲載中／停止。掲載開始・終了: 2026-12-20 または 2026-12-20 10:00（空なら期限なし）。自動付与: 自社の案件だけ「メールアドレスの確認」と書ける（空ならなし。列ごとなくてもよい）</li>
        <li>カテゴリ: {{ implode('・', $categories) ?: '（まだありません）' }}</li>
        <li>非表示・おすすめ・特集の印・並び順は CSV では変わりません</li>
    </ul>
    <form method="post" action="{{ route('admin.campaigns.import.preview') }}" enctype="multipart/form-data" class="inline">
        @csrf
        <div><label for="file">CSV ファイル</label><input id="file" type="file" name="file" accept=".csv,text/csv" required></div>
        <div><button type="submit" class="btn-outline">読み込んで確認する</button></div>
    </form>
</div>
@if ($preview)
    <div class="card">
        <h2>確認（{{ $preview['filename'] ?? '' }}）</h2>
        @if ($preview['errors'])
            @foreach ($preview['errors'] as $error)<p class="errors">{{ $error }}</p>@endforeach
        @else
            <p>新規 {{ $preview['counts']['create'] }}件・更新 {{ $preview['counts']['update'] }}件・エラー {{ $preview['counts']['error'] }}件</p>
            @if ($preview['counts']['error'] > 0)
                <p class="errors">エラーのある行があるため反映できません。CSV を直して、もう一度読み込んでください。</p>
            @else
                <form method="post" action="{{ route('admin.campaigns.import.apply') }}" onsubmit="return confirm('この内容で反映します。掲載中の案件はすぐに会員サイトに出ます。よろしいですか？')">
                    @csrf
                    <button type="submit">反映する</button>
                </form>
            @endif
            <div class="table-wrap">
                <table>
                    <thead><tr><th>行</th><th>処理</th><th>ポイフォ案件ID</th><th>案件名</th><th>エラー</th></tr></thead>
                    <tbody>
                    @foreach ($preview['rows'] as $row)
                        <tr class="{{ $row['errors'] ? 'warn' : '' }}">
                            <td>{{ $row['line'] }}</td>
                            <td>{{ $row['errors'] ? 'エラー' : ($row['action'] === 'create' ? '新規' : '更新') }}</td>
                            <td>{{ $row['campaign_id'] ?? '-' }}</td>
                            <td>{{ $row['name'] }}</td>
                            <td>@foreach ($row['errors'] as $error)<div>{{ $error }}</div>@endforeach</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endif
<p><a class="btn btn-outline" href="{{ route('admin.campaigns.index') }}">案件一覧に戻る</a></p>
@endsection
