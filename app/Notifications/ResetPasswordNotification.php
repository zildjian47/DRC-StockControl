<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

class ResetPasswordNotification
{
    /**
     * Daftarkan template email reset password kustom PT. Dian Raya Cipta
     * ke notifikasi bawaan Laravel agar tetap kompatibel dengan seluruh tes & broker password.
     */
    public static function configureMailView(): void
    {
        BaseResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            return self::buildMailMessage($notifiable, $token);
        });
    }

    /**
     * Bangun pesan email HTML + teks polos berbahasa Indonesia berstandar korporat PT. Dian Raya Cipta.
     */
    public static function buildMailMessage(object $notifiable, string $token): MailMessage
    {
        $email = method_exists($notifiable, 'getEmailForPasswordReset')
            ? $notifiable->getEmailForPasswordReset()
            : (string) ($notifiable->email ?? '');

        $username = trim((string) ($notifiable->username ?? ''));

        $params = [
            'token' => $token,
            'email' => $email,
        ];
        if ($username !== '') {
            $params['username'] = $username;
        }

        $url = url(route('password.reset', $params, false));

        $broker = (string) config('auth.defaults.passwords', 'users');
        $expire = (int) config("auth.passwords.{$broker}.expire", 60);

        $userName = trim((string) ($notifiable->name ?? ''));
        if ($userName === '') {
            $userName = 'Pengguna';
        }

        $roleLabel = trim((string) ($notifiable->role_label ?? ''));

        $accounts = [
            [
                'name'       => $userName,
                'username'   => $username,
                'role_label' => $roleLabel,
                'url'        => $url,
            ],
        ];

        return (new MailMessage())
            ->subject('Atur Ulang Password — DRC Stock Control')
            ->view(
                [
                    'html' => 'emails.reset-password',
                    'text' => 'emails.reset-password-text',
                ],
                [
                    'url'             => $url,
                    'userName'        => $userName,
                    'email'           => $email,
                    'expire'          => $expire,
                    'isMultiAccount'  => false,
                    'accounts'        => $accounts,
                ]
            );
    }
}