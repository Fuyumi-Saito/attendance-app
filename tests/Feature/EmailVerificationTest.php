<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 未認証ユーザーにメール認証誘導画面を表示する。
     */
    public function test_an_unverified_user_can_view_the_verification_notice(): void
    {
        // CSS・JSの読み込み処理をテスト中は省略する。
        $this->withoutVite();

        // 準備：メール未認証の一般ユーザーを保存する。
        $user = new User();
        $user->name = '未認証テストユーザー';
        $user->email = 'verification-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = null;
        $user->save();

        $this->actingAs($user);

        // 実行：メール認証誘導画面を開く。
        $response = $this->get(route('verification.notice'));

        // 確認：提供Bladeと認証案内が表示される。
        $response->assertOk();
        $response->assertViewIs('auth.verify-email');
        $response->assertSee('メール認証を完了してください。');
        $response->assertSee('認証メールを再送する');

        // 画面を開いただけでは認証は完了しない。
        $this->assertNull($user->fresh()->email_verified_at);
    }

    /**
     * 本人が有効な認証リンクを開くとメール認証が完了する。
     */
    public function test_a_user_can_verify_their_email_with_a_valid_link(): void
    {
        $this->withoutVite();

        // 準備：メール未認証の一般ユーザーを保存する。
        $user = new User();
        $user->name = '認証テストユーザー';
        $user->email = 'verify-link-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = null;
        $user->save();

        // 準備：60分間有効な署名付き認証URLを作る。
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $this->actingAs($user);

        // 実行：本人として認証リンクを開く。
        $response = $this->get($verificationUrl);

        // 確認：リダイレクト先のパスが勤怠登録画面である。
        $response->assertRedirect();

        $this->assertSame(
            '/attendance',
            parse_url(
                $response->headers->get('Location'),
                PHP_URL_PATH
            )
        );

        // 確認：DBに認証日時が保存されている。
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->assertAuthenticatedAs($user);

        // 確認：認証後は勤怠登録画面を開ける。
        $this->get('/attendance')
            ->assertOk()
            ->assertViewIs('user.attendance-register');
    }

    /**
     * 未認証ユーザーは認証メールを再送できる。
     */
    public function test_an_unverified_user_can_resend_the_verification_email(): void
    {
        $this->withoutVite();

        // 準備：実際の通知送信をテスト用に置き換える。
        Notification::fake();

        // 準備：メール未認証の一般ユーザーを保存する。
        $user = new User();
        $user->name = '再送テストユーザー';
        $user->email = 'resend-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = null;
        $user->save();

        $this->actingAs($user);

        // 実行：認証メールの再送を依頼する。
        $response = $this->from(route('verification.notice'))
            ->post(route('verification.send'));

        // 確認：認証誘導画面へ戻り、再送結果がセッションに入る。
        $response->assertRedirect(route('verification.notice'));
        $response->assertSessionHas(
            'status',
            'verification-link-sent'
        );

        // 確認：本人宛ての認証通知が1件だけ送られる。
        Notification::assertSentTo($user, VerifyEmail::class);
        Notification::assertCount(1);

        // 確認：再送しただけでは認証は完了しない。
        $this->assertNull($user->fresh()->email_verified_at);

        // 確認：戻った画面に再送メッセージが表示される。
        $this->get(route('verification.notice'))
            ->assertOk()
            ->assertSee('認証メールを再送しました。');
    }

    /**
     * 有効期限が切れた認証リンクでは認証できない。
     */
    public function test_an_expired_verification_link_is_rejected(): void
    {
        $user = $this->createUnverifiedUser(
            'expired-test@example.com'
        );

        // 過去の日時を有効期限に指定する。
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->subMinute(),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $this->actingAs($user);

        $response = $this->get($verificationUrl);

        $response->assertForbidden();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    /**
     * 改ざんされた認証リンクでは認証できない。
     */
    public function test_a_tampered_verification_link_is_rejected(): void
    {
        $user = $this->createUnverifiedUser(
            'tampered-test@example.com'
        );

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        // 署名を作成した後にURLの内容を変更する。
        $tamperedUrl = $verificationUrl . '&tampered=1';

        $this->actingAs($user);

        $response = $this->get($tamperedUrl);

        $response->assertForbidden();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    /**
     * ログイン中の本人以外の認証リンクでは認証できない。
     */
    public function test_another_users_verification_link_is_rejected(): void
    {
        $user = $this->createUnverifiedUser(
            'current-user@example.com'
        );

        $otherUser = $this->createUnverifiedUser(
            'other-user@example.com'
        );

        // 別のユーザーの情報で、有効な認証リンクを作る。
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $otherUser->id,
                'hash' => sha1($otherUser->getEmailForVerification()),
            ]
        );

        // リンクの持ち主とは別のユーザーでログインする。
        $this->actingAs($user);

        $response = $this->get($verificationUrl);

        $response->assertForbidden();

        // どちらのユーザーも認証されていない。
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($otherUser->fresh()->email_verified_at);
    }

    /**
     * テストで使用する未認証の一般ユーザーを作成する。
     */
    private function createUnverifiedUser(string $email): User
    {
        $user = new User();
        $user->name = '未認証テストユーザー';
        $user->email = $email;
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = null;
        $user->save();

        return $user;
    }
}
