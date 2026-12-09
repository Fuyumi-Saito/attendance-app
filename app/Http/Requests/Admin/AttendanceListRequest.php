<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AttendanceListRequest extends FormRequest
{
    /**
     * 入力エラー時の戻り先。
     *
     * @var string
     */
    protected $redirectRoute = 'admin.attendance.index';

    /**
     * 管理者のみ入力チェックを許可する。
     */
    public function authorize(): bool
    {
        return $this->user() !== null
            && $this->user()->admin_status;
    }

    /**
     * 表示日の入力ルール。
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
                'date_format:Y-m-d',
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
            'date.string' => '表示日はYYYY-MM-DD形式で指定してください',
            'date.date_format' => '表示日はYYYY-MM-DD形式で指定してください',
        ];
    }
}
