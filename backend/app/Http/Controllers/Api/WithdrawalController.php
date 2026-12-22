<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WithdrawalRequest;
use App\Services\Exchange\ExchangeMethods;
use App\Services\Points\PointBalance;
use App\Services\Withdrawals\WithdrawalException;
use App\Services\Withdrawals\WithdrawalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 会員のポイント交換（換金）の申請。交換先はデジタルギフトで発行する「銀行振込」「デジタルギフト」（機能仕様 7.7）。
 * 交換先の一覧と条件は GET /v1/exchange-methods。
 */
class WithdrawalController extends Controller
{
    /**
     * 交換申請の履歴（全交換先、新しい順に50件）。交換先ごとの条件は GET /v1/exchange-methods。
     */
    public function index(Request $request, PointBalance $balance): JsonResponse
    {
        $user = $request->user();
        $items = WithdrawalRequest::where('user_id', $user->id)->latest('id')->limit(50)->get();

        return response()->json([
            'data' => $items->map(fn (WithdrawalRequest $r) => [
                'id' => $r->id,
                'exchange_method' => $r->exchange_method,
                'exchange_method_name' => $r->exchangeMethodName(),
                'points' => $r->points,
                'amount_yen' => $r->transferYen(),
                // 会員には「却下」を「取り消し（ポイント返却）」として見せる
                'status' => $r->status,
                'created_at' => $r->created_at->toIso8601String(),
                'paid_at' => $r->paid_at?->toIso8601String(),
                // デジタルギフトの受け取り用URLと有効期限（発行済みのものだけ。本人にだけ返す）
                'gift' => self::gift($r),
            ]),
            'meta' => [
                'available_points' => $balance->for($user)['available'],
            ],
        ]);
    }

    /**
     * 交換を申請する。
     *
     * method は交換先コード（dg_bank・digital_gift）。申請した時点でポイントを残高から引く。
     */
    public function store(Request $request, WithdrawalService $withdrawals, ExchangeMethods $methods): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'string', Rule::in($methods->visible()->keys()->all())],
        ], ['method.in' => 'この交換先は選べません。'], ['points' => 'ポイント', 'method' => '交換先']);

        try {
            $withdrawal = $withdrawals->request($request->user(), (int) $data['points'], $data['method']);
        } catch (WithdrawalException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }

        return response()->json(['data' => [
            'id' => $withdrawal->id,
            'exchange_method' => $withdrawal->exchange_method,
            'exchange_method_name' => $withdrawal->exchangeMethodName(),
            'points' => $withdrawal->points,
            'amount_yen' => $withdrawal->transferYen(),
            'status' => $withdrawal->status,
        ]], 201);
    }

    /** @return array{url: string, expires_at: string|null}|null */
    private static function gift(WithdrawalRequest $r): ?array
    {
        if (! $r->isDigitalGift() || $r->status !== WithdrawalRequest::STATUS_PAID || ! $r->gift_url) {
            return null;
        }

        return ['url' => $r->gift_url, 'expires_at' => $r->gift_expires_at?->toIso8601String()];
    }
}
