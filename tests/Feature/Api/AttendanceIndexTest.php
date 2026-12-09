<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_can_view_paginated_attendance_records(): void
    {
        // 準備：勤怠の持ち主を作る。リクエスト時にはログインしない。
        $owner = new User();
        $owner->name = '一覧確認用ユーザー';
        $owner->email = 'index-owner@example.com';
        $owner->password = Hash::make('password');
        $owner->admin_status = false;
        $owner->email_verified_at = now();
        $owner->save();

        // 古い日から登録し、APIが新しい日から返すことを確認する。
        foreach (['2026-11-10', '2026-11-11', '2026-11-12'] as $date) {
            $owner->attendanceRecords()->create([
                'date' => $date,
                'clock_in' => '09:00:00',
                'clock_out' => '18:00:00',
            ]);
        }

        $url = route('api.v1.attendance-records.index');

        // 操作：1ページ目を取得する。ページ番号は省略する。
        $firstPage = $this->getJson($url . '?per_page=2');

        $firstPage->assertOk();
        $firstPage->assertJsonCount(2, 'data');
        $firstPage->assertJsonPath('data.0.date', '2026-11-12');
        $firstPage->assertJsonPath('data.1.date', '2026-11-11');
        $firstPage->assertJsonPath('meta.current_page', 1);
        $firstPage->assertJsonPath('meta.last_page', 2);
        $firstPage->assertJsonPath('meta.per_page', 2);
        $firstPage->assertJsonPath('meta.total', 3);

        // 操作：2ページ目を取得する。
        $secondPage = $this->getJson($url . '?per_page=2&page=2');

        $secondPage->assertOk();
        $secondPage->assertJsonCount(1, 'data');
        $secondPage->assertJsonPath('data.0.date', '2026-11-10');
        $secondPage->assertJsonPath('meta.current_page', 2);
        $secondPage->assertJsonPath('meta.total', 3);
        $secondPage->assertJsonPath('links.next', null);
    }

    /**
     * ユーザーID・日付・年月で勤怠一覧を絞り込める。
     */
    public function test_attendance_records_can_be_filtered(): void
    {
        $userA = $this->createIndexUser('a@example.com');
        $userB = $this->createIndexUser('b@example.com');

        // Aさんには11月と12月、Bさんには11月の勤怠を作る。
        $aNovember10 = $this->createIndexAttendance($userA, '2026-11-10');
        $aNovember11 = $this->createIndexAttendance($userA, '2026-11-11');
        $aDecember = $this->createIndexAttendance($userA, '2026-12-01');
        $bNovember10 = $this->createIndexAttendance($userB, '2026-11-10');

        $cases = [
            'ユーザーIDのみ' => [
                ['user_id' => $userA->id],
                [$aDecember->id, $aNovember11->id, $aNovember10->id],
            ],
            '日付のみ' => [
                ['date' => '2026-11-10'],
                [$bNovember10->id, $aNovember10->id],
            ],
            '年月のみ' => [
                ['month' => '2026-11'],
                [$aNovember11->id, $bNovember10->id, $aNovember10->id],
            ],
            'ユーザーID・日付・年月の組み合わせ' => [
                [
                    'user_id' => $userA->id,
                    'date' => '2026-11-10',
                    'month' => '2026-11',
                ],
                [$aNovember10->id],
            ],
            '日付と年月が一致しない' => [
                ['date' => '2026-11-10', 'month' => '2026-12'],
                [],
            ],
        ];

        foreach ($cases as $label => [$query, $expectedIds]) {
            $response = $this->getJson(
                route('api.v1.attendance-records.index', $query)
            );

            $response->assertOk();
            $response->assertJsonPath('meta.total', count($expectedIds));

            $this->assertSame(
                $expectedIds,
                array_column($response->json('data'), 'id'),
                $label
            );
        }
    }

    private function createIndexUser(string $email): User
    {
        $user = new User();
        $user->name = '一覧検索用ユーザー';
        $user->email = $email;
        $user->password = Hash::make('password');
        $user->admin_status = false;
        $user->save();

        return $user;
    }

    private function createIndexAttendance(
        User $user,
        string $date
    ): \App\Models\AttendanceRecord {
        return $user->attendanceRecords()->create([
            'date' => $date,
            'clock_in' => '09:00:00',
            'clock_out' => '18:00:00',
        ]);
    }

    /**
     * 不正な検索条件は422で拒否する。
     *
     * @dataProvider invalidIndexQueryProvider
     */
    public function test_invalid_index_queries_are_rejected(
        array $query,
        string $field,
        string $message
    ): void {
        $response = $this->getJson(
            route('api.v1.attendance-records.index', $query)
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors([$field]);
        $response->assertJsonPath('errors.' . $field . '.0', $message);
    }

    public static function invalidIndexQueryProvider(): array
    {
        return [
            'ユーザーIDが整数ではない' => [
                ['user_id' => 'abc'],
                'user_id',
                'ユーザーIDは整数で指定してください。',
            ],
            '存在しない日付' => [
                ['date' => '2026-02-30'],
                'date',
                '日付は YYYY-MM-DD 形式で指定してください。',
            ],
            '存在しない月' => [
                ['month' => '2026-13'],
                'month',
                '年月は YYYY-MM 形式で指定してください。',
            ],
            'ページ番号が0' => [
                ['page' => 0],
                'page',
                'ページ番号は1以上で指定してください。',
            ],
            '表示件数が上限を超える' => [
                ['per_page' => 101],
                'per_page',
                '表示件数は100以下で指定してください。',
            ],
        ];
    }
}
