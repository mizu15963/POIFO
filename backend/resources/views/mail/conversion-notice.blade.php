{{-- 会員宛てのメールは、確認メール（email-verification）と同じ見出し・署名の形にそろえる。テキストメールなので、ASP から来た案件名・成果地点名は HTML エスケープせずに出す（{!! !!}） --}}
━━━━━━━━━━━━━━━━━━━━
　ポイントが{{ $statusLabel }}になりました
━━━━━━━━━━━━━━━━━━━━

ポイフォをご利用いただきありがとうございます。
@if ($status === 'pending')
ご利用いただいた広告の成果を受け付けました。
@elseif ($status === 'approved')
ご利用いただいた広告のポイントが確定しました。
@else
ご利用いただいた広告の成果が否認されました。
@endif

■ 案件名
{!! $campaignName !!}
@if ($actionName)

■ 成果地点
{!! $actionName !!}
@endif

■ ポイント
{{ number_format($points) }}P

■ 状態
{{ $statusLabel }}
@if ($occurredAt)

■ 成果の日時
{{ $occurredAt }}
@endif

@if ($campaignUrl)
■ 案件の詳細（成果条件・却下条件）
{{ $campaignUrl }}

@endif
@if ($status === 'pending')
広告主の確認が終わると確定します。判定中のポイントは交換に使えません。
@elseif ($status === 'rejected')
獲得条件を満たしていないなどの理由で、広告主が否認しました。
@endif

■ ポイント通帳（マイページ）
{{ config('poifo.front_url') }}/mypage/points/

※ このメールの受け取りは登録情報から止められます。
{{ config('poifo.front_url') }}/mypage/account/
※ このメールは送信専用のため、ご返信いただいてもお答えできません。

────────────────────
ポイフォ運営事務局
{{ config('poifo.front_url') }}/
お問い合わせ：{{ config('poifo.front_url') }}/contact/
────────────────────
