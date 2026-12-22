<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WithdrawalRequest;
use App\Services\Admin\AuditLogger;
use App\Services\Exchange\ExchangeMethod;
use App\Services\Exchange\ExchangeMethods;
use App\Services\Withdrawals\WithdrawalException;
use App\Services\Withdrawals\WithdrawalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * 交換（換金）申請の確認。管理者が申請を確認して承認・却下する。交換先はどれもデジタルギフト®で、承認すると自動で発行して完了になる（機能仕様 7.7）。
 */
class WithdrawalController extends Controller
{
    public function __construct(private WithdrawalService $withdrawals, private AuditLogger $audit, private ExchangeMethods $methods) {}

    public function index(Request $request): View
    {
        [$month, $status, $method] = $this->filters($request);
        $requests = $this->query($month, $status, $method)->with('user')->get();

        return view('admin.withdrawals.index', [
            'month' => $month,
            'status' => $status,
            'method' => $method,
            'methodLabels' => $this->methods->all()->map(fn (ExchangeMethod $m) => $m->name)->all(),
            'requests' => $requests,
            'totals' => [
                'count' => $requests->count(),
                'amount' => $requests->sum(fn (WithdrawalRequest $r) => $r->transferYen()),
            ],
            'statusLabels' => WithdrawalRequest::STATUS_LABELS,
        ]);
    }

    /** チェックした申請をまとめて承認・却下する */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['ids.required' => '対象の申請を選んでください。']);

        $admin = Auth::guard('admin')->user();
        $done = 0;
        $errors = [];

        foreach (WithdrawalRequest::whereIn('id', $data['ids'])->orderBy('id')->get() as $withdrawal) {
            try {
                match ($data['action']) {
                    'approve' => $this->withdrawals->approve($withdrawal, $admin),
                    'reject' => $this->withdrawals->reject($withdrawal, $admin, $data['note'] ?? null),
                };
                $this->audit->log($admin, 'withdrawal.'.$data['action'], 'withdrawal_request', $withdrawal->id, array_filter(['note' => $data['note'] ?? null]));
                $done++;
            } catch (WithdrawalException $e) {
                $errors[] = $e->getMessage();
            }
        }

        $label = ['approve' => '承認', 'reject' => '却下'][$data['action']];

        $response = back()->with('status', "{$done} 件を{$label}しました。");

        return $errors ? $response->withErrors($errors) : $response;
    }

    /** @return array{0: CarbonImmutable, 1: ?string, 2: ?string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'status' => ['nullable', Rule::in(array_merge(array_keys(WithdrawalRequest::STATUS_LABELS), ['all']))],
            // 設定から消した交換先の申請も絞り込めるよう、値は文字列なら受け付ける
            'method' => ['nullable', 'string', 'max:40'],
        ]);

        $month = isset($data['month'])
            ? CarbonImmutable::createFromFormat('!Y-m', $data['month'])
            : CarbonImmutable::now()->startOfMonth();
        $status = $data['status'] ?? null;

        $method = $data['method'] ?? null;

        return [$month, $status === 'all' ? null : $status, $method === 'all' ? null : $method];
    }

    /** 申請日がその月の申請（月末の締めで、その月に出た申請をまとめて確認する） */
    private function query(CarbonImmutable $month, ?string $status, ?string $method = null): Builder
    {
        return WithdrawalRequest::query()
            ->whereBetween('created_at', [$month->startOfMonth(), $month->endOfMonth()])
            ->when($status, fn (Builder $q) => $q->where('status', $status))
            ->when($method, fn (Builder $q) => $q->where('exchange_method', $method))
            ->orderBy('id');
    }
}
