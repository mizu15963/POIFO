<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * ログイン中の会員がサイトを使った日を記録する（KPI の利用者数。docs/specs/functional-spec.md 9.3）。
 * 1日1回だけ書き込む: users.last_active_on が今日でなければ今日に変え、変えられたリクエストだけが
 * user_active_days に行を足す（複数台・同時リクエストでも二重にならないよう、条件付き UPDATE と insertOrIgnore で守る）。
 * 日付は日本時間（APP_TIMEZONE）で区切る。
 */
class RecordMemberActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            $today = now()->toDateString();

            if ($user->last_active_on?->toDateString() !== $today) {
                $changed = DB::table('users')
                    ->where('id', $user->id)
                    ->where(fn ($q) => $q->whereNull('last_active_on')->orWhere('last_active_on', '<>', $today))
                    ->update(['last_active_on' => $today]);

                if ($changed > 0) {
                    DB::table('user_active_days')->insertOrIgnore(['active_on' => $today, 'user_id' => $user->id]);
                }

                $user->setRawAttributes(array_merge($user->getAttributes(), ['last_active_on' => $today]), true);
            }
        }

        return $next($request);
    }
}
