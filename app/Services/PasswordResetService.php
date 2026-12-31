<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordResetService
{
    public function tableName(): string
    {
        $broker = (string) config('auth.defaults.passwords', 'users');

        return (string) config("auth.passwords.{$broker}.table", 'password_reset_tokens');
    }

    public function expireMinutes(): int
    {
        $broker = (string) config('auth.defaults.passwords', 'users');

        return max(1, (int) config("auth.passwords.{$broker}.expire", 60));
    }

    public function throttleSeconds(): int
    {
        $broker = (string) config('auth.defaults.passwords', 'users');

        return max(0, (int) config("auth.passwords.{$broker}.throttle", 60));
    }

    /**
     * Cek apakah akun baru saja menerima token reset dalam rentang throttle.
     */
    public function isThrottled(User $user): bool
    {
        $seconds = $this->throttleSeconds();
        if ($seconds <= 0) {
            return false;
        }

        $record = DB::table($this->tableName())
            ->where('user_id', $user->id)
            ->first();

        if (!$record || empty($record->created_at)) {
            return false;
        }

        return Carbon::parse($record->created_at)->addSeconds($seconds)->isFuture();
    }

    /**
     * Terbitkan token reset baru yang terikat khusus pada 1 akun ($user->id).
     */
    public function issueTokenForUser(User $user): string
    {
        $plainToken = hash_hmac('sha256', Str::random(40), (string) config('app.key'));
        $email      = Str::lower(trim((string) $user->email));

        DB::table($this->tableName())
            ->where('user_id', $user->id)
            ->delete();

        DB::table($this->tableName())->insert([
            'user_id'    => $user->id,
            'email'      => $email,
            'token'      => Hash::make($plainToken),
            'created_at' => now(),
        ]);

        return $plainToken;
    }

    /**
     * Cari baris token yang valid berdasarkan kombinasi token polos + email (+ opsional username).
     * Mengembalikan array ['record' => object, 'user' => User] atau null jika tidak valid / kedaluwarsa.
     *
     * @return array{record: object, user: User}|null
     */
    public function resolveValidToken(string $plainToken, string $email, ?string $username = null): ?array
    {
        $normalizedEmail    = Str::lower(trim($email));
        $normalizedUsername = $username !== null ? Str::lower(trim($username)) : '';
        $cutoff             = now()->subMinutes($this->expireMinutes());

        $records = DB::table($this->tableName())
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->whereNotNull('created_at')
            ->where('created_at', '>=', $cutoff)
            ->orderByDesc('id')
            ->get();

        foreach ($records as $record) {
            if (!Hash::check($plainToken, (string) $record->token)) {
                continue;
            }

            if ($record->user_id !== null) {
                $user = User::find((int) $record->user_id);
                if (!$user) {
                    return null;
                }

                if (Str::lower(trim((string) $user->email)) !== $normalizedEmail) {
                    return null;
                }

                if (
                    $normalizedUsername !== ''
                    && $user->username !== null
                    && Str::lower(trim((string) $user->username)) !== $normalizedUsername
                ) {
                    return null;
                }

                return [
                    'record' => $record,
                    'user'   => $user,
                ];
            }

            // Kompatibilitas token tanpa user_id (mis. dibuat langsung via Password::broker()->createToken())
            $candidates = User::whereRaw('LOWER(email) = ?', [$normalizedEmail])->get();
            if ($normalizedUsername !== '') {
                $matched = $candidates->first(
                    fn (User $u) => $u->username !== null && Str::lower(trim((string) $u->username)) === $normalizedUsername
                );
                if ($matched) {
                    return [
                        'record' => $record,
                        'user'   => $matched,
                    ];
                }
            }

            if ($candidates->count() === 1) {
                return [
                    'record' => $record,
                    'user'   => $candidates->first(),
                ];
            }

            return null;
        }

        return null;
    }

    /**
     * Hapus token setelah berhasil digunakan.
     */
    public function consumeToken(object $record): void
    {
        if (isset($record->id)) {
            DB::table($this->tableName())->where('id', $record->id)->delete();
        }
    }

    /**
     * Hapus seluruh token milik akun tertentu (mis. saat dinonaktifkan atau ganti password).
     */
    public function deleteTokensForUser(int $userId): void
    {
        DB::table($this->tableName())->where('user_id', $userId)->delete();
    }
}