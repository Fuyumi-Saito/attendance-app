<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 未ログインでは勤怠登録画面へアクセスできない。
     */
    public function test_a_guest_is_redirected_to_the_user_login(): void
    {
        $response = $this->get('/attendance');

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * 未ログインでは管理者の勤怠一覧へアクセスできない。
     */
    public function test_a_guest_is_redirected_to_the_admin_login(): void
    {
        $response = $this->get('/admin/attendance/list');

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    /**
     * 一般ユーザーは管理者の勤怠一覧へアクセスできない。
     */
    public function test_a_regular_user_cannot_access_the_admin_attendance_list(): void
    {
        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = '一般テストユーザー';
        $user->email = 'access-user@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        $this->actingAs($user);

        // 実行：管理者の勤怠一覧を直接開く。
        $response = $this->get('/admin/attendance/list');

        // 確認：権限がないため403になる。
        $response->assertForbidden();

        // アクセス拒否後も、一般ユーザーとしてログインしている。
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 管理者は一般ユーザーの勤怠登録画面へアクセスできない。
     */
    public function test_an_admin_cannot_access_the_user_attendance_page(): void
    {
        // 準備：メール認証済みの管理者を保存する。
        $admin = new User();
        $admin->name = '管理者テストユーザー';
        $admin->email = 'access-admin@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        $this->actingAs($admin);

        // 実行：一般ユーザーの勤怠登録画面を直接開く。
        $response = $this->get('/attendance');

        // 確認：権限がないため403になる。
        $response->assertForbidden();

        $this->assertAuthenticatedAs($admin);
    }
}
