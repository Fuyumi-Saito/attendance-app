<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use App\Http\Requests\AttendanceStampRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Http\Requests\AttendanceListRequest;
use Carbon\Carbon;
use App\Models\AttendanceRecord;
use App\Services\AttendanceTimeCalculator;
use App\Http\Requests\AttendanceApplicationRequest;

class AttendanceRecordController extends Controller
{
    /**
     * ログインユーザーの勤怠登録画面を表示する。
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        abort_if($user->admin_status, 403);

        $now = now('Asia/Tokyo');

        $attendance = $user->attendanceRecords()
            ->with('breaks')
            ->where('date', $now->toDateString())
            ->first();

        $attendanceStatus = '勤務外';

        if ($attendance !== null) {
            if ($attendance->clock_out !== null) {
                $attendanceStatus = '退勤済';
            } elseif (
                $attendance->breaks->contains(
                    fn($break): bool => $break->break_out === null
                )
            ) {
                $attendanceStatus = '休憩中';
            } else {
                $attendanceStatus = '出勤中';
            }
        }

        return view('user.attendance-register', [
            'user' => $user,
            'attendanceStatus' => $attendanceStatus,
            'formattedDate' => $now->locale('ja')->isoFormat('YYYY年M月D日(ddd)'),
            'formattedTime' => $now->format('H:i'),
        ]);
    }

    /**
     * ログイン中の一般ユーザーの打刻を記録する。
     */
    public function store(
        AttendanceStampRequest $request
    ): RedirectResponse {
        abort_if($request->user()->admin_status, 403);

        $validated = $request->validated();
        $action = $validated['action'];

        DB::transaction(function () use ($request, $action): void {
            // 同じユーザーの打刻処理を順番に実行する。
            $user = User::whereKey($request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();

            $now = now('Asia/Tokyo');

            $attendance = $user->attendanceRecords()
                ->where('date', $now->toDateString())
                ->first();

            // 出勤処理
            if ($action === 'clock_in') {
                if ($attendance !== null) {
                    throw ValidationException::withMessages([
                        'action' => '本日はすでに出勤しています',
                    ])->redirectTo(route('attendance.index'));
                }

                $user->attendanceRecords()->create([
                    'date' => $now->toDateString(),
                    'clock_in' => $now->format('H:i:s'),
                ]);

                return;
            }

            // 休憩・退勤は、出勤済み・未退勤の場合だけ受け付ける。
            if ($attendance === null || $attendance->clock_out !== null) {
                throw ValidationException::withMessages([
                    'action' => '出勤済み・未退勤の場合のみ操作できます',
                ])->redirectTo(route('attendance.index'));
            }

            // 終了時刻が未登録の休憩を取得する。
            $openBreak = $attendance->breaks()
                ->whereNull('break_out')
                ->first();

            // 退勤処理
            if ($action === 'clock_out') {
                if ($openBreak !== null) {
                    throw ValidationException::withMessages([
                        'action' => '休憩を終了してから退勤してください',
                    ])->redirectTo(route('attendance.index'));
                }

                $attendance->update([
                    'clock_out' => $now->format('H:i:s'),
                ]);

                return;
            }

            // 休憩入の処理
            if ($action === 'break_in') {
                if ($openBreak !== null) {
                    throw ValidationException::withMessages([
                        'action' => 'すでに休憩中です',
                    ])->redirectTo(route('attendance.index'));
                }

                $attendance->breaks()->create([
                    'break_in' => $now->format('H:i:s'),
                ]);

                return;
            }

            // 休憩戻の処理
            if ($action === 'break_out') {
                if ($openBreak === null) {
                    throw ValidationException::withMessages([
                        'action' => '休憩中ではありません',
                    ])->redirectTo(route('attendance.index'));
                }

                $openBreak->update([
                    'break_out' => $now->format('H:i:s'),
                ]);
            }
        });

        return redirect()->route('attendance.index');
    }

    /**
     * ログイン中の一般ユーザーの月別勤怠一覧を表示する。
     */
    public function list(
        AttendanceListRequest $request,
        AttendanceTimeCalculator $calculator
    ): View {
        abort_if($request->user()->admin_status, 403);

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

        $previousMonth = $date->copy()
            ->subMonth()
            ->format('Y-m');

        $nextMonth = $date->copy()
            ->addMonth()
            ->format('Y-m');

        // 表示月の月初・月末を取得する。
        $startDate = $date->copy()
            ->startOfMonth()
            ->toDateString();

        $endDate = $date->copy()
            ->endOfMonth()
            ->toDateString();

        // 本人の対象月の勤怠と休憩をまとめて取得する。
        $attendanceRecords = $request->user()
            ->attendanceRecords()
            ->with('breaks')
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date')
            ->get();

        // 勤怠IDをキーとして、各勤怠の計算結果を保持する。
        $calculatedTimes = $attendanceRecords->mapWithKeys(
            function (AttendanceRecord $attendance) use ($calculator): array {
                return [
                    $attendance->id => $calculator->calculate($attendance),
                ];
            }
        );

        // 日付をキーにして、対象日の勤怠を探せるようにする。
        $attendanceByDate = $attendanceRecords->keyBy(
            function (AttendanceRecord $attendance): string {
                return $attendance->date->format('Y-m-d');
            }
        );

        $formattedAttendanceRecords = [];

        // 表示月の全日付について、1日分ずつデータを作る。
        for ($day = 1; $day <= $date->daysInMonth; $day++) {
            $currentDate = $date->copy()->day($day);
            $dateKey = $currentDate->format('Y-m-d');

            $attendance = $attendanceByDate->get($dateKey);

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

            // 勤怠がある日だけ、時刻・計算結果を設定する。
            if ($attendance !== null) {
                $times = $calculatedTimes->get($attendance->id);

                $row['id'] = $attendance->id;

                $row['clock_in'] = substr(
                    $attendance->clock_in,
                    0,
                    5
                );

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

            $formattedAttendanceRecords[] = $row;
        }

        return view('user.user-attendance-list', [
            'date' => $date,
            'previousMonth' => $previousMonth,
            'nextMonth' => $nextMonth,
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
     * 本人の勤怠詳細を表示する。
     */
    public function show(Request $request, int $id): View
    {
        $user = $request->user();

        abort_if($user->admin_status, 403);

        $attendance = AttendanceRecord::with('breaks')
            ->findOrFail($id);

        // 他人の勤怠は表示しない。
        abort_unless($attendance->user_id === $user->id, 403);

        // 対象勤怠の承認待ち申請を取得する。
        $application = $attendance->applications()
            ->with('proposalBreaks')
            ->where('approval_status', '承認待ち')
            ->first();

        // 承認待ちなら申請内容、それ以外は元の勤怠を表示する。
        if ($application !== null) {
            $clockIn = $application->new_clock_in;
            $clockOut = $application->new_clock_out;
            $breaks = $application->proposalBreaks;
            $comment = $application->comment;
        } else {
            $clockIn = $attendance->clock_in;
            $clockOut = $attendance->clock_out;
            $breaks = $attendance->breaks;
            $comment = $attendance->comment;
        }

        $formattedBreaks = $breaks
            ->sortBy('break_in')
            ->values()
            ->map(function ($break): array {
                return [
                    'break_in' => substr($break->break_in, 0, 5),
                    'break_out' => $break->break_out !== null
                        ? substr($break->break_out, 0, 5)
                        : '',
                ];
            })
            ->all();

        $data = [
            'id' => $attendance->id,
            'year' => $attendance->date->format('Y年'),
            'date' => $attendance->date->format('n月j日'),
            'clock_in' => substr($clockIn, 0, 5),
            'clock_out' => $clockOut !== null
                ? substr($clockOut, 0, 5)
                : '',
            'breaks' => $formattedBreaks,
            'comment' => $comment ?? '',
            'application' => $application,
        ];

        return view('user.user-detail', [
            'user' => $user,
            'data' => $data,
        ]);
    }

    /**
     * 本人の勤怠に対する修正申請と休憩を保存する。
     */
    public function submitApplication(
        AttendanceApplicationRequest $request,
        int $id
    ): RedirectResponse {
        abort_if($request->user()->admin_status, 403);

        $validated = $request->validated();

        DB::transaction(function () use ($request, $id, $validated): void {
            // 同じ勤怠への申請処理を順番に実行する。
            $attendance = AttendanceRecord::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            // 他人の勤怠への申請を拒否する。
            abort_unless(
                $attendance->user_id === $request->user()->id,
                403
            );

            // 承認待ちの申請があれば、追加で作成しない。
            $pendingApplication = $attendance->applications()
                ->where('approval_status', '承認待ち')
                ->lockForUpdate()
                ->first();

            if ($pendingApplication !== null) {
                throw ValidationException::withMessages([
                    'application' => '承認待ちのため修正できません',
                ])->redirectTo(
                        route('attendance.show', ['id' => $id])
                    );
            }

            // 名前・日付・申請者・状態は、送信値から決めない。
            $application = $attendance->applications()->create([
                'user_id' => $request->user()->id,
                'new_date' => $attendance->date->format('Y-m-d'),
                'new_clock_in' => $validated['new_clock_in'] . ':00',
                'new_clock_out' => $validated['new_clock_out'] . ':00',
                'comment' => $validated['comment'],
                'approval_status' => '承認待ち',
                'application_date' => now(),
            ]);

            $breakIns = $validated['new_break_in'] ?? [];
            $breakOuts = $validated['new_break_out'] ?? [];

            foreach ($breakIns as $index => $breakIn) {
                $breakOut = $breakOuts[$index] ?? null;

                // 追加用の空欄は保存しない。
                if (
                    ($breakIn === null || $breakIn === '')
                    && ($breakOut === null || $breakOut === '')
                ) {
                    continue;
                }

                $application->proposalBreaks()->create([
                    'break_in' => $breakIn . ':00',
                    'break_out' => $breakOut . ':00',
                ]);
            }
        });

        return redirect()->route('attendance.show', [
            'id' => $id,
        ]);
    }
}
