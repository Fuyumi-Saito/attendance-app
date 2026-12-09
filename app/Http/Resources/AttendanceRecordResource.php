<?php

namespace App\Http\Resources;

use App\Models\AttendanceBreak;
use App\Services\AttendanceTimeCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Models\Application;

class AttendanceRecordResource extends JsonResource
{
    /**
     * 勤怠をAPI返却用の配列に変換する。
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $times = [
            'total_break_minutes' => null,
            'total_work_minutes' => null,
        ];

        if ($this->resource->relationLoaded('breaks')) {
            $times = app(AttendanceTimeCalculator::class)
                ->calculate($this->resource);
        }

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,

            'user_name' => $this->whenLoaded('user', function (): string {
                return $this->user->name;
            }),

            'user' => $this->whenLoaded('user', function (): array {
                return [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                ];
            }),

            'date' => $this->date->format('Y-m-d'),
            'clock_in' => $this->clock_in,
            'clock_out' => $this->clock_out,

            'total_time' => $this->formatDuration(
                $times['total_work_minutes']
            ),

            'total_break_time' => $this->formatDuration(
                $times['total_break_minutes']
            ),

            'comment' => $this->comment,

            'breaks' => $this->whenLoaded('breaks', function (): array {
                return $this->breaks
                    ->sortBy('break_in')
                    ->values()
                    ->map(function (AttendanceBreak $break): array {
                        return [
                            'id' => $break->id,
                            'break_in' => $break->break_in,
                            'break_out' => $break->break_out,
                        ];
                    })
                    ->all();
            }),

            'applications' => $this->whenLoaded(
                'applications',
                function (): array {
                    return $this->applications
                        ->sortByDesc('id')
                        ->values()
                        ->map(function (Application $application): array {
                            return [
                                'id' => $application->id,
                                'attendance_record_id' => $application->attendance_record_id,
                                'user_id' => $application->user_id,
                                'new_date' => $application->new_date->format('Y-m-d'),
                                'new_clock_in' => $application->new_clock_in,
                                'new_clock_out' => $application->new_clock_out,
                                'comment' => $application->comment,
                                'approval_status' => $application->approval_status,
                                'application_date' => $application->application_date
                                    ->copy()
                                    ->utc()
                                    ->toIso8601String(),
                            ];
                        })
                        ->all();
                }
            ),
        ];
    }

    /**
     * 分数をAPI用の「時間:分」に変換する。
     */
    private function formatDuration(?int $minutes): string
    {
        if ($minutes === null) {
            return '';
        }

        return sprintf(
            '%02d:%02d',
            intdiv($minutes, 60),
            $minutes % 60
        );
    }
}
