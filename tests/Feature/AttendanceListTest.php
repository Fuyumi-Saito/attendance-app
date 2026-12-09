<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Carbon\Carbon;

class AttendanceListTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人の対象月の勤怠だけを、月の全日付とともに表示する。
     */
    public function test_the_list_shows_only_the_users_selected_month(): void
    {
        $this->withoutVite();

        // 準備：ログインする本人を保存する。
        $user = new User();
        $user->name = '一覧テストユーザー';
        $user->email = 'attendance-list@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        // 準備：別ユーザーを保存する。
        $otherUser = new User();
        $otherUser->name = '別の一覧テストユーザー';
        $otherUser->email = 'other-list@example.com';
        $otherUser->password = Hash::make('password123');
        $otherUser->admin_status = false;
        $otherUser->email_verified_at = now();
        $otherUser->save();

        // 準備：本人の11月の勤怠を作る。
        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:30:00',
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

        // 準備：表示対象ではない、本人の前月の勤怠。
        $previousMonthAttendance = $user->attendanceRecords()->create([
            'date' => '2026-10-30',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
        ]);

        // 準備：表示対象ではない、別ユーザーの11月の勤怠。
        $otherAttendance = $otherUser->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
        ]);

        $this->actingAs($user);

        // 実行：2026年11月の一覧を開く。
        $response = $this->get('/attendance/list?date=2026-11');

        $response->assertOk();
        $response->assertViewIs('user.user-attendance-list');
        $response->assertSee('2026/11');

        // 確認：画面へ渡された1か月分のデータ。
        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertCount(30, $rows);

        // 月初から月末まで、日付が順番に並ぶ。
        $this->assertSame('11/01(日)', $rows[0]['date']);
        $this->assertSame('11/30(月)', $rows[29]['date']);

        // 本人の11月2日の勤怠と計算結果が入る。
        $this->assertSame([
            'id' => $attendance->id,
            'date' => '11/02(月)',
            'clock_in' => '09:00',
            'clock_out' => '18:30',
            'total_break_time' => '1:15',
            'total_time' => '8:15',
        ], $rows[1]);

        // 本人の勤怠がない11月3日は、時刻・IDが空になる。
        $this->assertSame([
            'id' => null,
            'date' => '11/03(火)',
            'clock_in' => '',
            'clock_out' => '',
            'total_break_time' => '',
            'total_time' => '',
        ], $rows[2]);

        // 一覧に含まれる勤怠IDは、本人の対象月の1件だけ。
        $displayedIds = array_values(array_filter(
            array_column($rows, 'id'),
            static fn($id): bool => $id !== null
        ));

        $this->assertSame([$attendance->id], $displayedIds);

        // 確認：整形した時間が実際のHTMLにも表示される。
        $response->assertSee('1:15');
        $response->assertSee('8:15');

        // 詳細リンクも、本人の対象月の勤怠だけが表示される。
        $response->assertSee(
            'href="' . url('/attendance/' . $attendance->id) . '"',
            false
        );

        $response->assertDontSee(
            'href="' . url('/attendance/' . $previousMonthAttendance->id) . '"',
            false
        );

        $response->assertDontSee(
            'href="' . url('/attendance/' . $otherAttendance->id) . '"',
            false
        );
    }

    /**
     * 月の指定がなければ、日本時間の当月を表示する。
     */
    public function test_the_list_defaults_to_the_current_month_in_japan(): void
    {
        $this->withoutVite();

        // UTCでは10月末だが、日本時間では11月1日。
        $this->travelTo(
            Carbon::parse('2026-10-31 15:30:00', 'UTC')
        );

        $user = $this->createAttendanceListUser();

        $this->actingAs($user);

        $response = $this->get('/attendance/list');

        $response->assertOk();
        $response->assertSee('2026/11');

        $date = $response->viewData('date');

        $this->assertSame('2026-11-01', $date->format('Y-m-d'));

        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertCount(30, $rows);
        $this->assertSame('11/01(日)', $rows[0]['date']);
        $this->assertSame('11/30(月)', $rows[29]['date']);

        $this->travelBack();
    }

    /**
     * 月の日数と前月・翌月のリンクが正しい。
     *
     * @dataProvider calendarMonthDataProvider
     */
    public function test_the_list_handles_calendar_months(
        string $yearMonth,
        int $expectedDays,
        string $expectedPreviousMonth,
        string $expectedNextMonth
    ): void {
        $this->withoutVite();

        $user = $this->createAttendanceListUser();

        $this->actingAs($user);

        $response = $this->get(
            '/attendance/list?date=' . $yearMonth
        );

        $response->assertOk();

        $this->assertSame(
            $yearMonth,
            $response->viewData('date')->format('Y-m')
        );

        $this->assertSame(
            $expectedPreviousMonth,
            $response->viewData('previousMonth')
        );

        $this->assertSame(
            $expectedNextMonth,
            $response->viewData('nextMonth')
        );

        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertCount($expectedDays, $rows);

        // 月初と月末の日付を確認する。
        $month = substr($yearMonth, 5, 2);

        $this->assertStringStartsWith(
            $month . '/01(',
            $rows[0]['date']
        );

        $this->assertStringStartsWith(
            sprintf('%s/%02d(', $month, $expectedDays),
            $rows[$expectedDays - 1]['date']
        );

        // 勤怠がない月でも、全日付の空欄データが作られる。
        foreach ($rows as $row) {
            $this->assertSame([
                'id' => null,
                'date' => $row['date'],
                'clock_in' => '',
                'clock_out' => '',
                'total_break_time' => '',
                'total_time' => '',
            ], $row);
        }

        // 実際のHTMLにも前月・翌月のリンクがある。
        $response->assertSee(
            'href="?date=' . $expectedPreviousMonth . '"',
            false
        );

        $response->assertSee(
            'href="?date=' . $expectedNextMonth . '"',
            false
        );
    }

    /**
     * 月の日数と、前月・翌月の期待値。
     *
     * @return array<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function calendarMonthDataProvider(): array
    {
        return [
            '30日の月' => [
                '2026-11',
                30,
                '2026-10',
                '2026-12',
            ],
            '12月から翌年へ' => [
                '2026-12',
                31,
                '2026-11',
                '2027-01',
            ],
            '1月から前年へ' => [
                '2027-01',
                31,
                '2026-12',
                '2027-02',
            ],
            '平年の2月' => [
                '2027-02',
                28,
                '2027-01',
                '2027-03',
            ],
            'うるう年の2月' => [
                '2028-02',
                29,
                '2028-01',
                '2028-03',
            ],
        ];
    }

    /**
     * 一覧テスト用の認証済み一般ユーザーを作成する。
     */
    private function createAttendanceListUser(): User
    {
        $user = new User();
        $user->name = '月表示テストユーザー';
        $user->email = 'calendar-list@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 不正な表示月はエラーになる。
     *
     * @dataProvider invalidListMonthDataProvider
     */
    public function test_invalid_list_months_are_rejected(string $query): void
    {
        $user = $this->createAttendanceListUser();

        $this->actingAs($user);

        $response = $this->get('/attendance/list?' . $query);

        $response->assertRedirect(route('attendance.list'));

        $response->assertSessionHasErrors([
            'date' => '表示月はYYYY-MM形式で指定してください',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    /**
     * 不正な表示月のクエリ文字列。
     *
     * @return array<string, array{0: string}>
     */
    public static function invalidListMonthDataProvider(): array
    {
        return [
            '存在しない月' => [
                'date=2026-13',
            ],
            '年月ではない文字列' => [
                'date=abc',
            ],
            '日付まで指定している' => [
                'date=2026-11-01',
            ],
            '月が1桁' => [
                'date=2026-1',
            ],
            '配列を指定している' => [
                'date[]=2026-11',
            ],
        ];
    }

    /**
     * 未ログインでは一般ユーザーの勤怠一覧を開けない。
     */
    public function test_a_guest_cannot_view_the_attendance_list(): void
    {
        $response = $this->get('/attendance/list');

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * メール未認証では一般ユーザーの勤怠一覧を開けない。
     */
    public function test_an_unverified_user_cannot_view_the_attendance_list(): void
    {
        $user = $this->createAttendanceListUser();

        // 今回は未認証の状態に変更する。
        $user->email_verified_at = null;
        $user->save();

        $this->actingAs($user);

        $response = $this->get('/attendance/list');

        $response->assertRedirect(route('verification.notice'));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 管理者は一般ユーザーの勤怠一覧を開けない。
     */
    public function test_an_admin_cannot_view_the_user_attendance_list(): void
    {
        $admin = $this->createAttendanceListUser();

        // 今回は管理者として準備する。
        $admin->admin_status = true;
        $admin->save();

        $this->actingAs($admin);

        $response = $this->get('/attendance/list');

        $response->assertForbidden();
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 勤怠の状態に応じて、空欄と時間を正しく表示する。
     *
     * @dataProvider attendanceDisplayStateDataProvider
     */
    public function test_the_list_formats_attendance_states(
        ?string $clockOut,
        array $breaks,
        string $expectedClockOut,
        string $expectedBreakTime,
        string $expectedTotalTime
    ): void {
        $this->withoutVite();

        $user = $this->createAttendanceListUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => $clockOut,
        ]);

        foreach ($breaks as $break) {
            $attendance->breaks()->create([
                'break_in' => $break[0],
                'break_out' => $break[1],
            ]);
        }

        $this->actingAs($user);

        $response = $this->get('/attendance/list?date=2026-11');

        $response->assertOk();

        $rows = $response->viewData('formattedAttendanceRecords');

        // 11月2日は、配列の位置1に入る。
        $this->assertSame([
            'id' => $attendance->id,
            'date' => '11/02(月)',
            'clock_in' => '09:00',
            'clock_out' => $expectedClockOut,
            'total_break_time' => $expectedBreakTime,
            'total_time' => $expectedTotalTime,
        ], $rows[1]);

        // 勤怠が存在するので、詳細リンクが表示される。
        $response->assertSee(
            'href="' . url('/attendance/' . $attendance->id) . '"',
            false
        );
    }

    /**
     * 勤怠の状態と、一覧に表示する期待値。
     *
     * @return array<string, array{
     *     0: string|null,
     *     1: array<int, array{0: string, 1: string|null}>,
     *     2: string,
     *     3: string,
     *     4: string
     * }>
     */
    public static function attendanceDisplayStateDataProvider(): array
    {
        return [
            '未退勤で休憩なし' => [
                null,
                [],
                '',
                '0:00',
                '',
            ],
            '未退勤で休憩終了済み' => [
                null,
                [
                    ['12:00:00', '13:00:00'],
                ],
                '',
                '1:00',
                '',
            ],
            '休憩中は終了済み休憩だけを表示する' => [
                null,
                [
                    ['12:00:00', '13:00:00'],
                    ['15:00:00', null],
                ],
                '',
                '1:00',
                '',
            ],
            '退勤済みで休憩なし' => [
                '18:00:00',
                [],
                '18:00',
                '0:00',
                '9:00',
            ],
        ];
    }
}
