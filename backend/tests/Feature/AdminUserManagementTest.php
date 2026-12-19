<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// 管理ユーザの追加・権限変更・停止・削除（docs/specs/functional-spec.md 9.4）
class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    private Admin $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = Admin::factory()->owner()->create();
    }

    private function as(Admin $admin): static
    {
        return $this->actingAs($admin, 'admin')->asAdminHost();
    }

    public function test_only_owners_can_open_admin_user_pages(): void
    {
        $staff = Admin::factory()->create();

        $this->as($this->owner)->get('/admins')->assertOk()->assertSee($staff->email);
        $this->as($this->owner)->get('/')->assertOk()->assertSee('管理ユーザ');

        $this->as($staff)->get('/admins')->assertForbidden();
        $this->as($staff)->get("/admins/{$this->owner->id}/edit")->assertForbidden();
        $this->as($staff)->post('/admins', [])->assertForbidden();
        // スタッフもほかの画面は使えて、ヘッダーに管理ユーザのリンクは出ない
        $this->as($staff)->get('/members')->assertOk()->assertDontSee('/admins"', false);
    }

    public function test_owner_creates_an_admin_user(): void
    {
        $this->as($this->owner)->post('/admins', [
            'name' => '新しい人', 'email' => 'New@Example.com', 'role' => 'staff',
            'password' => 'long-enough-pass', 'password_confirmation' => 'long-enough-pass',
        ])->assertRedirect('/admins');

        $created = Admin::firstWhere('email', 'new@example.com');
        $this->assertNotNull($created);
        $this->assertSame('staff', $created->role);
        $this->assertTrue(Hash::check('long-enough-pass', $created->password));
        $this->assertFalse($created->hasTwoFactor());
        $this->assertDatabaseHas('admin_audit_logs', ['admin_id' => $this->owner->id, 'action' => 'admin.create', 'target_id' => $created->id]);
    }

    public function test_create_rejects_short_password_and_used_email_including_deleted(): void
    {
        $deleted = Admin::factory()->create(['email' => 'gone@example.com']);
        $deleted->delete();

        $this->as($this->owner)->post('/admins', [
            'name' => 'x', 'email' => 'gone@example.com', 'role' => 'staff',
            'password' => 'short', 'password_confirmation' => 'short',
        ])->assertSessionHasErrors(['email', 'password']);
    }

    public function test_owner_changes_role_but_not_their_own(): void
    {
        $staff = Admin::factory()->create();

        $this->as($this->owner)->put("/admins/{$staff->id}", ['name' => '名前変更', 'role' => 'owner'])->assertSessionHasNoErrors();
        $this->assertSame('owner', $staff->fresh()->role);
        $this->assertSame('名前変更', $staff->fresh()->name);

        $this->as($this->owner)->put("/admins/{$this->owner->id}", ['name' => $this->owner->name, 'role' => 'staff'])->assertSessionHasErrors('role');
        $this->assertSame('owner', $this->owner->fresh()->role);
    }

    public function test_suspended_admin_is_logged_out_and_can_be_resumed(): void
    {
        $staff = Admin::factory()->create();

        $this->as($this->owner)->post("/admins/{$staff->id}/suspend")->assertSessionHasNoErrors();
        $this->assertFalse($staff->fresh()->is_active);

        $this->as($staff->fresh())->get('/members')->assertRedirect('/login');
        $this->assertGuest('admin');

        $this->as($this->owner)->post("/admins/{$staff->id}/resume");
        $this->assertTrue($staff->fresh()->is_active);
    }

    public function test_owner_cannot_suspend_delete_or_reset_themselves(): void
    {
        foreach (['suspend', 'two-factor-reset'] as $action) {
            $this->as($this->owner)->post("/admins/{$this->owner->id}/{$action}")->assertSessionHasErrors('admin');
        }
        $this->as($this->owner)->delete("/admins/{$this->owner->id}")->assertSessionHasErrors('admin');

        $owner = $this->owner->fresh();
        $this->assertTrue($owner->is_active);
        $this->assertNull($owner->deleted_at);
    }

    public function test_deleted_admin_disappears_cannot_log_in_and_keeps_logs(): void
    {
        $staff = Admin::factory()->create(['email' => 'staff@example.com']);
        AdminAuditLog::create(['admin_id' => $staff->id, 'action' => 'login']);

        $this->as($this->owner)->delete("/admins/{$staff->id}")->assertRedirect('/admins');

        $this->assertSoftDeleted('admins', ['id' => $staff->id]);
        $this->as($this->owner)->get('/admins')->assertDontSee('staff@example.com');
        $this->assertSame($staff->name, AdminAuditLog::where('action', 'login')->first()->admin->name);

        $this->asAdminHost()->post('/logout');
        $this->asAdminHost()->post('/login', ['email' => 'staff@example.com', 'password' => 'correct-horse-battery'])->assertSessionHasErrors('email');
    }

    public function test_password_and_two_factor_reset(): void
    {
        $staff = Admin::factory()->withTwoFactor('JBSWY3DPEHPK3PXP')->create();

        $this->as($this->owner)->post("/admins/{$staff->id}/password", ['password' => 'brand-new-password', 'password_confirmation' => 'brand-new-password'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('brand-new-password', $staff->fresh()->password));

        $this->as($this->owner)->post("/admins/{$staff->id}/two-factor-reset")->assertSessionHasNoErrors();
        $this->assertFalse($staff->fresh()->hasTwoFactor());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.two_factor_reset', 'target_id' => $staff->id]);
    }
}
