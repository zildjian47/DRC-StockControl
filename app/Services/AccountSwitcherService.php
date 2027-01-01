<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class AccountSwitcherService
{
    public const COOKIE_NAME          = 'drc_linked_accounts';
    public const COOKIE_MINUTES       = 43200; // 30 hari (khusus perangkat yang diingat)
    public const MAX_ACCOUNTS         = 5;
    public const SESSION_REMEMBER_KEY = 'drc_remember_device';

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
     * Nama cookie remember_web_* aktif milik guard web.
     */
    public function recallerCookieName(): ?string
    {
        $guard = Auth::guard('web');

        return method_exists($guard, 'getRecallerName')
            ? (string) $guard->getRecallerName()
            : null;
    }

    /**
     * Cek apakah perangkat saat ini menggunakan mode "Ingat perangkat ini".
     */
    public function isDeviceRemembered(Request $request): bool
    {
        if ($request->hasSession() && $request->session()->has(self::SESSION_REMEMBER_KEY)) {
            return (bool) $request->session()->get(self::SESSION_REMEMBER_KEY);
        }

        $guard = Auth::guard('web');
        if (method_exists($guard, 'viaRemember') && $guard->viaRemember()) {
            return true;
        }

        $recaller = $this->recallerCookieName();

        return $recaller !== null && $recaller !== '' && $request->cookies->has($recaller);
    }

    /**
     * Simpan preferensi "Ingat perangkat ini" pada sesi aktif.
     */
    public function setDeviceRemembered(Request $request, bool $remember): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_REMEMBER_KEY, $remember);
        }
    }

    /**
     * Hapus cookie remember_web_* yang tersisa agar akun sebelumnya tidak aktif kembali.
     */
    public function forgetRecallerCookie(): void
    {
        $name = $this->recallerCookieName();
        if ($name === null || $name === '') {
            return;
        }

        Cookie::queue(Cookie::forget(
            $name,
            (string) config('session.path', '/'),
            config('session.domain')
        ));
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
     * Bila perangkat tidak diingat ($persistent = false), cookie berlaku khusus sesi browser aktif (0 menit).
     *
     * @param  array<int, User>  $usersToEnsure
     */
    public function rememberAccounts(Request $request, array $usersToEnsure, ?bool $persistent = null): void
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

        $final      = array_slice(array_values($byId), -self::MAX_ACCOUNTS);
        $isPersist  = $persistent ?? $this->isDeviceRemembered($request);
        $this->queueCookie($final, $isPersist);
    }

    /**
     * Hapus 1 akun dari cookie perangkat ini, lalu kembalikan koleksi akun valid yang tersisa.
     * Jika sisa akun <= 1, cookie tautan langsung dihapus agar tidak meninggalkan sisa di browser.
     *
     * @return Collection<int, User>
     */
    public function removeAccount(Request $request, int $userIdToRemove, ?bool $persistent = null): Collection
    {
        $remaining = $this->getLinkedAccounts($request)
            ->reject(fn (User $u) => (int) $u->id === $userIdToRemove)
            ->values();

        if ($remaining->count() <= 1) {
            $this->forgetAll();

            return $remaining;
        }

        $entries = $remaining->map(fn (User $u) => [
            'id'  => (int) $u->id,
            'sig' => $this->signatureFor($u),
        ])->all();

        $isPersist = $persistent ?? $this->isDeviceRemembered($request);
        $this->queueCookie($entries, $isPersist);

        return $remaining;
    }

    /**
     * Hapus seluruh akun tertaut pada perangkat ini (Keluar Semua Akun / Login Baru).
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
    private function queueCookie(array $entries, bool $persistent = true): void
    {
        $minutes = $persistent ? self::COOKIE_MINUTES : 0;

        Cookie::queue(cookie(
            self::COOKIE_NAME,
            json_encode($entries, JSON_UNESCAPED_SLASHES),
            $minutes,
            (string) config('session.path', '/'),
            config('session.domain'),
            (bool) config('session.secure', false),
            true,
            false,
            config('session.same_site', 'lax')
        ));
    }
}