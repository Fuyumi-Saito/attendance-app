<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ApplicationDetailTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 選択した承認済み申請を、現在の勤怠や別申請と混同せず表示する。
     */
    public function test_the_selected_application_is_displayed_read_only(): void
    {
        $this->withoutVite();

        $user = $this->createApplicationDetailUser();

        // 準備：現在の勤怠。
        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '現在の勤怠の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '13:00:00',
            'break_out' => '14:00:00',
        ]);

        // 準備：今回開く、過去の承認済み申請。
        $application = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '選択した過去の申請',
            'approval_status' => '承認済み',
            'application_date' => now()->subDay(),
        ]);

        // あえて遅い休憩から登録する。
        $application->proposalBreaks()->createMany([
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
            [
                'break_in' => '12:30:00',
                'break_out' => '13:30:00',
            ],
        ]);

        // 準備：同じ勤怠への別の承認待ち申請。
        $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '11:00:00',
            'new_clock_out' => '20:00:00',
            'comment' => '別の承認待ち申請',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $attendanceBefore = $attendance->fresh()->getAttributes();
        $breakBefore = $originalBreak->fresh()->getAttributes();
        $applicationBefore = $application->fresh()->getAttributes();

        $this->actingAs($user);

        // 実行：勤怠IDではなく、選んだ申請のIDで開く。
        $response = $this->get('/application/' . $application->id);

        $response->assertOk();
        $response->assertViewIs('user.user-application-detail');

        $this->assertTrue(
            $response->viewData('user')->is($user)
        );

        // 確認：選択した申請の内容が、休憩の時刻順で渡される。
        $this->assertSame([
            'id' => $application->id,
            'year' => '2026年',
            'date' => '11月2日',
            'clock_in' => '09:30',
            'clock_out' => '18:30',
            'breaks' => [
                [
                    'break_in' => '12:30',
                    'break_out' => '13:30',
                ],
                [
                    'break_in' => '15:00',
                    'break_out' => '15:15',
                ],
            ],
            'comment' => '選択した過去の申請',
            'approval_status' => '承認済み',
        ], $response->viewData('data'));

        // 確認：HTMLにも選択した申請が表示される。
        $response->assertSee($user->name);
        $response->assertSee('選択した過去の申請');
        $response->assertSee('承認済み');

        $response->assertDontSee('現在の勤怠の備考');
        $response->assertDontSee('別の承認待ち申請');

        // 確認：出勤時刻の入力欄が閲覧専用。
        $this->assertMatchesRegularExpression(
            '/<input\b(?=[^>]*\bvalue="09:30")(?=[^>]*\breadonly\b)[^>]*>/',
            $response->getContent()
        );

        // 修正・承認用のボタンがない。
        $response->assertDontSee(
            'class="form__button--submit"',
            false
        );

        $response->assertDontSee(
            'class="applied-form__button--submit"',
            false
        );

        // 閲覧によって、元の勤怠や選択した申請が変わらない。
        $this->assertSame(
            $attendanceBefore,
            $attendance->fresh()->getAttributes()
        );

        $this->assertSame(
            $breakBefore,
            $originalBreak->fresh()->getAttributes()
        );

        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('applications', 2);
        $this->assertDatabaseCount('proposal_breaks', 2);
    }

    /**
     * 申請詳細用の認証済み一般ユーザーを作成する。
     */
    private function createApplicationDetailUser(): User
    {
        $user = new User();
        $user->name = '申請詳細テストユーザー';
        $user->email = 'application-detail@example.com';
        $user->password = Hash::make('password123');
        $user->admin_status = false;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * 休憩なしの承認待ち申請を、閲覧専用で表示できる。
     */
    public function test_a_pending_application_without_breaks_can_be_viewed(): void
    {
        $this->withoutVite();

        $user = $this->createApplicationDetailUser();

        $attendance = $user->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        // 元の勤怠には休憩がある。
        $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 申請には、修正後の休憩を登録しない。
        $application = $attendance->applications()->create([
            'user_id' => $user->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '休憩なしへの修正申請',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $this->actingAs($user);

        $response = $this->get('/application/' . $application->id);

        $response->assertOk();
        $response->assertViewIs('user.user-application-detail');

        $data = $response->viewData('data');

        $this->assertSame($application->id, $data['id']);
        $this->assertSame('承認待ち', $data['approval_status']);
        $this->assertSame([], $data['breaks']);

        $response->assertSee('休憩なしへの修正申請');
        $response->assertSee('承認待ち');

        // 元の勤怠の休憩を、申請内容として表示しない。
        $response->assertDontSee('value="12:00"', false);
        $response->assertDontSee('value="13:00"', false);

        // 空の閲覧専用inputが、休憩の開始・終了の2つだけある。
        $emptyInputs = preg_match_all(
            '/<input\b(?=[^>]*\bvalue="")(?=[^>]*\breadonly\b)[^>]*>/',
            $response->getContent()
        );

        $this->assertSame(2, $emptyInputs);

        // 修正・承認ボタンはない。
        $response->assertDontSee(
            'class="form__button--submit"',
            false
        );

        $response->assertDontSee(
            'class="applied-form__button--submit"',
            false
        );

        // 閲覧しただけで、申請された休憩が作られない。
        $this->assertDatabaseCount('proposal_breaks', 0);

        $this->assertSame(
            '承認待ち',
            $application->fresh()->approval_status
        );
    }

    /**
     * 一般ユーザーは、別ユーザーの申請詳細を開けない。
     */
    public function test_a_user_cannot_view_another_users_application(): void
    {
        // アクセスする一般ユーザー。
        $user = $this->createApplicationDetailUser();

        // 申請の持ち主。
        $otherUser = new User();
        $otherUser->name = '他人の申請の持ち主';
        $otherUser->email = 'other-application-detail@example.com';
        $otherUser->password = Hash::make('password123');
        $otherUser->admin_status = false;
        $otherUser->email_verified_at = now();
        $otherUser->save();

        $attendance = $otherUser->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $application = $attendance->applications()->create([
            'user_id' => $otherUser->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '他人の非公開の申請理由',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $applicationBefore = $application->fresh()->getAttributes();

        $this->actingAs($user);

        $response = $this->get('/application/' . $application->id);

        $response->assertForbidden();
        $response->assertDontSee('他人の非公開の申請理由');
        $response->assertDontSee($otherUser->name);

        $this->assertAuthenticatedAs($user);

        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getAttributes()
        );
    }

    /**
     * 存在しない申請IDでは404になる。
     */
    public function test_a_missing_application_returns_not_found(): void
    {
        $user = $this->createApplicationDetailUser();

        $this->actingAs($user);

        // このテストでは申請を作成していない。
        $this->assertDatabaseCount('applications', 0);

        $response = $this->get('/application/999999');

        $response->assertNotFound();
        $this->assertAuthenticatedAs($user);
    }

    /**
     * ログイン状態や権限によって申請詳細へのアクセスを拒否する。
     *
     * @dataProvider restrictedApplicationDetailDataProvider
     */
    public function test_restricted_users_cannot_view_application_detail(
        string $actorType,
        ?string $redirectRoute
    ): void {
        // 準備：申請の持ち主と、実在する申請。
        $owner = $this->createApplicationDetailUser();

        $attendance = $owner->attendanceRecords()->create([
            'date' => '2026-11-02',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);

        $application = $attendance->applications()->create([
            'user_id' => $owner->id,
            'new_date' => '2026-11-02',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => 'アクセスを制限する申請内容',
            'approval_status' => '承認待ち',
            'application_date' => now(),
        ]);

        $applicationBefore = $application->fresh()->getAttributes();

        $actor = null;

        if ($actorType === 'unverified') {
            // 本人でも、メール未認証なら開けない。
            $owner->email_verified_at = null;
            $owner->save();

            $actor = $owner;
        } elseif ($actorType === 'admin') {
            $actor = new User();
            $actor->name = '管理者申請詳細テストユーザー';
            $actor->email = 'admin-application-detail@example.com';
            $actor->password = Hash::make('password123');
            $actor->admin_status = true;
            $actor->email_verified_at = now();
            $actor->save();
        }

        // guestの場合は、ログイン状態を作らない。
        if ($actor !== null) {
            $this->actingAs($actor);
        }

        $response = $this->get(
            '/application/' . $application->id
        );

        if ($redirectRoute !== null) {
            $response->assertRedirect(route($redirectRoute));
        } else {
            $response->assertForbidden();
        }

        // 拒否されたレスポンスに、申請内容が含まれない。
        $response->assertDontSee('アクセスを制限する申請内容');

        // アクセスによって申請が変更されない。
        $this->assertSame(
            $applicationBefore,
            $application->fresh()->getAttributes()
        );

        if ($actor === null) {
            $this->assertGuest();
        } else {
            $this->assertAuthenticatedAs($actor);
        }
    }

    /**
     * 申請詳細へのアクセスを拒否する利用者。
     *
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function restrictedApplicationDetailDataProvider(): array
    {
        return [
            '未ログイン' => [
                'guest',
                'login',
            ],
            'メール未認証の本人' => [
                'unverified',
                'verification.notice',
            ],
            '管理者' => [
                'admin',
                null,
            ],
        ];
    }
}