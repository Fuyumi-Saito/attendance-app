<?php

namespace Tests\Unit;

use App\Models\AttendanceBreak;
use App\Models\AttendanceRecord;
use App\Services\AttendanceTimeCalculator;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

class AttendanceTimeCalculatorTest extends TestCase
{
    /**
     * 勤怠と休憩から、休憩時間・勤務時間を計算できる。
     *
     * @dataProvider attendanceTimeDataProvider
     */
    public function test_it_calculates_attendance_times(
        string $clockIn,
        ?string $clockOut,
        array $breaks,
        int $expectedBreakMinutes,
        ?int $expectedWorkMinutes
    ): void {
        // 準備：DBへ保存せず、勤怠モデルを作る。
        $attendance = new AttendanceRecord([
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
        ]);

        // 準備：休憩モデルも、保存せずに作る。
        $breakModels = [];

        foreach ($breaks as $break) {
            $breakModels[] = new AttendanceBreak([
                'break_in' => $break[0],
                'break_out' => $break[1],
            ]);
        }

        // 取得済みのリレーションとして休憩をセットする。
        $attendance->setRelation(
            'breaks',
            new Collection($breakModels)
        );

        // 実行：計算クラスへ勤怠を渡す。
        $calculator = new AttendanceTimeCalculator();
        $result = $calculator->calculate($attendance);

        // 確認：結果と型が期待どおりである。
        $this->assertSame([
            'total_break_minutes' => $expectedBreakMinutes,
            'total_work_minutes' => $expectedWorkMinutes,
        ], $result);
    }

    /**
     * 時間計算を確認するためのデータ。
     *
     * @return array<string, array{
     *     0: string,
     *     1: string|null,
     *     2: array<int, array{0: string, 1: string|null}>,
     *     3: int,
     *     4: int|null
     * }>
     */
    public static function attendanceTimeDataProvider(): array
    {
        return [
            '休憩なしで9時間勤務' => [
                '09:00:00',
                '18:00:00',
                [],
                0,
                540,
            ],
            '休憩1時間を差し引く' => [
                '09:00:00',
                '18:00:00',
                [
                    ['12:00:00', '13:00:00'],
                ],
                60,
                480,
            ],
            '複数回の休憩を合計する' => [
                '09:00:00',
                '18:30:00',
                [
                    ['12:00:00', '13:00:00'],
                    ['15:00:00', '15:15:00'],
                ],
                75,
                495,
            ],
            '未退勤なら勤務時間は未確定' => [
                '09:00:00',
                null,
                [
                    ['12:00:00', '13:00:00'],
                ],
                60,
                null,
            ],
            '休憩中は終了済み休憩だけを合計する' => [
                '09:00:00',
                null,
                [
                    ['12:00:00', '13:00:00'],
                    ['15:00:00', null],
                ],
                60,
                null,
            ],
            '勤務時間の1分未満を切り捨てる' => [
                '09:00:00',
                '18:00:30',
                [
                    ['12:00:00', '13:00:00'],
                ],
                60,
                480,
            ],
            '休憩の秒数は合計してから分に変換する' => [
                '09:00:00',
                '18:00:00',
                [
                    ['12:00:00', '12:00:30'],
                    ['15:00:00', '15:00:30'],
                ],
                1,
                539,
            ],
        ];
    }
}
