<?php

namespace App\Providers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Carbon::setLocale((string) config('app.locale', 'id'));

        View::composer('layouts.navigation', function ($view) {
            $user  = Auth::user();
            $count = 0;

            if ($user && $user->isPpic()) {
                $count = $this->app->runningUnitTests()
                    ? User::where('status', User::STATUS_PENDING)->count()
                    : (int) Cache::remember(
                        User::PENDING_COUNT_CACHE_KEY,
                        30,
                        fn () => User::where('status', User::STATUS_PENDING)->count()
                    );
            }

            $view->with('pendingUserBadge', $count);
        });

        // Paksa HTTPS penuh bila APP_URL sudah memakai https:// (berlaku untuk HTTP, CLI, & link email)
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');

            return;
        }

        // Untuk uji coba tunnel lokal (Cloudflare/Ngrok) saat APP_URL masih http://,
        // hanya terima header X-Forwarded-Proto bila koneksi masuk dari reverse proxy lokal (127.0.0.1 / ::1)
        if (!$this->app->runningInConsole()) {
            $remoteAddr          = (string) request()->server('REMOTE_ADDR', '');
            $isTrustedLocalProxy = in_array($remoteAddr, ['127.0.0.1', '::1'], true);
            $forwardedHttps      = strtolower((string) request()->header('X-Forwarded-Proto')) === 'https';

            if (request()->isSecure() || ($isTrustedLocalProxy && $forwardedHttps)) {
                URL::forceScheme('https');
            }
        }
    }
}