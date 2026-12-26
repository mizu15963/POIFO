@extends('admin.layouts.app')
@section('title', '個別お知らせを送る')
@section('content')
<h1>個別お知らせを送る</h1>
<form method="post" action="{{ route('admin.member-notices.store') }}" class="card" onsubmit="return confirm('入力した会員にお知らせを送ります。すぐに届きます。よろしいですか？')">
    @csrf
    <label for="uids">宛先の会員ID（必須。複数のときは改行で区切る。{{ \App\Http\Controllers\Admin\MemberNoticeController::MAX_RECIPIENTS }}人まで）</label>
    <textarea id="uids" name="uids" required style="min-height:80px">{{ old('uids', $uids) }}</textarea>
    <label for="title">タイトル（必須・100文字まで）</label>
    <input id="title" type="text" name="title" maxlength="100" required value="{{ old('title') }}">
    <label for="body">本文（必須・5,000文字まで。HTML は使えません。改行はそのまま出て、URL は自動でリンクになります）</label>
    <textarea id="body" name="body" maxlength="5000" required style="min-height:200px">{{ old('body') }}</textarea>
    <p class="muted">会員サイトのお知らせの「あなた宛て」に出ます。メールや LINE では届きません。</p>
    <p><button type="submit">送る</button> <a class="btn btn-outline" href="{{ route('admin.member-notices.index') }}">戻る</a></p>
</form>
@endsection
