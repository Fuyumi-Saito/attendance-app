<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AttendanceExportRequest extends FormRequest
{
    /**
     * 不正な入力の場合はスタッフ一覧へ戻す。
     *
     * @var string
     */
    protected $redirectRoute = 'admin.staff.index';

    /**
     * 管理者のみCSV出力を許可する。
     */
    public function authorize(): bool
    {
        return $this->user() !== null
            && $this->user()->admin_status;
    }

    /**
     * CSV出力対象の入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => [
                'bail',
                'required',
                'integer',
                Rule::exists('users', 'id')
                    ->where('admin_status', false),
            ],
            'year_month' => [
                'bail',
                'required',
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
            'user_id.required' => '出力対象のスタッフを指定してください',
            'user_id.integer' => '出力対象のスタッフが不正です',
            'user_id.exists' => '出力対象のスタッフが見つかりません',

            'year_month.required' => '出力対象の年月を指定してください',
            'year_month.string' => '出力対象の年月はYYYY-MM形式で指定してください',
            'year_month.date_format' => '出力対象の年月はYYYY-MM形式で指定してください',
        ];
    }
}
