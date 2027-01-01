<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\MultiAccountResetPasswordNotification;
use App\Services\AccountSwitcherService;
use App\Services\PasswordResetService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MultiAccountAndDuplicateEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $ppic;
    private User $weldMat;
    private User $weldFg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->ppic = User::create([
            'name'              => 'Admin PPIC',
            'username'          => 'ppic.multi',
            'email'             => 'ppic.multi@drc.co.id',
            'role'              => User::ROLE_PPIC,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('PasswordPpic1!'),
            'email_verified_at' => now(),
        ]);

        // Dua akun operator welding memakai 1 alamat Gmail yang sama, username & role berbeda
        $this->weldMat = User::create([
            'name'              => 'Budi Welding (Material)',
            'username'          => 'budi.rm',
            'email'             => 'budi.welding@gmail.com',
            'role'              => User::ROLE_STAFF_MATERIAL,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('MatPass123!'),
            'email_verified_at' => now(),
        ]);

        $this->weldFg = User::create([
            'name'              => 'Budi Welding (FG)',
            'username'          => 'budi.fg',
            'email'             => 'budi.welding@gmail.com',
            'role'              => User::ROLE_STAFF_FG,
            'status'            => User::STATUS_ACTIVE,
            'password'          => Hash::make('FgPass123!'),
            'email_verified_at' => now(),
        ]);
    }

    public function test_01_registrasi_acc_dan_profil_mengizinkan_email_sama_dengan_username_berbeda(): void
    {
        // Daftar akun ke-3 memakai email yang sama tetapi username baru -> diterima
        $this->post(route('register'), [
            'name'                  => 'Budi Welding (QC)',
            'username'              => 'budi.qc',
            'email'                 => 'budi.welding@gmail.com',
            'requested_role'        => User::ROLE_STAFF_QC,
            'password'              => 'QcPass123!',
            'password_confirmation' => 'QcPass123!',
        ])->assertRedirect(route('login'))
          ->assertSessionHas('status');

        $pendingQc = User::where('username', 'budi.qc')->firstOrFail();
        $this->assertSame('budi.welding@gmail.com', $pendingQc->email);
        $this->assertSame(User::STATUS_PENDING, $pendingQc->status);

        // Daftar memakai username duplikat tetap ditolak
        $this->post(route('register'), [
            'name'                  => 'Duplikat Username',
            'username'              => 'budi.rm',
            'email'                 => 'lain@gmail.com',
            'requested_role'        => User::ROLE_STAFF_MATERIAL,
            'password'              => 'Pass12345!',
            'password_confirmation' => 'Pass12345!',
        ])->assertSessionHasErrors('username');

        // PPIC ACC akun ber-email sama -> berhasil
        $this->actingAs($this->ppic)
            ->patch(route('users.approve', $pendingQc->id), [
                'name'     => 'Budi Welding (QC)',
                'username' => 'budi.qc',
                'email'    => 'budi.welding@gmail.com',
                'role'     => User::ROLE_STAFF_QC,
            ])->assertRedirect(route('users.index'))
              ->assertSessionHas('success');

        $this->assertSame(User::STATUS_ACTIVE, $pendingQc->fresh()->status);

        // Update profil memakai email yang sama dengan akun lain -> berhasil
        $this->actingAs($this->weldFg)
            ->patch(route('profile.update'), [
                'name'  => 'Budi Welding FG Updated',
                'email' => 'budi.welding@gmail.com',
            ])->assertSessionHasNoErrors()
              ->assertRedirect(route('profile.edit'));
    }

    public function test_02_login_email_ganda_mengarahkan_ke_username_sedangkan_username_dan_email_tunggal_sukses(): void
    {
        // Login memakai email yang dimiliki >1 akun -> ditolak agar tidak ambigu
        $this->post(route('login'), [
            'email'    => 'budi.welding@gmail.com',
            'password' => 'MatPass123!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Login memakai username masing-masing -> berhasil masuk ke akun yang tepat
        $this->post(route('login'), [
            'email'    => 'budi.rm',
            'password' => 'MatPass123!',
        ])->assertRedirect(route('scanner.portal', absolute: false));
        $this->assertAuthenticatedAs($this->weldMat);

        $this->post(route('logout'), ['scope' => 'all']);

        $this->post(route('login'), [
            'email'    => 'budi.fg',
            'password' => 'FgPass123!',
        ])->assertRedirect(route('scanner.portal', absolute: false));
        $this->assertAuthenticatedAs($this->weldFg);

        $this->post(route('logout'), ['scope' => 'all']);

        // Email tunggal (hanya dimiliki 1 akun) tetap bisa login memakai email
        $this->post(route('login'), [
            'email'    => 'ppic.multi@drc.co.id',
            'password' => 'PasswordPpic1!',
        ])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->ppic);
    }

    public function test_03_lupa_password_email_ganda_kirim_satu_email_multi_tombol_dan_reset_terisolasi_per_akun(): void
    {
        Notification::fake();

        $this->post(route('password.email'), [
            'email' => 'budi.welding@gmail.com',
        ])->assertSessionHas('status');

        $capturedAccounts = [];

        Notification::assertSentTo(
            $this->weldMat,
            MultiAccountResetPasswordNotification::class,
            function (MultiAccountResetPasswordNotification $notif) use (&$capturedAccounts) {
                $capturedAccounts = $notif->accounts;

                $mail = $notif->toMail($this->weldMat);
                $html = view($mail->view['html'], $mail->viewData)->render();
                $txt  = view($mail->view['text'], $mail->viewData)->render();

                $this->assertStringContainsString('@budi.rm', $html);
                $this->assertStringContainsString('@budi.fg', $html);
                $this->assertStringContainsString('STAFF MATERIAL', $html);
                $this->assertStringContainsString('STAFF FG', $html);
                $this->assertStringContainsString('@budi.rm', $txt);
                $this->assertStringContainsString('@budi.fg', $txt);

                return count($notif->accounts) === 2;
            }
        );

        $this->assertCount(2, $capturedAccounts);
        $fgEntry  = collect($capturedAccounts)->firstWhere('username', 'budi.fg');
        $matEntry = collect($capturedAccounts)->firstWhere('username', 'budi.rm');
        $this->assertNotNull($fgEntry);
        $this->assertNotNull($matEntry);

        // Buka halaman form reset akun FG -> menampilkan identitas akun FG
        $this->get($fgEntry['url'])
            ->assertOk()
            ->assertSee('@budi.fg')
            ->assertSee('STAFF FG');

        // Reset password akun FG -> hanya password budi.fg yang berubah, budi.rm tetap lama
        $this->post(route('password.store'), [
            'token'                 => $fgEntry['token'],
            'email'                 => 'budi.welding@gmail.com',
            'username'              => 'budi.fg',
            'password'              => 'FgBaru999!',
            'password_confirmation' => 'FgBaru999!',
        ])->assertSessionHasNoErrors()
          ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('FgBaru999!', $this->weldFg->fresh()->password));
        $this->assertTrue(Hash::check('MatPass123!', $this->weldMat->fresh()->password));

        // Token akun Material tidak ikut terhapus dan masih valid untuk mereset budi.rm
        $this->post(route('password.store'), [
            'token'                 => $matEntry['token'],
            'email'                 => 'budi.welding@gmail.com',
            'username'              => 'budi.rm',
            'password'              => 'MatBaru999!',
            'password_confirmation' => 'MatBaru999!',
        ])->assertSessionHasNoErrors()
          ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('MatBaru999!', $this->weldMat->fresh()->password));
    }

    public function test_04_ppic_kirim_reset_spesifik_pada_email_ganda_hanya_mereset_akun_target(): void
    {
        Notification::fake();

        $this->actingAs($this->ppic)
            ->post(route('users.send_reset_link', $this->weldFg->id))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $tokenForFg = null;
        Notification::assertSentTo($this->weldFg, ResetPassword::class, function (ResetPassword $n) use (&$tokenForFg) {
            $tokenForFg = $n->token;
            return true;
        });
        Notification::assertNotSentTo($this->weldMat, ResetPassword::class);

        // Logout PPIC, coba pakai token milik budi.fg untuk mereset username budi.rm -> ditolak
        $this->post(route('logout'), ['scope' => 'all']);

        $this->post(route('password.store'), [
            'token'                 => $tokenForFg,
            'email'                 => 'budi.welding@gmail.com',
            'username'              => 'budi.rm',
            'password'              => 'SalahTarget1!',
            'password_confirmation' => 'SalahTarget1!',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('MatPass123!', $this->weldMat->fresh()->password));

        // Pakai token untuk target benar (budi.fg) -> berhasil
        $this->post(route('password.store'), [
            'token'                 => $tokenForFg,
            'email'                 => 'budi.welding@gmail.com',
            'username'              => 'budi.fg',
            'password'              => 'TargetBenar1!',
            'password_confirmation' => 'TargetBenar1!',
        ])->assertSessionHasNoErrors()
          ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('TargetBenar1!', $this->weldFg->fresh()->password));
    }

    public function test_05_switch_akun_opsi_b_bolak_balik_proteksi_nonaktif_ganti_sandi_dan_logout_single_vs_all(): void
    {
        $switcher = app(AccountSwitcherService::class);

        // 1. Login akun Material
        $this->post(route('login'), [
            'email'    => 'budi.rm',
            'password' => 'MatPass123!',
        ])->assertRedirect(route('scanner.portal', absolute: false));
        $this->assertAuthenticatedAs($this->weldMat);

        // 2. Coba tautkan akun FG dengan password salah -> ditolak di bag addAccount
        $this->post(route('accounts.add'), [
            'login'    => 'budi.fg',
            'password' => 'PasswordSalah',
        ])->assertSessionHasErrors('login', null, 'addAccount');
        $this->assertAuthenticatedAs($this->weldMat);

        // 3. Tautkan akun FG dengan password benar -> langsung beralih ke budi.fg
        $this->post(route('accounts.add'), [
            'login'    => 'budi.fg',
            'password' => 'FgPass123!',
        ])->assertRedirect(route('scanner.portal'))
          ->assertSessionHas('success')
          ->assertCookie(AccountSwitcherService::COOKIE_NAME);
        $this->assertAuthenticatedAs($this->weldFg);

        // Simulasikan cookie terenkripsi untuk request berikutnya
        $linkedCookieValue = json_encode([
            ['id' => $this->weldMat->id, 'sig' => $switcher->signatureFor($this->weldMat)],
            ['id' => $this->weldFg->id,  'sig' => $switcher->signatureFor($this->weldFg)],
        ]);

        // Portal Scanner menampilkan tombol pindah cepat ke Staff Material
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->get(route('scanner.portal'))
            ->assertOk()
            ->assertSee('@budi.rm')
            ->assertSee('Staff Material');

        // 4. Beralih 1-klik kembali ke budi.rm -> langsung aktif & akses Material Out diizinkan
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->post(route('accounts.switch', $this->weldMat->id))
            ->assertRedirect(route('scanner.portal'))
            ->assertSessionHas('success');
        $this->assertAuthenticatedAs($this->weldMat);
        $this->get(route('material_outs.index', ['mode' => 'scanner']))->assertOk();

        // 5. Tidak bisa switch ke akun lain (PPIC) yang tidak pernah ditautkan
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->post(route('accounts.switch', $this->ppic->id))
            ->assertSessionHas('error');
        $this->assertAuthenticatedAs($this->weldMat);

        // 6. Jika PPIC menonaktifkan budi.fg -> switch ke budi.fg otomatis ditolak
        $this->weldFg->update(['status' => User::STATUS_INACTIVE]);
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->post(route('accounts.switch', $this->weldFg->id))
            ->assertSessionHas('error');
        $this->assertAuthenticatedAs($this->weldMat);

        // 7. Aktifkan lagi lalu ubah password budi.fg -> tanda tangan HMAC lama otomatis ditolak
        $this->weldFg->update([
            'status'   => User::STATUS_ACTIVE,
            'password' => Hash::make('PasswordBaruBerubah1!'),
        ]);
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->post(route('accounts.switch', $this->weldFg->id))
            ->assertSessionHas('error');
        $this->assertAuthenticatedAs($this->weldMat);

        // 8. Logout akun aktif saja (scope=single) saat masih ada akun tertaut valid -> otomatis pindah ke akun tersisa
        $freshCookieValue = json_encode([
            ['id' => $this->weldMat->id, 'sig' => $switcher->signatureFor($this->weldMat->fresh())],
            ['id' => $this->weldFg->id,  'sig' => $switcher->signatureFor($this->weldFg->fresh())],
        ]);
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $freshCookieValue)
            ->post(route('logout'), ['scope' => 'single'])
            ->assertRedirect(route('scanner.portal'))
            ->assertSessionHas('success');
        $this->assertAuthenticatedAs($this->weldFg);

        // 9. Logout semua akun (scope=all) -> keluar penuh ke halaman login
        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $freshCookieValue)
            ->post(route('logout'), ['scope' => 'all'])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_06_audit_wave1_isolasi_browser_bersama_remember_me_switch_update_sandi_dan_middleware_nonaktif(): void
    {
        $switcher     = app(AccountSwitcherService::class);
        $recallerName = Auth::guard('web')->getRecallerName();

        // 1. Halaman login mencentang "Ingat perangkat ini" secara default
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('id="remember_me" type="checkbox" name="remember" value="1" checked', false);

        // 2. Simulasikan PC bersama: cookie switcher lama milik PPIC masih tertinggal, lalu operator login baru di /login
        //    Login baru WAJIB menghapus cookie switcher lama agar operator tidak mewarisi sesi PPIC
        $stalePpicCookie = json_encode([
            ['id' => $this->ppic->id, 'sig' => $switcher->signatureFor($this->ppic)],
        ]);

        $loginResp = $this->withCookie(AccountSwitcherService::COOKIE_NAME, $stalePpicCookie)
            ->post(route('login'), [
                'email'    => 'budi.rm',
                'password' => 'MatPass123!',
                'remember' => '1',
            ]);

        $loginResp->assertRedirect(route('scanner.portal', absolute: false))
            ->assertCookieExpired(AccountSwitcherService::COOKIE_NAME)
            ->assertCookie($recallerName);
        $this->assertAuthenticatedAs($this->weldMat);
        $this->assertTrue((bool) session(AccountSwitcherService::SESSION_REMEMBER_KEY));

        // 3. Tautkan akun FG pada perangkat yang diingat -> cookie recaller otomatis diperbarui untuk akun tujuan
        $addResp = $this->post(route('accounts.add'), [
            'login'    => 'budi.fg',
            'password' => 'FgPass123!',
        ]);
        $addResp->assertRedirect(route('scanner.portal'))
            ->assertCookie(AccountSwitcherService::COOKIE_NAME)
            ->assertCookie($recallerName);
        $this->assertAuthenticatedAs($this->weldFg);
        $this->assertTrue((bool) session(AccountSwitcherService::SESSION_REMEMBER_KEY));

        // 4. Switch kembali ke budi.rm -> cookie recaller ikut menimpa ke budi.rm
        $linkedCookieValue = json_encode([
            ['id' => $this->weldMat->id, 'sig' => $switcher->signatureFor($this->weldMat->fresh())],
            ['id' => $this->weldFg->id,  'sig' => $switcher->signatureFor($this->weldFg->fresh())],
        ]);
        $switchResp = $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->post(route('accounts.switch', $this->weldMat->id));
        $switchResp->assertRedirect(route('scanner.portal'))
            ->assertCookie($recallerName);
        $this->assertAuthenticatedAs($this->weldMat);

        // 5. Ganti password di Profil: hapus token reset lama + segarkan recaller & cookie switcher di perangkat aktif
        $resetService = app(PasswordResetService::class);
        $resetService->issueTokenForUser($this->weldMat);
        $this->assertDatabaseHas('password_reset_tokens', ['user_id' => $this->weldMat->id]);

        $pwResp = $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->put(route('password.update'), [
                'current_password'      => 'MatPass123!',
                'password'              => 'MatPassBaru1!',
                'password_confirmation' => 'MatPassBaru1!',
            ]);
        $pwResp->assertSessionHas('status', 'password-updated')
            ->assertCookie($recallerName)
            ->assertCookie(AccountSwitcherService::COOKIE_NAME);
        $this->assertDatabaseMissing('password_reset_tokens', ['user_id' => $this->weldMat->id]);
        $this->assertTrue(Hash::check('MatPassBaru1!', $this->weldMat->fresh()->password));

        // 6. Login TANPA remember (PC bersama) -> menghapus recaller cookie
        $this->post(route('logout'), ['scope' => 'all']);
        $noRemResp = $this->post(route('login'), [
            'email'    => 'budi.rm',
            'password' => 'MatPassBaru1!',
        ]);
        $noRemResp->assertRedirect(route('scanner.portal', absolute: false))
            ->assertCookieExpired($recallerName);
        $this->assertFalse((bool) session(AccountSwitcherService::SESSION_REMEMBER_KEY));

        // 7. Jika akun dinonaktifkan PPIC -> middleware EnsureUserIsActive wajib auto-logout & hapus cookie switcher
        $this->weldMat->update(['status' => User::STATUS_INACTIVE]);
        Auth::forgetGuards();

        $this->withCookie(AccountSwitcherService::COOKIE_NAME, $linkedCookieValue)
            ->get(route('scanner.portal'))
            ->assertRedirect(route('login'))
            ->assertCookieExpired(AccountSwitcherService::COOKIE_NAME)
            ->assertCookieExpired($recallerName);
        $this->assertGuest();
    }
}