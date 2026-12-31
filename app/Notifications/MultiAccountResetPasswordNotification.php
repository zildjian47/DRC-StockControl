<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MultiAccountResetPasswordNotification extends Notification
{
    /**
     * @param  string  $email
     * @param  array<int, array{name: string, username: string, role_label: string, url: string, token: string}>  $accounts
     */
    public function __construct(
        public readonly string $email,
        public readonly array $accounts,
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $broker = (string) config('auth.defaults.passwords', 'users');
        $expire = (int) config("auth.passwords.{$broker}.expire", 60);

        $firstName = trim((string) ($this->accounts[0]['name'] ?? ($notifiable->name ?? 'Pengguna')));
        if ($firstName === '') {
            $firstName = 'Pengguna';
        }

        return (new MailMessage())
            ->subject('Atur Ulang Password — DRC Stock Control')
            ->view(
                [
                    'html' => 'emails.reset-password',
                    'text' => 'emails.reset-password-text',
                ],
                [
                    'url'            => (string) ($this->accounts[0]['url'] ?? ''),
                    'userName'       => $firstName,
                    'email'          => $this->email,
                    'expire'         => $expire,
                    'isMultiAccount' => true,
                    'accounts'       => $this->accounts,
                ]
            );
    }
}