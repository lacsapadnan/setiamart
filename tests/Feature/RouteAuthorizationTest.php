<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthorizeRoute;
use App\Models\Cashflow;
use App\Models\Employee;
use App\Models\Kas;
use App\Models\KasIncomeItem;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RouteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private User $cashier;

    private User $master;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'kasir', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'master', 'guard_name' => 'web']);
        $this->warehouse = $this->warehouse('Cabang A');
        $this->cashier = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $this->cashier->assignRole('kasir');
        $this->master = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $this->master->assignRole('master');
    }

    public function test_every_signed_in_route_is_in_the_permission_map(): void
    {
        $open = ['dashboard', 'profile.edit', 'profile.update', 'profile.destroy', 'logout', 'password.confirm', 'password.update', 'verification.notice', 'verification.verify', 'verification.send'];
        $unprotected = [];

        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (! in_array('auth', $middleware, true) || in_array($route->getName(), $open, true) || $route->uri() === 'confirm-password') {
                continue;
            }
            if (! in_array(AuthorizeRoute::class, $middleware, true) || AuthorizeRoute::permissionsFor($route->getActionName()) === null) {
                $unprotected[] = $route->uri().' '.$route->getActionName();
            }
        }

        $this->assertSame([], $unprotected);
    }

    public function test_cashier_cannot_change_users_or_roles(): void
    {
        $password = $this->master->password;
        $masterRole = (string) Role::findByName('master')->id;
        $this->actingAs($this->cashier);

        $this->put(route('user.update', $this->cashier), ['role' => $masterRole])->assertForbidden();
        $this->put(route('user.update', $this->master), ['role' => $masterRole, 'password' => 'diganti123'])->assertForbidden();
        $this->post(route('user.store'), ['name' => 'x', 'email' => 'x@example.com', 'password' => 'password', 'role' => $masterRole])->assertForbidden();
        $this->delete(route('user.destroy', $this->master))->assertForbidden();
        $this->post(route('role-permission.store'), ['name' => 'baru'])->assertForbidden();
        $this->getJson(route('api.user'))->assertForbidden();

        $this->assertTrue($this->cashier->fresh()->hasExactRoles('kasir'));
        $this->assertSame($password, $this->master->fresh()->password);
        $this->assertSame(2, User::count());
    }

    public function test_user_with_permission_can_still_manage_users(): void
    {
        $this->allow($this->master, 'update user');

        $this->actingAs($this->master)
            ->put(route('user.update', $this->cashier), ['role' => (string) Role::findByName('kasir')->id, 'name' => 'Baru'])
            ->assertRedirect(route('user.index'));

        $this->assertSame('Baru', $this->cashier->fresh()->name);
    }

    public function test_cashier_can_still_change_own_password(): void
    {
        $this->actingAs($this->cashier)
            ->put(route('newpassword.update', $this->cashier), ['current_password' => 'password', 'password' => 'diganti123'])
            ->assertRedirect(route('dashboard'));

        $this->assertTrue(Hash::check('diganti123', $this->cashier->fresh()->password));
    }

    public function test_cashier_without_permission_cannot_delete_cashflow(): void
    {
        $cashflow = Cashflow::create(['warehouse_id' => $this->warehouse->id, 'for' => 'Kas Masuk', 'description' => 'x', 'in' => 5, 'out' => 0, 'payment_method' => 'cash']);

        $this->actingAs($this->allow($this->cashier, 'baca laporan'))->delete(route('laporan.destroy', $cashflow->id))->assertForbidden();

        $this->assertNotNull($cashflow->fresh());
    }

    public function test_cashier_can_only_change_kas_of_own_branch(): void
    {
        $this->allow($this->cashier, 'update kas', 'hapus kas');
        $own = $this->kas($this->warehouse);
        $other = $this->kas($this->warehouse('Cabang B'));
        $this->actingAs($this->cashier);

        $this->get(route('kas.edit', $other))->assertForbidden();
        $this->put(route('kas.update', $other), ['type' => 'Kas Masuk', 'amount' => 1])->assertForbidden();
        $this->delete(route('kas.destroy', $other))->assertForbidden();
        $this->get(route('kas.edit', $own))->assertOk();
        $this->delete(route('kas.destroy', $own));

        $this->assertSame([$other->id], Kas::pluck('id')->all());

        $this->actingAs($this->allow($this->master, 'update kas'))->get(route('kas.edit', $other))->assertOk();
    }

    public function test_master_password_guesses_are_limited_per_user(): void
    {
        $this->actingAs($this->allow($this->cashier, 'simpan penjualan'));
        $guess = fn (string $password) => $this->postJson(route('validate-master-password'), ['user_id' => $this->master->id, 'password' => $password]);

        foreach (range(1, 4) as $i) {
            $guess('salah')->assertOk()->assertJson(['status' => 'failed']);
        }
        $guess('password')->assertOk()->assertJson(['status' => 'success']); // clears the count

        foreach (range(1, 5) as $i) {
            $guess('salah')->assertOk();
        }
        $guess('password')->assertStatus(429)->assertJson(['status' => 'failed']);

        $other = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $this->actingAs($this->allow($other, 'simpan penjualan'));
        $guess('password')->assertOk()->assertJson(['status' => 'success']);

        $this->travel(16)->minutes();
        $this->actingAs($this->cashier);
        $guess('password')->assertOk()->assertJson(['status' => 'success']);
    }

    public function test_read_permission_alone_cannot_change_split_modules(): void
    {
        $this->createNavbarPermissions();
        $this->allow($this->cashier, 'baca item pendapatan kas', 'baca item pengeluaran kas', 'baca mutasi', 'baca settlement', 'baca pindah stok');
        $this->actingAs($this->cashier);

        foreach (['kas-income-item', 'kas-expense-item', 'mutasi-kas', 'settlement', 'pindah-stok', 'pindah-stok-draft'] as $route) {
            $this->getJson(route("api.$route"))->assertOk();
            $this->get(route("$route.index"))->assertOk();
            $this->post(route("$route.store"))->assertForbidden();
            $this->delete(route("$route.destroy", 1))->assertForbidden();
        }
        $this->get(route('settlement.create'))->assertOk();
        $this->post(route('settlement.actionStore'))->assertForbidden();
        $this->put(route('kas-income-item.update', 1))->assertForbidden();
        $this->put(route('kas-expense-item.update', 1))->assertForbidden();
        $this->get(route('pindah-stok.create'))->assertForbidden();
        $this->post(route('pindah-stok-draft.complete', 1))->assertForbidden();
    }

    public function test_each_item_permission_opens_only_its_own_action(): void
    {
        $this->actingAs($this->allow($this->cashier, 'simpan item pendapatan kas'));
        $this->post(route('kas-income-item.store'), ['name' => 'Sewa'])->assertRedirect();
        $item = KasIncomeItem::where('name', 'Sewa')->sole();

        $this->delete(route('kas-income-item.destroy', $item))->assertForbidden();
        $this->post(route('kas-expense-item.store'), ['name' => 'Listrik'])->assertForbidden();

        $this->actingAs($this->allow($this->cashier, 'hapus item pendapatan kas'));
        $this->delete(route('kas-income-item.destroy', $item))->assertRedirect();
        $this->assertNull($item->fresh());
    }

    public function test_permission_split_keeps_existing_access(): void
    {
        $migration = require database_path('migrations/2026_12_29_000001_split_coarse_permissions.php');
        $migration->down();
        $this->allow($this->cashier, 'item pendapatan kas', 'baca pindah stok');
        Role::findByName('master')->givePermissionTo('baca settlement');

        $migration->up();

        $this->assertEqualsCanonicalizing([
            'baca item pendapatan kas', 'simpan item pendapatan kas', 'update item pendapatan kas', 'hapus item pendapatan kas',
            'baca pindah stok', 'simpan pindah stok', 'update pindah stok',
        ], $this->cashier->fresh()->getAllPermissions()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(
            ['baca settlement', 'simpan settlement', 'hapus settlement'],
            $this->master->fresh()->getAllPermissions()->pluck('name')->all()
        );
    }

    public function test_paying_debt_needs_its_own_permission(): void
    {
        $this->createNavbarPermissions();
        $this->actingAs($this->allow($this->cashier, 'baca hutang', 'baca piutang'));

        $this->get(route('hutang'))->assertOk()->assertDontSee('href="bayar-hutang/', false)->assertDontSee('detailPaymentLink');
        $this->get(route('piutang'))->assertOk()->assertDontSee('onclick="openPaymentModal', false);
        $this->get(route('bayar-hutang-page', 1))->assertForbidden();
        $this->post(route('bayar-hutang'))->assertForbidden();
        $this->post(route('bayar-piutang'))->assertForbidden();

        $this->actingAs($this->allow($this->cashier, 'bayar hutang', 'bayar piutang'));
        $this->get(route('hutang'))->assertSee('href="bayar-hutang/', false)->assertSee('detailPaymentLink');
        $this->get(route('piutang'))->assertSee('onclick="openPaymentModal', false);
        $this->assertNotSame(403, $this->post(route('bayar-hutang'))->status());
        $this->assertNotSame(403, $this->post(route('bayar-piutang'))->status());
    }

    public function test_buttons_are_hidden_without_their_permission(): void
    {
        $this->createNavbarPermissions();
        $add = 'data-bs-target="#kt_modal_1"';

        // route, permission to open the page, permission for the button, text of the button
        foreach ([
            ['user.index', 'baca user', 'simpan user', $add],
            ['user.index', 'baca user', 'update user', '/${data}/edit'],
            ['user.index', 'baca user', 'hapus user', '<form action="${routeUrl}"'],
            ['permission.index', 'baca permission', 'simpan permission', $add],
            ['permission.index', 'baca permission', 'hapus permission', '<form action="${routeUrl}"'],
            ['role-permission.index', 'baca role', 'simpan role', $add],
            ['kas.index', 'baca kas', 'simpan kas', 'btn-primary" data-bs-toggle="modal" '.$add],
            ['penjualan-retur.index', 'baca retur', 'simpan retur', 'Tambah retur'],
            ['gaji.index', 'baca gaji', 'simpan gaji', 'Tambah Pembayaran'],
            ['salary-settings.index', 'baca gaji', 'simpan gaji', 'Tambah Data Gaji'],
            ['attendance.index', 'kelola absensi', 'update absensi', 'btn-warning edit-btn'],
            ['attendance.index', 'kelola absensi', 'hapus absensi', 'btn-danger delete-btn'],
            ['attendance.recap', 'baca absensi', 'update absensi', 'btn-primary btn-edit'],
            ['attendance.recap', 'baca absensi', 'hapus absensi', 'btn-danger btn-delete'],
            ['penjualan-draft.index', 'baca draft', 'update penjualan', 'Lanjutkan Transaksi'],
            ['pembelian-draft.index', 'baca draft', 'update pembelian', 'Lanjutkan Transaksi'],
            ['penjualan-retur.index', 'baca retur', 'baca penjualan', route('produk.laporan')],
        ] as [$route, $read, $action, $button]) {
            $user = $this->allow(User::factory()->create(['warehouse_id' => $this->warehouse->id])->assignRole('kasir'), $read);

            $this->assertStringNotContainsString($button, $this->actingAs($user)->get(route($route))->assertOk()->getContent(), "$route without $action");
            $this->allow($user, $action);
            $this->assertStringContainsString($button, $this->actingAs($user)->get(route($route))->assertOk()->getContent(), "$route with $action");
        }
    }

    public function test_salary_row_buttons_follow_permissions(): void
    {
        $row = (new SalaryPayment)->forceFill(['id' => 1])->setRelation('employee', (new Employee)->forceFill(['name' => 'Budi']));
        $this->actingAs($this->allow($this->cashier, 'baca gaji'));
        $render = fn (string $view, ?string $status = null) => view($view, ['row' => $row->forceFill(['status' => $status])])->render();
        $buttons = ['draft' => ['Edit', 'Hitung', 'Hapus'], 'calculated' => ['Setujui'], 'approved' => ['Tandai Dibayar']];

        foreach ($buttons as $status => $labels) {
            $this->assertDoesNotMatchRegularExpression('/<(a|button) /', $render('pages.salary.actions', $status));
        }
        $this->assertDoesNotMatchRegularExpression('/<(a|button) /', $render('pages.salary.settings.actions'));

        $this->allow($this->cashier, 'update gaji', 'hapus gaji', 'approve gaji');
        foreach ($buttons as $status => $labels) {
            foreach ($labels as $label) {
                $this->assertMatchesRegularExpression("/<\/i>\s+$label\s+<\//", $render('pages.salary.actions', $status));
            }
        }
        $this->assertSame(2, preg_match_all('/<(a|button) /', $render('pages.salary.settings.actions')));
    }

    public function test_payment_permissions_are_copied_and_backup_is_not_granted(): void
    {
        $migration = require database_path('migrations/2026_12_29_000002_add_payment_and_backup_permissions.php');
        $migration->down();
        $this->allow($this->cashier, 'baca hutang');
        $this->allow($this->master, 'baca piutang');

        $migration->up();

        $this->assertEqualsCanonicalizing(['baca hutang', 'bayar hutang'], $this->cashier->fresh()->getAllPermissions()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['baca piutang', 'bayar piutang'], $this->master->fresh()->getAllPermissions()->pluck('name')->all());
        $this->assertTrue(Permission::where('name', 'backup database')->exists());
    }

    private function createNavbarPermissions(): void
    {
        // The navbar looks these up by name and fails when they do not exist.
        foreach (['baca absensi', 'baca gaji', 'baca hutang', 'baca inventory', 'baca pembelian', 'baca penjualan', 'baca piutang', 'baca retur', 'hapus gaji', 'kelola absensi', 'simpan gaji', 'update gaji'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    private function warehouse(string $name): Warehouse
    {
        return Warehouse::create(['name' => $name, 'address' => 'Jl. Tes', 'phone' => '0812']);
    }

    private function kas(Warehouse $warehouse): Kas
    {
        return Kas::create(['type' => 'Kas Masuk', 'date' => now()->toDateString(), 'amount' => 5000, 'description' => 'x', 'invoice' => 'KAS.'.$warehouse->id, 'warehouse_id' => $warehouse->id]);
    }
}
