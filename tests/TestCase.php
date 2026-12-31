<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\Models\Permission;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /** Give a user permissions that a fresh test database does not have yet. */
    protected function allow(User $user, string ...$permissions): User
    {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        return $user->givePermissionTo($permissions);
    }

    protected function createNavbarPermissions(): void
    {
        // The navbar looks these up by name and fails when they do not exist.
        foreach (['baca absensi', 'baca gaji', 'baca hutang', 'baca inventory', 'baca pembelian', 'baca penjualan', 'baca piutang', 'baca retur', 'hapus gaji', 'kelola absensi', 'simpan gaji', 'update gaji'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }
}
