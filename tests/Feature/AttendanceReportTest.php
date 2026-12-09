<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceReportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人の集計結果をレポート画面に表示する。
     */
    public function test_a_user_can_view_their_attendance_report(): void
    {
        $this->withoutVite();

        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportViewer(
                'レポートを見るユーザー',
                'user@example.com'
            );

            $otherUser = $this->createReportViewer(
                '別のユーザー',
                'other@example.com'
            );

            // 本人の勤怠：実働9時間・残業1時間・遅刻1回。
            $attendance = AttendanceRecord::create([
                'user_id' => $user->id,
                'date' => '2026-11-02',
                'clock_in' => '09:30:00',
                'clock_out' => '19:30:00',
                'comment' => '本人の勤怠',
            ]);

            $break = $attendance->breaks()->create([
                'break_in' => '12:00:00',
                'break_out' => '13:00:00',
            ]);

            // 別ユーザーの実働12時間は集計に含めない。
            AttendanceRecord::create([
                'user_id' => $otherUser->id,
                'date' => '2026-11-02',
                'clock_in' => '09:00:00',
                'clock_out' => '21:00:00',
                'comment' => '他人の勤怠',
            ]);

            $attendanceBefore = $attendance->fresh()->getRawOriginal();
            $breakBefore = $break->fresh()->getRawOriginal();

            $response = $this->actingAs($user)
                ->get(route('attendance.report'));

            $response->assertOk();
            $response->assertViewIs('reports.index');

            $response->assertViewHas(
                'user',
                function (User $viewUser) use ($user): bool {
                    return $viewUser->id === $user->id;
                }
            );

            $this->assertSame([
                'total_work_minutes' => 540,
                'total_overtime_minutes' => 60,
                'avg_work_minutes' => 540,
            ], $response->viewData('summary'));

            $monthlyTrend = $response->viewData('monthlyTrend');

            $this->assertSame(
                [
                    '2026/06',
                    '2026/07',
                    '2026/08',
                    '2026/09',
                    '2026/10',
                    '2026/11',
                ],
                array_column($monthlyTrend, 'month')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 540],
                array_column($monthlyTrend, 'work_minutes')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 60],
                array_column($monthlyTrend, 'overtime_minutes')
            );

            $this->assertSame([
                'late_count' => 1,
                'early_leave_count' => 0,
                'long_work_count' => 0,
            ], $response->viewData('anomalies'));

            // 実際のHTMLにも、レポートの項目と数値が表示される。
            $response->assertSeeText('マイ勤怠レポート');
            $response->assertSeeText('基本サマリー');
            $response->assertSeeText('月次推移');
            $response->assertSeeText('今月の異常検知');

            $response->assertSeeText('9h 0m');
            $response->assertSeeText('1h 0m');

            $response->assertSeeTextInOrder([
                '2026/06',
                '2026/07',
                '2026/08',
                '2026/09',
                '2026/10',
                '2026/11',
            ]);

            // 閲覧によって勤怠や休憩が変更されない。
            $this->assertSame(
                $attendanceBefore,
                $attendance->fresh()->getRawOriginal()
            );

            $this->assertSame(
                $breakBefore,
                $break->fresh()->getRawOriginal()
            );

            $this->assertDatabaseCount('attendance_records', 2);
            $this->assertDatabaseCount('breaks', 1);
            $this->assertDatabaseCount('applications', 0);
            $this->assertDatabaseCount('proposal_breaks', 0);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 勤怠がなくても、0のレポートを表示できる。
     */
    public function test_a_user_without_attendance_can_view_the_report(): void
    {
        $this->withoutVite();

        $this->travelTo(
            Carbon::parse('2026-11-20 10:00:00', 'Asia/Tokyo')
        );

        try {
            $user = $this->createReportViewer(
                '勤怠のないユーザー',
                'user@example.com'
            );

            $response = $this->actingAs($user)
                ->get(route('attendance.report'));

            $response->assertOk();
            $response->assertViewIs('reports.index');

            $this->assertSame([
                'total_work_minutes' => 0,
                'total_overtime_minutes' => 0,
                'avg_work_minutes' => 0,
            ], $response->viewData('summary'));

            $monthlyTrend = $response->viewData('monthlyTrend');

            $this->assertSame(
                [
                    '2026/06',
                    '2026/07',
                    '2026/08',
                    '2026/09',
                    '2026/10',
                    '2026/11',
                ],
                array_column($monthlyTrend, 'month')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($monthlyTrend, 'work_minutes')
            );

            $this->assertSame(
                [0, 0, 0, 0, 0, 0],
                array_column($monthlyTrend, 'overtime_minutes')
            );

            $this->assertSame([
                'late_count' => 0,
                'early_leave_count' => 0,
                'long_work_count' => 0,
            ], $response->viewData('anomalies'));

            $response->assertSeeText('マイ勤怠レポート');
            $response->assertSeeText('0h 0m');

            $this->assertDatabaseCount('attendance_records', 0);
            $this->assertDatabaseCount('breaks', 0);
            $this->assertDatabaseCount('applications', 0);
            $this->assertDatabaseCount('proposal_breaks', 0);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 未ログインではレポートを閲覧できない。
     */
    public function test_a_guest_cannot_view_the_report(): void
    {
        $response = $this->get(route('attendance.report'));

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * メール未認証の一般ユーザーは、認証誘導画面へ移動する。
     */
    public function test_an_unverified_user_cannot_view_the_report(): void
    {
        $user = $this->createReportViewer(
            'メール未認証のユーザー',
            'user@example.com',
            false,
            false
        );

        $response = $this->actingAs($user)
            ->get(route('attendance.report'));

        $response->assertRedirect(route('verification.notice'));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 管理者は一般ユーザー専用のレポートを閲覧できない。
     */
    public function test_an_admin_cannot_view_the_user_report(): void
    {
        $admin = $this->createReportViewer(
            '管理者',
            'admin@example.com',
            true,
            true
        );

        $response = $this->actingAs($admin)
            ->get(route('attendance.report'));

        $response->assertForbidden();
    }

    /**
     * レポート画面のテスト用ユーザーを作成する。
     */
    private function createReportViewer(
        string $name,
        string $email,
        bool $isAdmin = false,
        bool $isVerified = true
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password');
        $user->admin_status = $isAdmin;
        $user->email_verified_at = $isVerified ? now() : null;
        $user->save();

        return $user;
    }
}
