<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use App\Support\LoginLockout;
use App\Support\Maintenance;
use App\Support\Rbac;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate([
            'nip'                    => 'required|string|max:30',
            'password'               => 'required|string|max:255',
            'cf-turnstile-response'  => 'required|string',
        ]);

        $nip = trim($data['nip']);
        $ip  = $request->ip();

        // Batas IP, batas per NIP+IP, dan timeout fase dicek sebelum kredensial diperiksa.
        if ($blocked = LoginLockout::precheck($nip, $ip)) {
            return $this->quotaResponse($blocked, in_array($blocked['lock_type'], ['phase_timeout', 'ip_limit'], true) ? 429 : 422);
        }

        // Kegagalan Turnstile tidak dihitung sebagai percobaan gagal (bukan tebakan password).
        if (!$this->verifyTurnstile($data['cf-turnstile-response'], $ip)) {
            throw ValidationException::withMessages([
                'nip' => 'Verifikasi keamanan gagal. Silakan coba lagi.',
            ]);
        }

        $user = User::where('nip', $nip)->first();

        if (!$user || !Hash::check($data['password'], $user->password)) {
            Audit::log('auth.login_failed', null, ['nip' => $nip], $user);
            $quota = LoginLockout::recordFailure($nip, $ip, $user);

            return $this->quotaResponse($quota, $quota['lock_type'] === 'phase_timeout' ? 429 : 422);
        }

        if (!$user->is_active) {
            Audit::log('auth.login_blocked', null, ['reason' => 'inactive'], $user);

            // Nonaktif permanen otomatis (brute force) memakai pesan kuota; nonaktif manual memakai pesan biasa.
            if ($user->lock_reason === LoginLockout::LOCK_REASON) {
                return $this->quotaResponse(LoginLockout::deactivated(), 422);
            }

            throw ValidationException::withMessages([
                'nip' => 'Akun Anda dinonaktifkan. Hubungi administrator.',
            ]);
        }

        LoginLockout::clear($nip, $ip);

        Maintenance::activateIfDue();

        // Saat mode pemeliharaan aktif, hanya Super Admin, Admin, dan Support (IT Support) yang boleh masuk.
        if (!in_array($user->role, Rbac::MAINTENANCE_EXEMPT_ROLES, true) && Settings::get('maintenance_mode')) {
            throw ValidationException::withMessages([
                'nip' => Settings::get('maintenance_message'),
            ]);
        }

        if (Settings::get('single_session')) {
            $user->tokens()->where('name', User::SESSION_TOKEN)->delete();
        }

        // Idle timeout yang sama untuk semua role (lihat AppServiceProvider).
        $expiresAt = now()->addMinutes(Settings::get('session_idle_minutes'));
        $token = $user->createToken(User::SESSION_TOKEN, ['*'], $expiresAt)->plainTextToken;

        $user->forceFill(['last_login_at' => now()])->save();

        Audit::log('auth.login', null, [], $user);

        return response()->json([
            'token'      => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'user'       => self::payload($user),
        ]);
    }

    /**
     * Respons gagal login. `errors.nip` tetap ada agar klien lama tetap berfungsi;
     * field kuota (remaining_attempts, current_phase, retry_after, lock_type, ...) ditambahkan di level atas.
     */
    private function quotaResponse(array $quota, int $status)
    {
        $body = [
            'message' => $quota['message'],
            'errors'  => ['nip' => [$quota['message']]],
            ...collect($quota)->except('message')->all(),
        ];

        $response = response()->json($body, $status);
        if (!empty($quota['retry_after'])) {
            $response->headers->set('Retry-After', (string) $quota['retry_after']);
        }

        return $response;
    }

    public function me(Request $request)
    {
        return response()->json(self::payload($request->user()));
    }

    public function logout(Request $request)
    {
        Audit::log('auth.logout');

        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Berhasil keluar.']);
    }

    private function verifyTurnstile(string $token, ?string $ip): bool
    {
        $response = Http::asForm()
            ->timeout(10)
            ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret'   => config('services.turnstile.secret'),
                'response' => $token,
                'remoteip' => $ip,
            ]);

        return $response->successful() && $response->json('success') === true;
    }

    /** Data user untuk client. Permission selalu dihitung server dari role di database. */
    public static function payload(User $user): array
    {
        return [
            ...$user->only(['id', 'name', 'email', 'nip', 'role', 'is_active']),
            'role_label'   => Rbac::label($user->role),
            'permissions'  => $user->permissions(),
            'announcement' => Settings::get('announcement'),
        ];
    }
}
