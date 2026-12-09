<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 正しい入力で一般ユーザーを登録し、メール認証へ案内する。
     */
    public function test_a_user_can_register_with_valid_input(): void
    {
        // 準備：通知の送信をテスト用に置き換える。
        Notification::fake();

        // 実行：会員登録フォームと同じ送信先へデータを送る。
        $response = $this->post('/register', [
            'name' => '登録テストユーザー',
            'email' => 'register-test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        // 確認：入力エラーがなく、メール認証誘導画面へ移動する。
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('verification.notice'));

        // 確認：ユーザーが1件保存されている。
        $this->assertDatabaseCount('users', 1);

        $this->assertDatabaseHas('users', [
            'name' => '登録テストユーザー',
            'email' => 'register-test@example.com',
            'admin_status' => false,
            'email_verified_at' => null,
        ]);

        $user = User::where('email', 'register-test@example.com')
            ->firstOrFail();

        // 確認：パスワードがハッシュ化されている。
        $this->assertNotSame('password123', $user->password);
        $this->assertTrue(
            Hash::check('password123', $user->password)
        );

        // 確認：登録したユーザーでログインしている。
        $this->assertAuthenticatedAs($user);

        // 確認：メール認証の通知が登録ユーザー宛てに送られる。
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    /**
     * 不正な入力ではエラーになり、ユーザーが登録されない。
     *
     * @dataProvider invalidRegistrationDataProvider
     */
    public function test_invalid_input_is_rejected(
        array $overrides,
        string $field,
        string $message
    ): void {
        Notification::fake();

        $input = array_replace([
            'name' => '登録テストユーザー',
            'email' => 'register-test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ], $overrides);

        $response = $this->from('/register')
            ->post('/register', $input);

        $response->assertRedirect(route('register'));
        $response->assertSessionHasErrors([
            $field => $message,
        ]);

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();

        Notification::assertNothingSent();
    }

    /**
     * 入力エラーを確認するためのデータ。
     *
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function invalidRegistrationDataProvider(): array
    {
        return [
            '名前が未入力' => [
                ['name' => ''],
                'name',
                'お名前を入力してください',
            ],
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
                [
                    'password' => '',
                    'password_confirmation' => '',
                ],
                'password',
                'パスワードを入力してください',
            ],
            'パスワードが7文字' => [
                [
                    'password' => '1234567',
                    'password_confirmation' => '1234567',
                ],
                'password',
                'パスワードは8文字以上で入力してください',
            ],
            '確認用パスワードが未入力' => [
                ['password_confirmation' => ''],
                'password_confirmation',
                'パスワードと一致しません',
            ],
            '確認用パスワードが不一致' => [
                ['password_confirmation' => 'different123'],
                'password_confirmation',
                'パスワードと一致しません',
            ],
        ];
    }

    /**
     * 登録済みのメールアドレスでは新規登録できない。
     */
    public function test_an_existing_email_address_is_rejected(): void
    {
        Notification::fake();

        $existingUser = User::create([
            'name' => '登録済みユーザー',
            'email' => 'existing@example.com',
            'password' => Hash::make('password123'),
        ]);

        $response = $this->from('/register')
            ->post('/register', [
                'name' => '新しいユーザー',
                'email' => 'existing@example.com',
                'password' => 'password456',
                'password_confirmation' => 'password456',
            ]);

        $response->assertRedirect(route('register'));
        $response->assertSessionHasErrors([
            'email' => 'このメールアドレスは既に登録されています',
        ]);

        $this->assertDatabaseCount('users', 1);

        $this->assertDatabaseHas('users', [
            'id' => $existingUser->id,
            'name' => '登録済みユーザー',
            'email' => 'existing@example.com',
        ]);

        $this->assertGuest();

        Notification::assertNothingSent();
    }
}
