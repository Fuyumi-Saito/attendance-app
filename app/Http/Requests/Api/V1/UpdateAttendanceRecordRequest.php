<?php

namespace App\Http\Requests\Api\V1;

use App\Models\AttendanceRecord;
use Illuminate\Validation\Rule;

class UpdateAttendanceRecordRequest extends StoreAttendanceRecordRequest
{
    /**
     * 本人または管理者のみ更新を許可する。
     */
    public function authorize(): bool
    {
        $attendance = $this->existingAttendance();

        return $this->user() !== null
            && $attendance !== null
            && $this->user()->can('update', $attendance);
    }

    /**
     * 送信された項目だけを検証する。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $attendance = $this->existingAttendance();

        return [
            'date' => [
                'bail',
                'sometimes',
                'required',
                'string',
                'date_format:Y-m-d',
                Rule::unique('attendance_records', 'date')
                    ->where('user_id', $attendance->user_id)
                    ->ignore($attendance->id),
            ],
            'clock_in' => [
                'bail',
                'sometimes',
                'required',
                'string',
                'date_format:H:i:s',
            ],
            'clock_out' => [
                'bail',
                'sometimes',
                'nullable',
                'string',
                'date_format:H:i:s',
            ],
            'comment' => [
                'bail',
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * URLから取得された更新対象の勤怠を返す。
     */
    protected function existingAttendance(): ?AttendanceRecord
    {
        $attendance = $this->route('attendanceRecord');

        return $attendance instanceof AttendanceRecord
            ? $attendance
            : null;
    }
}
