<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;

class AccountSwitcherService
{
    public const COOKIE_NAME     = 'drc_linked_accounts';
    public const COOKIE_MINUTES  = 43200; // 30 hari
    public const MAX_ACCOUNTS    = 5;

    /**
     * Buat tanda tangan HMAC terikat ke ID dan hash password terkini.
     * Jika password diganti/di-reset, entri cookie lama otomatis tidak valid.
     */
    public function signatureFor(User $user): string
    {
        $payload = $user->id . '|' . (string) $user->getAuthPassword();

        return substr(hash_hmac('sha256', $payload, (string) config('app.key')), 0, 32);
    }

    /**
     * Baca daftar mentah [['id' => int, 'sig' => string], ...] dari cookie terenkripsi.
     *
     * @return array<int, array{id: int, sig: string}>
     */
    public function readRawEntries(Request $request): array
    {
        $raw = $request->cookie(self::COOKIE_NAME);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $entries = [];
        $seen    = [];

        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id  = isset($item['id']) ? (int) $item['id'] : 0;
            $sig = isset($item['sig']) && is_string($item['sig']) ? $item['sig'] : '';

            if ($id <= 0 || $sig === '' || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $entries[] = ['id' => $id, 'sig' => $sig];

            if (count($entries) >= self::MAX_ACCOUNTS) {
                break;
            }
        }

        return $entries;
    }

    /**
     * Kembalikan koleksi akun ACTIVE yang valid (tanda tangan HMAC cocok) pada perangkat ini.
     * Akun yang sedang aktif selalu ditempatkan di urutan pertama.
     *
     * @return Collection<int, User>
     */
    public function getLinkedAccounts(Request $request, ?User $currentUser = null): Collection
    {
        $entries = $this->readRawEntries($request);

        // Bila cookie belum berisi akun lain (hanya 0 atau 1 entri milik user aktif),
        // hindari query tambahan ke tabel users.
        if (
            $currentUser !== null
            && $currentUser->isActive()
            && (empty($entries) || (count($entries) === 1 && $entries[0]['id'] === (int) $currentUser->id))
        ) {
            return collect([$currentUser]);
        }

        $ids = array_values(array_unique(array_map(fn (array $e) => $e['id'], $entries)));
        if (empty($ids)) {
            return $currentUser && $currentUser->isActive() ? collect([$currentUser]) : collect();
        }

        $usersById = User::whereIn('id', $ids)
            ->where('status', User::STATUS_ACTIVE)
            ->get()
            ->keyBy('id');

        $valid = collect();

        foreach ($entries as $entry) {
            /** @var User|null $u */
            $u = $usersById->get($entry['id']);
            if (!$u) {
                continue;
            }
            if (!hash_equals($this->signatureFor($u), $entry['sig'])) {
                continue;
            }
            $valid->push($u);
        }

        if ($currentUser && $currentUser->isActive()) {
            $valid = $valid
                ->reject(fn (User $u) => (int) $u->id === (int) $currentUser->id)
                ->prepend($currentUser)
                ->values();
        }

        return $valid->take(self::MAX_ACCOUNTS)->values();
    }

    /**
     * Cek apakah targetUserId sah untuk di-switch oleh perangkat ini.
     */
    public function findSwitchableTarget(Request $request, int $targetUserId): ?User
    {
        $entries = $this->readRawEntries($request);
        $matched = null;

        foreach ($entries as $entry) {
            if ($entry['id'] === $targetUserId) {
                $matched = $entry;
                break;
            }
        }

        if ($matched === null) {
            return null;
        }

        $target = User::find($targetUserId);
        if (!$target || !$target->isActive()) {
            return null;
        }

        if (!hash_equals($this->signatureFor($target), $matched['sig'])) {
            return null;
        }

        return $target;
    }

    /**
     * Tambahkan atau perbarui satu atau lebih akun ke cookie terenkripsi perangkat ini.
     *
     * @param  array<int, User>  $usersToEnsure
     */
    public function rememberAccounts(Request $request, array $usersToEnsure): void
    {
        $entries = $this->readRawEntries($request);
        $byId    = [];

        foreach ($entries as $entry) {
            $byId[$entry['id']] = $entry;
        }

        foreach ($usersToEnsure as $user) {
            if (!$user->isActive()) {
                continue;
            }
            $byId[(int) $user->id] = [
                'id'  => (int) $user->id,
                'sig' => $this->signatureFor($user),
            ];
        }

        $final = array_slice(array_values($byId), -self::MAX_ACCOUNTS);
        $this->queueCookie($final);
    }

    /**
     * Hapus 1 akun dari cookie perangkat ini, lalu kembalikan koleksi akun valid yang tersisa.
     *
     * @return Collection<int, User>
     */
    public function removeAccount(Request $request, int $userIdToRemove): Collection
    {
        $remaining = $this->getLinkedAccounts($request)
            ->reject(fn (User $u) => (int) $u->id === $userIdToRemove)
            ->values();

        if ($remaining->isEmpty()) {
            $this->forgetAll();

            return collect();
        }

        $entries = $remaining->map(fn (User $u) => [
            'id'  => (int) $u->id,
            'sig' => $this->signatureFor($u),
        ])->all();

        $this->queueCookie($entries);

        return $remaining;
    }

    /**
     * Hapus seluruh akun tertaut pada perangkat ini (Keluar Semua Akun).
     */
    public function forgetAll(): void
    {
        Cookie::queue(Cookie::forget(
            self::COOKIE_NAME,
            (string) config('session.path', '/'),
            config('session.domain')
        ));
    }

    /**
     * @param  array<int, array{id: int, sig: string}>  $entries
     */
    private function queueCookie(array $entries): void
    {
        Cookie::queue(cookie(
            self::COOKIE_NAME,
            json_encode($entries, JSON_UNESCAPED_SLASHES),
            self::COOKIE_MINUTES,
            (string) config('session.path', '/'),
            config('session.domain'),
            (bool) config('session.secure', false),
            true,
            false,
            config('session.same_site', 'lax')
        ));
    }
}