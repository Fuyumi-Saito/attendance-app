<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ProposalBreak;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use App\Models\AttendanceRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class ApplicationController extends Controller
{
    /**
     * 一般ユーザーの申請内容を管理者向けに表示する。
     */
    public function show(int $id): View
    {
        $application = Application::with(['user', 'proposalBreaks'])
            ->whereHas('user', function (Builder $query): void {
                $query->where('admin_status', false);
            })
            ->findOrFail($id);

        $formattedBreaks = $application->proposalBreaks
            ->sortBy('break_in')
            ->values()
            ->map(function (ProposalBreak $break): array {
                return [
                    'break_in' => substr($break->break_in, 0, 5),
                    'break_out' => substr($break->break_out, 0, 5),
                ];
            })
            ->all();

        $formattedApplication = [
            'id' => $application->id,
            'year' => $application->new_date->format('Y年'),
            'date' => $application->new_date->format('n月j日'),
            'clock_in' => substr($application->new_clock_in, 0, 5),
            'clock_out' => substr($application->new_clock_out, 0, 5),
            'breaks' => $formattedBreaks,
            'comment' => $application->comment,
            'approval_status' => $application->approval_status,
        ];

        return view('admin.admin-application-detail', [
            'user' => $application->user,
            'application' => $formattedApplication,
        ]);
    }

    /**
     * 承認待ちの申請内容を勤怠・休憩に反映する。
     */
    public function approve(int $id): RedirectResponse
    {
        // 最初に、ロックする勤怠のIDを確認する。
        $target = Application::query()
            ->whereHas('user', function (Builder $query): void {
                $query->where('admin_status', false);
            })
            ->findOrFail($id);

        DB::transaction(function () use ($id, $target): void {
            // 他の修正処理と順番をそろえ、勤怠を先にロックする。
            $attendance = AttendanceRecord::query()
                ->whereHas('user', function (Builder $query): void {
                    $query->where('admin_status', false);
                })
                ->whereKey($target->attendance_record_id)
                ->lockForUpdate()
                ->firstOrFail();

            // ロック後に、申請の最新の状態を取得する。
            $application = Application::query()
                ->where('attendance_record_id', $attendance->id)
                ->where('user_id', $attendance->user_id)
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            // 承認済みなら、勤怠を再更新しない。
            if ($application->approval_status === '承認済み') {
                return;
            }

            // 承認待ち以外の状態は処理しない。
            abort_unless(
                $application->approval_status === '承認待ち',
                409,
                '承認待ちの申請のみ承認できます'
            );

            $proposalBreaks = $application->proposalBreaks()
                ->orderBy('break_in')
                ->get();

            // 画面から送信された値ではなく、保存済みの申請を反映する。
            $attendance->update([
                'date' => $application->new_date->format('Y-m-d'),
                'clock_in' => $application->new_clock_in,
                'clock_out' => $application->new_clock_out,
                'comment' => $application->comment,
            ]);

            $replacementBreaks = $proposalBreaks
                ->map(function (ProposalBreak $break): array {
                    return [
                        'break_in' => $break->break_in,
                        'break_out' => $break->break_out,
                    ];
                })
                ->all();

            // 元の休憩を、申請された休憩に置き換える。
            $attendance->breaks()->delete();

            if ($replacementBreaks !== []) {
                $attendance->breaks()->createMany($replacementBreaks);
            }

            // 申請と申請された休憩は、履歴として残す。
            $application->update([
                'approval_status' => '承認済み',
            ]);
        });

        return redirect()->route('admin.application.show', [
            'id' => $id,
        ]);
    }
}
