<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ApplicationSeeder extends Seeder
{
    /**
     * 承認待ちの修正申請と申請休憩を登録する。
     */
    public function run(): void
    {
        $targetMonth = now()->startOfMonth()->subMonth();

        $emails = [
            'user1@example.com',
            'user2@example.com',
        ];

        DB::transaction(function () use ($emails, $targetMonth): void {
            foreach ($emails as $email) {
                $user = User::where('email', $email)->firstOrFail();

                $attendance = $user->attendanceRecords()
                    ->whereBetween('date', [
                        $targetMonth->toDateString(),
                        $targetMonth->copy()->endOfMonth()->toDateString(),
                    ])
                    ->orderBy('date')
                    ->firstOrFail();

                $application = $attendance->applications()->updateOrCreate(
                    [
                        'approval_status' => '承認待ち',
                    ],
                    [
                        'user_id' => $user->id,
                        'new_date' => $attendance->date->toDateString(),
                        'new_clock_in' => '09:30:00',
                        'new_clock_out' => '18:30:00',
                        'comment' => '確認用：出退勤と休憩時刻の修正',
                        'application_date' => now(),
                    ]
                );

                $application->proposalBreaks()->updateOrCreate(
                    [
                        'break_in' => '12:30:00',
                    ],
                    [
                        'break_out' => '13:30:00',
                    ]
                );
            }
        });
    }
}
