<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LogoutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 一般ユーザーはログアウト後に勤怠登録画面へアクセスできない。
     */
    public function test_a_user_can_log_out(): void
    {
        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = '一般テストユーザー';
        $user->email = 'logout-user@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 準備：このユーザーでログインした状態にする。
        $this->actingAs($user);

        // 実行：一般ユーザー用のログアウト処理へ送信する。
        $response = $this->post('/logout');

        // 確認：ログイン画面へ移動し、未ログインになる。
        $response->assertRedirect(route('login'));
        $this->assertGuest();

        // 確認：勤怠登録画面へ直接アクセスしてもログインが必要。
        $this->get('/attendance')
            ->assertRedirect(route('login'));
    }

    /**
     * 管理者はログアウト後に管理者の勤怠一覧へアクセスできない。
     */
    public function test_an_admin_can_log_out(): void
    {
        // 準備：管理者を保存する。
        $admin = new User();
        $admin->name = '管理者テストユーザー';
        $admin->email = 'logout-admin@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        // 準備：この管理者でログインした状態にする。
        $this->actingAs($admin);

        // 実行：管理者用のログアウト処理へ送信する。
        $response = $this->post('/admin/logout');

        // 確認：管理者ログイン画面へ移動し、未ログインになる。
        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();

        // 確認：管理者の勤怠一覧へ直接アクセスしてもログインが必要。
        $this->get('/admin/attendance/list')
            ->assertRedirect(route('admin.login'));
    }
}
