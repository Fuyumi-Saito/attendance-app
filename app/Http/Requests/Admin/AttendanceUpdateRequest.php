<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\AttendanceApplicationRequest;

class AttendanceUpdateRequest extends AttendanceApplicationRequest
{
    /**
     * 管理者のみ入力チェックを許可する。
     */
    public function authorize(): bool
    {
        return $this->user() !== null
            && $this->user()->admin_status;
    }

    /**
     * 入力エラー時は、管理者用の対象勤怠詳細へ戻す。
     */
    protected function getRedirectUrl(): string
    {
        return route('admin.attendance.show', [
            'id' => $this->route('id'),
        ]);
    }
}
