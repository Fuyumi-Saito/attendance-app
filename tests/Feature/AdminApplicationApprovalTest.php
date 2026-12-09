<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminApplicationApprovalTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 承認すると申請内容を勤怠・休憩に反映する。
     */
    public function test_an_admin_can_approve_an_application(): void
    {
        $admin = $this->createApprovalUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createApprovalUser(
            '申請者',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠の備考',
        ]);

        $originalBreak = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '承認する申請の備考',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        $proposalBreak1 = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $proposalBreak2 = $application->proposalBreaks()->create([
            'break_in' => '15:00:00',
            'break_out' => '15:15:00',
        ]);

        // 更新対象ではない、別の日の勤怠も用意する。
        $otherAttendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-09',
            'clock_in' => '08:00:00',
            'clock_out' => '17:00:00',
            'comment' => '変更しない別日の勤怠',
        ]);

        $otherBreak = $otherAttendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        // 比較用の値は、DBから読み直して取得する。
        $otherAttendanceBefore = $otherAttendance->fresh()->getRawOriginal();
        $otherBreakBefore = $otherBreak->fresh()->getRawOriginal();
        $proposalBreak1Before = $proposalBreak1->fresh()->getRawOriginal();
        $proposalBreak2Before = $proposalBreak2->fresh()->getRawOriginal();
        $applicationBefore = $application->fresh()->getRawOriginal();

        $response = $this->actingAs($admin)
            ->post(route('admin.application.approve', [
                'id' => $application->id,
            ]));

        $response->assertRedirect(route('admin.application.show', [
            'id' => $application->id,
        ]));

        $response->assertSessionHasNoErrors();

        // 対象の勤怠に、申請内容が反映されている。
        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => '承認する申請の備考',
        ]);

        // 元の休憩は削除されている。
        $this->assertDatabaseMissing('breaks', [
            'id' => $originalBreak->id,
        ]);

        // 申請された2件の休憩に置き換わっている。
        $actualBreaks = $attendance->breaks()
            ->orderBy('break_in')
            ->get()
            ->map(function ($break): array {
                return [
                    'break_in' => $break->break_in,
                    'break_out' => $break->break_out,
                ];
            })
            ->all();

        $this->assertSame([
            [
                'break_in' => '12:30:00',
                'break_out' => '13:30:00',
            ],
            [
                'break_in' => '15:00:00',
                'break_out' => '15:15:00',
            ],
        ], $actualBreaks);

        // 別日の休憩1件と、承認で作成した休憩2件。
        $this->assertDatabaseCount('breaks', 3);

        $approved = $application->fresh();

        $this->assertSame(
            '承認済み',
            $approved->approval_status
        );

        // 状態と更新日時以外の申請内容は変更しない。
        $this->assertSame(
            \Illuminate\Support\Arr::except(
                $applicationBefore,
                ['approval_status', 'updated_at']
            ),
            \Illuminate\Support\Arr::except(
                $approved->getRawOriginal(),
                ['approval_status', 'updated_at']
            )
        );

        // 申請された休憩も履歴として残す。
        $this->assertSame(
            $proposalBreak1Before,
            $proposalBreak1->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $proposalBreak2Before,
            $proposalBreak2->fresh()->getRawOriginal()
        );

        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 2);

        // 別日の勤怠・休憩には影響しない。
        $this->assertSame(
            $otherAttendanceBefore,
            $otherAttendance->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $otherBreakBefore,
            $otherBreak->fresh()->getRawOriginal()
        );

        // 勤怠を追加するのではなく、既存の勤怠を更新する。
        $this->assertDatabaseCount('attendance_records', 2);
    }

    /**
     * 休憩なしの申請を承認すると、元の休憩をすべて削除する。
     */
    public function test_approving_an_application_without_breaks_removes_existing_breaks(): void
    {
        $admin = $this->createApprovalUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createApprovalUser(
            '申請者',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠',
        ]);

        $originalBreak1 = $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $originalBreak2 = $attendance->breaks()->create([
            'break_in' => '15:00:00',
            'break_out' => '15:15:00',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '休憩なしに修正',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        // 申請された休憩は作成しない。
        $response = $this->actingAs($admin)
            ->post(route('admin.application.approve', [
                'id' => $application->id,
            ]));

        $response->assertRedirect(route('admin.application.show', [
            'id' => $application->id,
        ]));

        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => '休憩なしに修正',
        ]);

        $this->assertDatabaseMissing('breaks', [
            'id' => $originalBreak1->id,
        ]);

        $this->assertDatabaseMissing('breaks', [
            'id' => $originalBreak2->id,
        ]);

        $this->assertSame(0, $attendance->breaks()->count());

        $this->assertSame(
            '承認済み',
            $application->fresh()->approval_status
        );

        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 承認済み申請を再送しても、承認後の直接修正を上書きしない。
     */
    public function test_resubmitting_an_approved_application_does_not_overwrite_later_changes(): void
    {
        $admin = $this->createApprovalUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user = $this->createApprovalUser(
            '申請者',
            'user@example.com'
        );

        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '元の勤怠',
        ]);

        $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => '最初に承認する内容',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        $proposalBreak = $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        $this->actingAs($admin);

        // 1回目の承認。
        $firstResponse = $this->post(
            route('admin.application.approve', [
                'id' => $application->id,
            ])
        );

        $firstResponse->assertRedirect(route('admin.application.show', [
            'id' => $application->id,
        ]));

        $this->assertSame(
            '承認済み',
            $application->fresh()->approval_status
        );

        // 承認後に管理者が直接修正する。
        $updateResponse = $this->post(
            route('admin.attendance.update', [
                'id' => $attendance->id,
            ]),
            [
                'new_clock_in' => '10:00',
                'new_clock_out' => '19:00',
                'new_break_in' => ['13:00'],
                'new_break_out' => ['14:00'],
                'comment' => '承認後に直接修正した内容',
            ]
        );

        $updateResponse->assertRedirect(route('admin.attendance.show', [
            'id' => $attendance->id,
        ]));

        $updateResponse->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'clock_in' => '10:00:00',
            'clock_out' => '19:00:00',
            'comment' => '承認後に直接修正した内容',
        ]);

        // 再送信前の状態をDBから取得する。
        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $applicationBefore = $application->fresh()->getRawOriginal();
        $proposalBreakBefore = $proposalBreak->fresh()->getRawOriginal();

        $breaksBefore = $attendance->breaks()
            ->orderBy('id')
            ->get()
            ->map(fn($break): array => $break->getRawOriginal())
            ->all();

        // 時間を進め、updated_at の不要な更新も検出できるようにする。
        $this->travel(1)->minutes();

        try {
            // 古い申請の承認リクエストを、もう一度送信する。
            $secondResponse = $this->post(
                route('admin.application.approve', [
                    'id' => $application->id,
                ])
            );

            $secondResponse->assertRedirect(
                route('admin.application.show', [
                    'id' => $application->id,
                ])
            );

            $secondResponse->assertSessionHasNoErrors();

            // 直接修正後の内容・更新日時が、そのまま維持される。
            $this->assertSame(
                $attendanceBefore,
                $attendance->fresh()->getRawOriginal()
            );

            $this->assertSame(
                $applicationBefore,
                $application->fresh()->getRawOriginal()
            );

            $this->assertSame(
                $proposalBreakBefore,
                $proposalBreak->fresh()->getRawOriginal()
            );

            // 休憩の内容だけでなく、IDも変わっていない。
            $breaksAfter = $attendance->breaks()
                ->orderBy('id')
                ->get()
                ->map(fn($break): array => $break->getRawOriginal())
                ->all();

            $this->assertSame($breaksBefore, $breaksAfter);

            $this->assertDatabaseCount('attendance_records', 1);
            $this->assertDatabaseCount('breaks', 1);
            $this->assertDatabaseCount('applications', 1);
            $this->assertDatabaseCount('proposal_breaks', 1);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * 未ログインでは承認できず、保存済みデータも変わらない。
     */
    public function test_a_guest_cannot_approve_an_application(): void
    {
        $user = $this->createApprovalUser(
            '申請者',
            'user@example.com'
        );

        $application = $this->createAccessApprovalApplication($user);
        $before = $this->approvalDataSnapshot($application);

        $response = $this->post(route('admin.application.approve', [
            'id' => $application->id,
        ]));

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();

        $this->assertSame(
            $before,
            $this->approvalDataSnapshot($application)
        );
    }

    /**
     * 一般ユーザーは、自分の申請でも承認できない。
     */
    public function test_a_regular_user_cannot_approve_an_application(): void
    {
        $user = $this->createApprovalUser(
            '申請者',
            'user@example.com'
        );

        $application = $this->createAccessApprovalApplication($user);
        $before = $this->approvalDataSnapshot($application);

        $response = $this->actingAs($user)
            ->post(route('admin.application.approve', [
                'id' => $application->id,
            ]));

        $response->assertForbidden();

        $this->assertSame(
            $before,
            $this->approvalDataSnapshot($application)
        );
    }

    /**
     * 存在しない申請の承認は404を返す。
     */
    public function test_approving_a_missing_application_returns_not_found(): void
    {
        $admin = $this->createApprovalUser(
            '管理者',
            'admin@example.com',
            true
        );

        $response = $this->actingAs($admin)
            ->post(route('admin.application.approve', [
                'id' => 999999,
            ]));

        $response->assertNotFound();

        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('breaks', 0);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('proposal_breaks', 0);
    }

    /**
     * 管理者の申請は承認対象にしない。
     */
    public function test_an_admins_application_cannot_be_approved(): void
    {
        $admin = $this->createApprovalUser(
            '管理者',
            'admin@example.com',
            true
        );

        $application = $this->createAccessApprovalApplication($admin);
        $before = $this->approvalDataSnapshot($application);

        $response = $this->actingAs($admin)
            ->post(route('admin.application.approve', [
                'id' => $application->id,
            ]));

        $response->assertNotFound();

        $this->assertSame(
            $before,
            $this->approvalDataSnapshot($application)
        );
    }

    /**
     * 送信されたID・時刻・備考ではなく、保存済み申請を反映する。
     */
    public function test_submitted_values_cannot_change_the_approval_target_or_contents(): void
    {
        $admin = $this->createApprovalUser(
            '管理者',
            'admin@example.com',
            true
        );

        $user1 = $this->createApprovalUser(
            '一人目の申請者',
            'user1@example.com'
        );

        $user2 = $this->createApprovalUser(
            '二人目の申請者',
            'user2@example.com'
        );

        $application = $this->createAccessApprovalApplication($user1);
        $otherApplication = $this->createAccessApprovalApplication($user2);

        $attendance = AttendanceRecord::findOrFail(
            $application->attendance_record_id
        );

        $originalBreakId = $attendance->breaks()->sole()->id;

        $applicationBefore = $application->fresh()->getRawOriginal();

        $proposalBreaksBefore = $application->proposalBreaks()
            ->orderBy('id')
            ->get()
            ->map(fn($break): array => $break->getRawOriginal())
            ->all();

        $otherBefore = $this->approvalDataSnapshot($otherApplication);

        // URLは一人目の申請を指定する。
        // 本文には、別のIDや申請と異なる値を送信する。
        $response = $this->actingAs($admin)
            ->post(
                route('admin.application.approve', [
                    'id' => $application->id,
                ]),
                [
                    'id' => $otherApplication->id,
                    'application_id' => $otherApplication->id,
                    'attendance_record_id' => $otherApplication->attendance_record_id,
                    'user_id' => $user2->id,
                    'date' => '2000-01-01',
                    'new_date' => '2000-01-01',
                    'new_clock_in' => '01:00',
                    'new_clock_out' => '23:00',
                    'new_break_in' => ['02:00'],
                    'new_break_out' => ['03:00'],
                    'comment' => '送信データで上書きしようとした備考',
                    'approval_status' => '承認待ち',
                    'application_date' => '2000-01-01 00:00:00',
                ]
            );

        $response->assertRedirect(route('admin.application.show', [
            'id' => $application->id,
        ]));

        $response->assertSessionHasNoErrors();

        // 本文で指定した値ではなく、一人目の保存済み申請を反映する。
        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'user_id' => $user1->id,
            'date' => '2026-11-10',
            'clock_in' => '09:30:00',
            'clock_out' => '18:30:00',
            'comment' => 'アクセス制限確認用の申請',
        ]);

        $actualBreaks = $attendance->breaks()
            ->orderBy('break_in')
            ->get()
            ->map(fn($break): array => [
                'break_in' => $break->break_in,
                'break_out' => $break->break_out,
            ])
            ->all();

        $this->assertSame([
            [
                'break_in' => '12:30:00',
                'break_out' => '13:30:00',
            ],
        ], $actualBreaks);

        $this->assertDatabaseMissing('breaks', [
            'id' => $originalBreakId,
        ]);

        $approved = $application->fresh();

        $this->assertSame('承認済み', $approved->approval_status);

        // 申請の状態・更新日時以外は変更されない。
        $this->assertSame(
            \Illuminate\Support\Arr::except(
                $applicationBefore,
                ['approval_status', 'updated_at']
            ),
            \Illuminate\Support\Arr::except(
                $approved->getRawOriginal(),
                ['approval_status', 'updated_at']
            )
        );

        $proposalBreaksAfter = $application->proposalBreaks()
            ->orderBy('id')
            ->get()
            ->map(fn($break): array => $break->getRawOriginal())
            ->all();

        $this->assertSame($proposalBreaksBefore, $proposalBreaksAfter);

        // 本文にIDを指定された二人目のデータには影響しない。
        $this->assertSame(
            $otherBefore,
            $this->approvalDataSnapshot($otherApplication)
        );

        $this->assertSame(
            '承認待ち',
            $otherApplication->fresh()->approval_status
        );

        $this->assertDatabaseCount('attendance_records', 2);
        $this->assertDatabaseCount('breaks', 2);
        $this->assertDatabaseCount('applications', 2);
        $this->assertDatabaseCount('proposal_breaks', 2);
    }

    /**
     * テスト用ユーザーを作成する。
     */
    private function createApprovalUser(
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
     * アクセス制限の確認に使う勤怠・申請・休憩を作成する。
     */
    private function createAccessApprovalApplication(User $user): Application
    {
        $attendance = AttendanceRecord::create([
            'user_id' => $user->id,
            'date' => '2026-11-10',
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
            'comment' => '変更してはいけない元の勤怠',
        ]);

        $attendance->breaks()->create([
            'break_in' => '12:00:00',
            'break_out' => '13:00:00',
        ]);

        $application = Application::create([
            'attendance_record_id' => $attendance->id,
            'user_id' => $user->id,
            'new_date' => '2026-11-10',
            'new_clock_in' => '09:30:00',
            'new_clock_out' => '18:30:00',
            'comment' => 'アクセス制限確認用の申請',
            'approval_status' => '承認待ち',
            'application_date' => '2026-11-11 01:00:00',
        ]);

        $application->proposalBreaks()->create([
            'break_in' => '12:30:00',
            'break_out' => '13:30:00',
        ]);

        return $application;
    }

    /**
     * 勤怠・休憩・申請の状態と件数を比較用に取得する。
     */
    private function approvalDataSnapshot(Application $application): array
    {
        $savedApplication = $application->fresh();

        $attendance = AttendanceRecord::findOrFail(
            $savedApplication->attendance_record_id
        );

        return [
            'attendance' => $attendance->getRawOriginal(),
            'breaks' => $attendance->breaks()
                ->orderBy('id')
                ->get()
                ->map(fn($break): array => $break->getRawOriginal())
                ->all(),
            'application' => $savedApplication->getRawOriginal(),
            'proposal_breaks' => $savedApplication->proposalBreaks()
                ->orderBy('id')
                ->get()
                ->map(fn($break): array => $break->getRawOriginal())
                ->all(),
            'counts' => [
                'attendance_records' => AttendanceRecord::count(),
                'breaks' => \App\Models\AttendanceBreak::count(),
                'applications' => Application::count(),
                'proposal_breaks' => \App\Models\ProposalBreak::count(),
            ],
        ];
    }
}
