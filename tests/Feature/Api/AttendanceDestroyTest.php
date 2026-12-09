<?php

namespace Tests\Feature\Api;

use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceDestroyTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_can_delete_attendance_and_its_related_records(): void
    {
        // 準備：勤怠の持ち主と、削除対象の勤怠を作る。
        $owner = $this->createDestroyUser();
        $attendance = $this->createDestroyAttendance($owner, '2026-11-10');

        $break = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = $attendance->applications()->create([
            'user_id' => $owner->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '出退勤と休憩の修正',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        $proposalBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        // 同じユーザーの別日の勤怠と休憩も用意しておく。
        $otherAttendance = $this->createDestroyAttendance($owner, '2026-11-11');

        $otherBreak = $otherAttendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 操作：本人として、11月10日の勤怠だけを削除する。
        Sanctum::actingAs($owner, ['*']);

        $response = $this->deleteJson(
            route('api.v1.attendance-records.destroy', [
                'attendanceRecord' => $attendance->id,
            ])
        );

        // 確認：204が返り、レスポンス本文は空。
        $response->assertNoContent();

        // 削除対象と、その関連データがなくなっている。
        $this->assertDatabaseMissing('attendance_records', [
            'id' => $attendance->id,
        ]);

        $this->assertDatabaseMissing('breaks', [
            'id' => $break->id,
        ]);

        $this->assertDatabaseMissing('applications', [
            'id' => $application->id,
        ]);

        $this->assertDatabaseMissing('proposal_breaks', [
            'id' => $proposalBreak->id,
        ]);

        // 11月11日の勤怠と休憩は残っている。
        $this->assertDatabaseHas('attendance_records', [
            'id' => $otherAttendance->id,
            'user_id' => $owner->id,
            'date' => '2026-11-11',
        ]);

        $this->assertDatabaseHas('breaks', [
            'id' => $otherBreak->id,
            'attendance_record_id' => $otherAttendance->id,
        ]);
    }

    /**
     * 管理者は、一般ユーザーの勤怠を削除できる。
     */
    public function test_an_admin_can_delete_another_users_attendance(): void
    {
        $owner = $this->createDestroyUser();
        $admin = $this->createDestroyUser(true);
        $attendance = $this->createDestroyAttendance($owner, '2026-11-10');

        // 勤怠の持ち主ではなく、管理者として操作する。
        Sanctum::actingAs($admin, ['*']);

        $response = $this->deleteJson(
            route('api.v1.attendance-records.destroy', [
                'attendanceRecord' => $attendance->id,
            ])
        );

        $response->assertNoContent();

        $this->assertDatabaseMissing('attendance_records', [
            'id' => $attendance->id,
        ]);
    }

    /**
     * 未認証の削除は拒否し、勤怠と休憩を変更しない。
     */
    public function test_an_unauthenticated_request_cannot_delete_attendance(): void
    {
        $owner = $this->createDestroyUser();
        $attendance = $this->createDestroyAttendance($owner, '2026-11-10');

        $break = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $breakBefore = $break->fresh()->getRawOriginal();

        // Sanctum::actingAs() を呼ばずにリクエストを送る。
        $response = $this->deleteJson(
            route('api.v1.attendance-records.destroy', [
                'attendanceRecord' => $attendance->id,
            ])
        );

        $response->assertUnauthorized();
        $response->assertExactJson([
            'message' => 'Unauthenticated.',
        ]);

        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()?->getRawOriginal()
        );

        $this->assertSame(
            $breakBefore,
            $break->fresh()?->getRawOriginal()
        );
    }

    /**
     * 存在しない勤怠を指定すると、404とエラーJSONを返す。
     */
    public function test_deleting_missing_attendance_returns_not_found(): void
    {
        $owner = $this->createDestroyUser();
        $attendance = $this->createDestroyAttendance($owner, '2026-11-10');

        Sanctum::actingAs($owner, ['*']);

        $response = $this->deleteJson(
            route('api.v1.attendance-records.destroy', [
                'attendanceRecord' => 999999,
            ])
        );

        $response->assertNotFound();
        $response->assertExactJson([
            'error' => '勤怠情報が見つかりませんでした。',
        ]);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $owner->id,
            'date' => '2026-11-10',
        ]);
    }

    private function createDestroyUser(bool $isAdmin = false): User
    {
        $user = new User();
        $user->name = $isAdmin ? '管理者' : '勤怠の持ち主';
        $user->email = $isAdmin ? 'admin@example.com' : 'owner@example.com';
        $user->password = Hash::make('password');
        $user->admin_status = $isAdmin;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function createDestroyAttendance(
        User $user,
        string $date
    ): AttendanceRecord {
        return $user->attendanceRecords()->create([
            'date' => $date,
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '削除APIのテスト用勤怠',
        ]);
    }
}
