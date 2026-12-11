<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit;
use App\Support\Rbac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditMaskingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $nip, string $name): User
    {
        return User::factory()->create(['nip' => $nip, 'name' => $name, 'role' => $role]);
    }

    public function test_aktivitas_super_admin_tampil_atas_nama_admin_di_audit_log(): void
    {
        $super = $this->user(Rbac::SUPER_ADMIN, '100001', 'Budi Super');
        $staff = $this->user(Rbac::STAFF, '200001', 'Staff Biasa');

        Audit::log('user.created', $staff, ['nip' => $staff->nip], $super);

        Sanctum::actingAs($super, ['*']);
        $row = $this->getJson('/api/audit-logs?action=user.created')->assertOk()->json('data.0');

        $this->assertSame(Rbac::ADMIN, $row['user']['role']);
        $this->assertSame('Admin', $row['user']['name']);
        $this->assertNull($row['user']['nip']);
        $this->assertNull($row['user_id']);
        $this->assertNotSame($super->id, $row['user_id']);
    }

    public function test_subject_super_admin_juga_tampil_sebagai_admin(): void
    {
        $super  = $this->user(Rbac::SUPER_ADMIN, '100002', 'Super Dua');
        $other  = $this->user(Rbac::SUPER_ADMIN, '100003', 'Super Tiga');
        $viewer = $this->user(Rbac::SUPER_ADMIN, '100004', 'Super Empat');

        Audit::log('user.updated', $other, ['nip' => $other->nip], $super);

        Sanctum::actingAs($viewer, ['*']);
        $row = $this->getJson('/api/audit-logs?action=user.updated')->assertOk()->json('data.0');

        $this->assertSame('Admin', $row['subject_label']);
        $this->assertSame(Rbac::ADMIN, $row['subject_role']);
        $this->assertNull($row['subject_id']);
    }

    public function test_aktivitas_login_super_admin_tetap_menampilkan_identitas_asli(): void
    {
        $super = $this->user(Rbac::SUPER_ADMIN, '100005', 'Super Lima');

        Audit::log('auth.login', null, [], $super);

        Sanctum::actingAs($super, ['*']);
        $row = $this->getJson('/api/audit-logs?action=auth.login')->assertOk()->json('data.0');

        $this->assertSame(Rbac::SUPER_ADMIN, $row['user']['role']);
        $this->assertSame('Super Lima', $row['user']['name']);
        $this->assertSame($super->id, $row['user_id']);
    }

    public function test_pencarian_nama_super_admin_tidak_membocorkan_identitas(): void
    {
        $super = $this->user(Rbac::SUPER_ADMIN, '100006', 'Rahasia Super');
        $staff = $this->user(Rbac::STAFF, '200002', 'Staff Dua');
        Audit::log('user.created', $staff, [], $super);

        Sanctum::actingAs($super, ['*']);
        $this->getJson('/api/audit-logs?q=Rahasia')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/audit-logs?q=100006')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_biasa_tidak_melihat_aktivitas_super_admin_selain_ubah_password(): void
    {
        $super = $this->user(Rbac::SUPER_ADMIN, '100007', 'Super Tujuh');
        $admin = $this->user(Rbac::ADMIN, '300001', 'Admin Biasa');
        $staff = $this->user(Rbac::STAFF, '200003', 'Staff Tiga');

        Audit::log('user.created', $staff, [], $super);
        Audit::log('user.password_reset', $staff, [], $super);

        Sanctum::actingAs($admin, ['*']);
        $rows = $this->getJson('/api/audit-logs')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('user.password_reset', $rows[0]['action']);
        $this->assertSame(Rbac::ADMIN, $rows[0]['user']['role']);
    }
}
