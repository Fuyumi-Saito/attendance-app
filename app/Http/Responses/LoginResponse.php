<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

class LoginResponse implements LoginResponseContract
{
    /**
     * ログイン成功後の応答を返す。
     *
     * @param \Illuminate\Http\Request $request
     * @return JsonResponse|RedirectResponse
     */
    /**
     * ユーザー区分とメール認証状態に応じて遷移する。
     *
     * @param \Illuminate\Http\Request $request
     * @return JsonResponse|RedirectResponse
     */
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['two_factor' => false]);
        }

        $user = $request->user();

        if ($user->admin_status) {
            return redirect('/admin/attendance/list');
        }

        if (!$user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        return redirect()->route('attendance.index');
    }
}