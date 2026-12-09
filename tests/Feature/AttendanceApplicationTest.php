<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceApplicationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 修正申請を保存し、元の勤怠と休憩は変更しない。
     */
    public function test_a_user_can_submit_an_attendance_application(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        $user = $this->createApplicationUser();

        // 準備：元の勤怠と休憩を作る。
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

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($user);

        // 実行：修正後の休憩2件と、追加用の空欄を送る。
        $response = $this->post(
            '/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:30',
                'new_clock_out' => '18:30',
                'new_break_in' => ['12:30', '15:00', ''],
                'new_break_out' => ['13:30', '15:15', ''],
                'comment' => '打刻時刻の修正をお願いします',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(route('attendance.show', [
            'id' => $attendance->id,
        ]));

        // 確認：対象勤怠の申請が1件保存される。
        $this->assertDatabaseCount('applications', 1);

        $application = $attendance->applications()->firstOrFail();

        $this->assertDatabaseHas('applications', [
            'id' => $application->id,
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '打刻時刻の修正をお願いします',
            'approval_status' => '承認待ち',
        ]);

        // 申請日時が、送信した瞬間の日本時間と一致する。
        $this->assertSame(
            '2026-11-20 10:00:00',
            $application->application_date
                ->copy()
                ->setTimezone('Asia/Tokyo')
                ->format('Y-m-d H:i:s')
        );

        // 確認：空欄を除いた休憩2件だけが保存される。
        $this->assertDatabaseCount('proposal_breaks', 2);

        $this->assertSame([
            [
                'break_in' => '12:30:00',
                'break_out' => '13:30:00',
            ],
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
        ], $application->proposalBreaks()
                ->orderBy('break_in')
                ->get(['break_in', 'break_out'])
                ->toArray());

        // 確認：元の勤怠・休憩は変更されない。
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );

        $this->travelBack();
    }

    /**
     * 申請テスト用の認証済み一般ユーザーを作成する。
     */
    private function createApplicationUser(): User
    {
        $user = new User();
        $user->name = '申請テストユーザー';
        $user->email = 'application-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 休憩欄が両方空なら、休憩なしの申請として保存する。
     */
    public function test_a_user_can_submit_an_application_without_breaks(): void
    {
        $user = $this->createApplicationUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // 元の勤怠には休憩がある。
        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($user);

        $response = $this->post(
            '/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:00',
                'new_clock_out' => '18:00',
                'new_break_in' => [''],
                'new_break_out' => [''],
                'comment' => '休憩の記録を修正します',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(route('attendance.show', [
            'id' => $attendance->id,
        ]));

        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 0);

        $application = $attendance->applications()->firstOrFail();

        $this->assertSame('承認待ち', $application->approval_status);
        $this->assertSame(
            '休憩の記録を修正します',
            $application->comment
        );

        // 申請時点では、元の休憩は削除・変更されない。
        $this->assertDatabaseCount('breaks', 1);

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );
    }

    /**
     * 承認待ちの間は再申請できず、最初の申請内容が保持される。
     */
    public function test_a_pending_application_prevents_duplicate_submission(): void
    {
        $user = $this->createApplicationUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の備考',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();

        $this->actingAs($user);

        $url = '/attendance/' . $attendance->id;

        // 実行：1回目の申請。
        $this->post($url, [
            'new_clock_in' => '09:30',
            'new_clock_out' => '18:30',
            'new_break_in' => ['12:30'],
            'new_break_out' => ['13:30'],
            'comment' => '最初の申請理由',
        ])->assertSessionHasNoErrors();

        $application = $attendance->applications()->firstOrFail();

        $applicationBefore = $application->fresh()->getAttributes();

        $proposalBreaksBefore = $application->proposalBreaks()
            ->orderBy('id')
            ->get()
            ->toArray();

        // 実行：異なる内容で2回目の申請。
        $response = $this->post($url, [
            'new_clock_in' => '10:00',
            'new_clock_out' => '19:00',
            'new_break_in' => ['13:00'],
            'new_break_out' => ['14:00'],
            'comment' => '2回目の申請理由',
        ]);

        $response->assertRedirect(route('attendance.show', [
            'id' => $attendance->id,
        ]));

        $response->assertSessionHasErrors([
            'application' => '承認待ちのため修正できません',
        ]);

        // 申請・申請された休憩が増えない。
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 1);

        // 最初の申請内容が上書きされない。
        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getAttributes()
        );

        $this->assertSame(
            $proposalBreaksBefore,
            $application->proposalBreaks()
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        // 元の勤怠も変更されない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 0);
    }

    /**
     * 承認済み履歴を保持したまま、新しい申請を作成できる。
     */
    public function test_a_user_can_reapply_after_approval(): void
    {
        $user = $this->createApplicationUser();

        // 過去の承認内容が反映済みの勤怠。
        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => '過去の申請理由',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $approvedApplication = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '過去の申請理由',
            'approval_status' => '承認済み',
            'application_date' => now(),
        ]);

        $approvedApplication->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        // 再申請前の保存内容を控える。
        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $approvedBefore = $approvedApplication
            ->fresh()
            ->getAttributes();

        $approvedBreaksBefore = $approvedApplication->proposalBreaks()
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->actingAs($user);

        // 実行：同じ勤怠へ、新しい修正内容を申請する。
        $response = $this->post(
            '/attendance/' . $attendance->id,
            [
                'new_clock_in' => '10:00',
                'new_clock_out' => '19:00',
                'new_break_in' => ['13:00'],
                'new_break_out' => ['14:00'],
                'comment' => '新しい申請理由',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(route('attendance.show', [
            'id' => $attendance->id,
        ]));

        // 過去の1件と、新しい1件が存在する。
        $this->assertDatabaseCount('applications', 2);
        $this->assertDatabaseCount('proposal_breaks', 2);

        $pendingApplication = $attendance->applications()
            ->where('approval_status', '承認待ち')
            ->firstOrFail();

        $this->assertNotSame(
            $approvedApplication->id,
            $pendingApplication->id
        );

        $this->assertDatabaseHas('applications', [
            'id' => $pendingApplication->id,
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_clock_in' => '10:00:00',
            'new_clock_out' => '19:00:00',
            'comment' => '新しい申請理由',
            'approval_status' => '承認待ち',
        ]);

        $this->assertDatabaseHas('proposal_breaks', [
            'application_id' => $pendingApplication->id,
            'break_in' => '13:00:00',
            'break_out' => '14:00:00',
        ]);

        // 過去の申請・申請された休憩は変更されない。
        $this->assertSame(
            $approvedBefore,
            $approvedApplication->fresh()->getAttributes()
        );

        $this->assertSame(
            $approvedBreaksBefore,
            $approvedApplication->proposalBreaks()
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        // 現在の勤怠・休憩も、承認前なので変更されない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );
    }

    /**
     * 入力エラーでは申請を作らず、元の勤怠と休憩も変更しない。
     */
    public function test_invalid_input_does_not_save_an_application(): void
    {
        $user = $this->createApplicationUser();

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

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();

        $this->actingAs($user);

        // 退勤18時に対して、休憩終了を18時30分にする。
        $response = $this->post(
            '/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:00',
                'new_clock_out' => '18:00',
                'new_break_in' => ['17:30'],
                'new_break_out' => ['18:30'],
                'comment' => '入力エラーの確認',
            ]
        );

        $response->assertRedirect(route('attendance.show', [
            'id' => $attendance->id,
        ]));

        $response->assertSessionHasErrors([
            'new_break_out.0' =>
                '休憩時間もしくは退勤時間が不適切な値です',
        ]);

        // 申請用テーブルには保存されない。
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);

        // 元の勤怠・休憩も保持される。
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );
    }

    /**
     * 権限のない申請では、申請を保存せず元データも変更しない。
     *
     * @dataProvider unauthorizedApplicationDataProvider
     */
    public function test_unauthorized_application_submission_is_rejected(
        string $actorType,
        ?string $redirectRoute
    ): void {
        // 準備：対象勤怠の持ち主。
        $owner = $this->createApplicationUser();

        $attendance = $owner->attendanceRecords()->create([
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

        // 未ログインのケースでは、ログイン状態を作らない。
        $actor = null;

        if ($actorType === 'unverified') {
            $owner->email_verified_at = null;
            $owner->save();

            $actor = $owner;
        } elseif (
            $actorType === 'other_user'
            || $actorType === 'admin'
        ) {
            $actor = new User();
            $actor->name = '申請アクセス確認ユーザー';
            $actor->email = 'application-actor@example.com';
            $actor->password = Hash::make('password123');
            $actor->admin_status = $actorType === 'admin';
            $actor->email_verified_at = now();
            $actor->save();
        }

        if ($actor !== null) {
            $this->actingAs($actor);
        }

        // 実行：入力ルールを満たす内容を送信する。
        $response = $this->post(
            '/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:30',
                'new_clock_out' => '18:30',
                'new_break_in' => ['12:30'],
                'new_break_out' => ['13:30'],
                'comment' => 'アクセス制限の確認',
            ]
        );

        // 確認：ケースに応じた方法で拒否される。
        if ($redirectRoute !== null) {
            $response->assertRedirect(route($redirectRoute));
        } else {
            $response->assertForbidden();
        }

        // 確認：申請が作成されない。
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);

        // 確認：元の勤怠・休憩も変更されない。
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );

        // アクセス拒否によってログイン状態が変わらない。
        if ($actor === null) {
            $this->assertGuest();
        } else {
            $this->assertAuthenticatedAs($actor);
        }
    }

    /**
     * 申請を拒否する利用者と、リダイレクト先。
     *
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function unauthorizedApplicationDataProvider(): array
    {
        return [
            '未ログイン' => [
                'guest',
                'login',
            ],
            'メール未認証の本人' => [
                'unverified',
                'verification.notice',
            ],
            '別の一般ユーザー' => [
                'other_user',
                null,
            ],
            '管理者' => [
                'admin',
                null,
            ],
        ];
    }

    /**
     * 申請者・対象勤怠・日付・状態・申請日時はサーバー側で決定する。
     */
    public function test_application_metadata_is_decided_by_the_server(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        $user = $this->createApplicationUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // 送信データに指定する、別ユーザーと別の勤怠。
        $otherUser = new User();
        $otherUser->name = '別の申請テストユーザー';
        $otherUser->email = 'other-application@example.com';
        $otherUser->password = Hash::make('password123');
        $otherUser->admin_status = false;
        $otherUser->email_verified_at = now();
        $otherUser->save();

        $otherAttendance = $otherUser->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $otherAttendanceBefore = $otherAttendance
            ->fresh()
            ->getAttributes();

        $this->actingAs($user);

        // 実行：正しい修正内容に加え、信用してはいけない値も送る。
        $response = $this->post(
            '/attendance/' . $attendance->id,
            [
                'new_clock_in' => '09:30',
                'new_clock_out' => '18:30',
                'new_break_in' => ['12:30'],
                'new_break_out' => ['13:30'],
                'comment' => '保存項目の確認',

                'user_id' => $otherUser->id,
                'attendance_record_id' => $otherAttendance->id,
                'new_date' => '2000-01-01',
                'approval_status' => '承認済み',
                'application_date' => '2000-01-01 00:00:00',
            ]
        );

        $response->assertSessionHasNoErrors();

        $response->assertRedirect(route('attendance.show', [
            'id' => $attendance->id,
        ]));

        $this->assertDatabaseCount('applications', 1);

        $application = $attendance->applications()->firstOrFail();

        // 確認：本人・対象勤怠の日付・承認待ちで保存される。
        $this->assertDatabaseHas('applications', [
            'id' => $application->id,
            'user_id' => $user->id,
            'attendance_record_id' => $attendance->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '保存項目の確認',
            'approval_status' => '承認待ち',
        ]);

        $this->assertSame(
            '2026-11-20 10:00:00',
            $application->application_date
                ->copy()
                ->setTimezone('Asia/Tokyo')
                ->format('Y-m-d H:i:s')
        );

        // 別ユーザー・別勤怠の申請は作られない。
        $this->assertDatabaseMissing('applications', [
            'user_id' => $otherUser->id,
        ]);

        $this->assertDatabaseMissing('applications', [
            'attendance_record_id' => $otherAttendance->id,
        ]);

        // 休憩も、今回作成した申請に紐づく。
        $this->assertDatabaseCount('proposal_breaks', 1);

        $this->assertDatabaseHas('proposal_breaks', [
            'application_id' => $application->id,
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        // 本人・別ユーザーの元の勤怠は変更されない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $otherAttendanceBefore,
            $otherAttendance->fresh()->getAttributes()
        );

        $this->travelBack();
    }
}
