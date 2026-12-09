<?php

namespace App\Services;

use App\Models\User;

class AttendanceReportService
{
    /**
     * 勤務時間を計算するサービスを受け取る。
     */
    public function __construct(
        private AttendanceTimeCalculator $calculator
    ) {
    }

    /**
     * 本人の当月を含む6か月分の勤怠レポートを作成する。
     *
     * @return array{
     *     summary: array{
     *         total_work_minutes: int,
     *         total_overtime_minutes: int,
     *         avg_work_minutes: int
     *     },
     *     monthlyTrend: array<int, array{
     *         month: string,
     *         work_minutes: int,
     *         overtime_minutes: int
     *     }>,
     *     anomalies: array{
     *         late_count: int,
     *         early_leave_count: int,
     *         long_work_count: int
     *     }
     * }
     */
    public function build(User $user): array
    {
        $currentMonth = now('Asia/Tokyo')->startOfMonth();

        $startDate = $currentMonth->copy()
            ->subMonths(5)
            ->toDateString();

        $endDate = $currentMonth->copy()
            ->endOfMonth()
            ->toDateString();

        // 記録のない月も含め、6か月分の入れ物を先に作る。
        $monthlyTotals = [];

        for ($monthsAgo = 5; $monthsAgo >= 0; $monthsAgo--) {
            $month = $currentMonth->copy()->subMonths($monthsAgo);

            $monthlyTotals[$month->format('Y-m')] = [
                'month' => $month->format('Y/m'),
                'work_minutes' => 0,
                'overtime_minutes' => 0,
            ];
        }

        $summary = [
            'total_work_minutes' => 0,
            'total_overtime_minutes' => 0,
            'avg_work_minutes' => 0,
        ];

        $anomalies = [
            'late_count' => 0,
            'early_leave_count' => 0,
            'long_work_count' => 0,
        ];

        $workDayCount = 0;
        $currentMonthKey = $currentMonth->format('Y-m');

        $attendanceRecords = $user->attendanceRecords()
            ->with('breaks')
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date')
            ->get();

        foreach ($attendanceRecords as $attendance) {
            $times = $this->calculator->calculate($attendance);
            $workMinutes = $times['total_work_minutes'];

            // 未退勤・休憩未終了の勤怠は、すべての集計から除外する。
            if ($workMinutes === null) {
                continue;
            }

            // 1日の実働8時間を超えた分を残業とする。
            $overtimeMinutes = max(0, $workMinutes - 8 * 60);

            $summary['total_work_minutes'] += $workMinutes;
            $summary['total_overtime_minutes'] += $overtimeMinutes;
            $workDayCount++;

            $monthKey = $attendance->date->format('Y-m');

            $monthlyTotals[$monthKey]['work_minutes'] += $workMinutes;
            $monthlyTotals[$monthKey]['overtime_minutes'] += $overtimeMinutes;

            // 異常検知は、当月の確定した勤怠だけを対象にする。
            if ($monthKey !== $currentMonthKey) {
                continue;
            }

            if ($attendance->clock_in > '09:00:00') {
                $anomalies['late_count']++;
            }

            if ($attendance->clock_out < '18:00:00') {
                $anomalies['early_leave_count']++;
            }

            if ($workMinutes > 10 * 60) {
                $anomalies['long_work_count']++;
            }
        }

        if ($workDayCount > 0) {
            $summary['avg_work_minutes'] = intdiv(
                $summary['total_work_minutes'],
                $workDayCount
            );
        }

        return [
            'summary' => $summary,
            'monthlyTrend' => array_values($monthlyTotals),
            'anomalies' => $anomalies,
        ];
    }
}