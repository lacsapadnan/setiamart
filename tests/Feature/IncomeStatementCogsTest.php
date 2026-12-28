<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IncomeStatementCogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cogs_converts_units_and_uses_the_branch_cost_price(): void
    {
        $inTown = Warehouse::create(['name' => 'Dalam Kota', 'address' => 'Jl. A', 'phone' => '081']);
        $outOfTown = Warehouse::create(['name' => 'Luar Kota', 'address' => 'Jl. B', 'phone' => '082']);
        DB::table('warehouses')->where('id', $outOfTown->id)->update(['isOutOfTown' => true]);

        $user = User::factory()->create(['warehouse_id' => $inTown->id]);
        $this->allow($user, 'baca laba rugi');
        $this->allow($user, 'lihat semua laba rugi');

        [$dus, $pak, $pcs] = array_map(fn ($name) => Unit::create(['name' => $name])->id, ['Dus', 'Pak', 'Pcs']);
        // pak_to_eceran 0 counts as 1.
        $product = Product::create([
            'group' => 'Test', 'name' => 'Produk Tes', 'isShow' => true,
            'unit_dus' => $dus, 'unit_pak' => $pak, 'unit_eceran' => $pcs,
            'dus_to_eceran' => 10, 'pak_to_eceran' => 0,
            'lastest_price_eceran' => 100, 'lastest_price_eceran_out_of_town' => 150,
        ]);

        $this->sell($user, $inTown, $product, 'lunas', [[$dus, 2], [$pak, 3], [$pcs, 0.5], [$pcs, 0]]); // 23.5 pcs
        $this->sell($user, $outOfTown, $product, 'lunas', [[$dus, 1]]); // 10 pcs
        $this->sell($user, $inTown, $product, 'piutang', [[$dus, 9]]); // not counted

        $all = $this->actingAs($user)->getJson(route('api.income-statement', ['all_branches' => 1]))->assertOk();
        $this->assertEqualsWithDelta(-3850, $all->json('cogs_data.total_cogs'), 0.001);
        $this->assertEqualsWithDelta(33.5, $all->json('cogs_data.cogs_by_product.0.quantity_sold_eceran'), 0.001);
        $this->assertEqualsWithDelta(3850 / 33.5, $all->json('cogs_data.cogs_by_product.0.cost_price'), 0.001);

        $one = $this->getJson(route('api.income-statement', ['all_branches' => 0, 'warehouse' => $inTown->id]))->assertOk();
        $this->assertEqualsWithDelta(-2350, $one->json('cogs_data.total_cogs'), 0.001);
    }

    public function test_sales_subtract_the_line_discount_once(): void
    {
        $warehouse = Warehouse::create(['name' => 'Cabang', 'address' => 'Jl. A', 'phone' => '081']);
        $user = User::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->allow($user, 'baca laba rugi');
        $this->allow($user, 'lihat semua laba rugi');

        $unit = Unit::create(['name' => 'Pcs'])->id;
        $product = Product::create([
            'group' => 'Test', 'name' => 'Produk Tes', 'isShow' => true,
            'unit_dus' => $unit, 'unit_pak' => $unit, 'unit_eceran' => $unit,
            'dus_to_eceran' => 1, 'pak_to_eceran' => 1, 'lastest_price_eceran' => 100,
        ]);

        // 600 x 1000 - 1200, then 0.5 x 1000 - 100. A fully returned line keeps its discount but sells nothing.
        $this->sell($user, $warehouse, $product, 'lunas', [[$unit, 600, 1200], [$unit, 0.5, 100], [$unit, 0, 5000]]);

        $response = $this->actingAs($user)->getJson(route('api.income-statement', ['all_branches' => 1]))->assertOk();
        $this->assertEqualsWithDelta(599200, $response->json('sales_data.total_revenue'), 0.001);
        $this->assertEqualsWithDelta(599200, $response->json('sales_data.sales_by_product.0.total_revenue'), 0.001);
        $this->assertEqualsWithDelta(600.5, $response->json('sales_data.sales_by_product.0.quantity_sold'), 0.001);
        $this->assertEqualsWithDelta(599200 - 60050, $response->json('gross_profit'), 0.001);
    }

    private function sell(User $user, Warehouse $warehouse, Product $product, string $status, array $lines): void
    {
        $sellId = DB::table('sells')->insertGetId([
            'cashier_id' => $user->id, 'customer_id' => Customer::firstOrCreate(['name' => 'Umum'])->id, 'warehouse_id' => $warehouse->id, 'order_number' => uniqid('PJ-'),
            'subtotal' => 0, 'grand_total' => 0, 'pay' => 0, 'change' => 0, 'transaction_date' => now()->toDateString(),
            'payment_method' => 'cash', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($lines as $line) {
            [$unitId, $quantity, $discount] = $line + [2 => 0];
            DB::table('sell_details')->insert([
                'sell_id' => $sellId, 'product_id' => $product->id, 'unit_id' => $unitId,
                'quantity' => $quantity, 'price' => 1000, 'diskon' => $discount,
            ]);
        }
    }
}
