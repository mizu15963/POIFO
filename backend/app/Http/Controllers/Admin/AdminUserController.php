<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * 管理ユーザの一覧・追加・名前と権限の変更・停止／再開・パスワードの再設定・二要素認証のやり直し・削除（機能仕様 9.4）。
 * 管理者（owner）だけが使える。自分自身の権限変更・停止・削除・二要素認証のやり直しはできない
 * （管理者が0人になって、誰も管理ユーザを触れなくなるのを防ぐため）。
 */
class AdminUserController extends Controller
{
    private const PASSWORD_RULES = ['required', 'string', 'min:12', 'max:255', 'confirmed'];

    private const ATTRIBUTES = ['name' => '名前', 'email' => 'メールアドレス', 'role' => '権限', 'password' => 'パスワード'];

    public function __construct(private AuditLogger $audit) {}

    public function index(): View
    {
        return view('admin.admins.index', [
            'admins' => Admin::query()->orderByRaw("role = 'owner' desc")->orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.admins.create', ['adminUser' => new Admin(['role' => Admin::ROLE_STAFF])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // 削除した管理ユーザも記録として残るので、同じアドレスは使えない
            'email' => ['required', 'email', 'max:255', Rule::unique('admins', 'email')],
            'role' => ['required', Rule::in(array_keys(Admin::ROLE_LABELS))],
            'password' => self::PASSWORD_RULES,
        ], ['email.unique' => 'このメールアドレスの管理ユーザは既にいます（削除した管理ユーザを含みます）。'], self::ATTRIBUTES);

        $created = Admin::create($data + ['is_active' => true]);
        $this->audit->log($this->me(), 'admin.create', 'admin', $created->id, ['email' => $created->email, 'role' => $created->role]);

        return redirect()->route('admin.admins.index')->with('status', "{$created->name} さんを追加しました。初回ログイン時に認証アプリを登録します。パスワードは本人に安全な方法で伝えてください。");
    }

    public function edit(Admin $adminUser): View
    {
        return view('admin.admins.edit', ['adminUser' => $adminUser, 'isSelf' => $this->isSelf($adminUser)]);
    }

    public function update(Request $request, Admin $adminUser): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'role' => ['required', Rule::in(array_keys(Admin::ROLE_LABELS))],
        ], [], self::ATTRIBUTES);

        if ($this->isSelf($adminUser) && $data['role'] !== $adminUser->role) {
            return back()->withErrors(['role' => '自分の権限は変えられません。ほかの管理者に変えてもらってください。']);
        }

        $before = $adminUser->only(['name', 'role']);
        $adminUser->fill($data)->save();
        $this->audit->log($this->me(), 'admin.update', 'admin', $adminUser->id, ['before' => $before, 'after' => $adminUser->only(['name', 'role'])]);

        return back()->with('status', '保存しました。');
    }

    public function suspend(Admin $adminUser): RedirectResponse
    {
        return $this->changeOther($adminUser, 'admin.suspend', '停止しました。次の操作でログアウトされ、ログインできなくなります。', function () use ($adminUser) {
            $adminUser->forceFill(['is_active' => false, 'remember_token' => null])->save();
        });
    }

    public function resume(Admin $adminUser): RedirectResponse
    {
        return $this->changeOther($adminUser, 'admin.resume', '再開しました。', function () use ($adminUser) {
            $adminUser->forceFill(['is_active' => true])->save();
        });
    }

    public function resetPassword(Request $request, Admin $adminUser): RedirectResponse
    {
        $data = $request->validate(['password' => self::PASSWORD_RULES], [], self::ATTRIBUTES);

        $adminUser->forceFill(['password' => $data['password'], 'remember_token' => null])->save();
        $this->audit->log($this->me(), 'admin.password_reset', 'admin', $adminUser->id);

        return back()->with('status', 'パスワードを変更しました。本人に安全な方法で伝えてください。');
    }

    public function resetTwoFactor(Admin $adminUser): RedirectResponse
    {
        return $this->changeOther($adminUser, 'admin.two_factor_reset', '二要素認証をリセットしました。次のログインで認証アプリを登録し直します。', function () use ($adminUser) {
            $adminUser->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_timestep' => null])->save();
        });
    }

    public function destroy(Admin $adminUser): RedirectResponse
    {
        if ($this->isSelf($adminUser)) {
            return back()->withErrors(['admin' => '自分自身は削除できません。ほかの管理者に頼んでください。']);
        }

        $adminUser->forceFill(['is_active' => false, 'remember_token' => null])->save();
        $adminUser->delete();
        $this->audit->log($this->me(), 'admin.delete', 'admin', $adminUser->id, ['email' => $adminUser->email]);

        return redirect()->route('admin.admins.index')->with('status', "{$adminUser->name} さんを削除しました。操作ログなどの記録には名前が残ります。");
    }

    /** 自分以外の管理ユーザへの操作。自分に対しては行わない */
    private function changeOther(Admin $adminUser, string $action, string $message, callable $change): RedirectResponse
    {
        if ($this->isSelf($adminUser)) {
            return back()->withErrors(['admin' => '自分自身にはこの操作はできません。ほかの管理者に頼んでください。']);
        }

        $change();
        $this->audit->log($this->me(), $action, 'admin', $adminUser->id);

        return back()->with('status', $message);
    }

    private function isSelf(Admin $adminUser): bool
    {
        return $adminUser->is($this->me());
    }

    private function me(): Admin
    {
        return Auth::guard('admin')->user();
    }
}
