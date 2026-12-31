<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request, PasswordResetService $resetService): View
    {
        $targetAccount = null;
        $token         = (string) $request->route('token');
        $email         = (string) $request->query('email', '');
        $username      = $request->query('username');

        if ($token !== '' && $email !== '') {
            $resolved = $resetService->resolveValidToken(
                $token,
                $email,
                is_string($username) ? $username : null
            );

            if ($resolved && $resolved['user']->isActive()) {
                $targetAccount = [
                    'name'       => $resolved['user']->name,
                    'username'   => $resolved['user']->username,
                    'role_label' => $resolved['user']->role_label,
                ];
            }
        }

        return view('auth.reset-password', [
            'request'       => $request,
            'targetAccount' => $targetAccount,
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, PasswordResetService $resetService): RedirectResponse
    {
        $request->merge([
            'email'    => Str::lower(trim((string) $request->input('email'))),
            'username' => $request->filled('username')
                ? Str::lower(trim((string) $request->input('username')))
                : null,
        ]);

        $request->validate([
            'token'    => ['required', 'string'],
            'email'    => ['required', 'email'],
            'username' => ['nullable', 'string', 'max:40'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $token    = (string) $request->input('token');
        $email    = (string) $request->input('email');
        $username = $request->input('username');

        $resolved = $resetService->resolveValidToken(
            $token,
            $email,
            is_string($username) ? $username : null
        );

        if (!$resolved) {
            // Cek apakah email terkait akun nonaktif/pending tunggal agar pesan tetap informatif
            $candidateQuery = User::whereRaw('LOWER(email) = ?', [$email]);
            if (is_string($username) && $username !== '') {
                $candidateQuery->whereRaw('LOWER(username) = ?', [$username]);
            }
            $candidates = $candidateQuery->get();

            if ($candidates->isNotEmpty() && $candidates->every(fn (User $u) => !$u->isActive())) {
                $hasPending = $candidates->contains(fn (User $u) => $u->isPending());
                $message    = $hasPending
                    ? 'Akun Anda masih menunggu persetujuan (ACC) dari PPIC sehingga belum dapat mengatur ulang password.'
                    : 'Akun Anda telah dinonaktifkan oleh PPIC. Silakan hubungi PPIC untuk bantuan.';

                return back()->withInput($request->only('email', 'username'))
                    ->withErrors(['email' => $message]);
            }

            return back()->withInput($request->only('email', 'username'))
                ->withErrors(['email' => __(Password::INVALID_TOKEN)]);
        }

        /** @var User $user */
        $user = $resolved['user'];

        if (!$user->isActive()) {
            $message = $user->isPending()
                ? 'Akun Anda masih menunggu persetujuan (ACC) dari PPIC sehingga belum dapat mengatur ulang password.'
                : 'Akun Anda telah dinonaktifkan oleh PPIC. Silakan hubungi PPIC untuk bantuan.';

            return back()->withInput($request->only('email', 'username'))
                ->withErrors(['email' => $message]);
        }

        $user->forceFill([
            'password'       => Hash::make((string) $request->input('password')),
            'remember_token' => Str::random(60),
        ])->save();

        $resetService->consumeToken($resolved['record']);

        // Keluarkan seluruh sesi lama perangkat lain setelah password di-reset
        $sessionTable = (string) config('session.table', 'sessions');
        if (config('session.driver') === 'database' && Schema::hasTable($sessionTable)) {
            DB::table($sessionTable)
                ->where('user_id', $user->id)
                ->delete();
        }

        event(new PasswordReset($user));

        return redirect()->route('login')->with('status', __(Password::PASSWORD_RESET));
    }
}