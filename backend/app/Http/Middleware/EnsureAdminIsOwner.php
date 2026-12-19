<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理ユーザの追加・権限変更・削除は「管理者」だけ（機能仕様 9.4）。スタッフには 403 を返す。
 */
class EnsureAdminIsOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Auth::guard('admin')->user()?->isOwner(), 403, 'この画面は管理者だけが使えます。');

        return $next($request);
    }
}
