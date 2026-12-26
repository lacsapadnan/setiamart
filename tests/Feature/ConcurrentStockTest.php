<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Sell;
use App\Models\SellCart;
use App\Models\SellCartDraft;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Another cashier's change is simulated right after this request has read the row, which is when it used to get lost.
 */
class ConcurrentStockTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Product $product;

    private Unit $unit;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $warehouse = Warehouse::create(['name' => 'Cabang A', 'address' => 'Jl. Tes', 'phone' => '0812']);
        $this->user = $this->allow(User::factory()->create(['warehouse_id' => $warehouse->id]), 'simpan penjualan', 'update penjualan');
        $this->unit = Unit::create(['name' => 'Pcs']);
        $dus = Unit::create(['name' => 'Dus']);
        $pak = Unit::create(['name' => 'Pak']);
        $this->product = Product::create([
            'name' => 'Gula',
            'unit_dus' => $dus->id,
            'unit_pak' => $pak->id,
            'unit_eceran' => $this->unit->id,
            'dus_to_eceran' => 10,
            'pak_to_eceran' => 5,
            'isShow' => true,
        ]);
        $this->inventory = Inventory::create(['product_id' => $this->product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 100]);
        $this->actingAs($this->user);
    }

    public function test_adding_to_cart_keeps_a_simultaneous_sale(): void
    {
        $this->otherCashierSells(30);

        $this->postJson(route('penjualan.addCart'), ['requests' => [$this->line()]])->assertOk();

        $this->assertStock(100 - 30 - 2);
    }

    public function test_adding_to_draft_cart_keeps_a_simultaneous_sale(): void
    {
        $sell = $this->draft();
        $this->otherCashierSells(30);

        $this->postJson(route('penjualan-draft.addCart'), ['requests' => [$this->line() + ['sell_id' => $sell->id]]])->assertOk();

        $this->assertStock(100 - 30 - 2);
    }

    public function test_changing_quantity_keeps_a_simultaneous_sale(): void
    {
        $cart = SellCart::create($this->cartRow());
        $draftCart = SellCartDraft::create($this->cartRow() + ['sell_id' => $this->draft()->id]);
        $this->otherCashierSells(30);

        $this->patchJson(route('penjualan.updateCartQuantity', $cart), ['quantity' => 5])->assertOk();
        $this->assertStock(100 - 30 - 3);

        $this->patchJson(route('penjualan-draft.updateCartQuantity', $draftCart), ['quantity' => 1])->assertOk();
        $this->assertStock(100 - 30 - 3 + 1);
    }

    public function test_draft_quantity_may_push_stock_below_zero(): void
    {
        $draftCart = SellCartDraft::create($this->cartRow() + ['sell_id' => $this->draft()->id]);

        $this->patchJson(route('penjualan-draft.updateCartQuantity', $draftCart), ['quantity' => 150])->assertOk();

        $this->assertStock(100 - 148);
        $this->assertEquals(150, $draftCart->fresh()->quantity);
    }

    public function test_item_deleted_twice_at_once_returns_stock_once(): void
    {
        $cart = SellCart::create($this->cartRow());
        $draftCart = SellCartDraft::create($this->cartRow() + ['sell_id' => $this->draft()->id]);
        // The other request deletes the row after this one has read it.
        SellCart::retrieved(fn ($row) => DB::table('sell_carts')->delete($row->id));
        SellCartDraft::retrieved(fn ($row) => DB::table('sell_cart_drafts')->delete($row->id));

        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->deleteJson(route('penjualan.destroyCart', $cart), ['product_id' => $this->product->id], $ajax)->assertNotFound();
        $this->deleteJson(route('penjualan-draft.destroyCart', $draftCart), ['product_id' => $this->product->id], $ajax)->assertNotFound();

        $this->assertStock(100);
    }

    private function otherCashierSells(int $quantity): void
    {
        $done = false;
        Inventory::retrieved(function (Inventory $inventory) use ($quantity, &$done) {
            if (! $done) {
                $done = true;
                DB::table('inventories')->where('id', $inventory->id)->decrement('quantity', $quantity);
            }
        });
    }

    private function assertStock(int $expected): void
    {
        $this->assertEquals($expected, DB::table('inventories')->where('id', $this->inventory->id)->value('quantity'));
    }

    private function line(): array
    {
        return ['product_id' => $this->product->id, 'quantity_eceran' => 2, 'unit_eceran' => $this->unit->id, 'unit_dus' => $this->product->unit_dus, 'unit_pak' => $this->product->unit_pak, 'price_eceran' => 1000];
    }

    private function cartRow(): array
    {
        return ['cashier_id' => $this->user->id, 'product_id' => $this->product->id, 'unit_id' => $this->unit->id, 'quantity' => 2, 'price' => 1000, 'diskon' => 0];
    }

    private function draft(): Sell
    {
        return Sell::create([
            'cashier_id' => $this->user->id,
            'warehouse_id' => $this->user->warehouse_id,
            'customer_id' => Customer::create(['name' => 'Budi', 'address' => 'x', 'phone' => '0812'])->id,
            'order_number' => 'PJ-TES-0001',
            'subtotal' => 0,
            'grand_total' => 0,
            'pay' => 0,
            'change' => 0,
            'payment_method' => 'cash',
            'cash' => 0,
            'transfer' => 0,
            'status' => 'draft',
            'transaction_date' => now(),
        ]);
    }
}
