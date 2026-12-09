<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAttendanceRecordRequest;
use App\Http\Resources\AttendanceRecordResource;
use App\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\JsonResponse;
use App\Http\Requests\Api\V1\StoreAttendanceRecordRequest;
use App\Http\Requests\Api\V1\UpdateAttendanceRecordRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceRecordController extends Controller
{
    /**
     * 検索条件に一致する勤怠一覧をページ単位で返す。
     */
    public function index(
        IndexAttendanceRecordRequest $request
    ): AnonymousResourceCollection {
        $validated = $request->validated();

        $query = AttendanceRecord::with(['user', 'breaks']);

        if (isset($validated['user_id'])) {
            $query->where('user_id', $validated['user_id']);
        }

        if (isset($validated['date'])) {
            $query->where('date', $validated['date']);
        }

        if (isset($validated['month'])) {
            $month = Carbon::createFromFormat(
                '!Y-m',
                $validated['month'],
                'Asia/Tokyo'
            );

            $query->whereBetween('date', [
                $month->toDateString(),
                $month->copy()->endOfMonth()->toDateString(),
            ]);
        }

        $perPage = (int) ($validated['per_page'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $attendanceRecords = $query
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page)
            ->withQueryString();

        return AttendanceRecordResource::collection($attendanceRecords);
    }

    /**
     * 指定した勤怠の詳細を返す。
     */
    public function show(
        AttendanceRecord $attendanceRecord
    ): AttendanceRecordResource {
        $attendanceRecord->load([
            'user',
            'breaks',
            'applications',
        ]);

        return new AttendanceRecordResource($attendanceRecord);
    }

    /**
     * 認証ユーザーの勤怠を登録する。
     */
    public function store(
        StoreAttendanceRecordRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        $attendance = DB::transaction(function () use ($request, $validated) {
            // 同じユーザーの登録処理が重ならないようにする。
            $user = $request->user()
                ->newQuery()
                ->whereKey($request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();

            // ロック待ちの間に同日の勤怠が作成されていないか再確認する。
            Validator::make(
                ['date' => $validated['date']],
                [
                    'date' => [
                        Rule::unique('attendance_records', 'date')
                            ->where('user_id', $user->id),
                    ],
                ],
                $request->messages()
            )->validate();

            return $user->attendanceRecords()->create($validated);
        });

        $attendance->load(['user', 'breaks']);

        return (new AttendanceRecordResource($attendance))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * 権限と現在の状態を確認し、送信された項目だけ更新する。
     */
    public function update(
        UpdateAttendanceRecordRequest $request,
        AttendanceRecord $attendanceRecord
    ): AttendanceRecordResource {
        $this->authorize('update', $attendanceRecord);

        $validated = $request->validated();

        $updated = DB::transaction(function () use ($request, $attendanceRecord, $validated) {
            // 最新の勤怠を取得してロックする。
            $attendance = AttendanceRecord::query()
                ->whereKey($attendanceRecord->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('update', $attendance);

            $pendingApplication = $attendance->applications()
                ->where('approval_status', '承認待ち')
                ->lockForUpdate()
                ->first();

            if ($pendingApplication !== null) {
                abort(409, '承認待ちの申請があるため更新できません。');
            }

            // 未送信項目を、ロック後に取得した既存値で補う。
            $effective = array_replace(
                [
                    'date' => $attendance->date->format('Y-m-d'),
                    'clock_in' => $attendance->clock_in,
                    'clock_out' => $attendance->clock_out,
                ],
                $validated
            );

            // 最新の既存値との前後関係・日付重複を再確認する。
            Validator::make(
                $effective,
                [
                    'date' => [
                        Rule::unique('attendance_records', 'date')
                            ->where('user_id', $attendance->user_id)
                            ->ignore($attendance->id),
                    ],
                    'clock_out' => [
                        'nullable',
                        'after:clock_in',
                    ],
                ],
                array_merge($request->messages(), [
                    'clock_out.after'
                    => '退勤時刻は出勤時刻より後の時刻を指定してください。',
                ])
            )->validate();

            $attendance->load('breaks');

            foreach ($attendance->breaks as $break) {
                if ($break->break_in < $effective['clock_in']) {
                    throw ValidationException::withMessages([
                        'clock_in' => '出勤時刻は既存の休憩開始時刻以前にしてください。',
                    ]);
                }

                if ($effective['clock_out'] !== null) {
                    if (
                        $break->break_out === null
                        || $break->break_in >= $effective['clock_out']
                        || $break->break_out > $effective['clock_out']
                    ) {
                        throw ValidationException::withMessages([
                            'clock_out'
                            => '退勤時刻と既存の休憩時間の関係が不正です。',
                        ]);
                    }
                }
            }

            // 補完した配列ではなく、送信・検証済みの項目だけ更新する。
            $attendance->update($validated);

            return $attendance;
        });

        $updated->load(['user', 'breaks']);

        return new AttendanceRecordResource($updated);
    }

    /**
     * 本人または管理者が勤怠を削除する。
     */
    public function destroy(
        AttendanceRecord $attendanceRecord
    ): Response {
        $this->authorize('delete', $attendanceRecord);

        DB::transaction(function () use ($attendanceRecord): void {
            $attendance = AttendanceRecord::query()
                ->whereKey($attendanceRecord->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('delete', $attendance);

            $attendance->delete();
        });

        return response()->noContent();
    }
}
