<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 認証済みの一般ユーザーはログインして勤怠登録画面へ移動する。
     */
    public function test_a_verified_user_can_log_in(): void
    {
        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = 'ログインテストユーザー';
        $user->email = 'login-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 実行：ログインフォームと同じ送信先へデータを送る。
        $response = $this->post('/login', [
            'email' => 'login-test@example.com',
            'password' => 'password123',
        ]);

        // 確認：ログインに成功して、勤怠登録画面へ移動する。
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('attendance.index'));

        $this->assertAuthenticatedAs($user);
    }

    /**
     * 未認証の一般ユーザーはログイン後にメール認証へ案内される。
     */
    public function test_an_unverified_user_is_redirected_to_email_verification(): void
    {
        // 準備：メール未認証の一般ユーザーを保存する。
        $user = new User();
        $user->name = '未認証テストユーザー';
        $user->email = 'unverified-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = null;
        $user->save();

        // 実行：正しいログイン情報を送る。
        $response = $this->post('/login', [
            'email' => 'unverified-test@example.com',
            'password' => 'password123',
        ]);

        // 確認：ログインには成功し、メール認証へ案内される。
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('verification.notice'));

        $this->assertAuthenticatedAs($user);

        // 確認：勤怠登録画面へ直接アクセスしても認証へ案内される。
        $this->get('/attendance')
            ->assertRedirect(route('verification.notice'));
    }

    /**
     * 入力不備や誤ったログイン情報ではログインできない。
     *
     * @dataProvider invalidLoginDataProvider
     */
    public function test_invalid_login_is_rejected(
        array $overrides,
        string $field,
        string $message
    ): void {
        // 準備：正しいログイン情報を持つ一般ユーザーを保存する。
        $user = new User();
        $user->name = 'ログインテストユーザー';
        $user->email = 'login-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 確認したい項目だけ、正常な入力から置き換える。
        $input = array_replace([
            'email' => 'login-test@example.com',
            'password' => 'password123',
        ], $overrides);

        // 実行：ログイン情報を送る。
        $response = $this->from('/login')
            ->post('/login', $input);

        // 確認：エラーになり、ログイン画面へ戻る。
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors([
            $field => $message,
        ]);

        // 確認：ログインしていない。
        $this->assertGuest();
    }

    /**
     * ログイン失敗を確認するためのデータ。
     *
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function invalidLoginDataProvider(): array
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
                ['email' => 'unknown@example.com'],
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

    /**
     * 管理者は一般ユーザー用の入口からログインできない。
     */
    public function test_an_admin_cannot_log_in_through_the_user_login(): void
    {
        // 準備：管理者を保存する。
        $admin = new User();
        $admin->name = '管理者テストユーザー';
        $admin->email = 'admin-test@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        // 実行：正しい管理者情報を一般ユーザー用の入口へ送る。
        $response = $this->from('/login')
            ->post('/login', [
                'email' => 'admin-test@example.com',
                'password' => 'password123',
            ]);

        // 確認：ログインが拒否される。
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors([
            'email' => 'ログイン情報が登録されていません',
        ]);

        $this->assertGuest();
    }
}
