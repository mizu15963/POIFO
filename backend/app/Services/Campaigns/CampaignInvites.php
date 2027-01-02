<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignInvite;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** 招待URL限定の案件（機能仕様 4.11）の招待URLの発行・停止 */
class CampaignInvites
{
    /** 案件ID は連番で推測できるので、URL に推測できない文字列を付ける */
    public function issue(Campaign $campaign, ?string $label, ?int $adminId): CampaignInvite
    {
        return CampaignInvite::create([
            'campaign_id' => $campaign->id,
            'token' => Str::random(32),
            'label' => $label,
            'created_by' => $adminId,
        ]);
    }

    /** 止める（行は残す）。止めた URL は元に戻せない。必要なら新しく発行する */
    public function revoke(CampaignInvite $invite): void
    {
        if ($invite->revoked_at === null) {
            $invite->update(['revoked_at' => now()]);
        }
    }

    /** リクエストの ?invite=（文字列でない・長すぎる値は、ない扱い） */
    public static function tokenFrom(Request $request): ?string
    {
        $token = $request->query('invite');

        return is_string($token) && $token !== '' && strlen($token) <= 64 ? $token : null;
    }
}
