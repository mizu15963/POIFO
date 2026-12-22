@extends('admin.layouts.app')
@section('title', '成果通知 #'.$log->id)
@section('content')
<h1>成果通知 #{{ $log->id }}</h1>
<div class="card">
    <p>受信 {{ $log->created_at?->format('Y/n/j H:i:s') }} ／ {{ $log->method }} ／ 送信元 IP {{ $log->ip_address }}<br>
    結果: {{ $labels[$log->result] ?? $log->result }} ／ 署名: @if ($log->provider === \App\Services\AdTrack\KickbackHandler::PROVIDER)なし（AD.TRACK は署名を付けない）@else{{ $log->hash_valid ? '一致' : '不一致または未確認' }}@endif ／ 応答: {{ $log->response_code ?? '-' }}</p>
    @if ($log->memberUid())<p>会員ID: @if ($member)<a href="{{ route('admin.members.show', $member) }}">{{ $log->memberUid() }}</a>（{{ $member->display_name ?: '表示名なし' }}）@else{{ $log->memberUid() }} <span class="muted">（該当する会員なし）</span>@endif</p>@endif
    @if ($log->error)<p class="errors">{{ $log->error }}</p>@endif
    @if ($log->method === \App\Models\PostbackLog::METHOD_REPROCESS)<p class="muted">管理画面から再処理した結果です（ASP への応答はしていません）。</p>@endif
</div>
@if ($log->result === 'error')
    <div class="card">
        @if ($log->canReprocess())
            <p>この通知は処理に失敗しています。ASP のリトライで反映済みのときは「重複」になるだけなので、二重には付与されません。</p>
            <form method="post" action="{{ route('admin.postbacks.reprocess', $log) }}" onsubmit="return confirm('この通知をもう一度処理します。よろしいですか？')">
                @csrf
                <button type="submit">この通知を再処理する</button>
            </form>
        @else
            <p>{{ $log->reprocessed_at?->format('Y/n/j H:i') }} に再処理しました。@if ($log->reprocess_log_id)<a href="{{ route('admin.postbacks.show', $log->reprocess_log_id) }}">再処理の結果 #{{ $log->reprocess_log_id }}</a>@endif</p>
        @endif
    </div>
@endif
<h2>パラメータ</h2>
@php($params = collect($log->params ?? [])->except('hash')->all())
<pre>{{ json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
<p class="muted">hash の値は表示していません。</p>
<p><a class="btn btn-outline" href="{{ route('admin.postbacks.index') }}">一覧へ戻る</a></p>
@endsection
