<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Rbac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LoginLockoutTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'rahasia123';

    /** Hasil verifikasi Turnstile yang disimulasikan. */
    private bool $turnstileOk = true;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['challenges.cloudflare.com/*' => fn () => Http::response(['success' => $this->turnstileOk])]);
    }

    private function makeUser(string $nip = '123456', string $role = Rbac::STAFF): User
    {
        return User::factory()->create([
            'nip'      => $nip,
            'password' => Hash::make(self::PASSWORD),
            'role'     => $role,
        ]);
    }

    private function login(string $nip = '123456', string $password = 'salah')
    {
        return $this->postJson('/api/auth/login', [
            'nip'                   => $nip,
            'password'              => $password,
            'cf-turnstile-response' => 'dummy-token',
        ]);
    }

    /** Gagal $n kali beruntun; mengembalikan respons terakhir. */
    private function failTimes(string $nip, int $n)
    {
        $last = null;
        for ($i = 0; $i < $n; $i++) {
            $last = $this->login($nip);
        }

        return $last;
    }

    /** Tunggu cooldown lewat (+1 detik) agar siklus berikutnya bisa dimulai. */
    private function waitSeconds(int $seconds): void
    {
        $this->travel($seconds + 1)->seconds();
    }

    // ---------------------------------------------------------------
    // Aturan A: role biasa
    // ---------------------------------------------------------------

    public function test_role_biasa_gagal_mengurangi_sisa_percobaan_di_burst(): void
    {
        $this->makeUser();

        $this->login()
            ->assertStatus(422)
            ->assertJsonPath('remaining_attempts', 2)
            ->assertJsonPath('max_attempts', 3)
            ->assertJsonPath('part', 1)
            ->assertJsonPath('current_phase', 1)
            ->assertJsonPath('total_remaining', 10)
            ->assertJsonPath('total_max', 11)
            ->assertJsonPath('lock_type', 'none');
    }

    public function test_part1_fase1_gagal_3x_cooldown_5_menit_lalu_fase2(): void
    {
        $this->makeUser();

        $this->failTimes('123456', 2);
        $this->login()
            ->assertStatus(429)
            ->assertJsonPath('lock_type', 'phase_timeout')
            ->assertJsonPath('retry_after', 300)
            ->assertJsonPath('current_phase', 2)
            ->assertJsonPath('remaining_attempts', 3);

        // Selama cooldown, login dengan password benar pun ditolak.
        $this->login('123456', self::PASSWORD)->assertStatus(429);
    }

    public function test_urutan_cooldown_part1_5_10_30_menit_lalu_part2(): void
    {
        $this->makeUser();

        // Fase 1 (3 gagal) → cooldown 5 menit.
        $this->failTimes('123456', 2);
        $this->login()->assertJsonPath('retry_after', 300);
        $this->waitSeconds(300);

        // Fase 2 (3 gagal) → cooldown 10 menit.
        $this->failTimes('123456', 2);
        $this->login()->assertJsonPath('retry_after', 600)->assertJsonPath('current_phase', 3);
        $this->waitSeconds(600);

        // Fase 3 (2 gagal) → cooldown 30 menit, lalu part 2.
        $this->failTimes('123456', 1);
        $this->login()
            ->assertJsonPath('retry_after', 1800)
            ->assertJsonPath('part', 2)
            ->assertJsonPath('current_phase', 1)
            ->assertJsonPath('max_attempts', 3)
            ->assertJsonPath('total_remaining', 3);
        $this->waitSeconds(1800);

        // Part 2: 3 gagal → akun nonaktif permanen.
        $this->failTimes('123456', 2);
        $this->login()
            ->assertStatus(422)
            ->assertJsonPath('lock_type', 'account_deactivated')
            ->assertJsonPath('account_locked', true)
            ->assertJsonPath('total_remaining', 0);
    }

    public function test_total_kuota_11_dan_total_cooldown_45_menit_lalu_nonaktif_permanen(): void
    {
        $user = $this->makeUser();
        $cooldownTotal = 0;

        for ($i = 0; $i < 8; $i++) {
            $response = $this->login();
            if ($i === 2 || $i === 5 || $i === 7) {
                $cooldownTotal += $response->json('retry_after');
                $this->waitSeconds($response->json('retry_after'));
            }
        }

        $final = $this->failTimes('123456', 3);
        $final->assertJsonPath('lock_type', 'account_deactivated');
        $this->assertSame(45 * 60, $cooldownTotal);

        $user->refresh();
        $this->assertFalse($user->is_active);
        $this->assertSame('brute_force', $user->lock_reason);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.auto_deactivated']);
    }

    public function test_nonaktif_permanen_tetap_berlaku_setelah_waktu_berlalu(): void
    {
        $user = $this->makeUser();
        $this->failTimes('123456', 3);
        $this->waitSeconds(300);
        $this->failTimes('123456', 3);
        $this->waitSeconds(600);
        $this->failTimes('123456', 2);
        $this->waitSeconds(1800);
        $this->failTimes('123456', 3);

        $this->travel(86400 * 30)->seconds();
        $this->login('123456', self::PASSWORD)->assertStatus(422)->assertJsonPath('lock_type', 'account_deactivated');
        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_login_berhasil_mereset_seluruh_hitungan(): void
    {
        $this->makeUser();

        $this->failTimes('123456', 2);
        $this->waitSeconds(300);
        $this->login('123456', self::PASSWORD)->assertOk();

        // Setelah berhasil, hitungan kembali ke awal: kegagalan berikutnya mulai dari part 1 fase 1.
        $this->login()
            ->assertJsonPath('remaining_attempts', 2)
            ->assertJsonPath('part', 1)
            ->assertJsonPath('current_phase', 1)
            ->assertJsonPath('total_remaining', 10);
    }

    public function test_akun_yang_dinonaktifkan_admin_tetap_ditolak(): void
    {
        $this->makeUser();
        User::where('nip', '123456')->update(['is_active' => false]);

        $this->login('123456', self::PASSWORD)->assertStatus(422);
    }

    // ---------------------------------------------------------------
    // Aturan B: Super Admin, Admin, Support
    // ---------------------------------------------------------------

    public function test_privileged_cooldown_bertingkat_5_10_20_40_lalu_mentok_60_menit(): void
    {
        $admin = $this->makeUser('777001', Rbac::ADMIN);

        $expected = [300, 600, 1200, 2400, 3600, 3600, 3600];
        foreach ($expected as $seconds) {
            $this->failTimes('777001', 2);
            $this->login('777001')
                ->assertStatus(429)
                ->assertJsonPath('lock_type', 'phase_timeout')
                ->assertJsonPath('retry_after', $seconds)
                ->assertJsonPath('total_remaining', null);
            $this->waitSeconds($seconds);
        }

        // Tidak pernah dikunci atau dinonaktifkan.
        $this->assertTrue($admin->fresh()->is_active);
        $this->assertNull($admin->fresh()->locked_at);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.auto_deactivated']);
    }

    public function test_privileged_login_berhasil_mereset_cooldown_ke_5_menit(): void
    {
        $this->makeUser('777002', Rbac::SUPPORT);

        $this->failTimes('777002', 2);
        $this->login('777002')->assertJsonPath('retry_after', 300);
        $this->waitSeconds(300);
        $this->failTimes('777002', 2);
        $this->login('777002')->assertJsonPath('retry_after', 600);
        $this->waitSeconds(600);

        $this->login('777002', self::PASSWORD)->assertOk();

        $this->failTimes('777002', 2);
        $this->login('777002')->assertJsonPath('retry_after', 300);
    }

    // ---------------------------------------------------------------
    // Batas IP, enumerasi, Turnstile, reaktivasi
    // ---------------------------------------------------------------

    public function test_batas_ip_20_per_5_menit_menolak_request_berikutnya(): void
    {
        // 20 NIP berbeda dari satu IP (tidak menyentuh batas per NIP).
        for ($i = 1; $i <= 20; $i++) {
            $this->login("9000{$i}")->assertStatus(422);
        }

        $this->login('900099')
            ->assertStatus(429)
            ->assertJsonPath('lock_type', 'ip_limit')
            ->assertHeader('Retry-After');

        $this->travel(301)->seconds();
        $this->login('900099')->assertStatus(422);
    }

    public function test_nip_tidak_terdaftar_mendapat_respons_identik(): void
    {
        $this->makeUser();

        $known   = [];
        $unknown = [];
        for ($i = 0; $i < 8; $i++) {
            $known   = $this->login('123456')->json();
            $unknown = $this->login('999999')->json();
            if (isset($known['retry_after'])) {
                $this->waitSeconds($known['retry_after']);
            }
        }

        $this->assertSame($known['message'], $unknown['message']);
        $this->assertSame($known['errors'], $unknown['errors']);
        $this->assertSame($known['lock_type'], $unknown['lock_type']);
        $this->assertSame($known['remaining_attempts'], $unknown['remaining_attempts']);
    }

    public function test_kegagalan_turnstile_tidak_dihitung(): void
    {
        $this->makeUser();

        $this->turnstileOk = false;
        $this->failTimes('123456', 6)->assertStatus(422);

        $this->turnstileOk = true;
        $this->login()->assertJsonPath('remaining_attempts', 2);
    }

    public function test_admin_mengaktifkan_ulang_membersihkan_lockout_dan_user_bisa_login(): void
    {
        $support = $this->makeUser('888001', Rbac::SUPPORT);
        $target  = $this->makeUser('123456', Rbac::STAFF);

        // Jalankan sampai nonaktif permanen.
        $this->failTimes('123456', 3);
        $this->waitSeconds(300);
        $this->failTimes('123456', 3);
        $this->waitSeconds(600);
        $this->failTimes('123456', 2);
        $this->waitSeconds(1800);
        $this->failTimes('123456', 3);
        $this->assertFalse($target->fresh()->is_active);

        Sanctum::actingAs($support, ['*']);
        $this->patchJson("/api/admin/users/{$target->id}/status", ['is_active' => true])->assertOk();

        $target->refresh();
        $this->assertTrue($target->is_active);
        $this->assertNull($target->locked_at);
        $this->assertNull($target->lock_reason);

        $this->app['auth']->forgetGuards();
        $this->login('123456', self::PASSWORD)->assertOk();
    }
}
