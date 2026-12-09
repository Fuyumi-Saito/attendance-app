<?php

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;

class LogoutResponse implements LogoutResponseContract
{
    /**
     * ログアウトの入口に応じた画面へ戻す。
     *
     * @param \Illuminate\Http\Request $request
     * @return RedirectResponse|Response
     */
    public function toResponse($request): RedirectResponse|Response
    {
        if ($request->wantsJson()) {
            return response()->noContent();
        }

        if ($request->routeIs('admin.logout')) {
            return redirect()->route('admin.login');
        }

        return redirect()->route('login');
    }
}