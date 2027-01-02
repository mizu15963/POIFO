<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignInvite;
use App\Services\Admin\AuditLogger;
use App\Services\Campaigns\CampaignInvites;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** 招待URL限定の案件の招待URL（機能仕様 4.11） */
class CampaignInviteController extends Controller
{
    public function __construct(private AuditLogger $audit, private CampaignInvites $invites) {}

    public function index(Campaign $campaign): View
    {
        return view('admin.campaigns.invites', [
            'campaign' => $campaign,
            'available' => Campaign::available()->whereKey($campaign->id)->exists(),
            'invites' => $campaign->invites()->with('creator')->latest('id')->paginate(50),
        ]);
    }

    public function store(Request $request, Campaign $campaign): RedirectResponse
    {
        $data = $request->validate(['label' => ['nullable', 'string', 'max:100']], [], ['label' => 'メモ']);
        if (! $campaign->is_invite_only) {
            return back()->withErrors(['label' => '招待URL限定の案件ではありません。案件一覧で「招待URL限定」にしてから発行してください。']);
        }

        $admin = Auth::guard('admin')->user();
        $invite = $this->invites->issue($campaign, $data['label'] ?? null, $admin->id);
        $this->audit->log($admin, 'campaign.invite_issue', 'campaign', $campaign->id, ['invite_id' => $invite->id, 'label' => $invite->label]);

        return redirect()->route('admin.campaigns.invites.index', $campaign)->with('status', '招待URLを発行しました。');
    }

    public function revoke(Campaign $campaign, CampaignInvite $invite): RedirectResponse
    {
        abort_unless($invite->campaign_id === $campaign->id, 404);

        $this->invites->revoke($invite);
        $this->audit->log(Auth::guard('admin')->user(), 'campaign.invite_revoke', 'campaign', $campaign->id, ['invite_id' => $invite->id, 'label' => $invite->label]);

        return back()->with('status', '招待URLを停止しました。');
    }
}
