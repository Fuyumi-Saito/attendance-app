<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAttendanceUpdateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 対象勤怠と休憩だけを直接更新し、申請は作成しない。
     */
    public function test_an_admin_can_update_attendance_and_replace_breaks(): void
    {
        $admin = $this->createUpdateUser(
            '直接修正の管理者',
            'update-admin@example.com',
            true
        );

        $staff = $this->createUpdateUser(
            '直接修正の対象スタッフ',
            'update-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '修正前の備考',
        ]);

        $attendance->breaks()->createMany([
            [
                'break_in' => '12:00:00',
                'break_out' => '13:00:00',
            ],
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
        ]);

        $originalBreakIds = $attendance->breaks()
            ->pluck('id')
            ->all();

        // 同じスタッフの別日の勤怠も用意する。
        $otherAttendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
            'comment' => '変更しない勤怠',
        ]);

        $otherBreak = $otherAttendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $otherAttendanceBefore = $otherAttendance
            ->fresh()
            ->getAttributes();

        $otherBreakBefore = $otherBreak->fresh()->getAttributes();

        $this->actingAs($admin);

        // 修正後の休憩1件と、空の追加欄を送る。
        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:30',
                'new_clock_out' => '18:30',
                'new_break_in' => ['12:30', ''],
                'new_break_out' => ['13:30', ''],
                'comment' => '管理者による直接修正',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(
            route('admin.attendance.show', [
                'id' => $attendance->id,
            ])
        );

        // 勤怠は増えず、元のID・持ち主・日付を保持して更新される。
        $this->assertDatabaseCount('attendance_records', 2);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $staff->id,
            'date' => '2026-11-02',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => '管理者による直接修正',
        ]);

        // 対象勤怠の休憩は、修正後の1件だけになる。
        $this->assertSame([
            [
                'break_in' => '12:30:00',
                'break_out' => '13:30:00',
            ],
        ], $attendance->breaks()
                ->orderBy('break_in')
                ->get(['break_in', 'break_out'])
                ->toArray());

        // 対象勤怠の元の休憩レコードは削除されている。
        foreach ($originalBreakIds as $breakId) {
            $this->assertDatabaseMissing('breaks', [
                'id' => $breakId,
            ]);
        }

        // 対象の1件と、別日の1件が残る。
        $this->assertDatabaseCount('breaks', 2);

        $this->assertSame(
            $otherAttendanceBefore,
            $otherAttendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $otherBreakBefore,
            $otherBreak->fresh()->getAttributes()
        );

        // 直接修正なので、申請は作成しない。
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);

        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 直接修正テスト用のユーザーを作成する。
     */
    private function createUpdateUser(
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
     * 休憩欄を両方空にすると、対象勤怠を休憩なしへ変更できる。
     */
    public function test_an_admin_can_remove_all_breaks(): void
    {
        $admin = $this->createUpdateUser(
            '休憩削除確認の管理者',
            'remove-breaks-admin@example.com',
            true
        );

        $staff = $this->createUpdateUser(
            '休憩削除確認スタッフ',
            'remove-breaks-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '修正前の備考',
        ]);

        $attendance->breaks()->createMany([
            [
                'break_in' => '12:00:00',
                'break_out' => '13:00:00',
            ],
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
        ]);

        $this->actingAs($admin);

        // 既存2組と追加用1組の休憩欄を、すべて空で送る。
        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:00',
                'new_clock_out' => '18:00',
                'new_break_in' => ['', '', ''],
                'new_break_out' => ['', '', ''],
                'comment' => '休憩なしに修正します',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(
            route('admin.attendance.show', [
                'id' => $attendance->id,
            ])
        );

        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $staff->id,
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '休憩なしに修正します',
        ]);

        $this->assertDatabaseCount('breaks', 0);
        $this->assertSame(0, $attendance->breaks()->count());

        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 直接修正しても、過去の承認済み申請と申請された休憩を保持する。
     */
    public function test_direct_updates_preserve_approved_application_history(): void
    {
        $admin = $this->createUpdateUser(
            '履歴保持確認の管理者',
            'history-update-admin@example.com',
            true
        );

        $staff = $this->createUpdateUser(
            '履歴保持確認スタッフ',
            'history-update-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => '過去の申請理由',
        ]);

        $attendance->breaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        // 過去の承認済み申請を用意する。
        $application = $attendance->applications()->create([
            'user_id' => $staff->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '過去の申請理由',
            'approval_status' => '承認済み',
            'application_date' => now()->subDay(),
        ]);

        $proposalBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $applicationBefore = $application->fresh()->getAttributes();
        $proposalBreakBefore = $proposalBreak->fresh()->getAttributes();

        $this->actingAs($admin);

        // 現在の勤怠だけを、新しい内容へ変更する。
        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            [
                'new_clock_in' => '10:00',
                'new_clock_out' => '19:00',
                'new_break_in' => ['13:00'],
                'new_break_out' => ['14:00'],
                'comment' => '承認後に管理者が直接修正',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(
            route('admin.attendance.show', [
                'id' => $attendance->id,
            ])
        );

        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $staff->id,
            'date' => '2026-11-02',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '承認後に管理者が直接修正',
        ]);

        $this->assertDatabaseCount('breaks', 1);

        $this->assertDatabaseHas('breaks', [
            'attendance_record_id' => $attendance->id,
            'break_in' => '13:00:00',
            'break_out' => '14:00:00',
        ]);

        // 申請履歴は増えず、過去の内容も変更されない。
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 1);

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
     * 承認待ち中は、直接POSTしても勤怠・休憩を更新しない。
     */
    public function test_pending_applications_prevent_direct_updates(): void
    {
        $admin = $this->createUpdateUser(
            '更新拒否確認の管理者',
            'pending-update-admin@example.com',
            true
        );

        $staff = $this->createUpdateUser(
            '更新拒否確認スタッフ',
            'pending-update-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = $attendance->applications()->create([
            'user_id' => $staff->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '確認を待っている申請',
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

        // 入力ルールを満たす内容を、直接送信する。
        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            [
                'new_clock_in' => '10:00',
                'new_clock_out' => '19:00',
                'new_break_in' => ['13:00'],
                'new_break_out' => ['14:00'],
                'comment' => '承認待ち中の直接修正',
            ]
        );

        $response->assertRedirect(
            route('admin.attendance.show', [
                'id' => $attendance->id,
            ])
        );

        $response->assertSessionHasErrors([
            'application' =>
                '承認待ちの申請があります。先に申請を確認・承認してください。',
        ]);

        // 勤怠・休憩・申請のすべてが保持される。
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

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 1);
    }

    /**
     * 入力エラーでは、元の勤怠・休憩を変更しない。
     */
    public function test_invalid_input_does_not_update_attendance(): void
    {
        $admin = $this->createUpdateUser(
            '入力エラー確認の管理者',
            'invalid-update-admin@example.com',
            true
        );

        $staff = $this->createUpdateUser(
            '入力エラー確認スタッフ',
            'invalid-update-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '変更されない備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($admin);

        // 休憩終了が退勤時刻を超える、不正な入力。
        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:30',
                'new_clock_out' => '18:30',
                'new_break_in' => ['18:00'],
                'new_break_out' => ['19:00'],
                'comment' => '保存されてはいけない備考',
            ]
        );

        $response->assertRedirect(
            route('admin.attendance.show', [
                'id' => $attendance->id,
            ])
        );

        $response->assertSessionHasErrors([
            'new_break_out.0' =>
                '休憩時間もしくは退勤時間が不適切な値です',
        ]);

        // 出勤時刻・備考も含め、一切更新されない。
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
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 未ログインでは管理者用の直接修正を実行できない。
     */
    public function test_a_guest_cannot_update_attendance(): void
    {
        $staff = $this->createUpdateUser(
            '未ログイン確認スタッフ',
            'guest-update-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の備考',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();

        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            $this->validUpdateInput()
        );

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 一般ユーザーは、本人の勤怠でも管理者用URLから更新できない。
     */
    public function test_a_regular_user_cannot_update_attendance(): void
    {
        $staff = $this->createUpdateUser(
            '権限確認スタッフ',
            'restricted-update-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($staff);

        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            $this->validUpdateInput()
        );

        $response->assertForbidden();
        $this->assertAuthenticatedAs($staff);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('breaks', 1);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 存在しない勤怠への更新は404になる。
     */
    public function test_updating_missing_attendance_returns_not_found(): void
    {
        $admin = $this->createUpdateUser(
            '対象確認の管理者',
            'missing-update-admin@example.com',
            true
        );

        $this->actingAs($admin);

        $this->assertDatabaseCount('attendance_records', 0);

        $response = $this->post(
            '/admin/attendance/999999',
            $this->validUpdateInput()
        );

        $response->assertNotFound();

        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 管理者が持つ勤怠は、直接修正の対象にできない。
     */
    public function test_an_admins_attendance_cannot_be_updated(): void
    {
        $admin = $this->createUpdateUser(
            '対象外勤怠の管理者',
            'excluded-update-admin@example.com',
            true
        );

        $attendance = $admin->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '対象外の勤怠',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($admin);

        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            $this->validUpdateInput()
        );

        $response->assertNotFound();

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
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 直接修正の入力ルールを満たすデータ。
     *
     * @return array<string, mixed>
     */
    private function validUpdateInput(): array
    {
        return [
            'new_clock_in' => '09:30',
            'new_clock_out' => '18:30',
            'new_break_in' => ['12:30'],
            'new_break_out' => ['13:30'],
            'comment' => '管理者による直接修正',
        ];
    }

    /**
     * 送信されたIDや日付では、更新対象・持ち主・勤務日を変更できない。
     */
    public function test_submitted_ids_and_dates_cannot_change_the_update_target(): void
    {
        $admin = $this->createUpdateUser(
            '保存項目確認の管理者',
            'metadata-update-admin@example.com',
            true
        );

        $staff = $this->createUpdateUser(
            '修正対象スタッフ',
            'metadata-update-staff@example.com'
        );

        $otherStaff = $this->createUpdateUser(
            '別のスタッフ',
            'metadata-update-other@example.com'
        );

        // URLで指定する、本来の更新対象。
        $attendance = $staff->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '修正前の備考',
        ]);

        $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 送信データに指定する、別スタッフの勤怠。
        $otherAttendance = $otherStaff->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
            'comment' => '変更しない別スタッフの勤怠',
        ]);

        $otherBreak = $otherAttendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $otherAttendanceBefore = $otherAttendance
            ->fresh()
            ->getAttributes();

        $otherBreakBefore = $otherBreak->fresh()->getAttributes();

        $this->actingAs($admin);

        // 正常な修正内容に、余分なID・日付を追加する。
        $input = array_merge($this->validUpdateInput(), [
            'id' => $otherAttendance->id,
            'attendance_record_id' => $otherAttendance->id,
            'user_id' => $otherStaff->id,
            'date' => '2000-01-01',
            'new_date' => '2000-01-01',
        ]);

        $response = $this->post(
            '/admin/attendance/' . $attendance->id,
            $input
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(
            route('admin.attendance.show', [
                'id' => $attendance->id,
            ])
        );

        // 本来の対象だけが更新され、持ち主と日付は保持される。
        $this->assertDatabaseCount('attendance_records', 2);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $staff->id,
            'date' => '2026-11-02',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => '管理者による直接修正',
        ]);

        $this->assertDatabaseMissing('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $otherStaff->id,
        ]);

        $this->assertDatabaseMissing('attendance_records', [
            'date' => '2000-01-01',
        ]);

        $this->assertSame([
            [
                'break_in' => '12:30:00',
                'break_out' => '13:30:00',
            ],
        ], $attendance->breaks()
                ->get(['break_in', 'break_out'])
                ->toArray());

        // 別スタッフの勤怠・休憩は変更されない。
        $this->assertSame(
            $otherAttendanceBefore,
            $otherAttendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $otherBreakBefore,
            $otherBreak->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('breaks', 2);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }
}
