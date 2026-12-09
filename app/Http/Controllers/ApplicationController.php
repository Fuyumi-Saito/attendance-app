<?php

namespace App\Http\Controllers;

use App\Models\Application;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use App\Models\ProposalBreak;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;

class ApplicationController extends Controller
{
    /**
     * ログイン中のユーザーの権限に応じて申請一覧を表示する。
     */
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        // 一般ユーザーにはメール認証を求める。
        if (!$user->admin_status && !$user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        if ($user->admin_status) {
            // 管理者には、一般ユーザー全員の申請を表示する。
            $applications = Application::with('user')
                ->whereHas('user', function (Builder $query): void {
                    $query->where('admin_status', false);
                })
                ->orderByDesc('application_date')
                ->orderByDesc('id')
                ->get();

            $viewName = 'admin.admin-application-list';
        } else {
            // 一般ユーザーには、本人の申請だけを表示する。
            $applications = $user->applications()
                ->orderByDesc('application_date')
                ->orderByDesc('id')
                ->get();

            $viewName = 'user.user-application-list';
        }

        $formattedApplications = $applications
            ->map(function (Application $application) use ($user): array {
                return [
                    'id' => $application->id,
                    'name' => $user->admin_status
                        ? $application->user->name
                        : $user->name,
                    'approval_status' => $application->approval_status,
                    'date' => $application->new_date->format('Y/m/d'),
                    'comment' => $application->comment,
                    'application_date' => $application->application_date
                        ->copy()
                        ->setTimezone('Asia/Tokyo')
                        ->format('Y/m/d'),
                ];
            })
            ->all();

        return view($viewName, [
            'user' => $user,
            'formattedApplications' => $formattedApplications,
        ]);
    }
    /**
     * 本人の申請に保存された内容を閲覧専用で表示する。
     */
    public function show(Request $request, int $id): View
    {
        $user = $request->user();

        abort_if($user->admin_status, 403);

        $application = Application::with('proposalBreaks')
            ->findOrFail($id);

        // 他人の申請は表示しない。
        abort_unless($application->user_id === $user->id, 403);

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

        $data = [
            'id' => $application->id,
            'year' => $application->new_date->format('Y年'),
            'date' => $application->new_date->format('n月j日'),
            'clock_in' => substr($application->new_clock_in, 0, 5),
            'clock_out' => substr($application->new_clock_out, 0, 5),
            'breaks' => $formattedBreaks,
            'comment' => $application->comment,
            'approval_status' => $application->approval_status,
        ];

        return view('user.user-application-detail', [
            'user' => $user,
            'data' => $data,
        ]);
    }
}
