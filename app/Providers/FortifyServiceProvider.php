<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Illuminate\Contracts\View\View;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * アプリケーションのサービスを登録する。
     */
    public function register(): void
    {
        $this->app->singleton(
            \Laravel\Fortify\Contracts\RegisterResponse::class,
            \App\Http\Responses\RegisterResponse::class
        );

        $this->app->bind(
            \Laravel\Fortify\Http\Requests\LoginRequest::class,
            \App\Http\Requests\LoginRequest::class
        );

        $this->app->singleton(
            \Laravel\Fortify\Contracts\LoginResponse::class,
            \App\Http\Responses\LoginResponse::class
        );

        $this->app->singleton(
            \Laravel\Fortify\Contracts\LogoutResponse::class,
            \App\Http\Responses\LogoutResponse::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);

        RateLimiter::for('login', function (Request $request): Limit {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())) . '|' . $request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        Fortify::registerView(function (): View {
            return view('user.register');
        });

        Fortify::loginView(function (): View {
            return view('user.user-login');
        });

        Fortify::verifyEmailView(function (): View {
            return view('auth.verify-email');
        });

        Fortify::authenticateUsing(function (Request $request): User {
            $isAdminLogin = $request->routeIs('admin.login.store');

            $user = User::where('email', $request->input('email'))
                ->where('admin_status', $isAdminLogin)
                ->first();

            if (
                $user === null
                || !Hash::check($request->input('password'), $user->password)
            ) {
                throw ValidationException::withMessages([
                    'email' => 'ログイン情報が登録されていません',
                ])->redirectTo(
                        route($isAdminLogin ? 'admin.login' : 'login')
                    );
            }

            return $user;
        });
    }
}
