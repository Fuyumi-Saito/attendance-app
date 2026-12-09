<?php

namespace App\Http\Requests\Api\V1;

use App\Models\AttendanceRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAttendanceRecordRequest extends FormRequest
{
    /**
     * 認証済みユーザーの登録を許可する。
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * 登録時の入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'date' => [
                'bail',
                'required',
                'string',
                'date_format:Y-m-d',
                Rule::unique('attendance_records', 'date')
                    ->where('user_id', $this->user()->id),
            ],
            'clock_in' => [
                'bail',
                'required',
                'string',
                'date_format:H:i:s',
            ],
            'clock_out' => [
                'bail',
                'nullable',
                'string',
                'date_format:H:i:s',
            ],
            'comment' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * 形式チェック後に、出退勤時刻の前後関係を確認する。
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $existing = $this->existingAttendance();
            $input = $this->all();

            // 未送信の場合だけ既存値を使う。
            // 明示的なnullは、そのまま更新内容として扱う。
            $clockIn = array_key_exists('clock_in', $input)
                ? $input['clock_in']
                : $existing?->clock_in;

            $clockOut = array_key_exists('clock_out', $input)
                ? $input['clock_out']
                : $existing?->clock_out;

            if (
                $clockIn !== null
                && $clockOut !== null
                && $clockOut !== ''
                && $clockOut <= $clockIn
            ) {
                $validator->errors()->add(
                    'clock_out',
                    '退勤時刻は出勤時刻より後の時刻を指定してください。'
                );
            }
        });
    }

    /**
     * 登録では、比較対象の既存勤怠はない。
     */
    protected function existingAttendance(): ?AttendanceRecord
    {
        return null;
    }

    /**
     * 入力エラーの日本語メッセージ。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date.required' => '勤怠日は必須です。',
            'date.string' => '勤怠日は YYYY-MM-DD 形式で指定してください。',
            'date.date_format' => '勤怠日は YYYY-MM-DD 形式で指定してください。',
            'date.unique' => 'この日付の勤怠は既に登録されています。',

            'clock_in.required' => '出勤時刻は必須です。',
            'clock_in.string' => '出勤時刻は HH:MM:SS 形式で指定してください。',
            'clock_in.date_format' => '出勤時刻は HH:MM:SS 形式で指定してください。',

            'clock_out.string' => '退勤時刻は HH:MM:SS 形式で指定してください。',
            'clock_out.date_format' => '退勤時刻は HH:MM:SS 形式で指定してください。',

            'comment.string' => '備考は文字列で入力してください。',
            'comment.max' => '備考は 255 文字以内で入力してください。',
        ];
    }
}
