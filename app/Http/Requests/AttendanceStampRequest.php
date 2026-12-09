<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AttendanceStampRequest extends FormRequest
{
    /**
     * 入力エラー時の戻り先ルート。
     *
     * @var string
     */
    protected $redirectRoute = 'attendance.index';

    /**
     * 打刻用の入力チェックを許可する。
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 打刻操作の入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => [
                'bail',
                'required',
                'string',
                Rule::in([
                    'clock_in',
                    'break_in',
                    'break_out',
                    'clock_out',
                ]),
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
            'action.required' => '打刻操作を選択してください',
            'action.string' => '打刻操作が不正です',
            'action.in' => '打刻操作が不正です',
        ];
    }
}