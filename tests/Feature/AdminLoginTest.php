<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 管理者はログインして管理者用の勤怠一覧へ移動する。
     */
    public function test_an_admin_can_log_in(): void
    {
        // 準備：管理者を保存する。
        $admin = new User();
        $admin->name = '管理者テストユーザー';
        $admin->email = 'admin-test@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        // 実行：管理者用の入口へ正しい情報を送る。
        $response = $this->post('/admin/login', [
            'email' => 'admin-test@example.com',
            'password' => 'password123',
        ]);

        // 確認：管理者の勤怠一覧へ移動する。
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(
            route('admin.attendance.index')
        );

        // 確認：準備した管理者本人でログインしている。
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 一般ユーザーは管理者用の入口からログインできない。
     */
    public function test_a_regular_user_cannot_log_in_through_the_admin_login(): void
    {
        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = '一般テストユーザー';
        $user->email = 'user-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 実行：正しい一般ユーザー情報を管理者用の入口へ送る。
        $response = $this->from('/admin/login')
            ->post('/admin/login', [
                'email' => 'user-test@example.com',
                'password' => 'password123',
            ]);

        // 確認：管理者ログイン画面へ戻り、エラーになる。
        $response->assertRedirect(route('admin.login'));
        $response->assertSessionHasErrors([
            'email' => 'ログイン情報が登録されていません',
        ]);

        // 確認：ログインしていない。
        $this->assertGuest();
    }

    /**
     * 入力不備や誤った情報では管理者としてログインできない。
     *
     * @dataProvider invalidAdminLoginDataProvider
     */
    public function test_invalid_admin_login_is_rejected(
        array $overrides,
        string $field,
        string $message
    ): void {
        // 準備：正しいログイン情報を持つ管理者を保存する。
        $admin = new User();
        $admin->name = '管理者テストユーザー';
        $admin->email = 'admin-test@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        // 確認したい項目だけ、正常な入力から置き換える。
        $input = array_replace([
            'email' => 'admin-test@example.com',
            'password' => 'password123',
        ], $overrides);

        // 実行：管理者用の入口へログイン情報を送る。
        $response = $this->from('/admin/login')
            ->post('/admin/login', $input);

        // 確認：管理者ログイン画面へ戻り、指定のエラーになる。
        $response->assertRedirect(route('admin.login'));
        $response->assertSessionHasErrors([
            $field => $message,
        ]);

        // 確認：ログインしていない。
        $this->assertGuest();
    }

    /**
     * 管理者ログインの失敗を確認するためのデータ。
     *
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function invalidAdminLoginDataProvider(): array
    {
        return [
            'メールアドレスが未入力' => [
                ['email' => ''],
                'email',
                'メールアドレスを入力してください',
            ],
            'メール形式ではない' => [
                ['email' => 'invalid-email'],
                'email',
                'メールアドレスはメール形式で入力してください',
            ],
            'パスワードが未入力' => [
                ['password' => ''],
                'password',
                'パスワードを入力してください',
            ],
            'メールアドレスが未登録' => [
                ['email' => 'unknown-admin@example.com'],
                'email',
                'ログイン情報が登録されていません',
            ],
            'パスワードが間違っている' => [
                ['password' => 'wrong-password'],
                'email',
                'ログイン情報が登録されていません',
            ],
        ];
    }
}
