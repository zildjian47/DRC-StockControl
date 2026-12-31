<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\MultiAccountResetPasswordNotification;
use App\Services\PasswordResetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, PasswordResetService $resetService): RedirectResponse
    {
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email    = (string) $request->input('email');
        $allUsers = User::whereRaw('LOWER(email) = ?', [$email])
            ->orderBy('id')
            ->get();

        if ($allUsers->isEmpty()) {
            return back()->withInput($request->only('email'))
                ->withErrors(['email' => __(Password::INVALID_USER)]);
        }

        $activeUsers = $allUsers->filter(fn (User $u) => $u->isActive())->values();

        if ($activeUsers->isEmpty()) {
            $hasPending = $allUsers->contains(fn (User $u) => $u->isPending());
            $message    = $hasPending
                ? 'Akun Anda masih menunggu persetujuan (ACC) dari PPIC sehingga belum dapat melakukan reset password.'
                : 'Akun Anda telah dinonaktifkan oleh PPIC. Silakan hubungi PPIC untuk bantuan.';

            return back()->withInput($request->only('email'))
                ->withErrors(['email' => $message]);
        }

        if ($activeUsers->every(fn (User $u) => $resetService->isThrottled($u))) {
            return back()->withInput($request->only('email'))
                ->withErrors(['email' => __(Password::RESET_THROTTLED)]);
        }

        try {
            if ($activeUsers->count() === 1) {
                /** @var User $singleUser */
                $singleUser = $activeUsers->first();
                $token      = $resetService->issueTokenForUser($singleUser);
                $singleUser->sendPasswordResetNotification($token);
            } else {
                $accounts = [];

                foreach ($activeUsers as $acc) {
                    $token    = $resetService->issueTokenForUser($acc);
                    $username = trim((string) ($acc->username ?? ''));
                    $params   = [
                        'token' => $token,
                        'email' => $acc->email,
                    ];
                    if ($username !== '') {
                        $params['username'] = $username;
                    }

                    $accounts[] = [
                        'name'       => trim((string) $acc->name) !== '' ? $acc->name : 'Pengguna',
                        'username'   => $username,
                        'role_label' => $acc->role_label,
                        'url'        => url(route('password.reset', $params, false)),
                        'token'      => $token,
                    ];
                }

                /** @var User $recipient */
                $recipient = $activeUsers->first();
                $recipient->notify(new MultiAccountResetPasswordNotification($email, $accounts));
            }
        } catch (\Throwable $e) {
            Log::error('Gagal mengirim email lupa password.', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            return back()->withInput($request->only('email'))
                ->withErrors(['email' => 'Gagal mengirim email reset password. Periksa koneksi internet server atau hubungi PPIC.']);
        }

        return back()->with('status', __(Password::RESET_LINK_SENT));
    }
}