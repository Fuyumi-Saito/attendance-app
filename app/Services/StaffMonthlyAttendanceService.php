<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\User;
use Carbon\Carbon;

class StaffMonthlyAttendanceService
{
    /**
     * 時間計算を担当するサービスを受け取る。
     */
    public function __construct(
        private AttendanceTimeCalculator $calculator
    ) {
    }

    /**
     * 対象スタッフの月初から月末までの表示データを作成する。
     *
     * @return array<int, array{
     *     id: int|null,
     *     date: string,
     *     clock_in: string,
     *     clock_out: string,
     *     total_break_time: string,
     *     total_time: string
     * }>
     */
    public function build(User $user, Carbon $month): array
    {
        // 呼び出し元のCarbonを変更しないよう、コピーして扱う。
        $date = $month->copy()->startOfMonth();

        $startDate = $date->toDateString();

        $endDate = $date->copy()
            ->endOfMonth()
            ->toDateString();

        $attendanceRecords = $user->attendanceRecords()
            ->with('breaks')
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date')
            ->get();

        $attendanceByDate = $attendanceRecords->keyBy(
            function (AttendanceRecord $attendance): string {
                return $attendance->date->format('Y-m-d');
            }
        );

        $rows = [];

        for ($day = 1; $day <= $date->daysInMonth; $day++) {
            $currentDate = $date->copy()->day($day);

            $attendance = $attendanceByDate->get(
                $currentDate->format('Y-m-d')
            );

            $row = [
                'id' => null,
                'date' => $currentDate
                    ->locale('ja')
                    ->isoFormat('MM/DD(ddd)'),
                'clock_in' => '',
                'clock_out' => '',
                'total_break_time' => '',
                'total_time' => '',
            ];

            if ($attendance !== null) {
                $times = $this->calculator->calculate($attendance);

                $row['id'] = $attendance->id;
                $row['clock_in'] = substr($attendance->clock_in, 0, 5);

                $row['clock_out'] = $attendance->clock_out !== null
                    ? substr($attendance->clock_out, 0, 5)
                    : '';

                $row['total_break_time'] = $this->formatDuration(
                    $times['total_break_minutes']
                );

                $row['total_time'] = $this->formatDuration(
                    $times['total_work_minutes']
                );
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * 分数を「時間:分」の表示へ変換する。
     */
    private function formatDuration(?int $minutes): string
    {
        if ($minutes === null) {
            return '';
        }

        return sprintf(
            '%d:%02d',
            intdiv($minutes, 60),
            $minutes % 60
        );
    }
}