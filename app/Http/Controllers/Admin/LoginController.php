<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class LoginController extends Controller
{
    /**
     * 管理者ログイン画面を表示する。
     */
    public function create(): View
    {
        return view('admin.admin-login');
    }
}
