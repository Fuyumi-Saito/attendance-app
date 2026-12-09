<?php

namespace App\Actions\Fortify;

use App\Http\Requests\RegisterRequest;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Illuminate\Validation\ValidationException;

class CreateNewUser implements CreatesNewUsers
{
    /**
     * 入力内容を検証し、一般ユーザーを登録する。
     *
     * @param array<string, mixed> $input
     * @return User
     */
    public function create(array $input): User
    {
        $request = new RegisterRequest();

        $validator = Validator::make(
            $input,
            $request->rules(),
            $request->messages()
        );

        if ($validator->fails()) {
            throw (new ValidationException($validator))
                ->redirectTo(route('register'));
        }

        $validated = $validator->validated();

        $user = new User();
        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->password = Hash::make($validated['password']);
        $user->admin_status = false;
        $user->save();

        return $user;
    }
}
