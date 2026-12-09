<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\AttendanceReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceReportServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * サマリー・月次推移・今月の異常検知を集計する。
     */
    public function test_it_calculates_the_attendance_report(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportUser(
                'レポート対象者',
                'user@example.com'
            );

            // 対象期間の最初の月：実働8時間。
            $this->createReportAttendance(
                $user,
                '2026-06-01',
                '09:00:00',
                '18:00:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                ]
            );

            // 当月：実働9時間・残業1時間・遅刻1回。
            $this->createReportAttendance(
                $user,
                '2026-11-02',
                '09:30:00',
                '19:30:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                ]
            );

            // 当月：実働7時間・早退1回。
            $this->createReportAttendance(
                $user,
                '2026-11-03',
                '09:00:00',
                '17:00:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                ]
            );

            $service = app(AttendanceReportService::class);

            $report = $service->build($user);

            $this->assertSame([
                'total_work_minutes' => 1440,
                'total_overtime_minutes' => 60,
                'avg_work_minutes' => 480,
            ], $report['summary']);

            $this->assertSame([
                [
                    'month' => '2026/06',
                    'work_minutes' => 480,
                    'overtime_minutes' => 0,
                ],
                [
                    'month' => '2026/07',
                    'work_minutes' => 0,
                    'overtime_minutes' => 0,
                ],
                [
                    'month' => '2026/08',
                    'work_minutes' => 0,
                    'overtime_minutes' => 0,
                ],
                [
                    'month' => '2026/09',
                    'work_minutes' => 0,
                    'overtime_minutes' => 0,
                ],
                [
                    'month' => '2026/10',
                    'work_minutes' => 0,
                    'overtime_minutes' => 0,
                ],
                [
                    'month' => '2026/11',
                    'work_minutes' => 960,
                    'overtime_minutes' => 60,
                ],
            ], $report['monthlyTrend']);

            $this->assertSame([
                'late_count' => 1,
                'early_leave_count' => 1,
                'long_work_count' => 0,
            ], $report['anomalies']);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * テスト用の一般ユーザーを作成する。
     */
    private function createReportUser(
        string $name,
        string $email
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * テスト用の勤怠と休憩を作成する。
     *
     * @param array<int, array{
     *     break_in: string,
     *     break_out: string|null
     * }> $breaks
     */

    /**
     * 本人の対象6か月分だけを集計する。
     */
    public function test_it_excludes_other_users_and_dates_outside_the_period(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-30 23:59:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportUser(
                '対象ユーザー',
                'user@example.com'
            );

            $otherUser = $this->createReportUser(
                '別のユーザー',
                'other@example.com'
            );

            // 対象期間の初日。実働8時間。
            $this->createReportAttendance(
                $user,
                '2026-06-01',
                '09:00:00',
                '17:00:00'
            );

            // 対象期間の最終日。実働8時間。
            $this->createReportAttendance(
                $user,
                '2026-11-30',
                '09:00:00',
                '18:00:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                ]
            );

            // 対象期間より1日前。集計しない。
            $this->createReportAttendance(
                $user,
                '2026-05-31',
                '09:00:00',
                '21:00:00'
            );

            // 対象期間より1日後。集計しない。
            $this->createReportAttendance(
                $user,
                '2026-12-01',
                '09:00:00',
                '21:00:00'
            );

            // 対象期間内でも、別のユーザーなので集計しない。
            $this->createReportAttendance(
                $otherUser,
                '2026-11-02',
                '10:00:00',
                '23:00:00'
            );

            $report = app(AttendanceReportService::class)->build($user);

            $this->assertSame([
                'total_work_minutes' => 960,
                'total_overtime_minutes' => 0,
                'avg_work_minutes' => 480,
            ], $report['summary']);

            $this->assertSame(
                [
                    '2026/06',
                    '2026/07',
                    '2026/08',
                    '2026/09',
                    '2026/10',
                    '2026/11',
                ],
                array_column($report['monthlyTrend'], 'month')
            );

            $this->assertSame(
                [480, 0, 0, 0, 0, 480],
                array_column($report['monthlyTrend'], 'work_minutes')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($report['monthlyTrend'], 'overtime_minutes')
            );

            // 6月の早退や、別ユーザーの遅刻・長時間労働は数えない。
            $this->assertSame([
                'late_count' => 0,
                'early_leave_count' => 0,
                'long_work_count' => 0,
            ], $report['anomalies']);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 未退勤・休憩未終了の勤怠は、すべての集計から除外する。
     */
    public function test_it_excludes_unfinished_attendance_from_all_statistics(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportUser(
                '対象ユーザー',
                'user@example.com'
            );

            // 集計する確定済み勤怠。実働8時間。
            $this->createReportAttendance(
                $user,
                '2026-11-01',
                '09:00:00',
                '18:00:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                ]
            );

            // 未退勤。遅刻時刻でも異常検知に含めない。
            $this->createReportAttendance(
                $user,
                '2026-11-02',
                '10:00:00',
                null,
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                ]
            );

            // 退勤があっても休憩未終了なら、勤務時間は未確定。
            $this->createReportAttendance(
                $user,
                '2026-11-03',
                '10:00:00',
                '17:00:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => null,
                    ],
                ]
            );

            $report = app(AttendanceReportService::class)->build($user);

            // 平均の分母も、確定した1日だけ。
            $this->assertSame([
                'total_work_minutes' => 480,
                'total_overtime_minutes' => 0,
                'avg_work_minutes' => 480,
            ], $report['summary']);

            $this->assertSame(
                [0, 0, 0, 0, 0, 480],
                array_column($report['monthlyTrend'], 'work_minutes')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($report['monthlyTrend'], 'overtime_minutes')
            );

            $this->assertSame([
                'late_count' => 0,
                'early_leave_count' => 0,
                'long_work_count' => 0,
            ], $report['anomalies']);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 異常検知の境界を正しく判定する。
     *
     * @dataProvider anomalyBoundaryProvider
     */
    public function test_it_detects_anomaly_boundaries(
        string $clockIn,
        string $clockOut,
        array $breaks,
        int $expectedWorkMinutes,
        array $expectedAnomalies
    ): void {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportUser(
                '対象ユーザー',
                'user@example.com'
            );

            $this->createReportAttendance(
                $user,
                '2026-11-01',
                $clockIn,
                $clockOut,
                $breaks
            );

            $report = app(AttendanceReportService::class)->build($user);

            $this->assertSame(
                $expectedWorkMinutes,
                $report['summary']['total_work_minutes']
            );

            $this->assertSame(
                $expectedAnomalies,
                $report['anomalies']
            );
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 異常検知の境界値と期待する結果。
     */
    public static function anomalyBoundaryProvider(): array
    {
        $oneHourBreak = [
            [
                'break_in' => '12:00:00',
                'break_out' => '13:00:00',
            ],
        ];

        return [
            '始業・終業ちょうどは遅刻でも早退でもない' => [
                '09:00:00',
                '18:00:00',
                $oneHourBreak,
                480,
                [
                    'late_count' => 0,
                    'early_leave_count' => 0,
                    'long_work_count' => 0,
                ],
            ],

            '始業1分後は遅刻' => [
                '09:01:00',
                '18:00:00',
                $oneHourBreak,
                479,
                [
                    'late_count' => 1,
                    'early_leave_count' => 0,
                    'long_work_count' => 0,
                ],
            ],

            '終業1分前は早退' => [
                '09:00:00',
                '17:59:00',
                $oneHourBreak,
                479,
                [
                    'late_count' => 0,
                    'early_leave_count' => 1,
                    'long_work_count' => 0,
                ],
            ],

            '実働10時間ちょうどは長時間労働に含めない' => [
                '09:00:00',
                '20:00:00',
                $oneHourBreak,
                600,
                [
                    'late_count' => 0,
                    'early_leave_count' => 0,
                    'long_work_count' => 0,
                ],
            ],

            '実働10時間1分は長時間労働に含める' => [
                '09:00:00',
                '20:01:00',
                $oneHourBreak,
                601,
                [
                    'late_count' => 0,
                    'early_leave_count' => 0,
                    'long_work_count' => 1,
                ],
            ],
        ];
    }

    /**
     * 集計対象が0件なら、すべて0で返す。
     */
    public function test_it_returns_zero_statistics_when_no_attendance_exists(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportUser(
                '勤怠のないユーザー',
                'user@example.com'
            );

            $report = app(AttendanceReportService::class)->build($user);

            $this->assertSame([
                'total_work_minutes' => 0,
                'total_overtime_minutes' => 0,
                'avg_work_minutes' => 0,
            ], $report['summary']);

            $this->assertSame(
                [
                    '2026/06',
                    '2026/07',
                    '2026/08',
                    '2026/09',
                    '2026/10',
                    '2026/11',
                ],
                array_column($report['monthlyTrend'], 'month')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($report['monthlyTrend'], 'work_minutes')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($report['monthlyTrend'], 'overtime_minutes')
            );

            $this->assertSame([
                'late_count' => 0,
                'early_leave_count' => 0,
                'long_work_count' => 0,
            ], $report['anomalies']);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 平均労働時間の1分未満を切り捨てる。
     */
    public function test_it_rounds_down_average_work_minutes(): void
    {
        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportUser(
                '対象ユーザー',
                'user@example.com'
            );

            // 休憩なしで実働480分。
            $this->createReportAttendance(
                $user,
                '2026-11-01',
                '09:00:00',
                '17:00:00'
            );

            // 休憩なしで実働481分。残業は1分。
            $this->createReportAttendance(
                $user,
                '2026-11-02',
                '09:00:00',
                '17:01:00'
            );

            $report = app(AttendanceReportService::class)->build($user);

            $this->assertSame([
                'total_work_minutes' => 961,
                'total_overtime_minutes' => 1,
                'avg_work_minutes' => 480,
            ], $report['summary']);

            $this->assertSame(
                [
                    'month' => '2026/11',
                    'work_minutes' => 961,
                    'overtime_minutes' => 1,
                ],
                $report['monthlyTrend'][5]
            );
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 日本時間の当月を基準に、年をまたぐ6か月を集計する。
     */
    public function test_it_uses_the_current_month_in_japan_across_year_boundaries(): void
    {
        // UTCでは12月31日だが、日本時間では1月1日。
        $this->travelTo(
            Carbon::parse('2026-12-31 15:00:00', 'UTC')
        );

        try {
            $user = $this->createReportUser(
                '対象ユーザー',
                'user@example.com'
            );

            // 対象期間の初日。実働8時間。
            $this->createReportAttendance(
                $user,
                '2026-08-01',
                '09:00:00',
                '17:00:00'
            );

            // 対象期間より前なので集計しない。
            $this->createReportAttendance(
                $user,
                '2026-07-31',
                '09:00:00',
                '21:00:00'
            );

            // 前月の遅刻。労働時間には含めるが、今月の異常検知には含めない。
            $this->createReportAttendance(
                $user,
                '2026-12-10',
                '10:00:00',
                '18:00:00'
            );

            $report = app(AttendanceReportService::class)->build($user);

            $this->assertSame(
                [
                    '2026/08',
                    '2026/09',
                    '2026/10',
                    '2026/11',
                    '2026/12',
                    '2027/01',
                ],
                array_column($report['monthlyTrend'], 'month')
            );

            $this->assertSame(
                [480, 0, 0, 0, 480, 0],
                array_column($report['monthlyTrend'], 'work_minutes')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($report['monthlyTrend'], 'overtime_minutes')
            );

            $this->assertSame([
                'total_work_minutes' => 960,
                'total_overtime_minutes' => 0,
                'avg_work_minutes' => 480,
            ], $report['summary']);

            // 日本時間の当月は1月。12月の遅刻は数えない。
            $this->assertSame([
                'late_count' => 0,
                'early_leave_count' => 0,
                'long_work_count' => 0,
            ], $report['anomalies']);
        } finally {
            $this->travelBack();
        }
    }
    private function createReportAttendance(
        User $user,
        string $date,
        string $clockIn,
        ?string $clockOut,
        array $breaks = []
    ): AttendanceRecord {
        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => $date,
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'comment' => 'レポート集計テスト',
        ]);

        foreach ($breaks as $break) {
            $attendance->breaks()->create($break);
        }

        return $attendance;
    }
}
