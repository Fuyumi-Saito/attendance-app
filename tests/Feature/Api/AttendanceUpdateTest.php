<?php

namespace Tests\Feature\Api;

use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use App\Models\Application;

class AttendanceUpdateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人が日付・出退勤・備考を更新できる。
     */
    public function test_a_user_can_update_their_attendance(): void
    {
        $user = $this->createUpdateUser(
            '更新するユーザー',
            'user@example.com'
        );

        $attendance = $this->createUpdateAttendance($user);
        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->putJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'date' => '2026-11-11',
                'clock_in' => '09:30:00',
                'clock_out' => '18:30:00',
                'comment' => 'APIで更新した備考',
            ]
        );

        $response->assertOk();

        $response->assertJsonPath('data.id', $attendance->id);
        $response->assertJsonPath('data.user_id', $user->id);
        $response->assertJsonPath('data.date', '2026-11-11');
        $response->assertJsonPath('data.clock_in', '09:30:00');
        $response->assertJsonPath('data.clock_out', '18:30:00');
        $response->assertJsonPath(
            'data.comment',
            'APIで更新した備考'
        );

        // 既存の休憩1時間を差し引き、実働8時間。
        $response->assertJsonPath('data.total_time', '08:00');
        $response->assertJsonPath('data.total_break_time', '01:00');

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user->id,
            'date' => '2026-11-11',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => 'APIで更新した備考',
        ]);

        $this->assertDatabaseMissing('attendance_records', [
            'id' => $attendance->id,
            'date' => '2026-11-10',
        ]);

        // API更新では、既存の休憩を作り直さない。
        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
        $this->assertDatabaseCount('applications', 0);
    }

    /**
     * 備考だけを更新した場合、未送信項目を維持する。
     */
    public function test_a_comment_only_patch_preserves_other_fields(): void
    {
        $user = $this->createUpdateUser(
            '更新するユーザー',
            'user@example.com'
        );

        $attendance = $this->createUpdateAttendance($user);
        $before = $attendance->fresh()->getRawOriginal();

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'comment' => '備考だけ変更しました',
            ]
        );

        $response->assertOk();

        $response->assertJsonPath(
            'data.comment',
            '備考だけ変更しました'
        );

        $updated = $attendance->fresh();

        // 変更を許可する項目以外は、すべて同じ。
        $this->assertSame(
            \Illuminate\Support\Arr::except(
                $before,
                ['comment', 'updated_at']
            ),
            \Illuminate\Support\Arr::except(
                $updated->getRawOriginal(),
                ['comment', 'updated_at']
            )
        );

        $this->assertSame(
            '備考だけ変更しました',
            $updated->comment
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $response->assertJsonPath('data.date', '2026-11-10');
        $response->assertJsonPath('data.clock_in', '09:00:00');
        $response->assertJsonPath('data.clock_out', '18:00:00');
        $response->assertJsonPath('data.total_time', '08:00');
    }

    /**
     * 明示的なnullは、退勤時刻・備考を空にする更新として扱う。
     */
    public function test_explicit_null_clears_clock_out_and_comment(): void
    {
        $user = $this->createUpdateUser(
            '更新するユーザー',
            'user@example.com'
        );

        $attendance = $this->createUpdateAttendance($user);

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'clock_out' => null,
                'comment' => null,
            ]
        );

        $response->assertOk();

        $response->assertJsonPath('data.clock_out', null);
        $response->assertJsonPath('data.comment', null);

        // 未退勤になったため、勤務時間は未確定。
        $response->assertJsonPath('data.total_time', '');

        // 終了済みの休憩は、そのまま残る。
        $response->assertJsonPath('data.total_break_time', '01:00');

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => null,
            'comment' => null,
        ]);

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
    }

    /**
     * 管理者は他ユーザーの勤怠を更新できる。
     */
    public function test_an_admin_can_update_another_users_attendance(): void
    {
        $owner = $this->createUpdateUser(
            '勤怠の持ち主',
            'owner@example.com'
        );

        $admin = $this->createUpdateUser(
            '管理者',
            'admin@example.com',
            true
        );

        $attendance = $this->createUpdateAttendance($owner);

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        // 管理者自身に同じ日付の勤怠があっても、
        // 持ち主が異なるため更新の妨げにはならない。
        $adminAttendance = $this->createUpdateAttendance($admin);
        $adminBefore = $adminAttendance->fresh()->getRawOriginal();

        Sanctum::actingAs($admin, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'date' => '2026-11-10',
                'comment' => '管理者が更新した備考',

                // 送信しても持ち主の変更には使われない。
                'user_id' => $admin->id,
            ]
        );

        $response->assertOk();

        $response->assertJsonPath('data.id', $attendance->id);
        $response->assertJsonPath('data.user_id', $owner->id);
        $response->assertJsonPath('data.user.name', $owner->name);
        $response->assertJsonPath(
            'data.comment',
            '管理者が更新した備考'
        );

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $owner->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '管理者が更新した備考',
        ]);

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $adminBefore,
            $adminAttendance->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 2);
    }

    /**
     * 管理者の更新でも、持ち主の別勤怠と同じ日付には変更できない。
     */
    public function test_an_update_cannot_duplicate_the_owners_attendance_date(): void
    {
        $owner = $this->createUpdateUser(
            '勤怠の持ち主',
            'owner@example.com'
        );

        $admin = $this->createUpdateUser(
            '管理者',
            'admin@example.com',
            true
        );

        $attendance = $this->createUpdateAttendance($owner);

        $otherAttendance = AttendanceRecord::create([
            'user_id' => $owner->id,
            'date' => '2026-11-11',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
            'comment' => '重複先の既存勤怠',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $otherBefore = $otherAttendance->fresh()->getRawOriginal();

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        Sanctum::actingAs($admin, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'date' => '2026-11-11',
            ]
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['date']);

        $this->assertSame(
            ['この日付の勤怠は既に登録されています。'],
            $response->json('errors.date')
        );

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $otherBefore,
            $otherAttendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 2);
        $this->assertDatabaseCount('breaks', 1);
    }

    /**
     * 別ユーザーに同じ日付の勤怠があっても更新できる。
     */
    public function test_another_users_date_does_not_prevent_an_update(): void
    {
        $owner = $this->createUpdateUser(
            '勤怠の持ち主',
            'owner@example.com'
        );

        $otherUser = $this->createUpdateUser(
            '別ユーザー',
            'other@example.com'
        );

        $attendance = $this->createUpdateAttendance($owner);

        $otherAttendance = AttendanceRecord::create([
            'user_id' => $otherUser->id,
            'date' => '2026-11-11',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
            'comment' => '別ユーザーの勤怠',
        ]);

        $otherBefore = $otherAttendance->fresh()->getRawOriginal();

        Sanctum::actingAs($owner, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'date' => '2026-11-11',
            ]
        );

        $response->assertOk();
        $response->assertJsonPath('data.date', '2026-11-11');
        $response->assertJsonPath('data.user_id', $owner->id);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $owner->id,
            'date' => '2026-11-11',
        ]);

        $this->assertSame(
            $otherBefore,
            $otherAttendance->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 2);
    }

    /**
     * 時刻の部分更新では、既存の出退勤・休憩との整合を確認する。
     *
     * @dataProvider invalidTimeUpdateProvider
     */
    public function test_inconsistent_partial_time_updates_are_rejected(
        array $input,
        string $errorField,
        string $expectedMessage
    ): void {
        $user = $this->createUpdateUser(
            '更新するユーザー',
            'user@example.com'
        );

        $attendance = $this->createUpdateAttendance($user);
        $attendanceBefore = $attendance->fresh()->getRawOriginal();

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            $input
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors([$errorField]);

        $this->assertSame(
            [$expectedMessage],
            $response->json('errors.' . $errorField)
        );

        // 拒否された場合、勤怠も休憩も変更しない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 既存値と矛盾する時刻の変更。
     */
    public static function invalidTimeUpdateProvider(): array
    {
        return [
            '出勤だけ変更して既存退勤より後になる' => [
                ['clock_in' => '19:00:00'],
                'clock_out',
                '退勤時刻は出勤時刻より後の時刻を指定してください。',
            ],

            '退勤だけ変更して既存出勤より前になる' => [
                ['clock_out' => '08:00:00'],
                'clock_out',
                '退勤時刻は出勤時刻より後の時刻を指定してください。',
            ],

            '出勤を既存休憩開始より後にする' => [
                ['clock_in' => '12:30:00'],
                'clock_in',
                '出勤時刻は既存の休憩開始時刻以前にしてください。',
            ],

            '退勤を既存休憩終了より前にする' => [
                ['clock_out' => '12:30:00'],
                'clock_out',
                '退勤時刻と既存の休憩時間の関係が不正です。',
            ],
        ];
    }

    /**
     * 承認待ちの申請がある場合は、本人・管理者ともに更新できない。
     *
     * @dataProvider pendingApplicationActorProvider
     */
    public function test_pending_applications_prevent_api_updates(
        bool $asAdmin
    ): void {
        $owner = $this->createUpdateUser(
            '勤怠の持ち主',
            'owner@example.com'
        );

        $actor = $asAdmin
            ? $this->createUpdateUser(
                '操作する管理者',
                'admin@example.com',
                true
            )
            : $owner;

        $attendance = $this->createUpdateAttendance($owner);
        $break = $attendance->breaks()->sole();

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $owner->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '承認待ちの申請内容',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        $proposalBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $breakBefore = $break->fresh()->getRawOriginal();
        $applicationBefore = $application->fresh()->getRawOriginal();
        $proposalBreakBefore = $proposalBreak->fresh()->getRawOriginal();

        Sanctum::actingAs($actor, ['*']);

        // 入力自体は正しい値を送る。
        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'comment' => 'APIから直接変更しようとした備考',
            ]
        );

        $response->assertStatus(409);

        $response->assertExactJson([
            'error' => '承認待ちの申請があるため更新できません。',
        ]);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $proposalBreakBefore,
            $proposalBreak->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 1);
    }

    /**
     * 承認待ちの勤怠を更新しようとする利用者。
     */
    public static function pendingApplicationActorProvider(): array
    {
        return [
            '本人による更新' => [false],
            '管理者による更新' => [true],
        ];
    }

    /**
     * 送信された更新項目が不正なら、422で拒否する。
     *
     * @dataProvider invalidUpdateInputProvider
     */
    public function test_invalid_update_input_is_rejected(
        array $input,
        string $errorField,
        string $expectedMessage
    ): void {
        $user = $this->createUpdateUser(
            '更新するユーザー',
            'user@example.com'
        );

        $attendance = $this->createUpdateAttendance($user);
        $attendanceBefore = $attendance->fresh()->getRawOriginal();

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            $input
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors([$errorField]);

        $this->assertSame(
            [$expectedMessage],
            $response->json('errors.' . $errorField)
        );

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
    }

    /**
     * 不正な更新内容と期待するメッセージ。
     */
    public static function invalidUpdateInputProvider(): array
    {
        return [
            '日付にnullを指定' => [
                ['date' => null],
                'date',
                '勤怠日は必須です。',
            ],
            '日付の形式が不正' => [
                ['date' => '2026/11/10'],
                'date',
                '勤怠日は YYYY-MM-DD 形式で指定してください。',
            ],
            '出勤時刻が空欄' => [
                ['clock_in' => ''],
                'clock_in',
                '出勤時刻は必須です。',
            ],
            '出勤時刻に秒がない' => [
                ['clock_in' => '09:00'],
                'clock_in',
                '出勤時刻は HH:MM:SS 形式で指定してください。',
            ],
            '退勤時刻に秒がない' => [
                ['clock_out' => '18:00'],
                'clock_out',
                '退勤時刻は HH:MM:SS 形式で指定してください。',
            ],
            '備考が256文字' => [
                ['comment' => str_repeat('あ', 256)],
                'comment',
                '備考は 255 文字以内で入力してください。',
            ],
        ];
    }

    /**
     * 未認証では勤怠を更新できない。
     */
    public function test_an_unauthenticated_request_cannot_update_attendance(): void
    {
        $user = $this->createUpdateUser(
            '勤怠の持ち主',
            'user@example.com'
        );

        $attendance = $this->createUpdateAttendance($user);
        $attendanceBefore = $attendance->fresh()->getRawOriginal();

        $break = $attendance->breaks()->sole();
        $breakBefore = $break->fresh()->getRawOriginal();

        // Sanctum::actingAs() を使わず、未認証のまま送信する。
        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            [
                'comment' => '未認証で変更しようとした備考',
            ]
        );

        $response->assertUnauthorized();

        $response->assertExactJson([
            'message' => 'Unauthenticated.',
        ]);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );
    }

    /**
     * 認証済みでも、存在しない勤怠は更新できない。
     */
    public function test_updating_missing_attendance_returns_not_found(): void
    {
        $user = $this->createUpdateUser(
            '更新するユーザー',
            'user@example.com'
        );

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson(
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => 999999,
            ]),
            [
                'comment' => '存在しない勤怠への更新',
            ]
        );

        $response->assertNotFound();

        $response->assertExactJson([
            'error' => '勤怠情報が見つかりませんでした。',
        ]);

        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
    }

    /**
     * テスト用ユーザーを作成する。
     */
    private function createUpdateUser(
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
     * 休憩1時間を含む、更新対象の勤怠を作成する。
     */
    private function createUpdateAttendance(User $user): AttendanceRecord
    {
        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の備考',
        ]);

        $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        return $attendance;
    }
}
