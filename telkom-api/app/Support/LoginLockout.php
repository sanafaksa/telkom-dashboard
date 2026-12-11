<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Perlindungan brute-force login.
 *
 * Lapisan 1 (per IP): 20 kegagalan per 5 menit per IP (kantor/NAT bersama).
 * Lapisan 2 (per NIP+IP): maksimal 5 percobaan per menit (jumlah diatur di Settings).
 *
 * Lapisan 3 (per NIP), dua aturan:
 *
 * A. Role biasa (staff, user, dan role lain selain yang di bawah):
 *    Part 1, fase 1: 3 gagal → cooldown 5 menit
 *    Part 1, fase 2: 3 gagal → cooldown 10 menit
 *    Part 1, fase 3: 2 gagal → cooldown 30 menit
 *    Part 2, fase 1: 3 gagal → akun nonaktif permanen (hanya Admin/IT Support yang bisa membuka)
 *    Total kuota 11 percobaan, total cooldown 45 menit.
 *
 * B. Role Super Admin, Admin, dan Support: tidak pernah dikunci atau dinonaktifkan.
 *    Setiap 3 gagal → cooldown 5, 10, 20, 40, lalu 60 menit dan seterusnya (maksimal 60 menit).
 *    Login berhasil mereset seluruh hitungan.
 *
 * State disimpan di Cache per NIP yang sudah dinormalisasi. NIP yang tidak terdaftar memakai
 * aturan A, sehingga respons tetap sama dan tidak membocorkan keberadaan akun.
 */
class LoginLockout
{
    public const IP_MAX        = 20;
    public const IP_DECAY_SEC  = 300;        // jendela batas IP (5 menit)
    public const STATE_TTL_SEC = 86400;     // state dihapus setelah 24 jam tanpa aktivitas
    public const LOCK_REASON   = 'brute_force';
    public const TOTAL_REGULAR = 11;

    /** Role dengan aturan B (cooldown bertingkat, tanpa penguncian akun). */
    public const PRIVILEGED_ROLES = [Rbac::SUPER_ADMIN, Rbac::ADMIN, Rbac::SUPPORT];

    /**
     * Tahapan aturan A. 'cooldown' null = akhir (nonaktif permanen).
     * part: 1 atau 2; fase: nomor fase di dalam part.
     */
    public const REGULAR_STAGES = [
        ['part' => 1, 'fase' => 1, 'size' => 3, 'cooldown' => 300],
        ['part' => 1, 'fase' => 2, 'size' => 3, 'cooldown' => 600],
        ['part' => 1, 'fase' => 3, 'size' => 2, 'cooldown' => 1800],
        ['part' => 2, 'fase' => 1, 'size' => 3, 'cooldown' => null],
    ];

    public const PRIVILEGED_BURST     = 3;
    public const PRIVILEGED_MAX_COOLDOWN = 3600;

    public static function normalize(string $nip): string
    {
        return strtolower(trim($nip));
    }

    public static function isPrivileged(?User $user): bool
    {
        return $user !== null && in_array($user->role, self::PRIVILEGED_ROLES, true);
    }

    private static function stateKey(string $nip): string
    {
        return 'login:state:' . self::normalize($nip);
    }

    private static function permKey(string $nip): string
    {
        return 'login:perm:' . self::normalize($nip);
    }

    private static function ipKey(?string $ip): string
    {
        return 'login-ip:' . ($ip ?? 'unknown');
    }

    private static function minuteKey(string $nip, ?string $ip): string
    {
        return 'login:nip-ip:' . self::normalize($nip) . '|' . ($ip ?? 'unknown');
    }

    private static function minuteMax(): int
    {
        return max(3, (int) Settings::get('login_max_attempts'));
    }

    /** @return array{stage:int, fails:int, total:int, locked_until:?int} */
    private static function state(string $nip): array
    {
        return Cache::get(self::stateKey($nip), ['stage' => 0, 'fails' => 0, 'total' => 0, 'locked_until' => null]);
    }

    private static function save(string $nip, array $state): void
    {
        Cache::put(self::stateKey($nip), $state, self::STATE_TTL_SEC);
    }

    /** Tahap aturan A untuk stage saat ini (stage terakhir ditahan di nilai maksimal). */
    private static function regularStage(array $state): array
    {
        return self::REGULAR_STAGES[min($state['stage'], count(self::REGULAR_STAGES) - 1)];
    }

    /** Jumlah percobaan dalam satu burst. */
    private static function burstSize(bool $privileged, array $state): int
    {
        return $privileged ? self::PRIVILEGED_BURST : self::regularStage($state)['size'];
    }

    /** Cooldown aturan B: 5, 10, 20, 40, lalu 60 menit (maksimal) untuk seterusnya. */
    private static function privilegedCooldown(int $cooldownsSoFar): int
    {
        return min(300 * (2 ** $cooldownsSoFar), self::PRIVILEGED_MAX_COOLDOWN);
    }

    /** Pandangan tampilan kuota untuk frontend, dihitung dari state. */
    public static function view(bool $privileged, array $state): array
    {
        if ($privileged) {
            return [
                'remaining'       => max(0, self::PRIVILEGED_BURST - $state['fails']),
                'size'            => self::PRIVILEGED_BURST,
                'part'            => null,
                'fase'            => null,
                'max_fase'        => null,
                'total_remaining' => null,
                'total_max'       => null,
            ];
        }

        $stage = self::regularStage($state);

        return [
            'remaining'       => max(0, $stage['size'] - $state['fails']),
            'size'            => $stage['size'],
            'part'            => $stage['part'],
            'fase'            => $stage['fase'],
            'max_fase'        => $stage['part'] === 1 ? 3 : 1,
            'total_remaining' => max(0, self::TOTAL_REGULAR - $state['total']),
            'total_max'       => self::TOTAL_REGULAR,
        ];
    }

    /**
     * Cek batas IP, batas per menit, status permanen, dan cooldown sebelum kredensial diperiksa.
     * Mengembalikan null jika boleh lanjut, atau data kuota (status 429/422) jika ditolak.
     */
    public static function precheck(string $nip, ?string $ip): ?array
    {
        if (RateLimiter::tooManyAttempts(self::ipKey($ip), self::IP_MAX)) {
            return self::payload(
                'Terlalu banyak percobaan login dari jaringan ini. Coba lagi nanti.',
                self::view(false, ['stage' => 0, 'fails' => 0, 'total' => 0]),
                retryAfter: RateLimiter::availableIn(self::ipKey($ip)),
                lockType: 'ip_limit',
            );
        }

        if (Cache::has(self::permKey($nip))) {
            return self::deactivated();
        }

        $privileged = self::isPrivileged(User::where('nip', $nip)->first());

        if (RateLimiter::tooManyAttempts(self::minuteKey($nip, $ip), self::minuteMax())) {
            return self::payload(
                'Terlalu banyak percobaan login. Coba lagi dalam 1 menit.',
                self::view($privileged, self::state($nip)),
                retryAfter: RateLimiter::availableIn(self::minuteKey($nip, $ip)),
                lockType: 'phase_timeout',
            );
        }

        $state = self::state($nip);
        if ($state['locked_until'] !== null && $state['locked_until'] > now()->timestamp) {
            $wait = $state['locked_until'] - now()->timestamp;

            return self::payload(
                self::cooldownMessage($wait),
                self::view($privileged, $state),
                retryAfter: $wait,
                lockType: 'phase_timeout',
            );
        }

        return null;
    }

    /**
     * Catat satu kegagalan kredensial (bukan kegagalan Turnstile).
     * Mengembalikan data kuota untuk respons 422 atau 429.
     */
    public static function recordFailure(string $nip, ?string $ip, ?User $user): array
    {
        RateLimiter::hit(self::ipKey($ip), self::IP_DECAY_SEC);
        RateLimiter::hit(self::minuteKey($nip, $ip), 60);

        $privileged = self::isPrivileged($user);
        $state      = self::state($nip);
        $state['fails']++;
        $state['total']++;

        // Burst belum habis.
        if ($state['fails'] < self::burstSize($privileged, $state)) {
            self::save($nip, $state);

            return self::payload(self::invalidMessage(), self::view($privileged, $state));
        }

        // Burst habis. Role biasa di tahap akhir: nonaktif permanen.
        if (!$privileged && self::regularStage($state)['cooldown'] === null) {
            return self::makePermanent($nip, $ip, $user);
        }

        $cooldown = $privileged
            ? self::privilegedCooldown($state['stage'])
            : self::regularStage($state)['cooldown'];

        $state = [
            'stage'        => $state['stage'] + 1,
            'fails'        => 0,
            'total'        => $state['total'],
            'locked_until' => now()->addSeconds($cooldown)->timestamp,
        ];
        self::save($nip, $state);

        Audit::log('auth.login_cooldown', null, ['nip' => $nip, 'detik' => $cooldown], $user);

        return self::payload(
            self::cooldownMessage($cooldown),
            self::view($privileged, $state),
            retryAfter: $cooldown,
            lockType: 'phase_timeout',
        );
    }

    /** Nonaktif permanen (aturan A, tahap akhir). Berlaku juga untuk NIP tidak terdaftar secara respons. */
    private static function makePermanent(string $nip, ?string $ip, ?User $user): array
    {
        Cache::forever(self::permKey($nip), true);
        Cache::forget(self::stateKey($nip));

        if ($user) {
            $user->forceFill([
                'is_active'   => false,
                'locked_at'   => now(),
                'lock_reason' => self::LOCK_REASON,
            ])->save();
            $user->tokens()->delete();

            Audit::log('auth.auto_deactivated', $user, [
                'nip'    => $user->nip,
                'ip'     => $ip,
                'at'     => now()->toIso8601String(),
                'alasan' => 'Gagal login 11 kali (part 2 habis)',
            ], $user);
        }

        return self::deactivated();
    }

    /** Respons untuk akun yang dinonaktifkan permanen oleh sistem. */
    public static function deactivated(): array
    {
        return self::payload(
            'Akun Anda dinonaktifkan permanen karena melebihi batas percobaan login. Hubungi Admin atau Support IT untuk aktivasi ulang.',
            self::view(false, ['stage' => count(self::REGULAR_STAGES) - 1, 'fails' => 0, 'total' => self::TOTAL_REGULAR]),
            lockType: 'account_deactivated',
            accountLocked: true,
        );
    }

    /** Login berhasil: seluruh hitungan dan cooldown direset. */
    public static function clear(string $nip, ?string $ip = null): void
    {
        Cache::forget(self::stateKey($nip));
        RateLimiter::clear(self::minuteKey($nip, $ip));
    }

    /** Dipanggil saat Admin/Support mengaktifkan kembali akun: seluruh state lockout dibersihkan. */
    public static function resetForReactivation(User $user): void
    {
        Cache::forget(self::stateKey($user->nip));
        Cache::forget(self::permKey($user->nip));
        $user->forceFill(['locked_at' => null, 'lock_reason' => null])->save();
    }

    public static function invalidMessage(): string
    {
        return 'NIP atau kata sandi salah.';
    }

    private static function cooldownMessage(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        return "Terlalu banyak percobaan gagal. Akun dikunci sementara selama {$minutes} menit.";
    }

    /** Payload kuota untuk frontend. */
    public static function payload(
        string $message,
        array $view,
        ?int $retryAfter = null,
        string $lockType = 'none',
        bool $accountLocked = false,
    ): array {
        return [
            'message'            => $message,
            'remaining_attempts' => $view['remaining'],
            'max_attempts'       => $view['size'],
            'part'               => $view['part'],
            'current_phase'      => $view['fase'],
            'max_phase'          => $view['max_fase'],
            'total_remaining'    => $view['total_remaining'],
            'total_max'          => $view['total_max'],
            'retry_after'        => $retryAfter,
            'account_locked'     => $accountLocked,
            'lock_type'          => $lockType,
        ];
    }
}
