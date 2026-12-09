<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceStampTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 一般ユーザーはサーバーの日本時間で出勤できる。
     */
    public function test_a_user_can_clock_in(): void
    {
        $this->withoutVite();

        // 準備：テスト中の現在時刻を日本時間の9時に固定する。
        $this->travelTo(
            Carbon::parse('2026-11-18 09:00:00', 'Asia/Tokyo')
        );

        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = '打刻テストユーザー';
        $user->email = 'stamp-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        $this->actingAs($user);

        // 実行：出勤ボタンと同じデータを送る。
        $response = $this->post('/attendance', [
            'action' => 'clock_in',
        ]);

        // 確認：入力エラーなく、勤怠登録画面へ戻る。
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('attendance.index'));

        // 確認：本人の勤怠が、固定した日時で1件保存される。
        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $user->id,
            'date' => '2026-11-18',
            'clock_in' => '09:00:00',
            'clock_out' => null,
        ]);

        // 出勤しただけなので、休憩はまだ作成されない。
        $this->assertDatabaseCount('breaks', 0);

        // 確認：画面が出勤中になる。
        $this->get('/attendance')
            ->assertOk()
            ->assertViewHas('attendanceStatus', '出勤中')
            ->assertSee('出勤中');

        // 固定した現在時刻を解除する。
        $this->travelBack();
    }

    /**
     * 一般ユーザーは休憩を開始・終了し、複数回記録できる。
     */
    public function test_a_user_can_take_multiple_breaks(): void
    {
        $this->withoutVite();

        // 準備：9時に出勤する。
        $this->travelTo(
            Carbon::parse('2026-11-18 09:00:00', 'Asia/Tokyo')
        );

        $user = new User();
        $user->name = '休憩テストユーザー';
        $user->email = 'break-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        $this->actingAs($user);

        $this->post('/attendance', [
            'action' => 'clock_in',
        ])->assertSessionHasNoErrors();

        $attendance = $user->attendanceRecords()->firstOrFail();

        // 実行：12時に1回目の休憩を開始する。
        $this->travelTo(
            Carbon::parse('2026-11-18 12:00:00', 'Asia/Tokyo')
        );

        $this->post('/attendance', [
            'action' => 'break_in',
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('attendance.index'));

        $this->assertDatabaseCount('breaks', 1);

        $this->assertDatabaseHas('breaks', [
            'attendance_record_id' => $attendance->id,
            'break_in' => '12:00:00',
            'break_out' => null,
        ]);

        $firstBreak = $attendance->breaks()->firstOrFail();

        $this->get('/attendance')
            ->assertOk()
            ->assertViewHas('attendanceStatus', '休憩中')
            ->assertSee('休憩中');

        // 実行：13時に1回目の休憩を終了する。
        $this->travelTo(
            Carbon::parse('2026-11-18 13:00:00', 'Asia/Tokyo')
        );

        $this->post('/attendance', [
            'action' => 'break_out',
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('attendance.index'));

        // 同じレコードに終了時刻が保存される。
        $this->assertDatabaseCount('breaks', 1);

        $this->assertDatabaseHas('breaks', [
            'id' => $firstBreak->id,
            'attendance_record_id' => $attendance->id,
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $this->get('/attendance')
            ->assertOk()
            ->assertViewHas('attendanceStatus', '出勤中');

        // 実行：15時に2回目の休憩を開始する。
        $this->travelTo(
            Carbon::parse('2026-11-18 15:00:00', 'Asia/Tokyo')
        );

        $this->post('/attendance', [
            'action' => 'break_in',
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('attendance.index'));

        $this->assertDatabaseCount('breaks', 2);

        $this->assertDatabaseHas('breaks', [
            'attendance_record_id' => $attendance->id,
            'break_in' => '15:00:00',
            'break_out' => null,
        ]);

        $this->get('/attendance')
            ->assertOk()
            ->assertViewHas('attendanceStatus', '休憩中');

        // 実行：15時15分に2回目の休憩を終了する。
        $this->travelTo(
            Carbon::parse('2026-11-18 15:15:00', 'Asia/Tokyo')
        );

        $this->post('/attendance', [
            'action' => 'break_out',
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('attendance.index'));

        $this->assertDatabaseCount('breaks', 2);

        $this->assertDatabaseHas('breaks', [
            'attendance_record_id' => $attendance->id,
            'break_in' => '15:00:00',
            'break_out' => '15:15:00',
        ]);

        // 1回目の休憩が上書きされていないことも確認する。
        $this->assertDatabaseHas('breaks', [
            'id' => $firstBreak->id,
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 休憩操作では勤怠が増えず、退勤時刻も変わらない。
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertNull($attendance->fresh()->clock_out);

        $this->get('/attendance')
            ->assertOk()
            ->assertViewHas('attendanceStatus', '出勤中');

        $this->travelBack();
    }

    /**
     * 一般ユーザーは退勤でき、画面に退勤済みと表示される。
     */
    public function test_a_user_can_clock_out(): void
    {
        $this->withoutVite();

        // 準備：9時に出勤する。
        $this->travelTo(
            Carbon::parse('2026-11-18 09:00:00', 'Asia/Tokyo')
        );

        $user = new User();
        $user->name = '退勤テストユーザー';
        $user->email = 'clock-out-test@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        $this->actingAs($user);

        $this->post('/attendance', [
            'action' => 'clock_in',
        ])->assertSessionHasNoErrors();

        $attendance = $user->attendanceRecords()->firstOrFail();

        // 実行：18時に退勤する。
        $this->travelTo(
            Carbon::parse('2026-11-18 18:00:00', 'Asia/Tokyo')
        );

        $response = $this->post('/attendance', [
            'action' => 'clock_out',
        ]);

        // 確認：エラーなく勤怠登録画面へ戻る。
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('attendance.index'));

        // 確認：既存の勤怠に退勤時刻が保存される。
        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user->id,
            'date' => '2026-11-18',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // 休憩を取っていないため、休憩レコードは作られない。
        $this->assertDatabaseCount('breaks', 0);

        // 確認：退勤済みの表示になり、打刻ボタンがなくなる。
        $this->get('/attendance')
            ->assertOk()
            ->assertViewHas('attendanceStatus', '退勤済')
            ->assertSee('退勤済')
            ->assertSee('お疲れ様でした。')
            ->assertDontSee('value="clock_in"', false)
            ->assertDontSee('value="break_in"', false)
            ->assertDontSee('value="break_out"', false)
            ->assertDontSee('value="clock_out"', false);

        $this->travelBack();
    }

    /**
     * 同じ日に再度出勤しても、勤怠は増えず出勤時刻も変わらない。
     */
    public function test_a_user_cannot_clock_in_twice_on_the_same_day(): void
    {
        // 準備：9時に出勤する。
        $this->travelTo(
            Carbon::parse('2026-11-18 09:00:00', 'Asia/Tokyo')
        );

        $user = new User();
        $user->name = '二重出勤テストユーザー';
        $user->email = 'duplicate-stamp@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        $this->actingAs($user);

        $this->post('/attendance', [
            'action' => 'clock_in',
        ])->assertSessionHasNoErrors();

        $attendance = $user->attendanceRecords()->firstOrFail();

        // 実行：9時5分に、もう一度出勤を送信する。
        $this->travelTo(
            Carbon::parse('2026-11-18 09:05:00', 'Asia/Tokyo')
        );

        $response = $this->from('/attendance')
            ->post('/attendance', [
                'action' => 'clock_in',
            ]);

        // 確認：エラーになり、勤怠登録画面へ戻る。
        $response->assertRedirect(route('attendance.index'));
        $response->assertSessionHasErrors([
            'action' => '本日はすでに出勤しています',
        ]);

        // 確認：元の勤怠が1件のまま保持される。
        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user->id,
            'date' => '2026-11-18',
            'clock_in' => '09:00:00',
            'clock_out' => null,
        ]);

        $this->assertDatabaseCount('breaks', 0);

        $this->travelBack();
    }

    /**
     * 現在の休憩状態に合わない操作ではデータを変更しない。
     *
     * @dataProvider invalidBreakOperationDataProvider
     */
    public function test_invalid_break_operations_do_not_change_data(
        bool $isOnBreak,
        string $action,
        string $message
    ): void {
        // 準備：操作する時刻を12時5分に固定する。
        $this->travelTo(
            Carbon::parse('2026-11-18 12:05:00', 'Asia/Tokyo')
        );

        $user = new User();
        $user->name = '休憩操作テストユーザー';
        $user->email = 'invalid-break@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 準備：9時に出勤済みの勤怠を作る。
        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-18',
            'clock_in' => '09:00:00',
        ]);

        // 「休憩中」のケースでは、終了していない休憩を作る。
        if ($isOnBreak) {
            $attendance->breaks()->create([
                'break_in' => '12:00:00',
            ]);
        }

        // 操作前のデータを保存しておく。
        $attendanceBefore = $attendance->fresh()->getAttributes();

        $breaksBefore = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->actingAs($user);

        // 実行：現在の状態では許可されない操作を送る。
        $response = $this->from('/attendance')
            ->post('/attendance', [
                'action' => $action,
            ]);

        // 確認：指定したエラーになる。
        $response->assertRedirect(route('attendance.index'));
        $response->assertSessionHasErrors([
            'action' => $message,
        ]);

        // 確認：勤怠が増えず、保存内容も変わらない。
        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        // 確認：休憩の件数と内容も変わらない。
        $this->assertDatabaseCount(
            'breaks',
            $isOnBreak ? 1 : 0
        );

        $this->assertSame(
            $breaksBefore,
            $attendance->breaks()
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->travelBack();
    }

    /**
     * 現在の状態では許可されない休憩・退勤操作。
     *
     * @return array<string, array{0: bool, 1: string, 2: string}>
     */
    public static function invalidBreakOperationDataProvider(): array
    {
        return [
            '休憩中の退勤' => [
                true,
                'clock_out',
                '休憩を終了してから退勤してください',
            ],
            '休憩中の休憩入' => [
                true,
                'break_in',
                'すでに休憩中です',
            ],
            '休憩していない状態での休憩戻' => [
                false,
                'break_out',
                '休憩中ではありません',
            ],
        ];
    }

    /**
     * 未出勤・退勤済みの状態では不正な打刻を受け付けない。
     *
     * @dataProvider invalidAttendanceStateDataProvider
     */
    public function test_invalid_attendance_states_do_not_allow_stamping(
        bool $hasClockedOut,
        string $action,
        string $message
    ): void {
        $this->travelTo(
            Carbon::parse('2026-11-18 19:00:00', 'Asia/Tokyo')
        );

        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = '勤怠状態テストユーザー';
        $user->email = 'attendance-state@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 退勤済みのケースだけ、終了した勤怠を作る。
        if ($hasClockedOut) {
            $user->attendanceRecords()->create([
                'date' => '2026-11-18',
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
            ]);
        }

        // 操作前の勤怠一覧を保存する。
        $attendanceBefore = $user->attendanceRecords()
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->actingAs($user);

        // 実行：現在の状態では許可されない操作を送る。
        $response = $this->from('/attendance')
            ->post('/attendance', [
                'action' => $action,
            ]);

        // 確認：指定のエラーになり、勤怠登録画面へ戻る。
        $response->assertRedirect(route('attendance.index'));
        $response->assertSessionHasErrors([
            'action' => $message,
        ]);

        // 確認：勤怠の件数と保存内容が変わらない。
        $this->assertDatabaseCount(
            'attendance_records',
            $hasClockedOut ? 1 : 0
        );

        $this->assertSame(
            $attendanceBefore,
            $user->attendanceRecords()
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        // 確認：不正な操作で休憩が作られない。
        $this->assertDatabaseCount('breaks', 0);

        $this->travelBack();
    }

    /**
     * 未出勤・退勤済みの状態で拒否する操作。
     *
     * @return array<string, array{0: bool, 1: string, 2: string}>
     */
    public static function invalidAttendanceStateDataProvider(): array
    {
        return [
            '未出勤で休憩入' => [
                false,
                'break_in',
                '出勤済み・未退勤の場合のみ操作できます',
            ],
            '未出勤で休憩戻' => [
                false,
                'break_out',
                '出勤済み・未退勤の場合のみ操作できます',
            ],
            '未出勤で退勤' => [
                false,
                'clock_out',
                '出勤済み・未退勤の場合のみ操作できます',
            ],
            '退勤済みで休憩入' => [
                true,
                'break_in',
                '出勤済み・未退勤の場合のみ操作できます',
            ],
            '退勤済みで休憩戻' => [
                true,
                'break_out',
                '出勤済み・未退勤の場合のみ操作できます',
            ],
            '退勤済みで再度退勤' => [
                true,
                'clock_out',
                '出勤済み・未退勤の場合のみ操作できます',
            ],
            '退勤済みで再度出勤' => [
                true,
                'clock_in',
                '本日はすでに出勤しています',
            ],
        ];
    }

    /**
     * 不正なactionでは、勤怠や休憩を作成しない。
     *
     * @dataProvider invalidStampActionDataProvider
     */
    public function test_invalid_stamp_actions_are_rejected(
        array $input,
        string $message
    ): void {
        // 準備：メール認証済みの一般ユーザーを保存する。
        $user = new User();
        $user->name = '打刻入力テストユーザー';
        $user->email = 'invalid-action@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        $this->actingAs($user);

        // 実行：不正な形式や値で打刻を送信する。
        $response = $this->from('/attendance')
            ->post('/attendance', $input);

        // 確認：FormRequestが指定したエラーを返す。
        $response->assertRedirect(route('attendance.index'));
        $response->assertSessionHasErrors([
            'action' => $message,
        ]);

        // 確認：データが作成されない。
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);

        // 入力エラーでログアウトはされない。
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 打刻操作の入力チェックに使用するデータ。
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidStampActionDataProvider(): array
    {
        return [
            'actionがない' => [
                [],
                '打刻操作を選択してください',
            ],
            'actionが空文字' => [
                ['action' => ''],
                '打刻操作を選択してください',
            ],
            '許可していない値' => [
                ['action' => 'delete'],
                '打刻操作が不正です',
            ],
            'actionが配列' => [
                ['action' => ['clock_in']],
                '打刻操作が不正です',
            ],
        ];
    }

    /**
     * 未ログインでは打刻できない。
     */
    public function test_a_guest_cannot_stamp_attendance(): void
    {
        // 実行：ログインせずに出勤を送信する。
        $response = $this->post('/attendance', [
            'action' => 'clock_in',
        ]);

        // 確認：ログイン画面へ案内される。
        $response->assertRedirect(route('login'));
        $this->assertGuest();

        // 確認：打刻データは保存されない。
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
    }

    /**
     * メール未認証の一般ユーザーは打刻できない。
     */
    public function test_an_unverified_user_cannot_stamp_attendance(): void
    {
        // 準備：メール未認証の一般ユーザーを保存する。
        $user = new User();
        $user->name = '未認証打刻テストユーザー';
        $user->email = 'unverified-stamp@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = null;
        $user->save();

        $this->actingAs($user);

        // 実行：出勤を送信する。
        $response = $this->post('/attendance', [
            'action' => 'clock_in',
        ]);

        // 確認：メール認証誘導画面へ案内される。
        $response->assertRedirect(route('verification.notice'));

        // ログイン状態は保持され、認証は未完了のまま。
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->fresh()->email_verified_at);

        // 確認：打刻データは保存されない。
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
    }

    /**
     * 管理者は一般ユーザー用の打刻処理を利用できない。
     */
    public function test_an_admin_cannot_stamp_attendance(): void
    {
        // 準備：メール認証済みの管理者を保存する。
        $admin = new User();
        $admin->name = '管理者打刻テストユーザー';
        $admin->email = 'admin-stamp@example.com';
        $admin->password = Hash::make('password123');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        $this->actingAs($admin);

        // 実行：一般ユーザー用の出勤を送信する。
        $response = $this->post('/attendance', [
            'action' => 'clock_in',
        ]);

        // 確認：権限がないため403になる。
        $response->assertForbidden();
        $this->assertAuthenticatedAs($admin);

        // 確認：打刻データは保存されない。
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
    }

    /**
     * 送信されたIDや日時ではなく、本人とサーバー時刻で出勤する。
     */
    public function test_clock_in_ignores_submitted_user_and_timestamps(): void
    {
        // 準備：サーバーの現在時刻を日本時間の9時に固定する。
        $this->travelTo(
            Carbon::parse('2026-11-18 09:00:00', 'Asia/Tokyo')
        );

        // 準備：ログインする本人を保存する。
        $user = new User();
        $user->name = '本人テストユーザー';
        $user->email = 'stamp-owner@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 準備：送信データに指定する別ユーザーを保存する。
        $otherUser = new User();
        $otherUser->name = '別のテストユーザー';
        $otherUser->email = 'stamp-other@example.com';
        $otherUser->password = Hash::make('password123');
        $otherUser->admin_status = false;
        $otherUser->email_verified_at = now();
        $otherUser->save();

        $this->actingAs($user);

        // 実行：本人とは異なるIDや、任意の日時も一緒に送る。
        $response = $this->post('/attendance', [
            'action' => 'clock_in',
            'user_id' => $otherUser->id,
            'date' => '2000-01-01',
            'clock_in' => '01:23:45',
            'clock_out' => '02:34:56',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('attendance.index'));

        // 確認：本人の勤怠だけが、サーバーの日時で保存される。
        $this->assertDatabaseCount('attendance_records', 1);

        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $user->id,
            'date' => '2026-11-18',
            'clock_in' => '09:00:00',
            'clock_out' => null,
        ]);

        // 確認：別ユーザーの勤怠は作られない。
        $this->assertDatabaseMissing('attendance_records', [
            'user_id' => $otherUser->id,
        ]);

        // 確認：送信された任意の日付も保存されない。
        $this->assertDatabaseMissing('attendance_records', [
            'date' => '2000-01-01',
        ]);

        $this->assertDatabaseCount('breaks', 0);
        $this->assertAuthenticatedAs($user);

        $this->travelBack();
    }
}
