<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** Permission that used to allow paying => the new permission its holders receive. */
    private array $splits = [
        'baca hutang' => 'bayar hutang',
        'baca piutang' => 'bayar piutang',
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach ($this->splits as $source => $name) {
                $this->copyHolders($this->permissionId($source), $this->permissionId($name));
            }

            // Already checked by the menu and route but never created. Not granted to anyone.
            $this->permissionId('backup database');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // "backup database" stays: it may have existed before this migration.
        Permission::whereIn('name', $this->splits)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function permissionId(string $name): int
    {
        return Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'])->id;
    }

    private function copyHolders(int $fromId, int $toId): void
    {
        foreach (['model_has_permissions', 'role_has_permissions'] as $table) {
            $rows = DB::table($table)->where('permission_id', $fromId)->get()
                ->map(fn ($row) => ['permission_id' => $toId] + (array) $row);

            DB::table($table)->insertOrIgnore($rows->all());
        }
    }
};
