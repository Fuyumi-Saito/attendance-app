<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AttendanceListRequest extends FormRequest
{
    /**
     * 入力エラー時の戻り先。
     *
     * @var string
     */
    protected $redirectRoute = 'attendance.list';

    /**
     * 入力チェックを許可する。
     */
    public function authorize(): bool
    {
        return true;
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
