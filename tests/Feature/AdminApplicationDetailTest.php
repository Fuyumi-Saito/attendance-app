<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminApplicationDetailTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 管理者には、元の勤怠ではなく申請内容を表示する。
     */
    public function test_an_admin_can_view_the_saved_application_details(): void
    {
        $this->withoutVite();

        $admin = $this->createDetailUser(
            '閲覧する管理者',
            'admin@example.com',
            true
        );

        $user = $this->createDetailUser(
            '申請した一般ユーザー',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '申請に保存した備考',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        // 作成順とは異なる開始時刻順で表示されることも確認する。
        $laterBreak = $application->proposalBreaks()->create([
            'break_in' => '15:00:00',
            'break_out' => '15:15:00',
        ]);

        $earlierBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $breakBefore = $originalBreak->fresh()->getRawOriginal();
        $applicationBefore = $application->fresh()->getRawOriginal();
        $earlierBreakBefore = $earlierBreak->fresh()->getRawOriginal();
        $laterBreakBefore = $laterBreak->fresh()->getRawOriginal();

        $response = $this->actingAs($admin)
            ->get(route('admin.application.show', [
                'id' => $application->id,
            ]));

        $response->assertOk();
        $response->assertViewIs('admin.admin-application-detail');

        // 名前欄には、ログイン中の管理者ではなく申請者を渡す。
        $response->assertViewHas('user', function (User $viewUser) use ($user): bool {
            return $viewUser->id === $user->id;
        });

        $data = $response->viewData('application');

        $this->assertSame([
            'id' => $application->id,
            'year' => '2026年',
            'date' => '11月10日',
            'clock_in' => '09:30',
            'clock_out' => '18:30',
            'breaks' => [
                [
                    'break_in' => '12:30',
                    'break_out' => '13:30',
                ],
                [
                    'break_in' => '15:00',
                    'break_out' => '15:15',
                ],
            ],
            'comment' => '申請に保存した備考',
            'approval_status' => '承認待ち',
        ], $data);

        // 実際のHTMLにも、申請内容が表示されている。
        $response->assertSee('value="申請した一般ユーザー"', false);
        $response->assertSee('value="09:30"', false);
        $response->assertSee('value="18:30"', false);
        $response->assertSee('value="12:30"', false);
        $response->assertSee('value="13:30"', false);
        $response->assertSeeText('申請に保存した備考');
        $response->assertDontSeeText('元の勤怠の備考');

        // 承認フォームが、この申請の承認URLを向いている。
        $response->assertSee(
            'action="' . route('admin.application.approve', [
                'id' => $application->id,
            ]) . '"',
            false
        );

        $response->assertSee('type="submit"', false);
        $response->assertSeeText('承認');

        // 閲覧しただけでは、保存済みデータは変わらない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $earlierBreakBefore,
            $earlierBreak->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $laterBreakBefore,
            $laterBreak->fresh()->getRawOriginal()
        );
    }

    /**
     * 承認済みの申請内容を履歴として表示する。
     */
    public function test_an_approved_application_is_displayed_as_history(): void
    {
        $this->withoutVite();

        $admin = $this->createDetailUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createDetailUser(
            '申請者',
            'user@example.com'
        );

        // 承認後に、管理者がさらに直接修正した勤怠を想定する。
        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '承認後に直接修正した備考',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '承認済み申請の備考',
            'approval_status' => '承認済み',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        $proposalBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $applicationBefore = $application->fresh()->getRawOriginal();
        $proposalBreakBefore = $proposalBreak->fresh()->getRawOriginal();

        $response = $this->actingAs($admin)
            ->get(route('admin.application.show', [
                'id' => $application->id,
            ]));

        $response->assertOk();
        $response->assertViewIs('admin.admin-application-detail');

        $data = $response->viewData('application');

        // 現在の勤怠ではなく、過去の申請内容を表示する。
        $this->assertSame('09:30', $data['clock_in']);
        $this->assertSame('18:30', $data['clock_out']);
        $this->assertSame('承認済み申請の備考', $data['comment']);
        $this->assertSame('承認済み', $data['approval_status']);

        $this->assertSame([
            [
                'break_in' => '12:30',
                'break_out' => '13:30',
            ],
        ], $data['breaks']);

        $response->assertSee('value="09:30"', false);
        $response->assertSee('value="18:30"', false);
        $response->assertSeeText('承認済み申請の備考');
        $response->assertDontSeeText('承認後に直接修正した備考');

        $response->assertSee(
            '<p class="applied-form__item">承認済み</p>',
            false
        );

        // レイアウトのログアウトボタンと区別し、承認ボタンだけを確認する。
        $this->assertDoesNotMatchRegularExpression(
            '/<button\b[^>]*class="[^"]*\bapplied-form__button--submit\b[^"]*"[^>]*>/',
            $response->getContent()
        );

        // 閲覧による更新がないことを確認する。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $proposalBreakBefore,
            $proposalBreak->fresh()->getRawOriginal()
        );
    }

    /**
     * 休憩なしの申請も、空の休憩欄を表示できる。
     */
    public function test_an_application_without_breaks_can_be_displayed(): void
    {
        $this->withoutVite();

        $admin = $this->createDetailUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createDetailUser(
            '申請者',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '休憩なしの申請',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        // proposal_breaks は作成しない。
        $response = $this->actingAs($admin)
            ->get(route('admin.application.show', [
                'id' => $application->id,
            ]));

        $response->assertOk();
        $response->assertViewIs('admin.admin-application-detail');

        $data = $response->viewData('application');

        $this->assertSame([], $data['breaks']);
        $this->assertSame('承認待ち', $data['approval_status']);

        $response->assertSeeText('休憩なしの申請');

        // 空の休憩欄が、開始・終了の2つ表示される。
        $this->assertSame(
            2,
            substr_count($response->getContent(), 'value=""')
        );

        // 表示したことで休憩データが作成されない。
        $this->assertDatabaseCount('proposal_breaks', 0);
        $this->assertDatabaseCount('breaks', 0);

        $this->assertSame(
            '承認待ち',
            $application->fresh()->approval_status
        );
    }

    /**
     * 存在しない申請は404を返す。
     */
    public function test_a_missing_application_returns_not_found(): void
    {
        $admin = $this->createDetailUser(
            '管理者',
            'admin@example.com',
            true
        );

        $response = $this->actingAs($admin)
            ->get(route('admin.application.show', [
                'id' => 999999,
            ]));

        $response->assertNotFound();
    }

    /**
     * 管理者自身の申請は、一般ユーザーの申請詳細として表示しない。
     */
    public function test_an_admins_application_returns_not_found(): void
    {
        $admin = $this->createDetailUser(
            '管理者',
            'admin@example.com',
            true
        );

        $application = $this->createAccessApplication($admin);

        $response = $this->actingAs($admin)
            ->get(route('admin.application.show', [
                'id' => $application->id,
            ]));

        $response->assertNotFound();

        $this->assertSame(
            '承認待ち',
            $application->fresh()->approval_status
        );
    }

    /**
     * 未ログインの場合は、管理者ログインへ移動する。
     */
    public function test_a_guest_cannot_view_admin_application_detail(): void
    {
        $user = $this->createDetailUser(
            '申請者',
            'user@example.com'
        );

        $application = $this->createAccessApplication($user);

        $response = $this->get(route('admin.application.show', [
            'id' => $application->id,
        ]));

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    /**
     * 一般ユーザーは、自分の申請でも管理者用詳細を閲覧できない。
     */
    public function test_a_regular_user_cannot_view_admin_application_detail(): void
    {
        $user = $this->createDetailUser(
            '申請者',
            'user@example.com'
        );

        $application = $this->createAccessApplication($user);

        $response = $this->actingAs($user)
            ->get(route('admin.application.show', [
                'id' => $application->id,
            ]));

        $response->assertForbidden();

        $this->assertSame(
            '承認待ち',
            $application->fresh()->approval_status
        );
    }

    /**
     * テスト用ユーザーを作成する。
     */
    private function createDetailUser(
        string $name,
        string $email,
        bool $isAdmin = false
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password');
        $user->admin_status = $isAdmin;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * アクセス制限の確認に使う勤怠と申請を作成する。
     */
    private function createAccessApplication(User $user): Application
    {
        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠',
        ]);

        return Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => 'アクセス制限確認用の申請',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);
    }
}
