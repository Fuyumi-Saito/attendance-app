<?php

use App\Http\Controllers\Api\V1\AttendanceRecordController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::prefix('v1')->name('api.v1.')->group(function () {
    // 読み取り系は認証不要。
    Route::get('/attendance-records', [
        AttendanceRecordController::class,
        'index',
    ])->name('attendance-records.index');

    Route::get('/attendance-records/{attendanceRecord}', [
        AttendanceRecordController::class,
        'show',
    ])
        ->whereNumber('attendanceRecord')
        ->name('attendance-records.show');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/attendance-records', [
            AttendanceRecordController::class,
            'store',
        ])->name('attendance-records.store');

        Route::match(
            ['put', 'patch'],
            '/attendance-records/{attendanceRecord}',
            [AttendanceRecordController::class, 'update']
        )
            ->whereNumber('attendanceRecord')
            ->name('attendance-records.update');

        Route::delete('/attendance-records/{attendanceRecord}', [
            AttendanceRecordController::class,
            'destroy',
        ])
            ->whereNumber('attendanceRecord')
            ->name('attendance-records.destroy');
    });
});
