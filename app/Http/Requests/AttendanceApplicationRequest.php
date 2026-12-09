<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AttendanceApplicationRequest extends FormRequest
{
    /**
     * 入力チェックを許可する。
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 入力エラー時は、対象の勤怠詳細へ戻す。
     */
    protected function getRedirectUrl(): string
    {
        return route('attendance.show', [
            'id' => $this->route('id'),
        ]);
    }

    /**
     * 修正申請の基本的な入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'new_clock_in' => [
                'bail',
                'required',
                'string',
                'date_format:H:i',
            ],
            'new_clock_out' => [
                'bail',
                'required',
                'string',
                'date_format:H:i',
            ],
            'new_break_in' => [
                'bail',
                'nullable',
                'array',
            ],
            'new_break_out' => [
                'bail',
                'nullable',
                'array',
            ],
            'new_break_in.*' => [
                'bail',
                'nullable',
                'string',
                'date_format:H:i',
            ],
            'new_break_out.*' => [
                'bail',
                'nullable',
                'string',
                'date_format:H:i',
            ],
            'comment' => [
                'bail',
                'required',
                'string',
                'max:255',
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
            'new_clock_in.required' => '出勤時間を入力してください',
            'new_clock_in.string' => '出勤時間はHH:MM形式で入力してください',
            'new_clock_in.date_format' => '出勤時間はHH:MM形式で入力してください',

            'new_clock_out.required' => '退勤時間を入力してください',
            'new_clock_out.string' => '退勤時間はHH:MM形式で入力してください',
            'new_clock_out.date_format' => '退勤時間はHH:MM形式で入力してください',

            'new_break_in.array' => '休憩時間の入力形式が不正です',
            'new_break_out.array' => '休憩時間の入力形式が不正です',

            'new_break_in.*.string' => '休憩開始時間はHH:MM形式で入力してください',
            'new_break_in.*.date_format' => '休憩開始時間はHH:MM形式で入力してください',

            'new_break_out.*.string' => '休憩終了時間はHH:MM形式で入力してください',
            'new_break_out.*.date_format' => '休憩終了時間はHH:MM形式で入力してください',

            'comment.required' => '備考を記入してください',
            'comment.string' => '備考は文字列で入力してください',
            'comment.max' => '備考は255文字以内で入力してください',
        ];
    }

    /**
     * 基本の入力チェック後に、時刻同士の関係を確認する。
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // 形式のエラーがあれば、時刻比較は行わない。
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $clockIn = $this->input('new_clock_in');
            $clockOut = $this->input('new_clock_out');

            // 出勤は退勤より前でなければならない。
            if ($clockIn >= $clockOut) {
                $validator->errors()->add(
                    'new_clock_in',
                    '出勤時間もしくは退勤時間が不適切な値です'
                );

                return;
            }

            $breakIns = $this->input('new_break_in') ?? [];
            $breakOuts = $this->input('new_break_out') ?? [];

            // どちらか一方の配列にだけある番号も確認する。
            $indexes = array_unique(array_merge(
                array_keys($breakIns),
                array_keys($breakOuts)
            ));

            $ranges = [];

            foreach ($indexes as $index) {
                $breakIn = $breakIns[$index] ?? null;
                $breakOut = $breakOuts[$index] ?? null;

                $hasBreakIn = $breakIn !== null && $breakIn !== '';
                $hasBreakOut = $breakOut !== null && $breakOut !== '';

                // 両方空欄なら、追加用の空欄として扱う。
                if (!$hasBreakIn && !$hasBreakOut) {
                    continue;
                }

                if (!$hasBreakIn) {
                    $validator->errors()->add(
                        'new_break_in.' . $index,
                        '休憩開始時間を入力してください'
                    );

                    continue;
                }

                if (!$hasBreakOut) {
                    $validator->errors()->add(
                        'new_break_out.' . $index,
                        '休憩終了時間を入力してください'
                    );

                    continue;
                }

                // 休憩開始は休憩終了より前でなければならない。
                if ($breakIn >= $breakOut) {
                    $validator->errors()->add(
                        'new_break_in.' . $index,
                        '休憩時間が不適切な値です'
                    );

                    continue;
                }

                $hasRangeError = false;

                if ($breakIn < $clockIn || $breakIn >= $clockOut) {
                    $validator->errors()->add(
                        'new_break_in.' . $index,
                        '休憩時間が不適切な値です'
                    );

                    $hasRangeError = true;
                }

                if ($breakOut > $clockOut) {
                    $validator->errors()->add(
                        'new_break_out.' . $index,
                        '休憩時間もしくは退勤時間が不適切な値です'
                    );

                    $hasRangeError = true;
                }

                if ($hasRangeError) {
                    continue;
                }

                $ranges[] = [
                    'index' => $index,
                    'start' => $breakIn,
                    'end' => $breakOut,
                ];
            }

            // 有効な休憩を開始時刻順に並べる。
            usort(
                $ranges,
                static function (array $first, array $second): int {
                    return strcmp($first['start'], $second['start']);
                }
            );

            $latestEnd = null;

            foreach ($ranges as $range) {
                if (
                    $latestEnd !== null
                    && $range['start'] < $latestEnd
                ) {
                    $validator->errors()->add(
                        'new_break_in.' . $range['index'],
                        '休憩時間が重複しています'
                    );
                }

                if ($latestEnd === null || $range['end'] > $latestEnd) {
                    $latestEnd = $range['end'];
                }
            }
        });
    }
}
