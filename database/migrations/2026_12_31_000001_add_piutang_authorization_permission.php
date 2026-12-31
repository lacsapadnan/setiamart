<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $permissionId = Permission::firstOrCreate(['name' => 'otorisasi piutang', 'guard_name' => 'web'])->id;

            // Only master users could authorize until now, so they keep it, as a permission of their own.
            $rows = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', 'master')
                ->where('model_type', (new User)->getMorphClass())
                ->get(['model_type', 'model_id'])
                ->map(fn ($row) => ['permission_id' => $permissionId] + (array) $row);

            DB::table('model_has_permissions')->insertOrIgnore($rows->all());
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'otorisasi piutang')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
