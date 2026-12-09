<?php

namespace Tests\Feature;

use App\Http\Requests\AttendanceApplicationRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class AttendanceApplicationRequestTest extends TestCase
{
    /**
     * 正常な修正申請の入力はチェックを通過する。
     *
     * @dataProvider validApplicationDataProvider
     */
    public function test_valid_application_input_passes(
        array $breakInput
    ): void {
        // 準備：出退勤・備考と、ケースごとの休憩入力。
        $input = array_merge([
            'new_clock_in' => '09:00',
            'new_clock_out' => '18:00',
            'comment' => '打刻時刻の修正をお願いします',
        ], $breakInput);

        $request = new AttendanceApplicationRequest();
        $request->merge($input);

        // 基本ルールとメッセージを設定する。
        $validator = Validator::make(
            $request->all(),
            $request->rules(),
            $request->messages()
        );

        // 時刻の関係を確認する追加チェックも登録する。
        $request->withValidator($validator);

        // 実行・確認：すべてのチェックを通過する。
        $this->assertTrue(
            $validator->passes(),
            $validator->errors()->toJson()
        );
    }

    /**
     * 正常として受け付ける休憩入力。
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function validApplicationDataProvider(): array
    {
        return [
            '正常な休憩1回' => [
                [
                    'new_break_in' => ['12:00'],
                    'new_break_out' => ['13:00'],
                ],
            ],
            '追加用の休憩欄が両方空' => [
                [
                    'new_break_in' => ['12:00', ''],
                    'new_break_out' => ['13:00', ''],
                ],
            ],
            '休憩の入力自体がない' => [
                [],
            ],
            '休憩の境界が接している' => [
                [
                    'new_break_in' => ['12:00', '13:00'],
                    'new_break_out' => ['13:00', '13:15'],
                ],
            ],
        ];
    }

    /**
     * 基本ルールに違反する入力を、指定のエラーで拒否する。
     *
     * @dataProvider invalidBasicApplicationDataProvider
     */
    public function test_invalid_basic_application_input_is_rejected(
        array $overrides,
        string $field,
        string $message
    ): void {
        // 準備：正常な入力から、確認したい項目だけを変更する。
        $input = array_replace([
            'new_clock_in' => '09:00',
            'new_clock_out' => '18:00',
            'new_break_in' => ['12:00'],
            'new_break_out' => ['13:00'],
            'comment' => '打刻時刻の修正をお願いします',
        ], $overrides);

        $request = new AttendanceApplicationRequest();
        $request->merge($input);

        $validator = Validator::make(
            $request->all(),
            $request->rules(),
            $request->messages()
        );

        $request->withValidator($validator);

        // 確認：入力チェックが失敗する。
        $this->assertFalse($validator->passes());

        // 確認：正しい項目へ、指定のメッセージが返る。
        $this->assertSame(
            $message,
            $validator->errors()->first($field)
        );
    }

    /**
     * 基本ルールで拒否する入力。
     *
     * @return array<string, array{
     *     0: array<string, mixed>,
     *     1: string,
     *     2: string
     * }>
     */
    public static function invalidBasicApplicationDataProvider(): array
    {
        return [
            '出勤が未入力' => [
                ['new_clock_in' => ''],
                'new_clock_in',
                '出勤時間を入力してください',
            ],
            '退勤が未入力' => [
                ['new_clock_out' => ''],
                'new_clock_out',
                '退勤時間を入力してください',
            ],
            '備考が未入力' => [
                ['comment' => ''],
                'comment',
                '備考を記入してください',
            ],
            '出勤に秒まで指定' => [
                ['new_clock_in' => '09:00:00'],
                'new_clock_in',
                '出勤時間はHH:MM形式で入力してください',
            ],
            '退勤に秒まで指定' => [
                ['new_clock_out' => '18:00:00'],
                'new_clock_out',
                '退勤時間はHH:MM形式で入力してください',
            ],
            '休憩開始が不正な時刻' => [
                ['new_break_in' => ['25:00']],
                'new_break_in.0',
                '休憩開始時間はHH:MM形式で入力してください',
            ],
            '休憩終了が不正な時刻' => [
                ['new_break_out' => ['13:60']],
                'new_break_out.0',
                '休憩終了時間はHH:MM形式で入力してください',
            ],
            '休憩開始が配列ではない' => [
                ['new_break_in' => '12:00'],
                'new_break_in',
                '休憩時間の入力形式が不正です',
            ],
            '休憩終了が配列ではない' => [
                ['new_break_out' => '13:00'],
                'new_break_out',
                '休憩時間の入力形式が不正です',
            ],
            '備考が256文字' => [
                ['comment' => str_repeat('あ', 256)],
                'comment',
                '備考は255文字以内で入力してください',
            ],
        ];
    }

    /**
     * 時刻同士の関係が不正な入力を拒否する。
     *
     * @dataProvider invalidApplicationTimeDataProvider
     */
    public function test_invalid_application_time_relationships_are_rejected(
        array $overrides,
        string $field,
        string $message
    ): void {
        $input = array_replace([
            'new_clock_in' => '09:00',
            'new_clock_out' => '18:00',
            'new_break_in' => ['12:00'],
            'new_break_out' => ['13:00'],
            'comment' => '打刻時刻の修正をお願いします',
        ], $overrides);

        $request = new AttendanceApplicationRequest();
        $request->merge($input);

        $validator = Validator::make(
            $request->all(),
            $request->rules(),
            $request->messages()
        );

        $request->withValidator($validator);

        $this->assertFalse($validator->passes());

        $this->assertSame(
            $message,
            $validator->errors()->first($field)
        );
    }

    /**
     * 時刻の関係を理由に拒否する入力。
     *
     * @return array<string, array{
     *     0: array<string, mixed>,
     *     1: string,
     *     2: string
     * }>
     */
    public static function invalidApplicationTimeDataProvider(): array
    {
        return [
            '出勤が退勤より後' => [
                ['new_clock_in' => '19:00'],
                'new_clock_in',
                '出勤時間もしくは退勤時間が不適切な値です',
            ],
            '出勤と退勤が同時刻' => [
                ['new_clock_in' => '18:00'],
                'new_clock_in',
                '出勤時間もしくは退勤時間が不適切な値です',
            ],
            '休憩開始だけ入力' => [
                ['new_break_out' => ['']],
                'new_break_out.0',
                '休憩終了時間を入力してください',
            ],
            '休憩終了だけ入力' => [
                ['new_break_in' => ['']],
                'new_break_in.0',
                '休憩開始時間を入力してください',
            ],
            '休憩開始が終了より後' => [
                [
                    'new_break_in' => ['14:00'],
                    'new_break_out' => ['13:00'],
                ],
                'new_break_in.0',
                '休憩時間が不適切な値です',
            ],
            '休憩開始と終了が同時刻' => [
                [
                    'new_break_in' => ['12:00'],
                    'new_break_out' => ['12:00'],
                ],
                'new_break_in.0',
                '休憩時間が不適切な値です',
            ],
            '休憩開始が出勤前' => [
                [
                    'new_break_in' => ['08:30'],
                    'new_break_out' => ['09:30'],
                ],
                'new_break_in.0',
                '休憩時間が不適切な値です',
            ],
            '休憩開始が退勤後' => [
                [
                    'new_break_in' => ['18:30'],
                    'new_break_out' => ['19:00'],
                ],
                'new_break_in.0',
                '休憩時間が不適切な値です',
            ],
            '休憩終了が退勤後' => [
                [
                    'new_break_in' => ['17:30'],
                    'new_break_out' => ['18:30'],
                ],
                'new_break_out.0',
                '休憩時間もしくは退勤時間が不適切な値です',
            ],
            '休憩同士が重複' => [
                [
                    'new_break_in' => ['12:00', '12:30'],
                    'new_break_out' => ['13:00', '13:30'],
                ],
                'new_break_in.1',
                '休憩時間が重複しています',
            ],
            '休憩が別の休憩に含まれる' => [
                [
                    'new_break_in' => ['12:00', '12:30'],
                    'new_break_out' => ['14:00', '13:00'],
                ],
                'new_break_in.1',
                '休憩時間が重複しています',
            ],
        ];
    }
}
