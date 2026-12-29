<?php

namespace Tests\Feature;

use App\Models\Cashflow;
use App\Models\Employee;
use App\Models\GoodsReceipt;
use App\Models\Kas;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Failures a user can cause must give a clear answer, not a 500, and must not lose data. */
class ErrorResponseTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private User $master;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true); // permissions are covered by RouteAuthorizationTest
        Role::firstOrCreate(['name' => 'master', 'guard_name' => 'web']);
        foreach (['baca absensi', 'baca gaji', 'baca hutang', 'baca inventory', 'baca pembelian', 'baca penerimaan barang', 'baca penjualan', 'baca pindah stok', 'baca piutang', 'baca retur', 'hapus gaji', 'kelola absensi', 'simpan gaji', 'update gaji'] as $name) { // the navbar needs these to exist
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->warehouse = Warehouse::create(['name' => 'Cabang A', 'address' => 'Jl. A', 'phone' => '021']);
        $this->master = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $this->master->assignRole('master');
        $this->actingAs($this->master)->from('/dashboard');
    }

    public function test_records_used_by_a_goods_receipt_are_kept_with_all_their_data(): void
    {
        $user = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $user->assignRole('master');
        $user->givePermissionTo('kelola absensi');
        $supplier = Supplier::create(['name' => 'PT Sumber']);
        GoodsReceipt::forceCreate(['receipt_number' => 'PB-1', 'receipt_date' => now(), 'supplier_id' => $supplier->id, 'warehouse_id' => $this->warehouse->id, 'user_id' => $user->id]);
        $cashflow = Cashflow::forceCreate(['user_id' => $user->id, 'warehouse_id' => $this->warehouse->id, 'for' => 'Kas', 'description' => 'x', 'in' => 1, 'out' => 0, 'payment_method' => 'cash']);

        foreach ([route('user.destroy', $user), route('supplier.destroy', $supplier), route('cabang.destroy', $this->warehouse)] as $url) {
            $this->delete($url)->assertRedirect('/dashboard')->assertSessionHas('error', fn ($message) => str_contains($message, 'masih dipakai'));
        }

        $this->assertModelExists($user);
        $this->assertModelExists($cashflow);
        $this->assertTrue($user->fresh()->hasDirectPermission('kelola absensi'));
        $this->assertTrue($user->fresh()->hasRole('master'));
        $this->assertModelExists($supplier);
        $this->assertModelExists($this->warehouse);
    }

    /** @return array<string, array{string, string}> */
    public static function branchData(): array
    {
        $columns = [
            'attendances.warehouse_id', 'cash_advances.warehouse_id', 'cashflows.warehouse_id', 'employees.warehouse_id', 'goods_receipts.warehouse_id',
            'inventories.warehouse_id', 'kas.warehouse_id', 'product_reports.warehouse_id', 'purchase_returs.warehouse_id', 'purchases.warehouse_id',
            'salary_payments.warehouse_id', 'salary_settings.warehouse_id', 'sell_returs.warehouse_id', 'sells.warehouse_id', 'send_stocks.from_warehouse',
            'send_stocks.to_warehouse', 'treasury_mutations.from_warehouse', 'users.warehouse_id',
        ];

        return array_combine($columns, array_map(fn ($column) => explode('.', $column), $columns));
    }

    #[DataProvider('branchData')]
    public function test_a_branch_with_data_in_any_table_is_kept(string $table, string $column): void
    {
        $branch = Warehouse::create(['name' => 'Cabang B', 'address' => 'Jl. B', 'phone' => '021']);
        $this->insertRow($table, [$column => $branch->id] + ($table === 'inventories' ? ['quantity' => -1] : []));

        $this->delete(route('cabang.destroy', $branch))->assertRedirect('/dashboard')->assertSessionHas('error');

        $this->assertModelExists($branch);
        $this->assertSame(1, DB::table($table)->where($column, $branch->id)->count());
    }

    public function test_a_branch_with_only_zero_stock_can_be_deleted(): void
    {
        $branch = Warehouse::create(['name' => 'Cabang B', 'address' => 'Jl. B', 'phone' => '021']);
        $this->insertRow('inventories', ['warehouse_id' => $branch->id, 'quantity' => 0]);

        $this->delete(route('cabang.destroy', $branch))->assertSessionHas('success');

        $this->assertModelMissing($branch);
        $this->assertSame(0, DB::table('inventories')->where('warehouse_id', $branch->id)->count());
    }

    /** Inserts a row with only the given values. Other required columns get MySQL's implicit default. */
    private function insertRow(string $table, array $values): void
    {
        $mode = DB::selectOne('select @@sql_mode as mode')->mode;
        DB::statement("set sql_mode = ''");
        DB::statement('set foreign_key_checks = 0');
        DB::table($table)->insert($values);
        DB::statement('set foreign_key_checks = 1');
        DB::statement('set sql_mode = ?', [$mode]);
    }

    public function test_an_unused_user_can_still_be_deleted(): void
    {
        $user = User::factory()->create(['warehouse_id' => $this->warehouse->id]);

        $this->delete(route('user.destroy', $user))->assertSessionHas('success');

        $this->assertModelMissing($user);
    }

    public function test_an_employee_with_attendance_is_kept_without_showing_sql(): void
    {
        $employee = Employee::create(['name' => 'Budi', 'warehouse_id' => $this->warehouse->id, 'isActive' => true]);
        // The testing schema has no attendances.employee_id, so raise MySQL's own error for a row that is still referenced.
        Employee::deleting(function () {
            $error = new \PDOException('SQLSTATE[23000]: 1451 Cannot delete or update a parent row');
            $error->errorInfo = ['23000', 1451, 'Cannot delete or update a parent row'];

            throw new QueryException('mysql', 'delete from employees', [], $error);
        });

        $this->delete(route('karyawan.destroy', $employee))->assertSessionHasErrors();

        $this->assertStringNotContainsString('SQLSTATE', session('errors')->first());
        $this->assertModelExists($employee);
    }

    public function test_salary_form_and_import_templates_open(): void
    {
        $this->get(route('gaji.create'))->assertOk();

        foreach (['produk', 'supplier', 'customer'] as $name) {
            $this->get(route("$name.template.download"))->assertOk()->assertDownload("template_import_$name.xlsx");
        }
    }

    /** @return array<string, array{string, string, int}> */
    public static function missingRecords(): array
    {
        return [
            'print penjualan' => ['get', '/penjualan/print/999999', 404],
            'print retur penjualan' => ['get', '/penjualan-retur/print/999999', 404],
            'print retur pembelian' => ['get', '/pembelian-retur/print/999999', 404],
            'print pindah stok' => ['get', '/pindah-stok/print/999999', 404],
            'bayar hutang' => ['get', '/bayar-hutang/999999', 404],
            'hapus permission' => ['delete', '/permission/999999', 404],
            'hapus retur pembelian' => ['delete', '/pembelian-retur/999999', 404],
            'hapus log' => ['delete', '/activity-log/999999', 404],
            'status karyawan' => ['post', '/karyawan/999999/toggle-active', 404],
            'keranjang pembelian' => ['delete', '/pembelian/cart/hapus/999999', 302],
            'keranjang retur jual' => ['delete', '/penjualan-retur/cart/hapus/999999', 302],
            'keranjang retur beli' => ['delete', '/pembelian-retur/cart/hapus/999999', 302],
            'hapus draft pindah stok' => ['delete', '/pindah-stok-draft/999999', 302],
            'selesaikan draft pindah stok' => ['post', '/pindah-stok-draft/999999/complete', 302],
        ];
    }

    #[DataProvider('missingRecords')]
    public function test_a_record_that_is_gone_is_not_a_server_error(string $method, string $url, int $status): void
    {
        $response = $this->$method($url)->assertStatus($status);

        $this->assertStringNotContainsString('No query results', (string) session('error'));
        if ($response->headers->get('content-type') === 'application/json') {
            $this->assertStringNotContainsString('No query results', $response->getContent());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function emptyForms(): array
    {
        return [
            'kas' => ['/simpan-kas', 'date'],
            'role' => ['/role-permission', 'name'],
            'simpan retur' => ['/penjualan-retur', 'sell_id'],
            'konfirmasi retur jual' => ['/konfirmReturn', 'selectedIds'],
            'konfirmasi retur beli' => ['/konfirmReturnPembelian', 'selectedIds'],
            'keranjang pembelian' => ['/pembelian/cart', 'requests'],
            'keranjang retur beli' => ['/pembelian-retur/cart', 'input_requests'],
        ];
    }

    #[DataProvider('emptyForms')]
    public function test_an_empty_form_gives_a_validation_message(string $url, string $field): void
    {
        $this->postJson($url)->assertStatus(422)->assertJsonValidationErrors($field);
    }

    public function test_kas_needs_a_real_type(): void
    {
        $kas = ['date' => now()->toDateString(), 'invoice' => 'KAS.1', 'amount' => 1000];

        $this->post(route('simpan-kas'), [...$kas, 'type' => 'Pilih Tipe'])->assertSessionHasErrors('type');

        $this->assertSame(0, Kas::count());

        $this->post(route('simpan-kas'), [...$kas, 'type' => 'Kas Masuk'])->assertSessionHas('success'); // the item is optional
        $this->assertSame(1, Kas::count());
    }

    public function test_the_user_form_still_saves_role_and_permissions(): void
    {
        $user = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $form = ['name' => 'Baru', 'email' => $user->email, 'warehouse_id' => $this->warehouse->id, 'permissions' => ['kelola absensi']];

        $this->get(route('user.edit', $user))->assertOk(); // has no role yet
        $this->put(route('user.update', $user), $form)->assertSessionHasErrors('role');
        $this->put(route('user.update', $user), [...$form, 'role' => (string) Role::findByName('master')->id])->assertSessionHasNoErrors();

        $user = $user->fresh();
        $this->assertSame('Baru', $user->name);
        $this->assertTrue($user->hasRole('master') && $user->hasDirectPermission('kelola absensi'));
    }

    public function test_a_user_without_role_and_branch_can_open_pages(): void
    {
        $this->actingAs(User::factory()->create(['warehouse_id' => null]));

        $urls = ['/dashboard', '/penjualan', '/penjualan-retur', '/penjualan-retur/create', '/pembelian', '/pembelian-retur', '/pembelian-retur/create', '/settlement', '/mutasi-kas', '/laporan', '/produk/laporan',
            '/penjualan/api/data', '/piutang/api/data', '/penjualan-retur/api/data', '/penjualan/retur/api/data', '/penjualan-retur/api/dataBySaleId/1', '/pembelian-retur/api/data', '/pembelian/retur/api/data',
            '/pembelian-retur/api/dataByPurchaseId/1', '/kas/api/data', '/inventory/api/data', '/laporan-produk/api/data', '/pindah-stok-draft/api/data'];
        $failed = array_filter($urls, fn ($url) => $this->get($url)->status() !== 200);

        $this->assertSame([], array_values($failed));
        $this->get('/penjualan/999999')->assertNotFound();
        $this->get('/pembelian/999999')->assertNotFound();
    }

    public function test_early_returns_close_their_transaction(): void
    {
        $level = DB::transactionLevel();

        $this->delete('/pembelian/999999');
        $this->assertSame($level, DB::transactionLevel(), 'hapus pembelian');
        $this->post('/bayar-hutang', ['debt_id' => 999999]);
        $this->assertSame($level, DB::transactionLevel(), 'bayar hutang');
        $this->post('/settlement');
        $this->assertSame($level, DB::transactionLevel(), 'settlement');
        $this->post('/pindah-stok');
        $this->assertSame($level, DB::transactionLevel(), 'pindah stok');
    }
}
