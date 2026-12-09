<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceDetailTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人の勤怠詳細を、休憩の時刻順で表示する。
     */
    public function test_a_user_can_view_their_attendance_detail(): void
    {
        $this->withoutVite();

        $user = $this->createDetailUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '詳細表示の確認',
        ]);

        // あえて遅い時刻の休憩から登録する。
        $attendance->breaks()->createMany([
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
            [
                'break_in' => '12:00:00',
                'break_out' => '13:00:00',
            ],
        ]);

        $this->actingAs($user);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertOk();
        $response->assertViewIs('user.user-detail');

        // 名前表示に使うユーザーが本人である。
        $viewUser = $response->viewData('user');
        $this->assertTrue($viewUser->is($user));

        // 勤怠詳細の画面用データを確認する。
        $data = $response->viewData('data');

        $this->assertSame([
            'id' => $attendance->id,
            'year' => '2026年',
            'date' => '11月2日',
            'clock_in' => '09:00',
            'clock_out' => '18:00',
            'breaks' => [
                [
                    'break_in' => '12:00',
                    'break_out' => '13:00',
                ],
                [
                    'break_in' => '15:00',
                    'break_out' => '15:15',
                ],
            ],
            'comment' => '詳細表示の確認',
            'application' => null,
        ], $data);

        // 実際のHTMLにも名前・日付・備考が表示される。
        $response->assertSee($user->name);
        $response->assertSee('2026年');
        $response->assertSee('11月2日');
        $response->assertSee('詳細表示の確認');

        // 既存の休憩2件に加え、3件目の追加欄がある。
        $response->assertSee('name="new_break_in[2]"', false);
        $response->assertSee('name="new_break_out[2]"', false);

        // 申請の送信先が対象勤怠を指している。
        $response->assertSee(
            'action="' . url('/attendance/' . $attendance->id) . '"',
            false
        );

        $response->assertDontSee('承認待ちのため修正できません');
    }

    /**
     * 詳細テスト用の認証済み一般ユーザーを作成する。
     */
    private function createDetailUser(): User
    {
        $user = new User();
        $user->name = '詳細テストユーザー';
        $user->email = 'detail-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 承認待ちでは申請内容を閲覧専用で表示し、元の勤怠を保持する。
     */
    public function test_a_pending_application_is_shown_as_read_only(): void
    {
        $this->withoutVite();

        $user = $this->createDetailUser();

        // 準備：元の勤怠と休憩。
        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 準備：元の勤怠とは異なる内容の承認待ち申請。
        $application = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '打刻時刻の修正をお願いします',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        // 操作前の保存内容を取得する。
        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($user);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertOk();
        $response->assertViewIs('user.user-detail');

        $data = $response->viewData('data');

        // 確認：承認待ちの申請が選ばれている。
        $this->assertNotNull($data['application']);
        $this->assertTrue($data['application']->is($application));
        $this->assertSame(
            '承認待ち',
            $data['application']->approval_status
        );

        // 確認：表示データは申請した修正後の内容。
        $this->assertSame('09:30', $data['clock_in']);
        $this->assertSame('18:30', $data['clock_out']);

        $this->assertSame([
            [
                'break_in' => '12:30',
                'break_out' => '13:30',
            ],
        ], $data['breaks']);

        $this->assertSame(
            '打刻時刻の修正をお願いします',
            $data['comment']
        );

        // 確認：HTMLにも申請内容と閲覧専用メッセージがある。
        $response->assertSee('value="09:30"', false);
        $response->assertSee('value="18:30"', false);
        $response->assertSee('value="12:30"', false);
        $response->assertSee('value="13:30"', false);
        $response->assertSee('打刻時刻の修正をお願いします');
        $response->assertSee('承認待ちのため修正できません');

        // 修正ボタンと追加用の休憩欄は表示されない。
        $response->assertDontSee(
            'class="form__button--submit"',
            false
        );

        $response->assertDontSee(
            'name="new_break_in[1]"',
            false
        );

        // 時刻の入力欄にreadonlyが付いている。
        $this->assertMatchesRegularExpression(
            '/<input\b(?=[^>]*\bvalue="09:30")(?=[^>]*\breadonly\b)[^>]*>/',
            $response->getContent()
        );

        // 確認：元の勤怠・休憩の保存内容は変わらない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);

        // 閲覧しただけで申請が増えたり、承認されたりしない。
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 1);

        $this->assertSame(
            '承認待ち',
            $application->fresh()->approval_status
        );
    }

    /**
     * 一般ユーザーは他人の勤怠詳細を開けない。
     */
    public function test_a_user_cannot_view_another_users_attendance(): void
    {
        $user = $this->createDetailUser();

        $otherUser = new User();
        $otherUser->name = '別の詳細テストユーザー';
        $otherUser->email = 'other-detail@example.com';
        $otherUser->password = Hash::make('password123');
        $otherUser->admin_status = false;
        $otherUser->email_verified_at = now();
        $otherUser->save();

        $attendance = $otherUser->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '他人の勤怠の備考',
        ]);

        $this->actingAs($user);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertForbidden();
        $response->assertDontSee('他人の勤怠の備考');

        $this->assertAuthenticatedAs($user);
    }

    /**
     * 存在しない勤怠IDでは404になる。
     */
    public function test_a_missing_attendance_returns_not_found(): void
    {
        $user = $this->createDetailUser();

        $this->actingAs($user);

        // このテストでは勤怠を作成していない。
        $this->assertDatabaseCount('attendance_records', 0);

        $response = $this->get('/attendance/999999');

        $response->assertNotFound();
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 未ログインでは勤怠詳細を開けない。
     */
    public function test_a_guest_cannot_view_attendance_detail(): void
    {
        $user = $this->createDetailUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // actingAs()を使わず、未ログインでアクセスする。
        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * メール未認証では本人の勤怠詳細でも開けない。
     */
    public function test_an_unverified_user_cannot_view_attendance_detail(): void
    {
        $user = $this->createDetailUser();
        $user->email_verified_at = null;
        $user->save();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $this->actingAs($user);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertRedirect(route('verification.notice'));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 管理者は一般ユーザー用の勤怠詳細を開けない。
     */
    public function test_an_admin_cannot_view_user_attendance_detail(): void
    {
        // 勤怠の持ち主である一般ユーザー。
        $user = $this->createDetailUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // アクセスする管理者。
        $admin = new User();
        $admin->name = '管理者詳細テストユーザー';
        $admin->email = 'admin-detail@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        $this->actingAs($admin);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertForbidden();
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 休憩がなく、退勤時刻や備考が未登録でも詳細を表示できる。
     *
     * @dataProvider detailWithoutBreaksDataProvider
     */
    public function test_attendance_without_breaks_can_be_displayed(
        ?string $clockOut,
        string $expectedClockOut
    ): void {
        $this->withoutVite();

        $user = $this->createDetailUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => $clockOut,
            'comment' => null,
        ]);

        $this->actingAs($user);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertOk();
        $response->assertViewIs('user.user-detail');

        $data = $response->viewData('data');

        $this->assertSame([
            'id' => $attendance->id,
            'year' => '2026年',
            'date' => '11月2日',
            'clock_in' => '09:00',
            'clock_out' => $expectedClockOut,
            'breaks' => [],
            'comment' => '',
            'application' => null,
        ], $data);

        // 休憩が0件でも、追加用の1組目の欄が表示される。
        $response->assertSee('name="new_break_in[0]"', false);
        $response->assertSee('name="new_break_out[0]"', false);

        // 不要な2組目は表示されない。
        $response->assertDontSee('name="new_break_in[1]"', false);
        $response->assertDontSee('name="new_break_out[1]"', false);

        $response->assertSee(
            'class="form__button--submit"',
            false
        );

        $response->assertDontSee('承認待ちのため修正できません');
    }

    /**
     * 休憩なしの勤怠の表示パターン。
     *
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function detailWithoutBreaksDataProvider(): array
    {
        return [
            '退勤済みで休憩なし' => [
                '18:00:00',
                '18:00',
            ],
            '未退勤で休憩なし' => [
                null,
                '',
            ],
        ];
    }

    /**
     * 承認済み履歴だけなら、現在の勤怠を修正フォームで表示する。
     */
    public function test_approved_history_does_not_lock_the_detail_form(): void
    {
        $this->withoutVite();

        $user = $this->createDetailUser();

        // 現在の勤怠。過去の申請内容とは異なる値を用意する。
        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '現在の勤怠の備考',
        ]);

        $attendance->breaks()->create([
            'break_in' => '13:00:00',
            'break_out' => '14:00:00',
        ]);

        // 過去の承認済み申請。
        $application = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '過去の承認済み申請の備考',
            'approval_status' => '承認済み',
            'application_date' => now(),
        ]);

        $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $this->actingAs($user);

        $response = $this->get('/attendance/' . $attendance->id);

        $response->assertOk();

        $data = $response->viewData('data');

        // 承認待ちはないため、フォームをロックしない。
        $this->assertNull($data['application']);

        // 過去の申請ではなく、現在の勤怠を表示する。
        $this->assertSame('10:00', $data['clock_in']);
        $this->assertSame('19:00', $data['clock_out']);

        $this->assertSame([
            [
                'break_in' => '13:00',
                'break_out' => '14:00',
            ],
        ], $data['breaks']);

        $this->assertSame(
            '現在の勤怠の備考',
            $data['comment']
        );

        $response->assertSee('現在の勤怠の備考');
        $response->assertDontSee('過去の承認済み申請の備考');

        $response->assertSee(
            'class="form__button--submit"',
            false
        );

        $response->assertDontSee('承認待ちのため修正できません');

        // 表示しただけで、過去の履歴は削除・変更されない。
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 1);

        $this->assertSame(
            '承認済み',
            $application->fresh()->approval_status
        );
    }
}
