<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AttendanceListRequest;
use App\Models\AttendanceRecord;
use App\Services\AttendanceTimeCalculator;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use App\Http\Requests\Admin\StaffAttendanceRequest;
use App\Models\User;
use App\Models\AttendanceBreak;
use App\Http\Requests\Admin\AttendanceUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Http\Requests\Admin\AttendanceExportRequest;
use App\Services\StaffMonthlyAttendanceService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceRecordController extends Controller
{
    /**
     * 指定日の一般ユーザーの勤怠一覧を表示する。
     */
    public function index(
        AttendanceListRequest $request,
        AttendanceTimeCalculator $calculator
    ): View {
        $validated = $request->validated();
        $selectedDate = $validated['date'] ?? null;

        if ($selectedDate === null) {
            $date = now('Asia/Tokyo')->startOfDay();
        } else {
            $date = Carbon::createFromFormat(
                '!Y-m-d',
                $selectedDate,
                'Asia/Tokyo'
            );
        }

        $attendanceRecords = AttendanceRecord::with(['user', 'breaks'])
            ->where('date', $date->toDateString())
            ->whereHas('user', function (Builder $query): void {
                $query->where('admin_status', false);
            })
            ->orderBy('user_id')
            ->get();

        $formattedAttendanceRecords = $attendanceRecords
            ->map(function (AttendanceRecord $attendance) use ($calculator): array {
                $times = $calculator->calculate($attendance);

                return [
                    'id' => $attendance->id,
                    'name' => $attendance->user->name,
                    'clock_in' => substr($attendance->clock_in, 0, 5),
                    'clock_out' => $attendance->clock_out !== null
                        ? substr($attendance->clock_out, 0, 5)
                        : '',
                    'total_break_time' => $this->formatDuration(
                        $times['total_break_minutes']
                    ),
                    'total_time' => $this->formatDuration(
                        $times['total_work_minutes']
                    ),
                ];
            })
            ->all();

        return view('admin.admin-attendance-list', [
            'date' => $date,
            'previousDay' => $date->copy()->subDay()->format('Y-m-d'),
            'nextDay' => $date->copy()->addDay()->format('Y-m-d'),
            'formattedAttendanceRecords' => $formattedAttendanceRecords,
        ]);
    }

    /**
     * 分数を「時間:分」形式へ変換する。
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

    /**
     * 選択したスタッフの月次勤怠を表示する。
     */
    public function staff(
        StaffAttendanceRequest $request,
        int $id,
        StaffMonthlyAttendanceService $monthlyAttendance
    ): View {
        // 管理者のユーザーIDは、スタッフとして扱わない。
        $user = User::where('admin_status', false)
            ->findOrFail($id);

        $validated = $request->validated();
        $yearMonth = $validated['date'] ?? null;

        if ($yearMonth === null) {
            $date = now('Asia/Tokyo')->startOfMonth();
        } else {
            $date = Carbon::createFromFormat(
                '!Y-m',
                $yearMonth,
                'Asia/Tokyo'
            );
        }

        $formattedAttendanceRecords = $monthlyAttendance->build(
            $user,
            $date
        );

        return view('admin.staff-attendance-list', [
            'user' => $user,
            'date' => $date,
            'previousMonth' => $date->copy()->subMonth()->format('Y-m'),
            'nextMonth' => $date->copy()->addMonth()->format('Y-m'),
            'formattedAttendanceRecords' => $formattedAttendanceRecords,
        ]);
    }

    /**
     * 一般ユーザーの勤怠詳細を管理者向けに表示する。
     */
    public function show(int $id): View
    {
        $attendance = AttendanceRecord::with(['user', 'breaks'])
            ->whereHas('user', function (Builder $query): void {
                $query->where('admin_status', false);
            })
            ->findOrFail($id);

        $hasPendingApplication = $attendance->applications()
            ->where('approval_status', '承認待ち')
            ->exists();

        $formattedBreaks = $attendance->breaks
            ->sortBy('break_in')
            ->values()
            ->map(function (AttendanceBreak $break): array {
                return [
                    'break_in' => substr($break->break_in, 0, 5),
                    'break_out' => $break->break_out !== null
                        ? substr($break->break_out, 0, 5)
                        : '',
                ];
            })
            ->all();

        $attendanceRecord = [
            'id' => $attendance->id,
            'year' => $attendance->date->format('Y年'),
            'date' => $attendance->date->format('n月j日'),
            'clock_in' => substr($attendance->clock_in, 0, 5),
            'clock_out' => $attendance->clock_out !== null
                ? substr($attendance->clock_out, 0, 5)
                : '',
            'breaks' => $formattedBreaks,
            'comment' => $attendance->comment ?? '',
        ];

        return view('admin.admin-detail', [
            'user' => $attendance->user,
            'attendanceRecord' => $attendanceRecord,
            'hasPendingApplication' => $hasPendingApplication,
        ]);
    }

    /**
     * 管理者が一般ユーザーの勤怠と休憩を直接更新する。
     */
    public function update(
        AttendanceUpdateRequest $request,
        int $id
    ): RedirectResponse {
        $validated = $request->validated();

        DB::transaction(function () use ($id, $validated): void {
            // 同じ勤怠への更新・申請処理を順番に実行する。
            $attendance = AttendanceRecord::whereHas(
                'user',
                function (Builder $query): void {
                    $query->where('admin_status', false);
                }
            )
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            // 画面表示後に申請が作られた場合も、ここで止める。
            $pendingApplication = $attendance->applications()
                ->where('approval_status', '承認待ち')
                ->lockForUpdate()
                ->first();

            if ($pendingApplication !== null) {
                throw ValidationException::withMessages([
                    'application' =>
                        '承認待ちの申請があります。先に申請を確認・承認してください。',
                ])->redirectTo(
                        route('admin.attendance.show', ['id' => $id])
                    );
            }

            $breakIns = $validated['new_break_in'] ?? [];
            $breakOuts = $validated['new_break_out'] ?? [];

            $replacementBreaks = [];

            foreach ($breakIns as $index => $breakIn) {
                $breakOut = $breakOuts[$index] ?? null;

                // 追加用の空欄や、両方空にした休憩は保存しない。
                if (
                    ($breakIn === null || $breakIn === '')
                    && ($breakOut === null || $breakOut === '')
                ) {
                    continue;
                }

                $replacementBreaks[] = [
                    'break_in' => $breakIn . ':00',
                    'break_out' => $breakOut . ':00',
                ];
            }

            // 持ち主と日付は変更せず、修正可能な項目だけ更新する。
            $attendance->update([
                'clock_in' => $validated['new_clock_in'] . ':00',
                'clock_out' => $validated['new_clock_out'] . ':00',
                'comment' => $validated['comment'],
            ]);

            // 対象勤怠の休憩を、入力された内容に入れ替える。
            $attendance->breaks()->delete();

            if ($replacementBreaks !== []) {
                $attendance->breaks()->createMany($replacementBreaks);
            }
        });

        return redirect()->route('admin.attendance.show', [
            'id' => $id,
        ]);
    }

    /**
     * 選択したスタッフの月次勤怠をCSVでダウンロードする。
     */
    public function export(
        AttendanceExportRequest $request,
        StaffMonthlyAttendanceService $monthlyAttendance
    ): StreamedResponse {
        $validated = $request->validated();

        // 出力対象を、存在する一般ユーザーに限定する。
        $user = User::where('admin_status', false)
            ->findOrFail($validated['user_id']);

        $date = Carbon::createFromFormat(
            '!Y-m',
            $validated['year_month'],
            'Asia/Tokyo'
        );

        // 月次画面と同じ処理でデータを作成する。
        $rows = $monthlyAttendance->build($user, $date);

        $filename = sprintf(
            'attendance_%d_%s.csv',
            $user->id,
            $date->format('Y-m')
        );

        return response()->streamDownload(
            function () use ($rows, $date): void {
                $output = fopen('php://output', 'w');

                if ($output === false) {
                    throw new \RuntimeException('CSVの出力先を開けませんでした');
                }

                try {
                    // UTF-8のBOMを書き込む。
                    fwrite($output, "\xEF\xBB\xBF");

                    fputcsv(
                        $output,
                        ['日付', '出勤', '退勤', '休憩', '合計'],
                        ',',
                        '"',
                        '',
                        "\r\n"
                    );

                    foreach ($rows as $index => $row) {
                        // 共通サービスは、月初から日付順に1日1行を返す。
                        $csvDate = $date->copy()
                            ->day($index + 1)
                            ->format('Y/m/d');

                        fputcsv(
                            $output,
                            [
                                $csvDate,
                                $row['clock_in'],
                                $row['clock_out'],
                                $row['total_break_time'],
                                $row['total_time'],
                            ],
                            ',',
                            '"',
                            '',
                            "\r\n"
                        );
                    }
                } finally {
                    fclose($output);
                }
            },
            $filename,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]
        );
    }
}
