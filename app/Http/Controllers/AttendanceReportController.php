<?php

namespace App\Http\Controllers;

use App\Services\AttendanceReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class AttendanceReportController extends Controller
{
    /**
     * 一般ユーザー本人の勤怠レポートを表示する。
     */
    public function index(
        Request $request,
        AttendanceReportService $reportService
    ): View {
        $user = $request->user();

        abort_if($user->admin_status, 403);

        $report = $reportService->build($user);

        return view('reports.index', [
            'user' => $user,
            'summary' => $report['summary'],
            'monthlyTrend' => $report['monthlyTrend'],
            'anomalies' => $report['anomalies'],
        ]);
    }
}
