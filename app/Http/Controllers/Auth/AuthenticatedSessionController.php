<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\AccountSwitcherService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function redirectHome(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user) {
            return redirect()->route($user->homeRouteName());
        }

        return redirect()->route('login');
    }

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request, AccountSwitcherService $switcher): RedirectResponse
    {
        $request->authenticate();

        $remember = $request->boolean('remember');

        $request->session()->regenerate();
        $switcher->setDeviceRemembered($request, $remember);

        // Login baru di /login wajib membersihkan sisa cookie multi-akun perangkat sebelumnya
        // agar pengguna pada browser bersama tidak mewarisi sesi akun lama.
        $switcher->forgetAll();
        if (!$remember) {
            $switcher->forgetRecallerCookie();
        }

        $user       = $request->user();
        $defaultUrl = route($user->homeRouteName(), absolute: false);

        if (!$user->isPpic()) {
            $intended = (string) $request->session()->get('url.intended', '');
            if ($intended !== '') {
                $path = (string) parse_url($intended, PHP_URL_PATH);
                $host = parse_url($intended, PHP_URL_HOST);

                $sameHost   = empty($host) || strcasecmp($host, $request->getHost()) === 0;
                $isItemCard = preg_match('#^/item-card(?:/\d+|/scan)?/?$#', $path) === 1;

                if ($sameHost && $isItemCard) {
                    return redirect()->intended($defaultUrl);
                }
            }

            $request->session()->forget('url.intended');

            return redirect($defaultUrl);
        }

        return redirect()->intended($defaultUrl);
    }

    public function destroy(Request $request, AccountSwitcherService $switcher): RedirectResponse
    {
        $scope       = strtolower(trim((string) $request->input('scope', 'single')));
        $currentUser = $request->user();
        $remember    = $switcher->isDeviceRemembered($request);

        if ($scope !== 'all' && $currentUser) {
            $remaining = $switcher->removeAccount($request, (int) $currentUser->id, $remember);

            /** @var User|null $nextUser */
            $nextUser = $remaining->first();
            if ($nextUser) {
                Auth::login($nextUser, $remember);
                if (!$remember) {
                    $switcher->forgetRecallerCookie();
                }

                $request->session()->regenerate();
                $switcher->setDeviceRemembered($request, $remember);
                $request->session()->forget('url.intended');

                return redirect()
                    ->route($nextUser->homeRouteName())
                    ->with('success', "Keluar dari akun {$currentUser->name}. Akun aktif sekarang: {$nextUser->name} ({$nextUser->role_label}).");
            }
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        // Panggil setelah logout() agar tidak dibatalkan oleh unqueue() internal SessionGuard
        $switcher->forgetAll();
        $switcher->forgetRecallerCookie();

        return redirect()->route('login');
    }
}