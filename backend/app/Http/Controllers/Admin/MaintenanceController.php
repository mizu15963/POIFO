<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceSchedule;
use App\Services\Admin\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * メンテナンスの予定（機能仕様 9.5、画面 A25）。予定は同時に1件だけで、登録・変更・取り消しをこの画面で行う。
 */
class MaintenanceController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function edit(): View
    {
        return view('admin.maintenance.edit', ['schedule' => MaintenanceSchedule::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at', 'after:now'],
            'campaigns_stop_at' => ['required', 'date', 'before_or_equal:starts_at'],
        ], [
            'ends_at.after' => '終了予定は開始より後で、今より後の日時にしてください。',
            'campaigns_stop_at.before_or_equal' => '案件を止める時刻は、開始と同じかそれより前にしてください。',
        ], [
            'starts_at' => '開始',
            'ends_at' => '終了予定',
            'campaigns_stop_at' => '案件を止める時刻',
        ]);
        $values = array_map(fn ($v) => Carbon::parse($v), $data);

        $schedule = MaintenanceSchedule::current();
        $action = $schedule ? 'maintenance.update' : 'maintenance.create';
        $schedule ??= new MaintenanceSchedule;
        $schedule->fill($values)->save();

        $this->audit->log(Auth::guard('admin')->user(), $action, 'maintenance_schedule', $schedule->id, [
            'starts_at' => $schedule->starts_at->toDateTimeString(),
            'ends_at' => $schedule->ends_at->toDateTimeString(),
            'campaigns_stop_at' => $schedule->campaigns_stop_at->toDateTimeString(),
        ]);

        return back()->with('status', 'メンテナンスの予定を保存しました。サイトの上部に予定が出ます。');
    }

    public function destroy(): RedirectResponse
    {
        $schedule = MaintenanceSchedule::current();
        if ($schedule) {
            $this->audit->log(Auth::guard('admin')->user(), 'maintenance.delete', 'maintenance_schedule', $schedule->id, [
                'starts_at' => $schedule->starts_at->toDateTimeString(),
                'ends_at' => $schedule->ends_at->toDateTimeString(),
            ]);
            $schedule->delete();
        }

        return back()->with('status', 'メンテナンスの予定を取り消しました。');
    }
}
