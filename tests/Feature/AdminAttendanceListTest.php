<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Carbon\Carbon;

class AdminAttendanceListTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 指定日に勤怠がある一般ユーザーだけを表示する。
     */
    public function test_the_list_shows_regular_users_attendance_for_the_selected_day(): void
    {
        $this->withoutVite();

        $admin = $this->createDailyListUser(
            '日別一覧の管理者',
            'daily-admin@example.com',
            true
        );

        $userA = $this->createDailyListUser(
            '日別スタッフA',
            'daily-a@example.com'
        );

        $userB = $this->createDailyListUser(
            '日別スタッフB',
            'daily-b@example.com'
        );

        $userC = $this->createDailyListUser(
            '勤怠なしスタッフC',
            'daily-c@example.com'
        );

        $attendanceA = $userA->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:30:00',
        ]);

        $attendanceA->breaks()->createMany([
            [
                'break_in' => '12:00:00',
                'break_out' => '13:00:00',
            ],
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
        ]);

        $attendanceB = $userB->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '10:00:00',
            'clock_out' => '18:00:00',
        ]);

        // 指定日とは別の勤怠。
        $otherDayAttendance = $userA->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
        ]);

        // 管理者に勤怠があっても、一覧から除外する。
        $adminAttendance = $admin->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/list?date=2026-11-02'
        );

        $response->assertOk();
        $response->assertViewIs('admin.admin-attendance-list');

        $this->assertSame(
            '2026-11-02',
            $response->viewData('date')->format('Y-m-d')
        );

        $rows = $response->viewData('formattedAttendanceRecords');

        // ユーザーID順に、対象の2件だけが表示される。
        $this->assertSame([
            [
                'id' => $attendanceA->id,
                'name' => $userA->name,
                'clock_in' => '09:00',
                'clock_out' => '18:30',
                'total_break_time' => '1:15',
                'total_time' => '8:15',
            ],
            [
                'id' => $attendanceB->id,
                'name' => $userB->name,
                'clock_in' => '10:00',
                'clock_out' => '18:00',
                'total_break_time' => '0:00',
                'total_time' => '8:00',
            ],
        ], $rows);

        $response->assertSee($userA->name);
        $response->assertSee($userB->name);
        $response->assertDontSee($userC->name);
        $response->assertDontSee($admin->name);

        $response->assertSee('1:15');
        $response->assertSee('8:15');
        $response->assertSee('0:00');

        // 詳細リンクは管理者用のURLを使う。
        foreach ([$attendanceA, $attendanceB] as $attendance) {
            $response->assertSee(
                'href="' . url('/admin/attendance/' . $attendance->id) . '"',
                false
            );
        }

        // 別日・管理者の勤怠へのリンクは表示しない。
        foreach ([$otherDayAttendance, $adminAttendance] as $attendance) {
            $response->assertDontSee(
                'href="' . url('/admin/attendance/' . $attendance->id) . '"',
                false
            );
        }
    }

    /**
     * 日別一覧テスト用のユーザーを作成する。
     */
    private function createDailyListUser(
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
     * 日付の指定がなければ、日本時間の当日を表示する。
     */
    public function test_the_list_defaults_to_today_in_japan(): void
    {
        $this->withoutVite();

        // UTCでは11月1日、日本では11月2日。
        $this->travelTo(
            Carbon::parse('2026-11-01 15:30:00', 'UTC')
        );

        $admin = $this->createDailyListUser(
            '当日表示の管理者',
            'today-admin@example.com',
            true
        );

        $user = $this->createDailyListUser(
            '当日表示スタッフ',
            'today-staff@example.com'
        );

        $todayAttendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '00:10:00',
        ]);

        $user->attendanceRecords()->create([
            'date' => '2026-11-01',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get('/admin/attendance/list');

        $response->assertOk();

        $this->assertSame(
            '2026-11-02',
            $response->viewData('date')->format('Y-m-d')
        );

        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertSame(
            [$todayAttendance->id],
            array_column($rows, 'id')
        );

        $response->assertSee('2026/11/02');

        $this->travelBack();
    }

    /**
     * 日付の境界をまたいでも、前日・翌日リンクが正しい。
     *
     * @dataProvider dailyNavigationDataProvider
     */
    public function test_previous_and_next_day_links_are_correct(
        string $selectedDate,
        string $expectedPreviousDay,
        string $expectedNextDay
    ): void {
        $this->withoutVite();

        $admin = $this->createDailyListUser(
            '日付切替の管理者',
            'navigation-admin@example.com',
            true
        );

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/list?date=' . $selectedDate
        );

        $response->assertOk();

        $this->assertSame(
            $selectedDate,
            $response->viewData('date')->format('Y-m-d')
        );

        $this->assertSame(
            $expectedPreviousDay,
            $response->viewData('previousDay')
        );

        $this->assertSame(
            $expectedNextDay,
            $response->viewData('nextDay')
        );

        $response->assertSee(
            'href="?date=' . $expectedPreviousDay . '"',
            false
        );

        $response->assertSee(
            'href="?date=' . $expectedNextDay . '"',
            false
        );
    }

    /**
     * 表示日と前日・翌日の期待値。
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function dailyNavigationDataProvider(): array
    {
        return [
            '月末から翌月へ' => [
                '2026-11-30',
                '2026-11-29',
                '2026-12-01',
            ],
            '年末から翌年へ' => [
                '2026-12-31',
                '2026-12-30',
                '2027-01-01',
            ],
            '年始から前年へ' => [
                '2027-01-01',
                '2026-12-31',
                '2027-01-02',
            ],
            'うるう年の2月末' => [
                '2028-02-29',
                '2028-02-28',
                '2028-03-01',
            ],
        ];
    }

    /**
     * 対象日の勤怠がなくても、日別一覧を表示できる。
     */
    public function test_a_day_without_attendance_can_be_displayed(): void
    {
        $this->withoutVite();

        $admin = $this->createDailyListUser(
            '空一覧の管理者',
            'empty-admin@example.com',
            true
        );

        $user = $this->createDailyListUser(
            '対象日に勤怠がないスタッフ',
            'empty-staff@example.com'
        );

        // 別日の勤怠は存在する状態にする。
        $otherAttendance = $user->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/list?date=2026-11-02'
        );

        $response->assertOk();
        $response->assertViewIs('admin.admin-attendance-list');

        $this->assertSame(
            [],
            $response->viewData('formattedAttendanceRecords')
        );

        $response->assertSee('2026/11/02');
        $response->assertSee('名前');
        $response->assertSee('出勤');
        $response->assertSee('退勤');
        $response->assertSee('休憩');
        $response->assertSee('合計');

        $response->assertDontSee($user->name);

        $response->assertDontSee(
            'href="' . url('/admin/attendance/' . $otherAttendance->id) . '"',
            false
        );
    }

    /**
     * 不正な表示日は、指定したエラーで拒否される。
     *
     * @dataProvider invalidDailyDateDataProvider
     */
    public function test_invalid_dates_are_rejected(string $query): void
    {
        $admin = $this->createDailyListUser(
            '日付入力確認の管理者',
            'invalid-date-admin@example.com',
            true
        );

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/list?' . $query
        );

        $response->assertRedirect(
            route('admin.attendance.index')
        );

        $response->assertSessionHasErrors([
            'date' => '表示日はYYYY-MM-DD形式で指定してください',
        ]);

        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 拒否する表示日のクエリ文字列。
     *
     * @return array<string, array{0: string}>
     */
    public static function invalidDailyDateDataProvider(): array
    {
        return [
            '存在しない日' => [
                'date=2026-11-31',
            ],
            '平年の2月29日' => [
                'date=2027-02-29',
            ],
            '日付ではない文字列' => [
                'date=abc',
            ],
            '年月だけを指定' => [
                'date=2026-11',
            ],
            '配列を指定' => [
                'date[]=2026-11-02',
            ],
        ];
    }

    /**
     * 未ログインでは管理者の日別勤怠一覧を開けない。
     */
    public function test_a_guest_cannot_view_the_admin_daily_list(): void
    {
        $response = $this->get(
            '/admin/attendance/list?date=2026-11-02'
        );

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    /**
     * 一般ユーザーは管理者の日別勤怠一覧を開けない。
     */
    public function test_a_regular_user_cannot_view_the_admin_daily_list(): void
    {
        $user = $this->createDailyListUser(
            'アクセス確認スタッフ',
            'restricted-daily-user@example.com'
        );

        $this->actingAs($user);

        $response = $this->get(
            '/admin/attendance/list?date=2026-11-02'
        );

        $response->assertForbidden();
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 未退勤では勤務時間を空欄にし、終了済みの休憩だけを表示する。
     *
     * @dataProvider unfinishedDailyAttendanceDataProvider
     */
    public function test_unfinished_attendance_is_displayed_correctly(
        array $breaks,
        string $expectedBreakTime
    ): void {
        $this->withoutVite();

        $admin = $this->createDailyListUser(
            '勤務途中確認の管理者',
            'unfinished-admin@example.com',
            true
        );

        $user = $this->createDailyListUser(
            '勤務途中のスタッフ',
            'unfinished-staff@example.com'
        );

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => null,
        ]);

        foreach ($breaks as $break) {
            $attendance->breaks()->create([
                'break_in' => $break[0],
                'break_out' => $break[1],
            ]);
        }

        // 表示によって保存内容が変わらないことも確認する。
        $attendanceBefore = $attendance->fresh()->getAttributes();

        $breaksBefore = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/list?date=2026-11-02'
        );

        $response->assertOk();
        $response->assertViewIs('admin.admin-attendance-list');

        $this->assertSame([
            [
                'id' => $attendance->id,
                'name' => $user->name,
                'clock_in' => '09:00',
                'clock_out' => '',
                'total_break_time' => $expectedBreakTime,
                'total_time' => '',
            ],
        ], $response->viewData('formattedAttendanceRecords'));

        // 勤務途中でも、存在する勤怠への詳細リンクは表示する。
        $response->assertSee(
            'href="' . url('/admin/attendance/' . $attendance->id) . '"',
            false
        );

        // 閲覧によって、退勤・休憩終了を自動登録しない。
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
    }

    /**
     * 未退勤の勤怠と、表示する休憩時間。
     *
     * @return array<string, array{
     *     0: array<int, array{0: string, 1: string|null}>,
     *     1: string
     * }>
     */
    public static function unfinishedDailyAttendanceDataProvider(): array
    {
        return [
            '休憩なしで出勤中' => [
                [],
                '0:00',
            ],
            '休憩終了後も出勤中' => [
                [
                    ['12:00:00', '13:00:00'],
                ],
                '1:00',
            ],
            '2回目の休憩中' => [
                [
                    ['12:00:00', '13:00:00'],
                    ['15:00:00', null],
                ],
                '1:00',
            ],
        ];
    }
}
