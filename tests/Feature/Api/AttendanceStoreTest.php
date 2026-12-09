<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use App\Models\AttendanceRecord;

class AttendanceStoreTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 認証ユーザーの勤怠を登録し、201とJSONを返す。
     */
    public function test_an_authenticated_user_can_create_their_attendance(): void
    {
        $user = $this->createStoreUser(
            '登録するユーザー',
            'user@example.com'
        );

        $otherUser = $this->createStoreUser(
            '別のユーザー',
            'other@example.com'
        );

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(
            route('api.v1.attendance-records.store'),
            [
                'date' => '2026-11-10',
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
                'comment' => 'APIから登録した勤怠',

                // 余分な項目を送っても、持ち主には使わせない。
                'user_id' => $otherUser->id,
            ]
        );

        $response->assertCreated();

        $response->assertJsonPath('data.user_id', $user->id);
        $response->assertJsonPath('data.user.id', $user->id);
        $response->assertJsonPath('data.user.name', $user->name);
        $response->assertJsonPath('data.date', '2026-11-10');
        $response->assertJsonPath('data.clock_in', '09:00:00');
        $response->assertJsonPath('data.clock_out', '18:00:00');
        $response->assertJsonPath(
            'data.comment',
            'APIから登録した勤怠'
        );

        // 休憩なしなので、実働は9時間。
        $response->assertJsonPath('data.total_time', '09:00');
        $response->assertJsonPath('data.total_break_time', '00:00');
        $response->assertJsonPath('data.breaks', []);

        $attendanceId = $response->json('data.id');

        $this->assertIsInt($attendanceId);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendanceId,
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => 'APIから登録した勤怠',
        ]);

        $this->assertDatabaseMissing('attendance_records', [
            'user_id' => $otherUser->id,
            'date' => '2026-11-10',
        ]);

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);

        // 公開するユーザー情報に認証情報を含めない。
        $this->assertArrayNotHasKey(
            'password',
            $response->json('data.user')
        );

        $this->assertArrayNotHasKey(
            'remember_token',
            $response->json('data.user')
        );
    }

    /**
     * 退勤時刻・備考を省略して登録できる。
     */
    public function test_a_user_can_create_attendance_without_clock_out_or_comment(): void
    {
        $user = $this->createStoreUser(
            '登録するユーザー',
            'user@example.com'
        );

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(
            route('api.v1.attendance-records.store'),
            [
                'date' => '2026-11-10',
                'clock_in' => '09:00:00',
            ]
        );

        $response->assertCreated();

        $response->assertJsonPath('data.user_id', $user->id);
        $response->assertJsonPath('data.clock_out', null);
        $response->assertJsonPath('data.comment', null);
        $response->assertJsonPath('data.total_time', '');
        $response->assertJsonPath('data.total_break_time', '00:00');
        $response->assertJsonPath('data.breaks', []);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $response->json('data.id'),
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => null,
            'comment' => null,
        ]);

        $this->assertDatabaseCount('attendance_records', 1);
    }

    /**
     * 不正な入力は422で拒否し、勤怠を保存しない。
     *
     * @dataProvider invalidStoreInputProvider
     */
    public function test_invalid_input_is_rejected(
        array $changes,
        array $missingFields,
        string $errorField,
        string $expectedMessage
    ): void {
        $user = $this->createStoreUser(
            '登録するユーザー',
            'user@example.com'
        );

        Sanctum::actingAs($user, ['*']);

        $input = array_replace([
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '入力チェックの確認',
        ], $changes);

        foreach ($missingFields as $field) {
            unset($input[$field]);
        }

        $response = $this->postJson(
            route('api.v1.attendance-records.store'),
            $input
        );

        $response->assertUnprocessable();

        $response->assertJsonValidationErrors([$errorField]);

        $this->assertSame(
            [$expectedMessage],
            $response->json('errors.' . $errorField)
        );

        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 不正な登録内容と期待するエラー。
     */
    public static function invalidStoreInputProvider(): array
    {
        return [
            '日付が未指定' => [
                [],
                ['date'],
                'date',
                '勤怠日は必須です。',
            ],
            '日付の形式が不正' => [
                ['date' => '2026/11/10'],
                [],
                'date',
                '勤怠日は YYYY-MM-DD 形式で指定してください。',
            ],
            '存在しない日付' => [
                ['date' => '2026-02-30'],
                [],
                'date',
                '勤怠日は YYYY-MM-DD 形式で指定してください。',
            ],
            '出勤時刻が未指定' => [
                [],
                ['clock_in'],
                'clock_in',
                '出勤時刻は必須です。',
            ],
            '出勤時刻に秒がない' => [
                ['clock_in' => '09:00'],
                [],
                'clock_in',
                '出勤時刻は HH:MM:SS 形式で指定してください。',
            ],
            '退勤時刻に秒がない' => [
                ['clock_out' => '18:00'],
                [],
                'clock_out',
                '退勤時刻は HH:MM:SS 形式で指定してください。',
            ],
            '退勤が出勤より前' => [
                ['clock_out' => '08:00:00'],
                [],
                'clock_out',
                '退勤時刻は出勤時刻より後の時刻を指定してください。',
            ],
            '出退勤が同時刻' => [
                ['clock_out' => '09:00:00'],
                [],
                'clock_out',
                '退勤時刻は出勤時刻より後の時刻を指定してください。',
            ],
            '備考が256文字' => [
                ['comment' => str_repeat('あ', 256)],
                [],
                'comment',
                '備考は 255 文字以内で入力してください。',
            ],
        ];
    }

    /**
     * 同じユーザーの同じ日付は、重複登録できない。
     */
    public function test_a_duplicate_date_for_the_same_user_is_rejected(): void
    {
        $user = $this->createStoreUser(
            '登録するユーザー',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '変更してはいけない既存勤怠',
        ]);

        $before = $attendance->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(
            route('api.v1.attendance-records.store'),
            [
                'date' => '2026-11-10',
                'clock_in' => '10:00:00',
                'clock_out' => '19:00:00',
                'comment' => '重複登録しようとした勤怠',
            ]
        );

        $response->assertUnprocessable();

        $response->assertJsonValidationErrors(['date']);

        $this->assertSame(
            ['この日付の勤怠は既に登録されています。'],
            $response->json('errors.date')
        );

        $this->assertSame(
            $before,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
    }

    /**
     * 別ユーザーの勤怠が存在しても、同じ日付で登録できる。
     */
    public function test_the_same_date_can_be_used_by_different_users(): void
    {
        $user = $this->createStoreUser(
            '登録するユーザー',
            'user@example.com'
        );

        $otherUser = $this->createStoreUser(
            '別のユーザー',
            'other@example.com'
        );

        $otherAttendance = AttendanceRecord::create([
            'user_id' => $otherUser->id,
            'date' => '2026-11-10',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
            'comment' => '別ユーザーの既存勤怠',
        ]);

        $before = $otherAttendance->fresh()->getRawOriginal();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(
            route('api.v1.attendance-records.store'),
            [
                'date' => '2026-11-10',
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
            ]
        );

        $response->assertCreated();

        $response->assertJsonPath('data.user_id', $user->id);

        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
        ]);

        $this->assertSame(
            $before,
            $otherAttendance->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 2);
    }

    /**
     * 未認証では勤怠を登録できない。
     */
    public function test_an_unauthenticated_request_cannot_create_attendance(): void
    {
        $response = $this->postJson(
            route('api.v1.attendance-records.store'),
            [
                'date' => '2026-11-10',
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
            ]
        );

        $response->assertUnauthorized();

        $response->assertExactJson([
            'message' => 'Unauthenticated.',
        ]);

        $this->assertDatabaseCount('attendance_records', 0);
    }

    /**
     * 有効なBearerトークンで本人の勤怠を登録できる。
     */
    public function test_a_valid_bearer_token_can_create_attendance(): void
    {
        $user = $this->createStoreUser(
            'トークン認証の確認用ユーザー',
            'token-user@example.com'
        );

        $issuedToken = $user->createToken('attendance-api-test');

        $response = $this->withToken($issuedToken->plainTextToken)
            ->postJson(route('api.v1.attendance-records.store'), [
                'date' => '2026-11-10',
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
            ]);

        $response->assertCreated();
        $response->assertJsonPath('data.user_id', $user->id);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $response->json('data.id'),
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);
    }

    /**
     * 失効させたBearerトークンでは勤怠を登録できない。
     */
    public function test_a_revoked_bearer_token_cannot_create_attendance(): void
    {
        $user = $this->createStoreUser(
            '失効確認用ユーザー',
            'revoked-token-user@example.com'
        );

        $issuedToken = $user->createToken('attendance-api-test');

        // 送信用の文字列を控え、DBに保存されたトークンを削除する。
        $token = $issuedToken->plainTextToken;
        $issuedToken->accessToken->delete();

        $response = $this->withToken($token)
            ->postJson(route('api.v1.attendance-records.store'), [
                'date' => '2026-11-10',
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
            ]);

        $response->assertUnauthorized();
        $response->assertExactJson([
            'message' => 'Unauthenticated.',
        ]);

        $this->assertDatabaseCount('attendance_records', 0);
    }

    /**
     * テスト用ユーザーを作成する。
     */
    private function createStoreUser(
        string $name,
        string $email
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }
}
