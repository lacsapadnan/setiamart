<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthorizeRoute;
use App\Models\Cashflow;
use App\Models\Kas;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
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

    private function warehouse(string $name): Warehouse
    {
        return Warehouse::create(['name' => $name, 'address' => 'Jl. Tes', 'phone' => '0812']);
    }

    private function kas(Warehouse $warehouse): Kas
    {
        return Kas::create(['type' => 'Kas Masuk', 'date' => now()->toDateString(), 'amount' => 5000, 'description' => 'x', 'invoice' => 'KAS.'.$warehouse->id, 'warehouse_id' => $warehouse->id]);
    }
}
