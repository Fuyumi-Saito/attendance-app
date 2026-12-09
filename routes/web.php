<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AttendanceRecordController;
use App\Http\Controllers\Admin\LoginController;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController
as FortifyAuthenticatedSessionController;
use App\Http\Controllers\Admin\AttendanceRecordController
as AdminAttendanceRecordController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\ApplicationController as AdminApplicationController;
use App\Http\Controllers\AttendanceReportController;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

Route::get('/attendance', [AttendanceRecordController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('attendance.index');

Route::get('/admin/login', [LoginController::class, 'create'])
    ->middleware('guest:web')
    ->name('admin.login');

Route::post('/admin/login', [
    FortifyAuthenticatedSessionController::class,
    'store',
])
    ->middleware(['guest:web', 'throttle:login'])
    ->name('admin.login.store');

Route::get('/admin/attendance/list', [
    AdminAttendanceRecordController::class,
    'index',
])
    ->middleware('admin')
    ->name('admin.attendance.index');

Route::get('/admin/attendance/staff/{id}', [
    AdminAttendanceRecordController::class,
    'staff',
])
    ->whereNumber('id')
    ->middleware('admin')
    ->name('admin.attendance.staff');

Route::get('/admin/staff/list', [
    StaffController::class,
    'index',
])
    ->middleware('admin')
    ->name('admin.staff.index');

Route::post('/admin/logout', [
    FortifyAuthenticatedSessionController::class,
    'destroy',
])
    ->middleware('admin')
    ->name('admin.logout');

Route::get('/admin/attendance/{id}', [
    AdminAttendanceRecordController::class,
    'show',
])
    ->whereNumber('id')
    ->middleware('admin')
    ->name('admin.attendance.show');

Route::post('/admin/attendance/{id}', [
    AdminAttendanceRecordController::class,
    'update',
])
    ->whereNumber('id')
    ->middleware('admin')
    ->name('admin.attendance.update');

Route::post('/admin/attendance/export', [
    AdminAttendanceRecordController::class,
    'export',
])
    ->middleware('admin')
    ->name('admin.attendance.export');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/attendance/report', [
        AttendanceReportController::class,
        'index',
    ])->name('attendance.report');

    Route::get('/attendance', [
        AttendanceRecordController::class,
        'index',
    ])->name('attendance.index');

    Route::post('/attendance', [
        AttendanceRecordController::class,
        'store',
    ])->name('attendance.store');

    Route::get('/attendance/list', [
        AttendanceRecordController::class,
        'list',
    ])->name('attendance.list');

    Route::get('/attendance/{id}', [
        AttendanceRecordController::class,
        'show',
    ])
        ->whereNumber('id')
        ->name('attendance.show');

    Route::post('/attendance/{id}', [
        AttendanceRecordController::class,
        'submitApplication',
    ])
        ->whereNumber('id')
        ->name('attendance.application.store');

    Route::get('/application/{id}', [
        ApplicationController::class,
        'show',
    ])
        ->whereNumber('id')
        ->name('application.show');
});

Route::get('/stamp_correction_request/list', [
    ApplicationController::class,
    'index',
])
    ->middleware('auth')
    ->name('application.index');

Route::get('/stamp_correction_request/approve/{id}', [
    AdminApplicationController::class,
    'show',
])
    ->middleware('admin')
    ->whereNumber('id')
    ->name('admin.application.show');

Route::post('/stamp_correction_request/approve/{id}', [
    AdminApplicationController::class,
    'approve',
])
    ->middleware('admin')
    ->whereNumber('id')
    ->name('admin.application.approve');