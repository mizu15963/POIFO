{{-- テキストメールなので、入力された文字は HTML エスケープせずにそのまま出す（{!! !!}） --}}
お問い合わせフォームから届きました。このメールに返信すると、送った人に返せます。

■ 種類
{{ $data['category'] }}

■ お名前
{!! $data['name'] !!}

■ メールアドレス
{!! $data['email'] !!}
@foreach ($data['details'] as $label => $value)

■ {{ $label }}
{!! $value !!}
@endforeach

■ 会員
@if ($data['member_uid'])
会員ID: {{ $data['member_uid'] }}（登録日 {{ $data['member_registered_at'] }}・{{ $data['member_status'] }}）
@else
ログインせずに送信
@endif

■ お問い合わせ内容
{!! $data['body'] !!}

---
送信日時: {{ $data['sent_at'] }}
