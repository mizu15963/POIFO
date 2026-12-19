@extends('admin.layouts.app')
@section('title', '管理ユーザの編集')
@section('content')
<h1>{{ $adminUser->name }} <span class="muted">{{ $adminUser->email }}</span></h1>
<p class="muted">状態: {{ $adminUser->is_active ? '利用中' : '停止中' }} ／ 二要素認証: {{ $adminUser->hasTwoFactor() ? '登録済み' : '未登録' }} ／ 最終ログイン: {{ $adminUser->last_login_at?->format('Y-m-d H:i') ?? '—' }}</p>

<form method="post" action="{{ route('admin.admins.update', $adminUser) }}" class="card" style="max-width:640px">
    @csrf
    @method('put')
    <h2>名前・権限</h2>
    <label for="name">名前（必須・100文字まで）</label>
    <input id="name" type="text" name="name" maxlength="100" required value="{{ old('name', $adminUser->name) }}">
    @if ($isSelf)
        <input type="hidden" name="role" value="{{ $adminUser->role }}">
        @include('admin.admins.role-select', ['current' => $adminUser->role, 'disabled' => true])
        <p class="muted">自分の権限は変えられません。</p>
    @else
        @include('admin.admins.role-select', ['current' => old('role', $adminUser->role)])
    @endif
    <p><button type="submit">保存</button></p>
</form>

<form method="post" action="{{ route('admin.admins.password', $adminUser) }}" class="card" style="max-width:640px">
    @csrf
    <h2>パスワードの再設定</h2>
    <label for="password">新しいパスワード（12文字以上）</label>
    <input id="password" type="password" name="password" minlength="12" required autocomplete="new-password">
    <label for="password_confirmation">新しいパスワード（もう一度）</label>
    <input id="password_confirmation" type="password" name="password_confirmation" minlength="12" required autocomplete="new-password">
    <p><button type="submit">パスワードを変更</button></p>
</form>

@unless ($isSelf)
<div class="card" style="max-width:640px">
    <h2>二要素認証・停止・削除</h2>
    <form method="post" action="{{ route('admin.admins.two-factor-reset', $adminUser) }}" onsubmit="return confirm('二要素認証をリセットしますか？次のログインで認証アプリを登録し直します。')">
        @csrf
        <p><button type="submit" class="btn-outline">二要素認証をリセット</button> <span class="muted">スマホの紛失・機種変更のとき</span></p>
    </form>
    @if ($adminUser->is_active)
        <form method="post" action="{{ route('admin.admins.suspend', $adminUser) }}" onsubmit="return confirm('停止しますか？ログインできなくなります。')">
            @csrf
            <p><button type="submit" class="btn-outline">停止する</button> <span class="muted">一時的に使えなくする。あとで再開できます</span></p>
        </form>
    @else
        <form method="post" action="{{ route('admin.admins.resume', $adminUser) }}">
            @csrf
            <p><button type="submit" class="btn-outline">再開する</button></p>
        </form>
    @endif
    <form method="post" action="{{ route('admin.admins.destroy', $adminUser) }}" onsubmit="return confirm('この管理ユーザを削除しますか？元に戻せません。')">
        @csrf
        @method('delete')
        <p><button type="submit" class="btn-danger">削除する</button> <span class="muted">一覧から消え、ログインできなくなります。操作ログなどの記録には名前が残ります。同じメールアドレスでは追加し直せません</span></p>
    </form>
</div>
@endunless
<p><a class="btn btn-outline" href="{{ route('admin.admins.index') }}">一覧に戻る</a></p>
@endsection
