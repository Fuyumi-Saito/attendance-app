<?php

namespace Tests\Feature\Api;

use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人・他人・管理者の更新・削除権限を判定する。
     */
    public function test_the_policy_allows_the_owner_and_admin_only(): void
    {
        $owner = $this->createApiUser(
            '勤怠の本人',
            'owner@example.com'
        );

        $otherUser = $this->createApiUser(
            '別の一般ユーザー',
            'other@example.com'
        );

        $admin = $this->createApiUser(
            '管理者',
            'admin@example.com',
            true
        );

        $attendance = $this->createAttendance($owner);

        foreach (['update', 'delete'] as $ability) {
            $this->assertTrue(
                Gate::forUser($owner)->allows($ability, $attendance)
            );

            $this->assertFalse(
                Gate::forUser($otherUser)->allows($ability, $attendance)
            );

            $this->assertTrue(
                Gate::forUser($admin)->allows($ability, $attendance)
            );
        }
    }

    /**
     * 他人の勤怠への更新・削除は、403のJSONで拒否する。
     *
     * @dataProvider forbiddenOperationProvider
     */
    public function test_another_users_operation_returns_forbidden_json(
        string $method,
        array $input
    ): void {
        $owner = $this->createApiUser(
            '勤怠の本人',
            'owner@example.com'
        );

        $otherUser = $this->createApiUser(
            '別の一般ユーザー',
            'other@example.com'
        );

        $attendance = $this->createAttendance($owner);

        $break = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $breakBefore = $break->fresh()->getRawOriginal();

        // 別の一般ユーザーとして、API認証済みの状態を作る。
        Sanctum::actingAs($otherUser, ['*']);

        $response = $this->json(
            $method,
            route('api.v1.attendance-records.update', [
                'attendanceRecord' => $attendance->id,
            ]),
            $input
        );

        $response->assertForbidden();

        $response->assertExactJson([
            'error' => 'この操作を実行する権限がありません。',
        ]);

        // 拒否されたリクエストでデータが変わらない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 1);
    }

    /**
     * 拒否される更新・削除リクエスト。
     */
    public static function forbiddenOperationProvider(): array
    {
        return [
            '他人の勤怠をPUTで更新' => [
                'PUT',
                [
                    'date' => '2026-11-10',
                    'clock_in' => '09:30:00',
                    'clock_out' => '18:30:00',
                    'comment' => '許可されない更新',
                ],
            ],
            '他人の勤怠をPATCHで更新' => [
                'PATCH',
                ['comment' => '許可されない更新'],
            ],
            '他人の勤怠をDELETEで削除' => [
                'DELETE',
                [],
            ],
        ];
    }

    /**
     * テスト用ユーザーを作成する。
     */
    private function createApiUser(
        string $name,
        string $email,
        bool $isAdmin = false
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password');
        $user->admin_status = $isAdmin;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * テスト用の勤怠を作成する。
     */
    private function createAttendance(User $user): AttendanceRecord
    {
        return AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '変更してはいけない勤怠',
        ]);
    }
}
