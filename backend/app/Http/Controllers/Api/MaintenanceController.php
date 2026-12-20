<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceSchedule;
use Illuminate\Http\JsonResponse;

/**
 * メンテナンスの予定（機能仕様 9.5）。ログインしなくても読める。
 */
class MaintenanceController extends Controller
{
    /**
     * 今のメンテナンスの予定。
     *
     * 終了予定を過ぎていない予定が登録されていれば返し、なければ `data` は null。
     * サイトの上部のお知らせバー、案件詳細の一時停止、メンテナンス画面の終了予定時刻に使う。
     * メンテナンス中（CloudFront で止めている間・artisan down 中）もこの API だけは通す。
     * `campaigns_stopped` が true の間は、案件への遷移（/go/）を止めている。
     */
    public function show(): JsonResponse
    {
        $schedule = MaintenanceSchedule::current();

        return response()->json([
            'data' => $schedule ? [
                'starts_at' => $schedule->starts_at->toIso8601String(),
                'ends_at' => $schedule->ends_at->toIso8601String(),
                'campaigns_stop_at' => $schedule->campaigns_stop_at->toIso8601String(),
                'campaigns_stopped' => $schedule->campaignsStopped(),
            ] : null,
        ])->header('Cache-Control', 'no-store');
    }
}
