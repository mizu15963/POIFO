<?php

namespace App\Services\Conversions;

use App\Models\Conversion;

/**
 * 成果を案件情報と突き合わせる（ASP ごと）。会員不明の保留に会員を付けたとき（機能仕様 6.5）に、
 * 保存してある通知（conversions.last_payload）で突き合わせ直すのに使う。
 */
interface CampaignMatcher
{
    /** @return array{0: ?string, 1: ?int} [保留の理由（問題なければ null）, 案件情報のポイント数（null 可）] */
    public function recheck(Conversion $conversion): array;
}
