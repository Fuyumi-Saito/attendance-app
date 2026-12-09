<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAttendanceDetailTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 管理者は対象スタッフの勤怠詳細を表示できる。
     */
    public function test_an_admin_can_view_a_staffs_attendance_detail(): void
    {
        $this->withoutVite();

        $admin = $this->createAdminDetailUser(
            '勤怠詳細の管理者',
            'attendance-detail-admin@example.com',
            true
        );

        $staff = $this->createAdminDetailUser(
            '対象スタッフ',
            'attendance-detail-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '管理者向け詳細の確認',
        ]);

        // あえて遅い時刻から登録する。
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

        $attendanceBefore = $attendance->fresh()->getAttributes();

        $breaksBefore = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/' . $attendance->id
        );

        $response->assertOk();
        $response->assertViewIs('admin.admin-detail');

        // 名前表示に使うuserは、対象スタッフ。
        $this->assertTrue(
            $response->viewData('user')->is($staff)
        );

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
            'comment' => '管理者向け詳細の確認',
        ], $response->viewData('attendanceRecord'));

        $this->assertFalse(
            $response->viewData('hasPendingApplication')
        );

        $response->assertSee($staff->name);
        $response->assertDontSee($admin->name);
        $response->assertSee('管理者向け詳細の確認');

        // 承認待ちがないため、修正ボタンが表示される。
        $response->assertSee(
            'class="form__button--submit"',
            false
        );

        // 休憩2件の次に、追加用の3件目の欄がある。
        $response->assertSee('name="new_break_in[2]"', false);
        $response->assertSee('name="new_break_out[2]"', false);

        // 送信先は管理者用のURL。
        $response->assertSee(
            'action="' . url(
                '/admin/attendance/' . $attendance->id
            ) . '"',
            false
        );

        $response->assertDontSee(
            'action="' . url(
                '/attendance/' . $attendance->id
            ) . '"',
            false
        );

        // 閲覧によって保存内容が変更されない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breaksBefore,
            $attendance->breaks()
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 管理者の勤怠詳細テスト用ユーザーを作成する。
     */
    private function createAdminDetailUser(
        string $name,
        string $email,
        bool $isAdmin = false
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password123');
        $user->admin_status = $isAdmin;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 承認待ちがある場合は、現在の勤怠を閲覧専用で表示する。
     */
    public function test_a_pending_application_locks_the_admin_detail_form(): void
    {
        $this->withoutVite();

        $admin = $this->createAdminDetailUser(
            '承認待ち確認の管理者',
            'pending-detail-admin@example.com',
            true
        );

        $staff = $this->createAdminDetailUser(
            '承認待ち確認スタッフ',
            'pending-detail-staff@example.com'
        );

        // 準備：現在の勤怠と休憩。
        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '現在の勤怠の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 準備：現在の勤怠とは異なる内容の申請。
        $application = $attendance->applications()->create([
            'user_id' => $staff->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '承認待ち申請の備考',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $proposalBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();
        $applicationBefore = $application->fresh()->getAttributes();
        $proposalBreakBefore = $proposalBreak->fresh()->getAttributes();

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/' . $attendance->id
        );

        $response->assertOk();
        $response->assertViewIs('admin.admin-detail');

        $this->assertTrue(
            $response->viewData('hasPendingApplication')
        );

        // 表示内容は申請値ではなく、現在の勤怠。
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
            ],
            'comment' => '現在の勤怠の備考',
        ], $response->viewData('attendanceRecord'));

        $response->assertSee('現在の勤怠の備考');
        $response->assertDontSee('承認待ち申請の備考');

        $response->assertSee(
            '承認待ちの申請があります。先に申請を確認・承認してください。'
        );

        $response->assertDontSee(
            'class="form__button--submit"',
            false
        );

        // 出退勤・既存休憩・追加用休憩がすべて閲覧専用。
        foreach ([
            'new_clock_in',
            'new_clock_out',
            'new_break_in[0]',
            'new_break_out[0]',
            'new_break_in[1]',
            'new_break_out[1]',
        ] as $name) {
            $pattern = '/<input\b'
                . '(?=[^>]*\bname="' . preg_quote($name, '/') . '")'
                . '(?=[^>]*\breadonly\b)[^>]*>/';

            $this->assertMatchesRegularExpression(
                $pattern,
                $response->getContent()
            );
        }

        // 備考も閲覧専用。
        $this->assertMatchesRegularExpression(
            '/<textarea\b(?=[^>]*\bname="comment")(?=[^>]*\breadonly\b)[^>]*>/',
            $response->getContent()
        );

        // 閲覧によって、勤怠・休憩・申請は変更されない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );

        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getAttributes()
        );

        $this->assertSame(
            $proposalBreakBefore,
            $proposalBreak->fresh()->getAttributes()
        );
    }

    /**
     * 承認済み履歴だけなら、現在の勤怠を修正可能なフォームで表示する。
     */
    public function test_approved_history_does_not_lock_the_admin_form(): void
    {
        $this->withoutVite();

        $admin = $this->createAdminDetailUser(
            '履歴確認の管理者',
            'approved-detail-admin@example.com',
            true
        );

        $staff = $this->createAdminDetailUser(
            '履歴確認スタッフ',
            'approved-detail-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '現在の勤怠内容',
        ]);

        // 現在の勤怠とは異なる内容の、過去の承認済み履歴。
        $application = $attendance->applications()->create([
            'user_id' => $staff->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '過去の承認済み内容',
            'approval_status' => '承認済み',
            'application_date' => now()->subDay(),
        ]);

        $applicationBefore = $application->fresh()->getAttributes();

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/' . $attendance->id
        );

        $response->assertOk();

        $this->assertFalse(
            $response->viewData('hasPendingApplication')
        );

        $data = $response->viewData('attendanceRecord');

        $this->assertSame('10:00', $data['clock_in']);
        $this->assertSame('19:00', $data['clock_out']);
        $this->assertSame('現在の勤怠内容', $data['comment']);

        $response->assertSee('現在の勤怠内容');
        $response->assertDontSee('過去の承認済み内容');

        $response->assertSee(
            'class="form__button--submit"',
            false
        );

        $response->assertDontSee(
            '承認待ちの申請があります。先に申請を確認・承認してください。'
        );

        // 出勤入力がreadonlyになっていないことを確認する。
        $this->assertDoesNotMatchRegularExpression(
            '/<input\b(?=[^>]*\bname="new_clock_in")(?=[^>]*\breadonly\b)[^>]*>/',
            $response->getContent()
        );

        // 閲覧しても過去の履歴を変更しない。
        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('applications', 1);
    }

    /**
     * 存在しない勤怠IDでは404になる。
     */
    public function test_a_missing_attendance_returns_not_found(): void
    {
        $admin = $this->createAdminDetailUser(
            '対象確認の管理者',
            'missing-detail-admin@example.com',
            true
        );

        $this->actingAs($admin);

        $this->assertDatabaseCount('attendance_records', 0);

        $response = $this->get('/admin/attendance/999999');

        $response->assertNotFound();
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 管理者が持つ勤怠は、スタッフの勤怠詳細の対象にしない。
     */
    public function test_an_admins_attendance_is_not_available_as_staff_detail(): void
    {
        $admin = $this->createAdminDetailUser(
            '対象外勤怠の管理者',
            'excluded-detail-admin@example.com',
            true
        );

        $attendance = $admin->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/' . $attendance->id
        );

        $response->assertNotFound();
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 未ログインでは管理者用の勤怠詳細を開けない。
     */
    public function test_a_guest_cannot_view_admin_attendance_detail(): void
    {
        $staff = $this->createAdminDetailUser(
            '未ログイン確認スタッフ',
            'guest-detail-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $response = $this->get(
            '/admin/attendance/' . $attendance->id
        );

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    /**
     * 一般ユーザーは、本人の勤怠でも管理者用詳細を開けない。
     */
    public function test_a_regular_user_cannot_view_admin_attendance_detail(): void
    {
        $staff = $this->createAdminDetailUser(
            '権限確認スタッフ',
            'restricted-detail-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '管理者用詳細の非表示確認',
        ]);

        $this->actingAs($staff);

        $response = $this->get(
            '/admin/attendance/' . $attendance->id
        );

        $response->assertForbidden();
        $response->assertDontSee('管理者用詳細の非表示確認');

        $this->assertAuthenticatedAs($staff);
    }
}

