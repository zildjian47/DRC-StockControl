<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AccountSwitcherService;
use App\Services\PasswordResetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(
        Request $request,
        PasswordResetService $resetService,
        AccountSwitcherService $switcher
    ): RedirectResponse {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password'         => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user     = $request->user();
        $remember = $switcher->isDeviceRemembered($request);

        $user->forceFill([
            'password'       => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        // Hapus token reset password lama milik akun ini bila sempat diminta sebelumnya
        $resetService->deleteTokensForUser((int) $user->id);

        // Terbitkan ulang cookie remember pada perangkat aktif saja agar sesi tidak terputus
        if ($remember) {
            Auth::login($user, true);
        }

        // Segarkan tanda tangan HMAC di perangkat aktif bila memiliki akun tertaut
        if (!empty($switcher->readRawEntries($request))) {
            $switcher->rememberAccounts($request, [$user], $remember);
        }

        $request->session()->regenerate();
        $switcher->setDeviceRemembered($request, $remember);

        // Keluarkan sesi perangkat lain yang masih aktif saat password diganti
        $sessionTable = (string) config('session.table', 'sessions');
        if (config('session.driver') === 'database' && Schema::hasTable($sessionTable)) {
            DB::table($sessionTable)
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        return back()->with('status', 'password-updated');
    }
}