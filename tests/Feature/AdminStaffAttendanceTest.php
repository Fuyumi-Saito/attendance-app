<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Carbon\Carbon;

class AdminStaffAttendanceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 選択したスタッフの対象月の勤怠だけを、全日付とともに表示する。
     */
    public function test_the_list_shows_the_selected_staffs_monthly_attendance(): void
    {
        $this->withoutVite();

        $admin = $this->createStaffAttendanceUser(
            '月次勤怠の管理者',
            'monthly-admin@example.com',
            true
        );

        $userA = $this->createStaffAttendanceUser(
            '月次スタッフA',
            'monthly-a@example.com'
        );

        $userB = $this->createStaffAttendanceUser(
            '月次スタッフB',
            'monthly-b@example.com'
        );

        $attendance = $userA->attendanceRecords()->create([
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

        $previousMonthAttendance = $userA->attendanceRecords()->create([
            'date' => '2026-10-30',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
        ]);

        $otherUserAttendance = $userB->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
        ]);

        $adminAttendance = $admin->attendanceRecords()->create([
            'date' => '2026-11-04',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/staff/' . $userA->id
            . '?date=2026-11'
        );

        $response->assertOk();
        $response->assertViewIs('admin.staff-attendance-list');

        // Bladeへ渡すuserは、ログイン中の管理者ではなくスタッフA。
        $this->assertTrue(
            $response->viewData('user')->is($userA)
        );

        $response->assertSee($userA->name . 'さんの勤怠');
        $response->assertSee('2026/11');

        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertCount(30, $rows);
        $this->assertSame('11/01(日)', $rows[0]['date']);
        $this->assertSame('11/30(月)', $rows[29]['date']);

        // 11月2日に、Aの勤怠と計算結果が表示される。
        $this->assertSame([
            'id' => $attendance->id,
            'date' => '11/02(月)',
            'clock_in' => '09:00',
            'clock_out' => '18:30',
            'total_break_time' => '1:15',
            'total_time' => '8:15',
        ], $rows[1]);

        // Bの勤怠がある日でも、Aの勤怠がなければ空欄。
        $this->assertSame([
            'id' => null,
            'date' => '11/03(火)',
            'clock_in' => '',
            'clock_out' => '',
            'total_break_time' => '',
            'total_time' => '',
        ], $rows[2]);

        // 表示する勤怠IDは、Aの対象月の1件だけ。
        $displayedIds = array_values(array_filter(
            array_column($rows, 'id'),
            static fn($id): bool => $id !== null
        ));

        $this->assertSame([$attendance->id], $displayedIds);

        $response->assertSee('1:15');
        $response->assertSee('8:15');

        // 管理者用の勤怠詳細リンクを表示する。
        $response->assertSee(
            'href="' . url('/admin/attendance/' . $attendance->id) . '"',
            false
        );

        // 一般ユーザー用の詳細リンクは使わない。
        $response->assertDontSee(
            'href="' . url('/attendance/' . $attendance->id) . '"',
            false
        );

        foreach ([
            $previousMonthAttendance,
            $otherUserAttendance,
            $adminAttendance,
        ] as $excludedAttendance) {
            $response->assertDontSee(
                'href="' . url(
                    '/admin/attendance/' . $excludedAttendance->id
                ) . '"',
                false
            );
        }
    }

    /**
     * スタッフ別月次勤怠テスト用のユーザーを作成する。
     */
    private function createStaffAttendanceUser(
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
     * 表示月の指定がなければ、日本時間の当月を表示する。
     */
    public function test_the_staff_list_defaults_to_the_current_month_in_japan(): void
    {
        $this->withoutVite();

        // UTCでは10月末、日本では11月1日。
        $this->travelTo(
            Carbon::parse('2026-10-31 15:30:00', 'UTC')
        );

        $admin = $this->createStaffAttendanceUser(
            '当月確認の管理者',
            'staff-current-admin@example.com',
            true
        );

        $staff = $this->createStaffAttendanceUser(
            '当月確認スタッフ',
            'staff-current-user@example.com'
        );

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/staff/' . $staff->id
        );

        $response->assertOk();
        $response->assertSee('2026/11');

        $this->assertTrue(
            $response->viewData('user')->is($staff)
        );

        $this->assertSame(
            '2026-11-01',
            $response->viewData('date')->format('Y-m-d')
        );

        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertCount(30, $rows);
        $this->assertSame('11/01(日)', $rows[0]['date']);
        $this->assertSame('11/30(月)', $rows[29]['date']);

        $this->travelBack();
    }

    /**
     * 月の日数と前月・翌月のリンクが正しく、対象スタッフも保持される。
     *
     * @dataProvider staffCalendarMonthDataProvider
     */
    public function test_staff_calendar_months_are_displayed_correctly(
        string $yearMonth,
        int $expectedDays,
        string $expectedPreviousMonth,
        string $expectedNextMonth
    ): void {
        $this->withoutVite();

        $admin = $this->createStaffAttendanceUser(
            '月切替の管理者',
            'staff-calendar-admin@example.com',
            true
        );

        $staff = $this->createStaffAttendanceUser(
            '月切替スタッフ',
            'staff-calendar-user@example.com'
        );

        $this->actingAs($admin);

        $path = '/admin/attendance/staff/' . $staff->id;

        $response = $this->get(
            $path . '?date=' . $yearMonth
        );

        $response->assertOk();

        $this->assertTrue(
            $response->viewData('user')->is($staff)
        );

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

        $month = substr($yearMonth, 5, 2);

        $this->assertStringStartsWith(
            $month . '/01(',
            $rows[0]['date']
        );

        $this->assertStringStartsWith(
            sprintf('%s/%02d(', $month, $expectedDays),
            $rows[$expectedDays - 1]['date']
        );

        // 勤怠0件でも、その月の全日付が空欄付きで表示される。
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

        $response->assertSee(
            'href="?date=' . $expectedPreviousMonth . '"',
            false
        );

        $response->assertSee(
            'href="?date=' . $expectedNextMonth . '"',
            false
        );

        // 前月へ移動しても、同じスタッフの一覧になる。
        $previousResponse = $this->get(
            $path . '?date=' . $expectedPreviousMonth
        );

        $previousResponse->assertOk();

        $this->assertTrue(
            $previousResponse->viewData('user')->is($staff)
        );

        $this->assertSame(
            $expectedPreviousMonth,
            $previousResponse->viewData('date')->format('Y-m')
        );

        // 翌月へ移動しても、同じスタッフの一覧になる。
        $nextResponse = $this->get(
            $path . '?date=' . $expectedNextMonth
        );

        $nextResponse->assertOk();

        $this->assertTrue(
            $nextResponse->viewData('user')->is($staff)
        );

        $this->assertSame(
            $expectedNextMonth,
            $nextResponse->viewData('date')->format('Y-m')
        );
    }

    /**
     * 表示月の日数と前月・翌月。
     *
     * @return array<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function staffCalendarMonthDataProvider(): array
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
     * 不正な年月では、対象スタッフの一覧へ戻ってエラーになる。
     *
     * @dataProvider invalidStaffMonthDataProvider
     */
    public function test_invalid_staff_months_are_rejected(
        string $query
    ): void {
        $admin = $this->createStaffAttendanceUser(
            '年月入力確認の管理者',
            'invalid-month-admin@example.com',
            true
        );

        $staff = $this->createStaffAttendanceUser(
            '年月入力確認スタッフ',
            'invalid-month-staff@example.com'
        );

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/staff/' . $staff->id
            . '?' . $query
        );

        // 対象スタッフのIDを保持し、不正なクエリは除いて戻る。
        $response->assertRedirect(
            route('admin.attendance.staff', [
                'id' => $staff->id,
            ])
        );

        $response->assertSessionHasErrors([
            'date' => '表示月はYYYY-MM形式で指定してください',
        ]);

        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 拒否する表示月のクエリ文字列。
     *
     * @return array<string, array{0: string}>
     */
    public static function invalidStaffMonthDataProvider(): array
    {
        return [
            '存在しない月' => [
                'date=2026-13',
            ],
            '年月ではない文字列' => [
                'date=abc',
            ],
            '日付まで指定' => [
                'date=2026-11-02',
            ],
            '月が1桁' => [
                'date=2026-1',
            ],
            '配列を指定' => [
                'date[]=2026-11',
            ],
        ];
    }

    /**
     * 存在しないスタッフIDでは404になる。
     */
    public function test_a_missing_staff_returns_not_found(): void
    {
        $admin = $this->createStaffAttendanceUser(
            '対象確認の管理者',
            'missing-staff-admin@example.com',
            true
        );

        $this->actingAs($admin);

        // 指定するIDが存在しないことを確認する。
        $this->assertFalse(
            User::whereKey(999999)->exists()
        );

        $response = $this->get(
            '/admin/attendance/staff/999999?date=2026-11'
        );

        $response->assertNotFound();
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 管理者のIDは、スタッフ別月次勤怠の対象にできない。
     */
    public function test_an_admin_id_cannot_be_selected_as_staff(): void
    {
        $admin = $this->createStaffAttendanceUser(
            '対象外の管理者',
            'excluded-staff-admin@example.com',
            true
        );

        // 管理者に勤怠があっても、スタッフの対象にはしない。
        $admin->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/staff/' . $admin->id
            . '?date=2026-11'
        );

        $response->assertNotFound();
        $this->assertAuthenticatedAs($admin);
    }

    /**
     * 未ログインではスタッフ別月次勤怠を開けない。
     */
    public function test_a_guest_cannot_view_staff_attendance(): void
    {
        $staff = $this->createStaffAttendanceUser(
            '未ログイン確認スタッフ',
            'guest-check-staff@example.com'
        );

        $response = $this->get(
            '/admin/attendance/staff/' . $staff->id
            . '?date=2026-11'
        );

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    /**
     * 一般ユーザーは、自分の勤怠でも管理者用URLでは開けない。
     */
    public function test_a_regular_user_cannot_view_staff_attendance(): void
    {
        $staff = $this->createStaffAttendanceUser(
            '権限確認スタッフ',
            'restricted-monthly-staff@example.com'
        );

        $this->actingAs($staff);

        $response = $this->get(
            '/admin/attendance/staff/' . $staff->id
            . '?date=2026-11'
        );

        $response->assertForbidden();
        $this->assertAuthenticatedAs($staff);
    }

    /**
     * 勤務途中の勤怠を、未確定の時間は空欄として表示する。
     *
     * @dataProvider unfinishedStaffAttendanceDataProvider
     */
    public function test_unfinished_staff_attendance_is_displayed_correctly(
        array $breaks,
        string $expectedBreakTime
    ): void {
        $this->withoutVite();

        $admin = $this->createStaffAttendanceUser(
            '勤務途中確認の管理者',
            'unfinished-monthly-admin@example.com',
            true
        );

        $staff = $this->createStaffAttendanceUser(
            '勤務途中確認スタッフ',
            'unfinished-monthly-staff@example.com'
        );

        $attendance = $staff->attendanceRecords()->create([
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

        $attendanceBefore = $attendance->fresh()->getAttributes();

        $breaksBefore = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->actingAs($admin);

        $response = $this->get(
            '/admin/attendance/staff/' . $staff->id
            . '?date=2026-11'
        );

        $response->assertOk();
        $response->assertViewIs('admin.staff-attendance-list');

        $rows = $response->viewData('formattedAttendanceRecords');

        $this->assertCount(30, $rows);

        // 11月2日は、配列の位置1。
        $this->assertSame([
            'id' => $attendance->id,
            'date' => '11/02(月)',
            'clock_in' => '09:00',
            'clock_out' => '',
            'total_break_time' => $expectedBreakTime,
            'total_time' => '',
        ], $rows[1]);

        $response->assertSee(
            'href="' . url('/admin/attendance/' . $attendance->id) . '"',
            false
        );

        // 閲覧によって退勤・休憩終了を登録しない。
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
     * 未退勤の休憩データと、表示する休憩時間。
     *
     * @return array<string, array{
     *     0: array<int, array{0: string, 1: string|null}>,
     *     1: string
     * }>
     */
    public static function unfinishedStaffAttendanceDataProvider(): array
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
