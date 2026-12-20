@extends('admin.layouts.app')
@section('title', 'メンテナンス予定')
@section('content')
<h1>メンテナンス予定</h1>
<div class="card">
    <p>登録すると、サイトの全ページの上部に予定を出します。「案件を止める時刻」を過ぎると、案件詳細のボタンと広告への移動（オファーウォールを含む）を止めます。終了予定を過ぎると、予定は自動で消えます。</p>
    <p class="muted">メンテナンス自体の開始・終了はここでは切り替わりません。GitHub の Variables の <code>MAINTENANCE_MODE</code> を変えて、更新ワークフローを実行してください（docs/server/README.md「メンテナンス」）。お知らせ一覧への記事は「お知らせ」から別に登録してください。</p>
</div>

@if ($schedule)
    <div class="card">
        <p><strong>今の予定</strong>: {{ $schedule->starts_at->format('Y-m-d H:i') }} 〜 {{ $schedule->ends_at->format('Y-m-d H:i') }}（案件を止める時刻 {{ $schedule->campaigns_stop_at->format('Y-m-d H:i') }}）</p>
        <p>{{ $schedule->campaignsStopped() ? '今は案件への移動を止めています。' : '案件への移動はまだ止めていません。' }}</p>
    </div>
@endif

<form method="post" action="{{ route('admin.maintenance.update') }}" class="card">
    @csrf
    @method('put')
    <div class="grid2">
        <div>
            <label for="starts_at">開始（必須）</label>
            <input id="starts_at" type="datetime-local" name="starts_at" required value="{{ old('starts_at', $schedule?->starts_at->format('Y-m-d\TH:i')) }}">
        </div>
        <div>
            <label for="ends_at">終了予定（必須）</label>
            <input id="ends_at" type="datetime-local" name="ends_at" required value="{{ old('ends_at', $schedule?->ends_at->format('Y-m-d\TH:i')) }}">
        </div>
        <div>
            <label for="campaigns_stop_at">案件を止める時刻（必須。開始と同じかそれより前）</label>
            <input id="campaigns_stop_at" type="datetime-local" name="campaigns_stop_at" required value="{{ old('campaigns_stop_at', $schedule?->campaigns_stop_at->format('Y-m-d\TH:i')) }}">
        </div>
    </div>
    <p><button type="submit">{{ $schedule ? '予定を変更する' : '予定を登録する' }}</button></p>
</form>

@if ($schedule)
    <form method="post" action="{{ route('admin.maintenance.destroy') }}" onsubmit="return confirm('メンテナンスの予定を取り消しますか？サイトの上部の表示も消えます。');">
        @csrf
        @method('delete')
        <p><button type="submit" class="btn-outline">予定を取り消す</button></p>
    </form>
@endif
@endsection
