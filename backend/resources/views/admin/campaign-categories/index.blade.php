@extends('admin.layouts.app')
@section('title', 'カテゴリ')
@section('content')
<h1>カテゴリ</h1>
@if ($unmapped > 0)
    <div class="card" role="alert"><strong>対応先が決まっていない ASP のカテゴリが {{ $unmapped }} 件あります。</strong> 下の「ASP のカテゴリの対応表」で対応先を選んでください。決まるまで、その案件はカテゴリなし（未分類）で出ます。</div>
@endif
<p class="muted">会員サイトの案件一覧のタブと、メニューの「カテゴリから探す」のボタンに使うカテゴリです（機能仕様 4.7）。表示名はメニューのボタンに出す短い名前で、空なら名前をそのまま出します。並び順を入れたカテゴリが先（小さいほど前）、空のカテゴリはそのあとに掲載中の件数の多い順です。掲載中の案件が0件のカテゴリはサイトに出ません。「ゲーム」のボタンは特集の印（ゲーム案件特集）の一覧につながる固定のボタンで、ここには出ません。変更は操作ログに残ります。</p>
<form method="post" action="{{ route('admin.campaign-categories.update') }}">
    @csrf @method('put')
    <div class="card">
        <div class="table-wrap"><table>
            <thead><tr><th>名前</th><th>掲載中／つながっている案件</th><th>表示名</th><th>並び順</th><th>メニューに出す</th></tr></thead>
            <tbody>
            @forelse ($rows as $i => $row)
                @php($c = $row['category'])
                <tr>
                    <td><input type="hidden" name="categories[{{ $i }}][id]" value="{{ $c->id }}"><input type="text" name="categories[{{ $i }}][name]" value="{{ old("categories.$i.name", $c->name) }}" maxlength="64" required aria-label="{{ $c->name }} の名前"></td>
                    <td>{{ $row['listed'] }}件／{{ $row['total'] }}件</td>
                    <td><input type="text" name="categories[{{ $i }}][label]" value="{{ old("categories.$i.label", $c->label) }}" maxlength="32" placeholder="{{ $c->name }}" aria-label="{{ $c->name }} の表示名"></td>
                    <td><input type="number" name="categories[{{ $i }}][sort_order]" value="{{ old("categories.$i.sort_order", $c->sort_order) }}" min="-9999" max="9999" style="max-width:6em" aria-label="{{ $c->name }} の並び順"></td>
                    <td><input type="hidden" name="categories[{{ $i }}][in_menu]" value="0"><label style="margin:0;font-weight:400"><input type="checkbox" name="categories[{{ $i }}][in_menu]" value="1" @checked(old("categories.$i.in_menu", $c->in_menu))> 出す</label></td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">まだカテゴリがありません。</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
    @if ($rows->isNotEmpty())<p><button type="submit">保存する</button></p>@endif
</form>

@php($deletable = $rows->filter(fn ($r) => $r['total'] === 0))
@if ($deletable->isNotEmpty())
    <div class="card">
        <h2>使っていないカテゴリを消す</h2>
        <p class="muted">案件が1件もつながっていないカテゴリだけ消せます。対応表でつないでいたものは「未対応」に戻ります。</p>
        @foreach ($deletable as $row)
            <form method="post" action="{{ route('admin.campaign-categories.destroy', $row['category']) }}" style="display:inline-block;margin:0 .5em .5em 0">
                @csrf @method('delete')
                <button type="submit" class="btn-outline">「{{ $row['category']->name }}」を消す</button>
            </form>
        @endforeach
    </div>
@endif

<div class="card">
    <h2>カテゴリを足す</h2>
    <form method="post" action="{{ route('admin.campaign-categories.store') }}">
        @csrf
        <label for="new-name">名前（必須、64文字まで）</label>
        <input type="text" id="new-name" name="name" value="{{ old('name') }}" maxlength="64" required>
        <label for="new-label">表示名（32文字まで、空なら名前のまま）</label>
        <input type="text" id="new-label" name="label" value="{{ old('label') }}" maxlength="32">
        <p><button type="submit">足す</button></p>
    </form>
</div>

<h2>ASP のカテゴリの対応表</h2>
<p class="muted">案件一覧 API から取り込む ASP（GF Rewards など）のカテゴリ名を、ポイフォのカテゴリにつなぎます。取り込みで知らない名前が来ると「未対応」で自動で足されます。対応先を変えると、その ASP のその名前の案件のカテゴリをすぐに付け直します。手入力・CSV の案件はここを使わず、登録するときにカテゴリを選びます。</p>
@if ($mappings->isEmpty())
    <p class="muted">まだありません（案件一覧 API から取り込んだ案件がないため）。</p>
@else
    <form method="post" action="{{ route('admin.campaign-categories.mappings.update') }}">
        @csrf @method('put')
        <div class="card">
            <div class="table-wrap"><table>
                <thead><tr><th>ASP</th><th>ASP のカテゴリ名</th><th>取り込み済みの案件</th><th>対応先のカテゴリ</th></tr></thead>
                <tbody>
                @foreach ($mappings as $i => $row)
                    @php($m = $row['mapping'])
                    <tr>
                        <td>{{ $providerNames[$m->provider] ?? $m->provider }}</td>
                        <td>{{ $m->external_name }}</td>
                        <td>{{ $row['total'] }}件</td>
                        <td>
                            <input type="hidden" name="mappings[{{ $i }}][id]" value="{{ $m->id }}">
                            <select name="mappings[{{ $i }}][campaign_category_id]" aria-label="{{ $m->external_name }} の対応先">
                                <option value="">（未対応）</option>
                                @foreach ($categoryOptions as $id => $name)
                                    <option value="{{ $id }}" @selected((string) old("mappings.$i.campaign_category_id", $m->campaign_category_id) === (string) $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </div>
        <p><button type="submit">対応表を保存する</button></p>
    </form>
@endif
@endsection
