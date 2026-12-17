<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conversion;
use App\Models\Event;
use App\Models\PostbackLog;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(): View
    {
        $counts = WithdrawalRequest::query()
            ->selectRaw('status, COUNT(*) as count')
            ->whereIn('status', [WithdrawalRequest::STATUS_REQUESTED, WithdrawalRequest::STATUS_APPROVED])
            ->groupBy('status')
            ->pluck('count', 'status');

        $giftErrors = WithdrawalRequest::query()
            ->where('status', WithdrawalRequest::STATUS_APPROVED)
            ->whereNotNull('gift_error')
            ->get(['id', 'created_at']);

        return view('admin.home', [
            'requestedCount' => (int) ($counts[WithdrawalRequest::STATUS_REQUESTED] ?? 0),
            'approvedCount' => (int) ($counts[WithdrawalRequest::STATUS_APPROVED] ?? 0),
            'heldCount' => Conversion::whereNotNull('hold_reason')->count(),
            // エラー時の補填が要るもの（管理者メールを見落としても、ここで気づけるように）
            'conflictCount' => Conversion::whereNotNull('conflict_status')->count(),
            'failedPostbacks' => PostbackLog::unresolvedErrors(),
            'giftErrorCount' => $giftErrors->count(),
            // 換金一覧は申請月で絞るので、いちばん古い発行エラーの月を開く
            'giftErrorMonth' => $giftErrors->min('created_at')?->format('Y-m'),
            'failedJobCount' => DB::table((string) config('queue.failed.table', 'failed_jobs'))->count(),
            'upcomingEvents' => Event::upcoming()->orderBy('starts_at')->limit(5)->get(),
        ]);
    }
}
