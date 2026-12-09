<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_can_view_attendance_details(): void
    {
        // 準備：勤怠の持ち主を作る。APIを呼ぶ側はログインしない。
        $owner = new User();
        $owner->name = '詳細確認用ユーザー';
        $owner->email = 'show-owner@example.com';
        $owner->password = Hash::make('password');
        $owner->admin_status = false;
        $owner->save();

        $attendance = $owner->attendanceRecords()->create([
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠の備考',
        ]);

        $break = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = $attendance->applications()->create([
            'user_id' => $owner->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '出退勤時刻の修正申請',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        // 操作：作成した勤怠のIDを指定して取得する。
        $response = $this->getJson(
            route('api.v1.attendance-records.show', [
                'attendanceRecord' => $attendance->id,
            ])
        );

        // 確認：指定した勤怠と、その持ち主が返る。
        $response->assertOk();
        $response->assertJsonPath('data.id', $attendance->id);
        $response->assertJsonPath('data.date', '2026-11-10');
        $response->assertJsonPath('data.user.id', $owner->id);
        $response->assertJsonPath('data.user.name', $owner->name);
        $this->assertArrayNotHasKey('email', $response->json('data.user'));

        // 出退勤時刻と、休憩を差し引いた実働時間を確認する。
        $response->assertJsonPath('data.clock_in', '09:00:00');
        $response->assertJsonPath('data.clock_out', '18:00:00');
        $response->assertJsonPath('data.total_break_time', '01:00');
        $response->assertJsonPath('data.total_time', '08:00');

        $response->assertJsonCount(1, 'data.breaks');
        $response->assertJsonPath('data.breaks.0.id', $break->id);
        $response->assertJsonPath('data.breaks.0.break_in', '12:00:00');
        $response->assertJsonPath('data.breaks.0.break_out', '13:00:00');

        // 承認待ちの時刻は、元の勤怠と区別して返る。
        $response->assertJsonCount(1, 'data.applications');
        $response->assertJsonPath('data.applications.0.id', $application->id);
        $response->assertJsonPath('data.applications.0.new_clock_in', '09:30:00');
        $response->assertJsonPath('data.applications.0.new_clock_out', '18:30:00');
        $response->assertJsonPath(
            'data.applications.0.approval_status',
            '承認待ち'
        );
    }

    public function test_viewing_missing_attendance_returns_not_found(): void
    {
        // このテストでは勤怠を作成せず、存在しないIDを指定する。
        $response = $this->getJson(
            route('api.v1.attendance-records.show', [
                'attendanceRecord' => 999999,
            ])
        );

        $response->assertNotFound();
        $response->assertExactJson([
            'error' => '勤怠情報が見つかりませんでした。',
        ]);
    }
}
