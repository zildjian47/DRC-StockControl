<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountSwitcherService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountSwitchController extends Controller
{
    /**
     * Tautkan akun tambahan ke perangkat ini setelah verifikasi username/email + password,
     * lalu langsung beralih ke akun tersebut.
     */
    public function store(Request $request, AccountSwitcherService $switcher): RedirectResponse
    {
        $rawLogin = trim((string) $request->input('login', $request->input('email', '')));
        $request->merge([
            'login'  => $rawLogin,
            '_modal' => 'add_account',
        ]);

        $validated = $request->validateWithBag('addAccount', [
            'login'    => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'login.required'    => 'Username atau email wajib diisi.',
            'password.required' => 'Password wajib diisi.',
        ]);

        $login       = Str::lower(trim($validated['login']));
        $throttleKey = 'account-add|' . Str::transliterate($login . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'login' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ])->errorBag('addAccount');
        }

        $isEmail = filter_var($login, FILTER_VALIDATE_EMAIL) !== false;

        if ($isEmail) {
            $matches = User::whereRaw('LOWER(email) = ?', [$login])->get();

            if ($matches->count() > 1) {
                RateLimiter::hit($throttleKey);

                throw ValidationException::withMessages([
                    'login' => 'Email ini terdaftar pada lebih dari satu akun. Gunakan Username akun yang dituju.',
                ])->errorBag('addAccount');
            }

            $target = $matches->first();
        } else {
            $target = User::whereRaw('LOWER(username) = ?', [$login])->first();
        }

        if (!$target || !Hash::check($validated['password'], (string) $target->password)) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ])->errorBag('addAccount');
        }

        if ($target->isPending()) {
            RateLimiter::clear($throttleKey);

            throw ValidationException::withMessages([
                'login' => 'Akun ini masih menunggu verifikasi dan persetujuan (ACC) dari PPIC.',
            ])->errorBag('addAccount');
        }

        if ($target->isInactive()) {
            RateLimiter::clear($throttleKey);

            throw ValidationException::withMessages([
                'login' => 'Akun ini telah dinonaktifkan oleh PPIC. Silakan hubungi PPIC.',
            ])->errorBag('addAccount');
        }

        $currentUser = $request->user();

        if ($currentUser && (int) $target->id === (int) $currentUser->id) {
            RateLimiter::clear($throttleKey);

            throw ValidationException::withMessages([
                'login' => 'Akun ini sedang aktif digunakan saat ini.',
            ])->errorBag('addAccount');
        }

        RateLimiter::clear($throttleKey);

        $remember = $switcher->isDeviceRemembered($request);

        // Simpan akun aktif saat ini + akun target ke cookie terenkripsi perangkat
        $usersToRemember = $currentUser ? [$currentUser, $target] : [$target];
        $switcher->rememberAccounts($request, $usersToRemember, $remember);

        Auth::login($target, $remember);
        if (!$remember) {
            $switcher->forgetRecallerCookie();
        }

        $request->session()->regenerate();
        $switcher->setDeviceRemembered($request, $remember);
        $request->session()->forget('url.intended');

        return redirect()
            ->route($target->homeRouteName())
            ->with('success', "Berhasil menautkan dan beralih ke akun {$target->name} ({$target->role_label}).");
    }

    /**
     * Beralih 1-klik ke akun lain yang sudah tertaut dan masih berstatus ACTIVE.
     */
    public function switchTo(Request $request, User $user, AccountSwitcherService $switcher): RedirectResponse
    {
        $currentUser = $request->user();

        if ($currentUser && (int) $currentUser->id === (int) $user->id) {
            return redirect()->route($user->homeRouteName());
        }

        $remember = $switcher->isDeviceRemembered($request);
        $target   = $switcher->findSwitchableTarget($request, (int) $user->id);

        if (!$target) {
            $switcher->removeAccount($request, (int) $user->id, $remember);

            return back()->with(
                'error',
                'Akun tujuan tidak dapat diakses karena sesi tautan berakhir, password berubah, atau akun dinonaktifkan. Silakan tautkan ulang akun tersebut.'
            );
        }

        // Segarkan tanda tangan cookie akun saat ini & target (termasuk bila password akun aktif baru saja diperbarui)
        $usersToRemember = $currentUser ? [$currentUser, $target] : [$target];
        $switcher->rememberAccounts($request, $usersToRemember, $remember);

        Auth::login($target, $remember);
        if (!$remember) {
            $switcher->forgetRecallerCookie();
        }

        $request->session()->regenerate();
        $switcher->setDeviceRemembered($request, $remember);
        $request->session()->forget('url.intended');

        return redirect()
            ->route($target->homeRouteName())
            ->with('success', "Beralih ke akun {$target->name} ({$target->role_label}).");
    }

    /**
     * Lepaskan akun tertaut lain dari perangkat ini tanpa keluar dari akun yang sedang aktif.
     */
    public function remove(Request $request, User $user, AccountSwitcherService $switcher): RedirectResponse
    {
        $currentUser = $request->user();

        if ($currentUser && (int) $currentUser->id === (int) $user->id) {
            return back()->with('error', 'Gunakan tombol Keluar untuk keluar dari akun yang sedang aktif.');
        }

        $switcher->removeAccount($request, (int) $user->id);

        return back()->with('success', "Akun {$user->name} telah dilepaskan dari perangkat ini.");
    }
}