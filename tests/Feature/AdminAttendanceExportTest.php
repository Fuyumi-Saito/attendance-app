<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAttendanceExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 指定したスタッフ・月の勤怠をCSVで出力する。
     */
    public function test_an_admin_can_export_the_selected_staffs_monthly_attendance(): void
    {
        $admin = $this->createExportUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createExportUser(
            '出力対象スタッフ',
            'user@example.com'
        );

        $otherUser = $this->createExportUser(
            '別のスタッフ',
            'other@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-01',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '出力対象の勤怠',
        ]);

        $break = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 同じスタッフでも、別の月の勤怠は出力しない。
        AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-10-31',
            'clock_in' => '07:00:00',
            'clock_out' => '16:00:00',
            'comment' => '別月の勤怠',
        ]);

        // 同じ日でも、別スタッフの勤怠は出力しない。
        AttendanceRecord::create([
            'user_id' => $otherUser->id,
            'date' => '2026-11-01',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '別スタッフの勤怠',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $breakBefore = $break->fresh()->getRawOriginal();

        $response = $this->actingAs($admin)
            ->post(route('admin.attendance.export'), [
                'user_id' => $user->id,
                'year_month' => '2026-11',
            ]);

        $response->assertOk();
        $response->assertSessionHasNoErrors();

        $response->assertDownload(
            'attendance_' . $user->id . '_2026-11.csv'
        );

        $response->assertHeader(
            'Content-Type',
            'text/csv; charset=UTF-8'
        );

        // ダウンロードされるCSVの本文を取得する。
        $content = $response->streamedContent();

        // 先頭3バイトがUTF-8のBOMになっている。
        $this->assertSame(
            "\xEF\xBB\xBF",
            substr($content, 0, 3)
        );

        $rows = $this->parseExportCsv($content);

        $this->assertSame(
            ['日付', '出勤', '退勤', '休憩', '合計'],
            $rows[0]
        );

        // 見出し1行＋11月の30日分。
        $this->assertCount(31, $rows);

        $this->assertSame(
            ['2026/11/01', '09:00', '18:00', '1:00', '8:00'],
            $rows[1]
        );

        // 勤怠がない日は、日付以外を空欄にする。
        $this->assertSame(
            ['2026/11/02', '', '', '', ''],
            $rows[2]
        );

        $this->assertSame(
            ['2026/11/30', '', '', '', ''],
            $rows[30]
        );

        // 全日の日付が、月初から順番に並ぶ。
        $expectedDates = [];

        for ($day = 1; $day <= 30; $day++) {
            $expectedDates[] = sprintf('2026/11/%02d', $day);
        }

        $this->assertSame(
            $expectedDates,
            array_column(array_slice($rows, 1), 0)
        );

        // 別月・別スタッフの時刻が混ざっていない。
        $this->assertStringNotContainsString('2026/10/31', $content);
        $this->assertStringNotContainsString('07:00', $content);
        $this->assertStringNotContainsString('10:00', $content);
        $this->assertStringNotContainsString('19:00', $content);

        // CSV出力によってデータは変更されない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 3);
        $this->assertDatabaseCount('breaks', 1);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 勤怠がない月も、月末までの日付を出力する。
     *
     * @dataProvider calendarMonthProvider
     */
    public function test_calendar_months_are_exported_correctly(
        string $yearMonth,
        int $daysInMonth
    ): void {
        $admin = $this->createExportUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createExportUser(
            '出力対象スタッフ',
            'user@example.com'
        );

        $response = $this->actingAs($admin)
            ->post(route('admin.attendance.export'), [
                'user_id' => $user->id,
                'year_month' => $yearMonth,
            ]);

        $response->assertOk();

        $response->assertDownload(
            'attendance_' . $user->id . '_' . $yearMonth . '.csv'
        );

        $rows = $this->parseExportCsv($response->streamedContent());

        $this->assertCount($daysInMonth + 1, $rows);

        $datePrefix = str_replace('-', '/', $yearMonth);

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $this->assertSame(
                [
                    sprintf('%s/%02d', $datePrefix, $day),
                    '',
                    '',
                    '',
                    '',
                ],
                $rows[$day]
            );
        }

        // 出力のために勤怠データを作成しない。
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
    }

    /**
     * 日数の異なる対象月。
     */
    public static function calendarMonthProvider(): array
    {
        return [
            '31日の月' => ['2026-12', 31],
            '平年の2月' => ['2026-02', 28],
            'うるう年の2月' => ['2028-02', 29],
        ];
    }

    /**
     * 複数休憩・未退勤・休憩中の時間を正しく出力する。
     *
     * @dataProvider attendanceStateProvider
     */
    public function test_attendance_states_are_exported_correctly(
        ?string $clockOut,
        array $breaks,
        array $expectedTimes
    ): void {
        $admin = $this->createExportUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createExportUser(
            '出力対象スタッフ',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-01',
            'clock_in' => '09:00:00',
            'clock_out' => $clockOut,
            'comment' => '勤怠状態の確認',
        ]);

        foreach ($breaks as $break) {
            $attendance->breaks()->create($break);
        }

        $attendanceBefore = $attendance->fresh()->getRawOriginal();

        $breaksBefore = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->map(fn($break): array => $break->getRawOriginal())
            ->all();

        $response = $this->actingAs($admin)
            ->post(route('admin.attendance.export'), [
                'user_id' => $user->id,
                'year_month' => '2026-11',
            ]);

        $response->assertOk();

        $rows = $this->parseExportCsv($response->streamedContent());

        $this->assertSame(
            array_merge(['2026/11/01'], $expectedTimes),
            $rows[1]
        );

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $breaksAfter = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->map(fn($break): array => $break->getRawOriginal())
            ->all();

        $this->assertSame($breaksBefore, $breaksAfter);
    }

    /**
     * 勤怠の状態と、出勤・退勤・休憩・合計の期待値。
     */
    public static function attendanceStateProvider(): array
    {
        return [
            '複数休憩を合計する' => [
                '18:00:00',
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                    [
                        'break_in' => '15:00:00',
                        'break_out' => '15:15:00',
                    ],
                ],
                ['09:00', '18:00', '1:15', '7:45'],
            ],

            '未退勤で休憩なし' => [
                null,
                [],
                ['09:00', '', '0:00', ''],
            ],

            '休憩中は終了済み休憩だけを合計する' => [
                null,
                [
                    [
                        'break_in' => '12:00:00',
                        'break_out' => '13:00:00',
                    ],
                    [
                        'break_in' => '15:00:00',
                        'break_out' => null,
                    ],
                ],
                ['09:00', '', '1:00', ''],
            ],
        ];
    }

    /**
     * 不正な年月ではCSVを出力しない。
     *
     * @dataProvider invalidExportMonthProvider
     */
    public function test_invalid_export_months_are_rejected(
        array $monthInput,
        string $expectedMessage
    ): void {
        $admin = $this->createExportUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createExportUser(
            '出力対象スタッフ',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-01',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '変更しない勤怠',
        ]);

        $break = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $breakBefore = $break->fresh()->getRawOriginal();

        $input = array_merge(
            ['user_id' => $user->id],
            $monthInput
        );

        $response = $this->actingAs($admin)
            ->post(route('admin.attendance.export'), $input);

        $response->assertRedirect(route('admin.staff.index'));

        $response->assertSessionHasErrors([
            'year_month' => $expectedMessage,
        ]);

        // ダウンロード用のレスポンスを返していない。
        $this->assertFalse(
            $response->headers->has('Content-Disposition')
        );

        // 不正な入力によって、保存済みデータが変わらない。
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
     * 不正な出力年月と期待するメッセージ。
     */
    public static function invalidExportMonthProvider(): array
    {
        return [
            '年月が未指定' => [
                [],
                '出力対象の年月を指定してください',
            ],
            '年月が空欄' => [
                ['year_month' => ''],
                '出力対象の年月を指定してください',
            ],
            '存在しない月' => [
                ['year_month' => '2026-13'],
                '出力対象の年月はYYYY-MM形式で指定してください',
            ],
            '月が1桁' => [
                ['year_month' => '2026-1'],
                '出力対象の年月はYYYY-MM形式で指定してください',
            ],
            '日付まで指定' => [
                ['year_month' => '2026-11-01'],
                '出力対象の年月はYYYY-MM形式で指定してください',
            ],
            '年月ではない文字列' => [
                ['year_month' => 'abc'],
                '出力対象の年月はYYYY-MM形式で指定してください',
            ],
            '配列を指定' => [
                ['year_month' => ['2026-11']],
                '出力対象の年月はYYYY-MM形式で指定してください',
            ],
        ];
    }

    /**
     * 不正なスタッフIDではCSVを出力しない。
     *
     * @dataProvider invalidExportStaffProvider
     */
    public function test_invalid_export_staff_are_rejected(
        string $case,
        string $expectedMessage
    ): void {
        $admin = $this->createExportUser(
            '管理者',
            'admin@example.com',
            true
        );

        $input = [
            'year_month' => '2026-11',
        ];

        switch ($case) {
            case 'missing':
                // user_id を送信しない。
                break;

            case 'empty':
                $input['user_id'] = '';
                break;

            case 'string':
                $input['user_id'] = 'abc';
                break;

            case 'array':
                $input['user_id'] = [$admin->id];
                break;

            case 'not_found':
                $input['user_id'] = 999999;
                break;

            case 'admin':
                $input['user_id'] = $admin->id;
                break;

            default:
                throw new \LogicException('未定義のテストケースです');
        }

        $response = $this->actingAs($admin)
            ->post(route('admin.attendance.export'), $input);

        $response->assertRedirect(route('admin.staff.index'));

        $response->assertSessionHasErrors([
            'user_id' => $expectedMessage,
        ]);

        $this->assertFalse(
            $response->headers->has('Content-Disposition')
        );

        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 不正なスタッフIDのケース。
     */
    public static function invalidExportStaffProvider(): array
    {
        return [
            'スタッフIDが未指定' => [
                'missing',
                '出力対象のスタッフを指定してください',
            ],
            'スタッフIDが空欄' => [
                'empty',
                '出力対象のスタッフを指定してください',
            ],
            '整数ではない文字列' => [
                'string',
                '出力対象のスタッフが不正です',
            ],
            '配列を指定' => [
                'array',
                '出力対象のスタッフが不正です',
            ],
            '存在しないスタッフ' => [
                'not_found',
                '出力対象のスタッフが見つかりません',
            ],
            '管理者のIDを指定' => [
                'admin',
                '出力対象のスタッフが見つかりません',
            ],
        ];
    }

    /**
     * 未ログインではCSVを出力できない。
     */
    public function test_a_guest_cannot_export_attendance(): void
    {
        $user = $this->createExportUser(
            '出力対象スタッフ',
            'user@example.com'
        );

        $response = $this->post(route('admin.attendance.export'), [
            'user_id' => $user->id,
            'year_month' => '2026-11',
        ]);

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();

        $this->assertFalse(
            $response->headers->has('Content-Disposition')
        );
    }

    /**
     * 一般ユーザーは、自分の勤怠でもCSVを出力できない。
     */
    public function test_a_regular_user_cannot_export_attendance(): void
    {
        $user = $this->createExportUser(
            '一般ユーザー',
            'user@example.com'
        );

        $response = $this->actingAs($user)
            ->post(route('admin.attendance.export'), [
                'user_id' => $user->id,
                'year_month' => '2026-11',
            ]);

        $response->assertForbidden();

        $this->assertFalse(
            $response->headers->has('Content-Disposition')
        );
    }

    /**
     * メール未認証の管理者もCSVを出力できる。
     */
    public function test_an_unverified_admin_can_export_attendance(): void
    {
        $admin = $this->createExportUser(
            'メール未認証の管理者',
            'admin@example.com',
            true
        );

        $admin->email_verified_at = null;
        $admin->save();

        $user = $this->createExportUser(
            '出力対象スタッフ',
            'user@example.com'
        );

        $response = $this->actingAs($admin)
            ->post(route('admin.attendance.export'), [
                'user_id' => $user->id,
                'year_month' => '2026-11',
            ]);

        $response->assertOk();

        $response->assertDownload(
            'attendance_' . $user->id . '_2026-11.csv'
        );

        $rows = $this->parseExportCsv($response->streamedContent());

        $this->assertCount(31, $rows);

        $this->assertSame(
            ['2026/11/01', '', '', '', ''],
            $rows[1]
        );

        $this->assertDatabaseCount('attendance_records', 0);
    }

    /**
     * テスト用ユーザーを作成する。
     */
    private function createExportUser(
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
     * BOM付きCSVを、比較用の行配列へ変換する。
     *
     * @return array<int, array<int, string|null>>
     */
    private function parseExportCsv(string $content): array
    {
        $stream = fopen('php://memory', 'r+');

        if ($stream === false) {
            throw new \RuntimeException('CSVの読み取り先を開けませんでした');
        }

        try {
            // BOMは見出しの文字列に含めず、取り除いてから読む。
            fwrite($stream, substr($content, 3));
            rewind($stream);

            $rows = [];

            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }
}
