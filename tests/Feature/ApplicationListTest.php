<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use App\Models\Application;
use App\Models\AttendanceRecord;
use Carbon\Carbon;

class ApplicationListTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 申請一覧には、状態を問わず本人の申請だけが含まれる。
     */
    public function test_the_list_contains_only_the_users_applications(): void
    {
        $this->withoutVite();

        $user = $this->createApplicationListUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $approvedApplication = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '本人の承認済み申請',
            'approval_status' => '承認済み',
            'application_date' => now()->subDay(),
        ]);

        $pendingApplication = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '10:00:00',
            'new_clock_out' => '19:00:00',
            'comment' => '本人の承認待ち申請',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        // 準備：別ユーザーの申請も作成する。
        $otherUser = new User();
        $otherUser->name = '別の申請一覧ユーザー';
        $otherUser->email = 'other-application-list@example.com';
        $otherUser->password = Hash::make('password123');
        $otherUser->admin_status = false;
        $otherUser->email_verified_at = now();
        $otherUser->save();

        $otherAttendance = $otherUser->attendanceRecords()->create([
            'date' => '2026-11-03',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $otherApplication = $otherAttendance->applications()->create([
            'user_id' => $otherUser->id,
            'new_date' => '2026-11-03',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '他人の申請理由',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $this->actingAs($user);

        $response = $this->get('/stamp_correction_request/list');

        $response->assertOk();
        $response->assertViewIs('user.user-application-list');

        // 名前表示に使うユーザーが本人である。
        $this->assertTrue(
            $response->viewData('user')->is($user)
        );

        $rows = $response->viewData('formattedApplications');

        $this->assertCount(2, $rows);

        // 新しい申請から順に、本人の2件だけが含まれる。
        $this->assertSame([
            $pendingApplication->id,
            $approvedApplication->id,
        ], array_column($rows, 'id'));

        $this->assertSame([
            '承認待ち',
            '承認済み',
        ], array_column($rows, 'approval_status'));

        // 本人の両方の申請がHTMLに含まれる。
        $response->assertSee('本人の承認待ち申請');
        $response->assertSee('本人の承認済み申請');
        $response->assertSee($user->name);

        // 別ユーザーの情報は含まれない。
        $response->assertDontSee('他人の申請理由');
        $response->assertDontSee($otherUser->name);

        // 詳細リンクは、それぞれの申請IDを使う。
        $response->assertSee(
            'href="' . url('/application/' . $pendingApplication->id) . '"',
            false
        );

        $response->assertSee(
            'href="' . url('/application/' . $approvedApplication->id) . '"',
            false
        );

        $response->assertDontSee(
            'href="' . url('/application/' . $otherApplication->id) . '"',
            false
        );
    }

    /**
     * 申請一覧用の認証済み一般ユーザーを作成する。
     */
    private function createApplicationListUser(): User
    {
        $user = new User();
        $user->name = '申請一覧テストユーザー';
        $user->email = 'application-list@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 指定したUTC日時で、一覧確認用の承認済み申請を作成する。
     */
    private function createListApplication(
        AttendanceRecord $attendance,
        string $utcDateTime,
        string $comment
    ): Application {
        return $attendance->applications()->create([
            'user_id' => $attendance->user_id,
            'new_date' => $attendance->date->format('Y-m-d'),
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => $comment,
            'approval_status' => '承認済み',
            'application_date' => Carbon::parse($utcDateTime, 'UTC')
                ->setTimezone(config('app.timezone')),
        ]);
    }

    /**
     * 申請日時の降順、同時刻なら申請IDの降順に表示する。
     */
    public function test_applications_are_sorted_by_datetime_and_id(): void
    {
        $this->withoutVite();

        $user = $this->createApplicationListUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // 最初に、新しい日時の申請を作る。
        $first = $this->createListApplication(
            $attendance,
            '2026-11-20 01:00:00',
            '同時刻の小さいID'
        );

        // 次に、古い日時の申請を作る。
        $older = $this->createListApplication(
            $attendance,
            '2026-11-19 01:00:00',
            '古い日時の申請'
        );

        // 最後に、最初と同時刻の申請を作る。
        $last = $this->createListApplication(
            $attendance,
            '2026-11-20 01:00:00',
            '同時刻の大きいID'
        );

        $this->actingAs($user);

        $response = $this->get('/stamp_correction_request/list');

        $response->assertOk();

        $rows = $response->viewData('formattedApplications');

        $this->assertCount(3, $rows);

        $this->assertSame([
            $last->id,
            $first->id,
            $older->id,
        ], array_column($rows, 'id'));

        // 同じ承認済みタブ内のHTMLの順番も確認する。
        $response->assertSeeInOrder([
            '同時刻の大きいID',
            '同時刻の小さいID',
            '古い日時の申請',
        ]);
    }

    /**
     * 対象勤務日と、日本時間へ変換した申請日を表示する。
     */
    public function test_application_dates_are_displayed_in_japan_time(): void
    {
        $this->withoutVite();

        $user = $this->createApplicationListUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // UTCでは11月19日、日本では11月20日となる日時。
        $application = $this->createListApplication(
            $attendance,
            '2026-11-19 16:30:00',
            '日本時間の日付確認'
        );

        $this->actingAs($user);

        $response = $this->get('/stamp_correction_request/list');

        $response->assertOk();

        $rows = $response->viewData('formattedApplications');

        $this->assertCount(1, $rows);

        $this->assertSame([
            'id' => $application->id,
            'name' => $user->name,
            'approval_status' => '承認済み',
            'date' => '2026/11/02',
            'comment' => '日本時間の日付確認',
            'application_date' => '2026/11/20',
        ], $rows[0]);

        $response->assertSee('2026/11/02');
        $response->assertSee('2026/11/20');
        $response->assertDontSee('2026/11/19');
    }

    /**
     * 申請がなくても、一覧の見出し・タブ・表を表示できる。
     */
    public function test_a_user_without_applications_can_view_the_list(): void
    {
        $this->withoutVite();

        $user = $this->createApplicationListUser();

        $this->actingAs($user);

        $response = $this->get('/stamp_correction_request/list');

        $response->assertOk();
        $response->assertViewIs('user.user-application-list');

        $this->assertSame(
            [],
            $response->viewData('formattedApplications')
        );

        $response->assertSee('申請一覧');
        $response->assertSee('承認待ち');
        $response->assertSee('承認済み');
        $response->assertSee('対象日時');
        $response->assertSee('申請理由');
        $response->assertSee('申請日時');

        // 申請がないので、申請詳細のリンクはない。
        $this->assertDoesNotMatchRegularExpression(
            '/href="[^"]*\/application\/[0-9]+"/',
            $response->getContent()
        );
    }

    /**
     * 未ログインでは申請一覧を開けない。
     */
    public function test_a_guest_cannot_view_the_application_list(): void
    {
        $response = $this->get('/stamp_correction_request/list');

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * メール未認証では申請一覧を開けない。
     */
    public function test_an_unverified_user_cannot_view_the_application_list(): void
    {
        $user = $this->createApplicationListUser();
        $user->email_verified_at = null;
        $user->save();

        $this->actingAs($user);

        $response = $this->get('/stamp_correction_request/list');

        $response->assertRedirect(route('verification.notice'));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 管理者には管理者用の申請一覧を表示する。
     */
    public function test_an_admin_can_view_the_admin_application_list(): void
    {
        $this->withoutVite();

        $admin = new \App\Models\User();
        $admin->name = '申請一覧確認用管理者';
        $admin->email = 'application-list-admin@example.com';
        $admin->password = \Illuminate\Support\Facades\Hash::make('password');
        $admin->admin_status = true;
        $admin->email_verified_at = now();
        $admin->save();

        $response = $this->actingAs($admin)
            ->get(route('application.index'));

        $response->assertOk();
        $response->assertViewIs('admin.admin-application-list');
        $response->assertViewHas('formattedApplications', []);
    }
}
