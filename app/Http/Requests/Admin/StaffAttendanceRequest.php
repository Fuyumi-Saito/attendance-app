<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StaffAttendanceRequest extends FormRequest
{
    /**
     * 管理者のみ入力チェックを許可する。
     */
    public function authorize(): bool
    {
        return $this->user() !== null
            && $this->user()->admin_status;
    }

    /**
     * 入力エラー時は、対象スタッフの月次勤怠へ戻す。
     */
    protected function getRedirectUrl(): string
    {
        return route('admin.attendance.staff', [
            'id' => $this->route('id'),
        ]);
    }

    /**
     * 表示月の入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'date' => [
                'bail',
                'nullable',
                'string',
                'date_format:Y-m',
            ],
        ];
    }

    /**
     * 入力エラーの日本語メッセージ。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date.string' => '表示月はYYYY-MM形式で指定してください',
            'date.date_format' => '表示月はYYYY-MM形式で指定してください',
        ];
    }
}
