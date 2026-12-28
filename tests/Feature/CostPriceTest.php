<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Sell;
use App\Models\SellCart;
use App\Models\SellCartDraft;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CostPriceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CostPriceTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $inTown;

    private Warehouse $outOfTown;

    private User $user;

    private Product $product;

    private int $dus;

    private int $pak;

    private int $pcs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inTown = Warehouse::create(['name' => 'Dalam Kota', 'address' => 'Jl. A', 'phone' => '081']);
        $this->outOfTown = Warehouse::create(['name' => 'Luar Kota', 'address' => 'Jl. B', 'phone' => '082']);
        DB::table('warehouses')->where('id', $this->outOfTown->id)->update(['isOutOfTown' => true]);
        $this->user = User::factory()->create(['warehouse_id' => $this->inTown->id]);
        $this->allow($this->user, 'baca laba rugi', 'lihat semua laba rugi');

        [$this->dus, $this->pak, $this->pcs] = array_map(fn ($name) => Unit::create(['name' => $name])->id, ['Dus', 'Pak', 'Pcs']);
        $this->product = $this->product(['dus_to_eceran' => 10, 'pak_to_eceran' => 5]);
    }

    public function test_cost_comes_from_the_last_valid_purchase_before_the_sale(): void
    {
        $this->purchase('2026-01-01', $this->dus, 1000);                                          // 100
        $this->purchase('2026-01-02', $this->pak, 600);                                           // 120
        $this->purchase('2026-01-03', $this->pcs, 100, ['subtotal' => 1000, 'potongan' => 100]);  // 90
        $this->purchase('2026-01-04', $this->pcs, 110, ['subtotal' => 1000, 'potongan' => 300]);  // over 20%: not a price cut
        $this->purchase('2026-01-05', $this->pcs, 0);                                             // free goods
        $this->purchase('2026-01-06', $this->pcs, 999, ['status' => 'draft']);
        $this->purchase('2026-01-07', $this->pcs, 200, ['warehouse_id' => $this->outOfTown->id]);

        $this->assertNull($this->costAt('2025-12-31 00:00:00'));
        $this->assertEqualsWithDelta(100, $this->costAt('2026-01-01 23:00:00'), 0.0001);
        $this->assertEqualsWithDelta(120, $this->costAt('2026-01-02 23:00:00'), 0.0001);
        $this->assertEqualsWithDelta(90, $this->costAt('2026-01-03 23:00:00'), 0.0001);
        $this->assertEqualsWithDelta(110, $this->costAt('2026-01-08 00:00:00'), 0.0001);
        // Out of town: its own purchases first, in-town ones until there are any.
        $this->assertEqualsWithDelta(110, $this->costAt('2026-01-06 23:00:00', true), 0.0001);
        $this->assertEqualsWithDelta(200, $this->costAt('2026-01-08 00:00:00', true), 0.0001);
    }

    public function test_purchase_with_an_empty_conversion_is_skipped(): void
    {
        $product = $this->product(['dus_to_eceran' => 0, 'pak_to_eceran' => 5]);
        $this->purchase('2026-01-01', $this->pcs, 100, [], $product);
        $this->purchase('2026-01-02', $this->dus, 5000, [], $product);

        $this->assertEqualsWithDelta(100, $this->costAt('2026-01-03 00:00:00', false, $product), 0.0001);
    }

    public function test_checkout_stores_the_cost_and_a_later_purchase_does_not_change_it(): void
    {
        $this->purchase(now()->subDay()->toDateString(), $this->dus, 1000);
        $unbought = $this->product(['lastest_price_eceran' => 70]);

        foreach ([$this->product, $unbought] as $product) {
            Inventory::create(['warehouse_id' => $this->inTown->id, 'product_id' => $product->id, 'quantity' => 100]);
            SellCart::create(['cashier_id' => $this->user->id, 'product_id' => $product->id, 'unit_id' => $this->pcs, 'quantity' => 2, 'price' => 1000, 'diskon' => 0]);
        }

        $this->allow($this->user, 'simpan penjualan');
        $this->actingAs($this->user)->post(route('penjualan.store'), $this->checkout(4000))->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(100, $this->storedCost($this->product), 0.0001);
        $this->assertEqualsWithDelta(70, $this->storedCost($unbought), 0.0001);

        $this->product->update(['lastest_price_eceran' => 500]);
        $unbought->update(['lastest_price_eceran' => 500]);
        $report = $this->getJson(route('api.income-statement', ['all_branches' => 1]))->assertOk();
        $this->assertEqualsWithDelta(-340, $report->json('cogs_data.total_cogs'), 0.001);
    }

    public function test_completing_a_draft_stores_the_cost(): void
    {
        $this->purchase(now()->subDay()->toDateString(), $this->dus, 1000);
        Inventory::create(['warehouse_id' => $this->inTown->id, 'product_id' => $this->product->id, 'quantity' => 100]);
        $sellId = $this->sell('draft', now()->toDateTimeString(), []);
        SellCartDraft::create(['sell_id' => $sellId, 'cashier_id' => $this->user->id, 'product_id' => $this->product->id, 'unit_id' => $this->pcs, 'quantity' => 2, 'price' => 1000, 'diskon' => 0]);

        $this->allow($this->user, 'update penjualan');
        $this->actingAs($this->user)->put(route('penjualan-draft.update', $sellId), $this->checkout(2000))->assertSessionHasNoErrors();

        $this->assertSame('lunas', Sell::find($sellId)->status);
        $this->assertEqualsWithDelta(100, $this->storedCost($this->product), 0.0001);
    }

    public function test_report_for_one_user_stops_at_gross_profit(): void
    {
        $this->sell('lunas', now()->toDateTimeString(), [[$this->pcs, 2]]);

        $one = $this->actingAs($this->user)->getJson(route('api.income-statement', ['all_branches' => 1, 'user_id' => $this->user->id]))->assertOk();
        $this->assertNotNull($one->json('gross_profit'));
        foreach (['stock_burden', 'operating_expenses', 'net_income'] as $key) {
            $this->assertNull($one->json($key));
        }

        $all = $this->getJson(route('api.income-statement', ['all_branches' => 1]))->assertOk();
        foreach (['stock_burden', 'operating_expenses', 'net_income'] as $key) {
            $this->assertNotNull($all->json($key));
        }
    }

    public function test_command_fills_old_sales_and_can_run_again(): void
    {
        $this->purchase('2026-01-01', $this->dus, 1000);
        $this->purchase('2026-02-01', $this->dus, 3000);
        $this->sell('lunas', '2026-01-15 10:00:00', [[$this->dus, 1]]);
        $this->sell('piutang', '2026-02-15 10:00:00', [[$this->pcs, 1]]);
        $this->sell('lunas', '2025-12-15 10:00:00', [[$this->pcs, 1]]); // outside the range
        $costs = fn () => DB::table('sell_details')->orderBy('id')->pluck('cost_price')->map(fn ($cost) => $cost === null ? null : (float) $cost)->all();
        $range = ['--from' => '2026-01-01', '--to' => '2026-02-28'];

        $this->artisan('sells:fill-cost-price')->assertFailed();
        $this->artisan('sells:fill-cost-price', $range + ['--dry-run' => true])->expectsOutputToContain('akan diubah: 2')->assertSuccessful();
        $this->assertSame([null, null, null], $costs());

        $this->artisan('sells:fill-cost-price', $range)->expectsOutputToContain('diubah: 2')->assertSuccessful();
        $this->assertSame([100.0, 300.0, null], $costs());
        $this->artisan('sells:fill-cost-price', $range)->expectsOutputToContain('diubah: 0')->assertSuccessful();

        // A corrected purchase price reaches the sales when the command runs again.
        DB::table('purchase_details')->where('price_unit', 1000)->update(['price_unit' => 1200]);
        $this->artisan('sells:fill-cost-price', $range + ['--product' => $this->product->id])->assertSuccessful();
        $this->assertSame([120.0, 300.0, null], $costs());
    }

    private function costAt(string $moment, bool $outOfTown = false, ?Product $product = null): ?float
    {
        $service = app(CostPriceService::class);
        $id = ($product ?? $this->product)->id;

        return $service->costAt($service->history([$id])[$id] ?? [], $outOfTown, $moment);
    }

    private function storedCost(Product $product): float
    {
        return (float) DB::table('sell_details')->where('product_id', $product->id)->value('cost_price');
    }

    private function product(array $attributes): Product
    {
        return Product::create($attributes + [
            'group' => 'Test', 'name' => uniqid('Produk '), 'isShow' => true,
            'unit_dus' => $this->dus, 'unit_pak' => $this->pak, 'unit_eceran' => $this->pcs,
            'dus_to_eceran' => 10, 'pak_to_eceran' => 5, 'lastest_price_eceran' => 50,
        ]);
    }

    private function purchase(string $date, int $unitId, int $price, array $attributes = [], ?Product $product = null): void
    {
        $purchaseId = DB::table('purchases')->insertGetId($attributes + [
            'supplier_id' => Supplier::firstOrCreate(['name' => 'Supplier'], ['code' => 'S1', 'address' => '-', 'phone' => '-'])->id,
            'warehouse_id' => $this->inTown->id, 'user_id' => $this->user->id, 'invoice' => 'INV', 'order_number' => uniqid('PB-'),
            'subtotal' => 1000, 'potongan' => 0, 'grand_total' => 1000, 'pay' => 0, 'tax' => 0, 'status' => 'lunas',
            'reciept_date' => $date, 'created_at' => $date.' 08:00:00', 'updated_at' => $date.' 08:00:00',
        ]);
        DB::table('purchase_details')->insert([
            'purchase_id' => $purchaseId, 'product_id' => ($product ?? $this->product)->id, 'unit_id' => $unitId,
            'quantity' => 1, 'price_unit' => $price, 'total_price' => $price,
        ]);
    }

    private function sell(string $status, string $createdAt, array $lines): int
    {
        $sellId = DB::table('sells')->insertGetId([
            'cashier_id' => $this->user->id, 'customer_id' => Customer::firstOrCreate(['name' => 'Umum'])->id, 'warehouse_id' => $this->inTown->id, 'order_number' => uniqid('PJ-'),
            'subtotal' => 0, 'grand_total' => 0, 'pay' => 0, 'change' => 0, 'transaction_date' => substr($createdAt, 0, 10),
            'payment_method' => 'cash', 'status' => $status, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        foreach ($lines as [$unitId, $quantity]) {
            DB::table('sell_details')->insert(['sell_id' => $sellId, 'product_id' => $this->product->id, 'unit_id' => $unitId, 'quantity' => $quantity, 'price' => 1000, 'diskon' => 0]);
        }

        return $sellId;
    }

    private function checkout(int $total): array
    {
        return [
            'order_number' => 'PJ-TEST', 'customer' => Customer::firstOrCreate(['name' => 'Umum'])->id,
            'subtotal' => (string) $total, 'grand_total' => (string) $total, 'cash' => (string) $total, 'transfer' => '0', 'pay' => (string) $total, 'change' => '0',
            'transaction_date' => now()->format('d/m/Y'), 'payment_method' => 'cash', 'status' => 'lunas',
        ];
    }
}
