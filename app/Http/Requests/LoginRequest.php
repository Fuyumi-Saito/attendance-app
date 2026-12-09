<?php

namespace App\Http\Requests;

use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;

class LoginRequest extends FortifyLoginRequest
{
    /**
     * 入力エラー時の戻り先ルート。
     *
     * @var string
     */
    /**
     * ログインの入口に応じて入力エラーの戻り先を決める。
     */
    protected function getRedirectUrl(): string
    {
        return route(
            $this->routeIs('admin.login.store')
            ? 'admin.login'
            : 'login'
        );
    }
    public function authorize(): bool
    {
        return true;
    }

    /**
     * ログインの入力ルール。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => [
                'bail',
                'required',
                'string',
                'email',
            ],
            'password' => [
                'bail',
                'required',
                'string',
            ],
        ];
    }

    /**
     * 入力エラーの日本語メッセージ。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールアドレスを入力してください',
            'email.string' => 'メールアドレスはメール形式で入力してください',
            'email.email' => 'メールアドレスはメール形式で入力してください',

            'password.required' => 'パスワードを入力してください',
            'password.string' => 'パスワードは文字列で入力してください',
        ];
    }
}
