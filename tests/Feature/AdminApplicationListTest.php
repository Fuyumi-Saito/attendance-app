<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminApplicationListTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 管理者には一般ユーザー全員の申請を表示する。
     */
    public function test_an_admin_can_view_all_regular_users_applications(): void
    {
        $this->withoutVite();

        $admin = $this->createListUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user1 = $this->createListUser(
            '申請者一人目',
            'user1@example.com'
        );

        $user2 = $this->createListUser(
            '申請者二人目',
            'user2@example.com'
        );

        $pending = $this->createListApplication(
            $user1,
            '2026-11-10',
            '承認待ち',
            '一人目の修正理由',
            '2026-11-12 01:00:00'
        );

        $approved = $this->createListApplication(
            $user2,
            '2026-11-11',
            '承認済み',
            '二人目の修正理由',
            '2026-11-13 01:00:00'
        );

        // 管理者の申請は一覧の対象外とする。
        $adminApplication = $this->createListApplication(
            $admin,
            '2026-11-09',
            '承認待ち',
            '一覧に出さない管理者の申請',
            '2026-11-14 01:00:00'
        );

        $response = $this->actingAs($admin)
            ->get(route('application.index'));

        $response->assertOk();
        $response->assertViewIs('admin.admin-application-list');

        $rows = $response->viewData('formattedApplications');

        // 新しい申請が先に並び、管理者の申請は含まれない。
        $this->assertCount(2, $rows);

        $this->assertSame(
            [$approved->id, $pending->id],
            array_column($rows, 'id')
        );

        $this->assertNotContains(
            $adminApplication->id,
            array_column($rows, 'id')
        );

        // 各申請に、申請した本人の名前が設定されている。
        $this->assertSame('申請者二人目', $rows[0]['name']);
        $this->assertSame('申請者一人目', $rows[1]['name']);

        $this->assertSame('承認済み', $rows[0]['approval_status']);
        $this->assertSame('承認待ち', $rows[1]['approval_status']);

        $this->assertSame('2026/11/11', $rows[0]['date']);
        $this->assertSame('二人目の修正理由', $rows[0]['comment']);
        $this->assertSame('2026/11/13', $rows[0]['application_date']);

        // 両方のタブに表示する申請内容がHTMLに含まれている。
        $response->assertSeeText('一人目の修正理由');
        $response->assertSeeText('二人目の修正理由');
        $response->assertDontSeeText('一覧に出さない管理者の申請');

        // 詳細リンクには、勤怠IDではなく申請IDを使う。
        $response->assertSee(
            route('admin.application.show', ['id' => $pending->id]),
            false
        );

        $response->assertSee(
            route('admin.application.show', ['id' => $approved->id]),
            false
        );
    }

    /**
     * 申請日時が同じ場合は、IDの降順で表示する。
     */
    public function test_applications_with_the_same_datetime_are_sorted_by_id(): void
    {
        $this->withoutVite();

        $admin = $this->createListUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createListUser(
            '一般ユーザー',
            'user@example.com'
        );

        $first = $this->createListApplication(
            $user,
            '2026-11-10',
            '承認待ち',
            '先に作成した申請',
            '2026-11-12 01:00:00'
        );

        $second = $this->createListApplication(
            $user,
            '2026-11-11',
            '承認待ち',
            '後に作成した申請',
            '2026-11-12 01:00:00'
        );

        $response = $this->actingAs($admin)
            ->get(route('application.index'));

        $response->assertOk();

        $rows = $response->viewData('formattedApplications');

        $this->assertSame(
            [$second->id, $first->id],
            array_column($rows, 'id')
        );

        $response->assertSeeTextInOrder([
            '後に作成した申請',
            '先に作成した申請',
        ]);
    }

    /**
     * 申請日時を日本時間の日付で表示する。
     */
    public function test_application_dates_are_displayed_in_japan_time(): void
    {
        $this->withoutVite();

        $admin = $this->createListUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createListUser(
            '一般ユーザー',
            'user@example.com'
        );

        $application = $this->createListApplication(
            $user,
            '2026-11-10',
            '承認待ち',
            '日本時間の確認',
            '2026-11-19 15:30:00'
        );

        $response = $this->actingAs($admin)
            ->get(route('application.index'));

        $response->assertOk();

        $rows = $response->viewData('formattedApplications');

        $this->assertCount(1, $rows);
        $this->assertSame($application->id, $rows[0]['id']);

        // UTCの11月19日15:30は、日本時間では11月20日00:30。
        $this->assertSame(
            '2026/11/20',
            $rows[0]['application_date']
        );

        $response->assertSeeText('2026/11/20');
    }

    /**
     * メール未認証の管理者も、申請がない一覧を表示できる。
     */
    public function test_an_unverified_admin_can_view_an_empty_list(): void
    {
        $this->withoutVite();

        $admin = $this->createListUser(
            'メール未認証の管理者',
            'admin@example.com',
            true
        );

        $admin->email_verified_at = null;
        $admin->save();

        $response = $this->actingAs($admin)
            ->get(route('application.index'));

        $response->assertOk();
        $response->assertViewIs('admin.admin-application-list');
        $response->assertViewHas('formattedApplications', []);

        $response->assertSeeText('承認待ち');
        $response->assertSeeText('承認済み');

        $this->assertDatabaseCount('applications', 0);
    }

    /**
     * テスト用のユーザーを作成する。
     */
    private function createListUser(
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
     * テスト用の勤怠と申請を作成する。
     */
    private function createListApplication(
        User $user,
        string $date,
        string $status,
        string $comment,
        string $applicationDate
    ): Application {
        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => $date,
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠',
        ]);

        return Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => $date,
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => $comment,
            'approval_status' => $status,
            'application_date' => $applicationDate,
        ]);
    }
}
