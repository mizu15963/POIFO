@extends('admin.layouts.app')
@section('title', '管理ユーザの追加')
@section('content')
<h1>管理ユーザの追加</h1>
<form method="post" action="{{ route('admin.admins.store') }}" class="card" style="max-width:640px">
    @csrf
    <label for="name">名前（必須・100文字まで）</label>
    <input id="name" type="text" name="name" maxlength="100" required value="{{ old('name') }}">
    <label for="email">メールアドレス（必須。ログインに使います）</label>
    <input id="email" type="email" name="email" maxlength="255" required value="{{ old('email') }}">
    @include('admin.admins.role-select', ['current' => old('role', $adminUser->role)])
    <label for="password">初期パスワード（必須・12文字以上）</label>
    <input id="password" type="password" name="password" minlength="12" required autocomplete="new-password">
    <label for="password_confirmation">初期パスワード（もう一度）</label>
    <input id="password_confirmation" type="password" name="password_confirmation" minlength="12" required autocomplete="new-password">
    <p class="muted">このパスワードは本人に安全な方法で伝えてください（メールに書かない）。初回ログインで認証アプリ（二要素認証）を登録すると使えるようになります。</p>
    <p><button type="submit">追加する</button> <a class="btn btn-outline" href="{{ route('admin.admins.index') }}">戻る</a></p>
</form>
@endsection
