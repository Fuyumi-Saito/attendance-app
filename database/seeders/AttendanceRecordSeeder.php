<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AttendanceRecordSeeder extends Seeder
{
    /**
     * 一般ユーザー1の指定された勤怠・休憩データを登録する。
     */
    public function run(): void
    {
        $user = User::where('email', 'user1@example.com')->firstOrFail();

        $currentMonth = now()->startOfMonth();

        DB::transaction(function () use ($user, $currentMonth): void {
            for ($monthsAgo = 5; $monthsAgo >= 0; $monthsAgo--) {
                $month = $currentMonth->copy()->subMonths($monthsAgo);
                $requiredDays = $monthsAgo === 0 ? 17 : 15;
                $workDates = [];

                for (
                    $date = $month->copy();
                    $date->lt($month->copy()->addMonth())
                    && count($workDates) < $requiredDays;
                    $date->addDay()
                ) {
                    if ($date->isWeekday()) {
                        $workDates[] = $date->toDateString();
                    }
                }

                foreach ($workDates as $index => $workDate) {
                    $clockIn = '09:00:00';
                    $clockOut = '18:00:00';

                    if ($monthsAgo === 0) {
                        if ($index >= 10 && $index <= 12) {
                            $clockOut = '20:00:00';
                        } elseif ($index >= 13 && $index <= 14) {
                            $clockIn = '09:30:00';
                        } elseif ($index === 15) {
                            $clockOut = '17:00:00';
                        } elseif ($index === 16) {
                            $clockIn = '08:00:00';
                            $clockOut = '21:00:00';
                        }
                    }

                    $attendance = $user->attendanceRecords()->updateOrCreate(
                        [
                            'date' => $workDate,
                        ],
                        [
                            'clock_in' => $clockIn,
                            'clock_out' => $clockOut,
                            'comment' => null,
                        ]
                    );

                    $attendance->breaks()->updateOrCreate(
                        [
                            'break_in' => '12:00:00',
                        ],
                        [
                            'break_out' => '13:00:00',
                        ]
                    );
                }
            }
        });

        $otherUsers = User::whereIn('email', [
            'user2@example.com',
            'user3@example.com',
        ])->get();

        if ($otherUsers->count() !== 2) {
            throw new \RuntimeException(
                '先にUserSeederを実行し、一般ユーザー2と管理者を用意してください。'
            );
        }

        DB::transaction(function () use ($otherUsers, $currentMonth): void {
            foreach ($otherUsers as $otherUser) {
                for ($monthsAgo = 5; $monthsAgo >= 0; $monthsAgo--) {
                    $month = $currentMonth->copy()->subMonths($monthsAgo);
                    $workDates = [];

                    for (
                        $date = $month->copy();
                        $date->lt($month->copy()->addMonth())
                        && count($workDates) < 15;
                        $date->addDay()
                    ) {
                        if ($date->isWeekday()) {
                            $workDates[] = $date->toDateString();
                        }
                    }

                    foreach ($workDates as $workDate) {
                        $attendance = $otherUser
                            ->attendanceRecords()
                            ->updateOrCreate(
                                [
                                    'date' => $workDate,
                                ],
                                [
                                    'clock_in' => '09:00:00',
                                    'clock_out' => '18:00:00',
                                    'comment' => null,
                                ]
                            );

                        $attendance->breaks()->updateOrCreate(
                            [
                                'break_in' => '12:00:00',
                            ],
                            [
                                'break_out' => '13:00:00',
                            ]
                        );
                    }
                }
            }
        });
    }
}
