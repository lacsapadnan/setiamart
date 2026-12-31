<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** Old name => new name. Renaming the row keeps everyone who has it. */
    private array $renames = [
        'item pendapatan kas' => 'baca item pendapatan kas',
        'item pengeluaran kas' => 'baca item pengeluaran kas',
    ];

    /** Permission that used to allow everything => the new permissions its holders receive. */
    private array $splits = [
        'baca item pendapatan kas' => ['simpan item pendapatan kas', 'update item pendapatan kas', 'hapus item pendapatan kas'],
        'baca item pengeluaran kas' => ['simpan item pengeluaran kas', 'update item pengeluaran kas', 'hapus item pengeluaran kas'],
        'baca mutasi' => ['simpan mutasi'],
        'baca settlement' => ['simpan settlement', 'hapus settlement'],
        'baca pindah stok' => ['simpan pindah stok', 'update pindah stok'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach ($this->renames as $old => $new) {
                Permission::where('name', $old)->update(['name' => $new]);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            foreach ($this->splits as $source => $names) {
                $sourceId = $this->permissionId($source);
                foreach ($names as $name) {
                    $this->copyHolders($sourceId, $this->permissionId($name));
                }
            }

            // Already checked by the code but never created. Not granted: "baca pindah stok" did not allow this delete.
            $this->permissionId('hapus pindah stok');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::transaction(function () {
            // "hapus pindah stok" stays: it may have existed before this migration.
            Permission::whereIn('name', array_merge(...array_values($this->splits)))->delete();

            foreach ($this->renames as $old => $new) {
                Permission::where('name', $new)->update(['name' => $old]);
            }
        });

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
