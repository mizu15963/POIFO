@extends('admin.layouts.app')
@section('title', '管理ユーザ')
@section('content')
<h1>管理ユーザ</h1>
<p class="muted">「管理者」は全部の画面と、この管理ユーザの画面を使えます。「スタッフ」はこの画面以外を使えます。自分自身の権限変更・停止・削除はできません。</p>
<p><a class="btn" href="{{ route('admin.admins.create') }}">管理ユーザを追加</a></p>
<div class="table-wrap">
<table>
    <thead>
        <tr><th>名前</th><th>メールアドレス</th><th>権限</th><th>状態</th><th>二要素認証</th><th>最終ログイン</th><th></th></tr>
    </thead>
    <tbody>
    @foreach ($admins as $a)
        <tr>
            <td>{{ $a->name }}@if ($a->is(auth('admin')->user())) <span class="badge">自分</span>@endif</td>
            <td>{{ $a->email }}</td>
            <td><span class="badge {{ $a->isOwner() ? 'badge-approved' : '' }}">{{ $a->roleLabel() }}</span></td>
            <td>@if ($a->is_active) 利用中 @else <span class="badge badge-rejected">停止中</span> @endif</td>
            <td>{{ $a->hasTwoFactor() ? '登録済み' : '未登録（次のログインで登録）' }}</td>
            <td>{{ $a->last_login_at?->format('Y-m-d H:i') ?? '—' }}</td>
            <td><a class="btn btn-outline" href="{{ route('admin.admins.edit', $a) }}">編集</a></td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
@endsection
