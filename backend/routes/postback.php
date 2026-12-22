<?php

use App\Http\Controllers\PostbackController;
use App\Http\Middleware\VerifyPostbackSource;
use Illuminate\Support\Facades\Route;

// 秘密の文字列と送信元 IP は受け口（ASP）ごと（config poifo.postback.sources）。API 用 CloudFront の Function でも
// 受け口（URL の3つ目の区切り）ごとに IP を確かめる（docs/infra/README.md）。CloudFront 側は未設定のこともあるので、ここでも必ず確かめる

// afb のリアルタイムポストバック（機能仕様 6.7）: https://api.<domain>/postback/<afb 用の秘密の文字列>/afb
Route::get('/{token}/afb', [PostbackController::class, 'afb'])
    ->middleware(VerifyPostbackSource::class.':afb')
    ->where('token', '[A-Za-z0-9_-]{1,128}');

// GF Rewards（2026-12-04 提携終了。IP 許可リストを空にして全て拒否）: https://api.<domain>/postback/<秘密の文字列>/gf-rewards
Route::match(['get', 'post'], '/{token}/gf-rewards', [PostbackController::class, 'gfRewards'])
    ->middleware(VerifyPostbackSource::class.':gf_rewards')
    ->where('token', '[A-Za-z0-9_-]{1,128}');

// AD.TRACK のキックバック（機能仕様 6.6）: https://api.<domain>/postback/<秘密の文字列>/adtrack/{auto|pending|approved|rejected}
// の4本をセレスに登録する（実際の URL はリポジトリに書かない）
Route::get('/{token}/adtrack/{kind}', [PostbackController::class, 'adTrack'])
    ->middleware(VerifyPostbackSource::class.':adtrack')
    ->where('token', '[A-Za-z0-9_-]{1,128}')
    ->where('kind', '[A-Za-z0-9_-]{1,32}'); // 4種類以外は KickbackHandler が 400 にする（設定ミスに気付いてもらう）
