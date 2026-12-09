<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class IndexAttendanceRecordRequest extends FormRequest
{
    /**
     * 公開APIの一覧取得を許可する。
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 検索条件とページ分割の入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'month' => ['bail', 'nullable', 'string', 'date_format:Y-m'],
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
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
            'user_id.integer' => 'ユーザーIDは整数で指定してください。',
            'user_id.min' => 'ユーザーIDは1以上で指定してください。',

            'date.string' => '日付は YYYY-MM-DD 形式で指定してください。',
            'date.date_format' => '日付は YYYY-MM-DD 形式で指定してください。',

            'month.string' => '年月は YYYY-MM 形式で指定してください。',
            'month.date_format' => '年月は YYYY-MM 形式で指定してください。',

            'page.integer' => 'ページ番号は整数で指定してください。',
            'page.min' => 'ページ番号は1以上で指定してください。',

            'per_page.integer' => '表示件数は整数で指定してください。',
            'per_page.min' => '表示件数は1以上で指定してください。',
            'per_page.max' => '表示件数は100以下で指定してください。',
        ];
    }
}
