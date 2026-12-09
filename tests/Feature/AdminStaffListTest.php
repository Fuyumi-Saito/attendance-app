<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminStaffListTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 勤怠やメール認証の有無にかかわらず、一般ユーザーだけを表示する。
     */
    public function test_the_staff_list_shows_all_regular_users(): void
    {
        $this->withoutVite();

        $admin = $this->createStaffListUser(
            'スタッフ一覧の管理者',
            'staff-list-admin@example.com',
            true
        );

        $userA = $this->createStaffListUser(
            'スタッフA',
            'staff-list-a@example.com'
        );

        $userB = $this->createStaffListUser(
            'スタッフB',
            'staff-list-b@example.com'
        );

        $userC = $this->createStaffListUser(
            'スタッフC',
            'staff-list-c@example.com'
        );

        // Cはメール未認証にする。
        $userC->email_verified_at = null;
        $userC->save();

        // Aだけに勤怠を作る。
        $attendance = $userA->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $this->actingAs($admin);

        $response = $this->get('/admin/staff/list');

        $response->assertOk();
        $response->assertViewIs('admin.staff-list');

        // 画面へ渡すユーザーが、ID順の一般ユーザー3人だけ。
        $users = $response->viewData('users');

        $this->assertSame([
            $userA->id,
            $userB->id,
            $userC->id,
        ], $users->modelKeys());

        foreach ([$userA, $userB, $userC] as $user) {
            $response->assertSee($user->name);
            $response->assertSee($user->email);

            // 月次勤怠へのリンクには、ユーザーIDを使う。
            $response->assertSee(
                'href="' . url('/admin/attendance/staff/' . $user->id) . '"',
                false
            );
        }

        $response->assertSeeInOrder([
            $userA->name,
            $userB->name,
            $userC->name,
        ]);

        // 管理者の情報・月次勤怠リンクは表示しない。
        $response->assertDontSee($admin->name);
        $response->assertDontSee($admin->email);

        $response->assertDontSee(
            'href="' . url('/admin/attendance/staff/' . $admin->id) . '"',
            false
        );

        // ユーザーIDと勤怠IDが異なるデータで確認している。
        $this->assertNotSame($userA->id, $attendance->id);
    }

    /**
     * スタッフ一覧テスト用のユーザーを作成する。
     */
    private function createStaffListUser(
        string $name,
        string $email,
        bool $isAdmin = false
    ): User {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make('password123');
        $user->admin_status = $isAdmin;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 一般ユーザーがいなくてもスタッフ一覧を表示できる。
     */
    public function test_the_staff_list_can_be_empty(): void
    {
        $this->withoutVite();

        // 管理者だけを作成し、一般ユーザーは作成しない。
        $admin = $this->createStaffListUser(
            '空のスタッフ一覧の管理者',
            'empty-staff-admin@example.com',
            true
        );

        $this->actingAs($admin);

        $response = $this->get('/admin/staff/list');

        $response->assertOk();
        $response->assertViewIs('admin.staff-list');

        $this->assertCount(
            0,
            $response->viewData('users')
        );

        $response->assertSee('スタッフ一覧');
        $response->assertSee('名前');
        $response->assertSee('メールアドレス');
        $response->assertSee('月次勤怠');

        // 管理者はスタッフの行に表示されない。
        $response->assertDontSee($admin->name);
        $response->assertDontSee($admin->email);

        // スタッフ別月次勤怠へのリンクもない。
        $this->assertDoesNotMatchRegularExpression(
            '/href="[^"]*\/admin\/attendance\/staff\/[0-9]+"/',
            $response->getContent()
        );
    }

    /**
     * 未ログインではスタッフ一覧を開けない。
     */
    public function test_a_guest_cannot_view_the_staff_list(): void
    {
        $response = $this->get('/admin/staff/list');

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    /**
     * 一般ユーザーはスタッフ一覧を開けない。
     */
    public function test_a_regular_user_cannot_view_the_staff_list(): void
    {
        $user = $this->createStaffListUser(
            'アクセス確認の一般ユーザー',
            'restricted-staff-user@example.com'
        );

        $this->actingAs($user);

        $response = $this->get('/admin/staff/list');

        $response->assertForbidden();

        // 権限不足による拒否であり、ログアウトはされない。
        $this->assertAuthenticatedAs($user);

        // スタッフの一覧ビューは返されていない。
        $response->assertDontSee($user->email);
    }
}
