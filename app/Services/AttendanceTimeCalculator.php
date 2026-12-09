<?php

namespace App\Services;

use App\Models\AttendanceRecord;

class AttendanceTimeCalculator
{
    /**
     * 勤怠の休憩時間と勤務時間を分単位で計算する。
     *
     * @return array{
     *     total_break_minutes: int,
     *     total_work_minutes: int|null
     * }
     */
    public function calculate(AttendanceRecord $attendance): array
    {
        $totalBreakSeconds = 0;
        $hasOpenBreak = false;

        foreach ($attendance->breaks as $break) {
            // 終了していない休憩は、合計に含めない。
            if ($break->break_out === null) {
                $hasOpenBreak = true;
                continue;
            }

            $totalBreakSeconds +=
                $this->timeToSeconds($break->break_out)
                - $this->timeToSeconds($break->break_in);
        }

        $totalWorkMinutes = null;

        // 退勤済みで、終了していない休憩もなければ計算する。
        if (
            $attendance->clock_out !== null
            && !$hasOpenBreak
        ) {
            $workSeconds =
                $this->timeToSeconds($attendance->clock_out)
                - $this->timeToSeconds($attendance->clock_in)
                - $totalBreakSeconds;

            $totalWorkMinutes = intdiv($workSeconds, 60);
        }

        return [
            'total_break_minutes' => intdiv($totalBreakSeconds, 60),
            'total_work_minutes' => $totalWorkMinutes,
        ];
    }

    /**
     * HH:MM:SS形式の時刻を、午前0時からの秒数へ変換する。
     */
    private function timeToSeconds(string $time): int
    {
        [$hours, $minutes, $seconds] = array_map(
            'intval',
            explode(':', $time)
        );

        return $hours * 3600 + $minutes * 60 + $seconds;
    }
}