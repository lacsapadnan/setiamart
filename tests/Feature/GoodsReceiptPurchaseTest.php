<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptDetail;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseCart;
use App\Models\PurchaseDetail;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GoodsReceiptPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private User $gudang;

    private User $purchaser;

    private Supplier $supplier;

    private Unit $dus;

    private Unit $pcs;

    private Product $gula;

    private Product $minyak;

    private Product $kopi;

    protected function setUp(): void
    {
        parent::setUp();

        $warehouse = Warehouse::create(['name' => 'Gudang Tes', 'address' => 'Jl. Test', 'phone' => '0812']);
        $this->supplier = Supplier::create(['name' => 'Supplier Tes', 'address' => 'Jl. Supplier', 'phone' => '0811']);
        $this->dus = Unit::create(['name' => 'Dus']);
        $pak = Unit::create(['name' => 'Pak']);
        $this->pcs = Unit::create(['name' => 'Pcs']);

        foreach (['gula' => 'Gula', 'minyak' => 'Minyak', 'kopi' => 'Kopi'] as $prop => $name) {
            $this->{$prop} = Product::create([
                'group' => 'Test', 'name' => $name,
                'unit_dus' => $this->dus->id, 'unit_pak' => $pak->id, 'unit_eceran' => $this->pcs->id,
                'dus_to_eceran' => 10, 'pak_to_eceran' => 5,
                'price_sell_dus' => 10000, 'price_sell_pak' => 5000, 'price_sell_eceran' => 1000,
                'isShow' => true,
            ]);
        }

        foreach (['baca', 'simpan', 'update', 'hapus'] as $action) {
            Permission::firstOrCreate(['name' => "$action penerimaan barang", 'guard_name' => 'web']);
        }
        Permission::firstOrCreate(['name' => 'simpan pembelian', 'guard_name' => 'web']);

        $this->gudang = User::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->gudang->givePermissionTo(['baca penerimaan barang', 'simpan penerimaan barang', 'update penerimaan barang', 'hapus penerimaan barang']);

        $this->purchaser = User::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->allow($this->purchaser, 'simpan pembelian', 'update pembelian', 'hapus pembelian');
    }

    public function test_receipt_adds_stock_immediately(): void
    {
        $receipt = $this->createReceipt();

        $this->assertSame(20.0, $this->stock($this->gula)); // 2 dus x 10
        $this->assertSame(7.0, $this->stock($this->minyak));
        $this->assertSame(10.0, $this->stock($this->kopi));
        $this->assertSame('pending', $receipt->status);
        $this->assertStringStartsWith('PB-', $receipt->receipt_number);
        $this->assertDatabaseHas('product_reports', ['product_id' => $this->gula->id, 'type' => 'PENERIMAAN BARANG', 'for' => 'MASUK']);
    }

    public function test_user_without_permission_cannot_open_receipts(): void
    {
        $this->actingAs($this->purchaser)->get(route('penerimaan-barang.index'))->assertForbidden();
        $this->actingAs($this->purchaser)->post(route('penerimaan-barang.store'), [])->assertForbidden();
    }

    public function test_gudang_edit_adjusts_stock_by_difference_and_can_remove_pending_line(): void
    {
        $receipt = $this->createReceipt();
        [$gula, $minyak] = $receipt->details;

        $this->actingAs($this->gudang)->put(route('penerimaan-barang.update', $receipt->id), $this->payload([
            ['id' => $gula->id, 'product_id' => $this->gula->id, 'unit_id' => $this->dus->id, 'quantity' => 3],
            ['id' => $minyak->id, 'product_id' => $this->minyak->id, 'unit_id' => $this->dus->id, 'quantity' => 1],
        ]))->assertRedirect(route('penerimaan-barang.show', $receipt->id));

        $this->assertSame(30.0, $this->stock($this->gula));
        $this->assertSame(10.0, $this->stock($this->minyak)); // 7 pcs became 1 dus
        $this->assertSame(0.0, $this->stock($this->kopi)); // line removed
        $this->assertSame(2, $receipt->details()->count());
    }

    public function test_purchase_from_checked_lines_books_only_the_difference(): void
    {
        $receipt = $this->createReceipt();
        [$gula, $minyak, $kopi] = $receipt->details;

        $this->addToCart($this->purchaser, [$gula->id, $minyak->id])
            ->assertSessionHasNoErrors();

        // invoice says 6 pcs minyak, gudang counted 7
        PurchaseCart::where('goods_receipt_detail_id', $minyak->id)->update(['quantity' => 6]);

        $this->storePurchase()->assertRedirect(route('pembelian.index'));

        $this->assertSame(20.0, $this->stock($this->gula));
        $this->assertSame(6.0, $this->stock($this->minyak));
        $this->assertSame(10.0, $this->stock($this->kopi));
        $this->assertSame('partial', $receipt->fresh()->status);
        $this->assertTrue(GoodsReceiptDetail::pending()->whereKey($kopi->id)->exists());
        $this->assertDatabaseHas('purchase_details', ['goods_receipt_detail_id' => $gula->id]);
        $this->assertDatabaseHas('product_reports', ['product_id' => $this->minyak->id, 'type' => 'PENYESUAIAN PENERIMAAN', 'qty' => -1]);
        $this->assertDatabaseMissing('product_reports', ['type' => 'PEMBELIAN']);

        // consumed line is locked for gudang
        $this->actingAs($this->gudang)->put(route('penerimaan-barang.update', $receipt->id), $this->payload([
            ['id' => $gula->id, 'product_id' => $this->gula->id, 'unit_id' => $this->dus->id, 'quantity' => 5],
        ]))->assertSessionHasErrors('items');
        $this->assertSame(20.0, $this->stock($this->gula));

        // receipt with consumed lines cannot be deleted
        $this->actingAs($this->gudang)->delete(route('penerimaan-barang.destroy', $receipt->id))->assertSessionHas('error');
        $this->assertNotNull($receipt->fresh());
    }

    public function test_deleting_purchase_returns_lines_to_pending_and_stock_to_receipt_level(): void
    {
        $receipt = $this->createReceipt();
        $minyak = $receipt->details[1];

        $this->addToCart($this->purchaser, $receipt->details->pluck('id')->all());
        PurchaseCart::where('goods_receipt_detail_id', $minyak->id)->update(['quantity' => 6]);
        $this->storePurchase();
        $this->assertSame('done', $receipt->fresh()->status);

        $this->actingAs($this->purchaser)->delete(route('pembelian.destroy', Purchase::first()->id));

        $this->assertSame(20.0, $this->stock($this->gula));
        $this->assertSame(7.0, $this->stock($this->minyak));
        $this->assertSame(10.0, $this->stock($this->kopi));
        $this->assertSame('pending', $receipt->fresh()->status);
        $this->assertSame(3, GoodsReceiptDetail::pending()->count());
    }

    public function test_receipt_line_cannot_be_purchased_twice(): void
    {
        $receipt = $this->createReceipt();
        $gula = $receipt->details[0];
        $other = User::factory()->create(['warehouse_id' => $this->purchaser->warehouse_id]);
        $other->givePermissionTo('simpan pembelian');

        // both users put the same line in their cart before either saves
        $this->addToCart($this->purchaser, [$gula->id]);
        $this->addToCart($other, [$gula->id]);

        $this->storePurchase($this->purchaser)->assertRedirect(route('pembelian.index'));
        $this->storePurchase($other)->assertSessionHasErrors('error');

        $this->assertSame(1, Purchase::count());
        $this->assertSame(20.0, $this->stock($this->gula));
        $this->addToCart($other, [$gula->id])->assertSessionHasErrors('error');
    }

    public function test_purchase_rejected_when_gudang_changed_unit_after_line_was_put_in_cart(): void
    {
        $receipt = $this->createReceipt();
        $gula = $receipt->details[0];
        $this->addToCart($this->purchaser, [$gula->id]);

        $this->actingAs($this->gudang)->put(route('penerimaan-barang.update', $receipt->id), $this->payload([
            ['id' => $gula->id, 'product_id' => $this->gula->id, 'unit_id' => $this->pcs->id, 'quantity' => 15],
        ]))->assertSessionHasNoErrors();
        $this->assertSame(15.0, $this->stock($this->gula));

        $this->storePurchase()->assertSessionHasErrors('error');
        $this->assertSame(0, Purchase::count());
        $this->assertSame(15.0, $this->stock($this->gula));
    }

    public function test_purchaser_must_enter_price_and_it_lands_in_the_purchase(): void
    {
        $receipt = $this->createReceipt();
        $gula = $receipt->details[0];

        $this->addToCart($this->purchaser, [$gula->id], [$gula->id => ''])->assertSessionHasErrors('error');
        $this->assertSame(0, PurchaseCart::count());

        $this->addToCart($this->purchaser, [$gula->id], [$gula->id => 95000])->assertSessionHasNoErrors();
        $this->storePurchase()->assertRedirect(route('pembelian.index'));

        $this->assertDatabaseHas('purchase_details', ['goods_receipt_detail_id' => $gula->id, 'price_unit' => 95000, 'total_price' => 190000]);
        $this->assertSame(9500.0, (float) $this->gula->fresh()->lastest_price_eceran);
    }

    public function test_stacked_discounts_flow_from_cart_to_purchase_and_edit(): void
    {
        $receipt = $this->createReceipt();
        $gula = $receipt->details[0]; // 2 dus

        $this->actingAs($this->purchaser)->post(route('pembelian.addCartFromReceipt'), [
            'detail_ids' => [$gula->id],
            // inputs arrive formatted with id-ID thousand separators
            'prices' => [$gula->id => '50.000'],
            'discounts' => [$gula->id => [
                ['type' => 'promo', 'mode' => 'percent', 'value' => '10'],    // 100.000 -> 90.000
                ['type' => 'extra', 'mode' => 'nominal', 'value' => '2.000'], // -> 88.000
            ]],
        ])->assertSessionHasNoErrors();

        $cart = PurchaseCart::firstOrFail();
        $this->assertSame(88000, (int) $cart->total_price);
        $this->assertSame(44000.0, (float) $cart->price_unit);
        $this->assertSame(50000.0, (float) $cart->gross_price_unit);

        // qty change recomputes from gross: 3 x 50.000 = 150.000 -> 135.000 -> 133.000
        $this->actingAs($this->purchaser)->patchJson(route('pembelian.updateCartQuantity', $cart->id), ['quantity' => 3])
            ->assertJsonPath('data.subtotal', 133000);

        $this->storePurchase()->assertRedirect(route('pembelian.index'));
        $detail = PurchaseDetail::firstOrFail();
        $this->assertSame(133000, (int) $detail->total_price);
        $this->assertCount(2, $detail->discounts);
        // latest price uses the net unit price: 133.000 / 3 dus / 10 pcs (column stores whole rupiah)
        $this->assertEqualsWithDelta(4433, (float) $this->gula->fresh()->lastest_price_eceran, 1);

        // editing the purchase keeps the discounts and recalculates from the new gross price
        $purchase = Purchase::firstOrFail();
        $this->actingAs($this->purchaser)->put(route('pembelian.update', $purchase->id), [
            'invoice' => 'INV-1', 'supplier_id' => $this->supplier->id, 'tax' => 0,
            'product_id' => [$this->gula->id], 'unit_id' => [$this->dus->id], 'qty' => [3],
            'discount_fix' => [0], 'discount_percent' => [0], 'price_unit' => ['60.000'],
        ])->assertRedirect(route('pembelian.index'));

        // 180.000 -> 162.000 -> 160.000
        $this->assertSame(160000, (int) $detail->fresh()->total_price);
        $this->assertSame(60000.0, (float) $detail->fresh()->gross_price_unit);
        $this->assertSame(160000.0, (float) $purchase->fresh()->subtotal);
    }

    public function test_discount_larger_than_price_is_rejected(): void
    {
        $receipt = $this->createReceipt();
        $gula = $receipt->details[0];

        $this->actingAs($this->purchaser)->post(route('pembelian.addCartFromReceipt'), [
            'detail_ids' => [$gula->id],
            'prices' => [$gula->id => 1000],
            'discounts' => [$gula->id => [['type' => 'lainnya', 'mode' => 'nominal', 'value' => 5000]]],
        ])->assertSessionHasErrors('error');
        $this->assertSame(0, PurchaseCart::count());
    }

    public function test_ppn_is_a_nominal_amount_only_when_checked(): void
    {
        $receipt = $this->createReceipt();
        $this->addToCart($this->purchaser, [$receipt->details[0]->id], [$receipt->details[0]->id => '50.000']); // 2 dus = 100.000

        // grand total is rebuilt from the cart: 100.000 + PPN 11.000
        $this->storePurchase(null, ['has_tax' => '1', 'tax' => '11.000', 'grand_total' => 1])
            ->assertRedirect(route('pembelian.index'));
        $purchase = Purchase::firstOrFail();
        $this->assertSame(11000, (int) $purchase->tax);
        $this->assertSame(111000, (int) $purchase->grand_total);

        // unchecked box ignores whatever is in the PPN field
        $this->actingAs($this->purchaser)->put(route('pembelian.update', $purchase->id), [
            'invoice' => 'INV-1', 'supplier_id' => $this->supplier->id, 'tax' => '11.000',
            'product_id' => [$this->gula->id], 'unit_id' => [$this->dus->id], 'qty' => [2],
            'discount_fix' => [0], 'discount_percent' => [0], 'price_unit' => ['50.000'],
        ])->assertRedirect(route('pembelian.index'));
        $this->assertSame(0, (int) $purchase->fresh()->tax);
        $this->assertSame(100000, (int) $purchase->fresh()->grand_total);
    }

    public function test_deductions_carry_over_to_the_next_purchase_of_the_supplier(): void
    {
        // purchase A records OTP 5.000 + Kuli 2.000; they do not reduce A itself
        $a = $this->createReceipt();
        $this->addToCart($this->purchaser, [$a->details[0]->id], [$a->details[0]->id => '50.000']); // 100.000
        $this->storePurchase(null, ['order_number' => 'PL-A', 'deductions' => [
            ['name' => 'OTP', 'amount' => '5.000'],
            ['name' => 'Kuli', 'amount' => '2.000'],
            ['name' => '', 'amount' => ''],
        ]])->assertRedirect(route('pembelian.index'));
        $purchaseA = Purchase::where('order_number', 'PL-A')->firstOrFail();
        $this->assertSame(100000, (int) $purchaseA->grand_total);
        $this->assertSame(0, (int) $purchaseA->potongan);

        $available = $this->actingAs($this->purchaser)->getJson(route('api.pembelian.potongan', ['supplier_id' => $this->supplier->id]))
            ->assertOk()->assertJsonCount(2)->json();
        $this->assertSame('INV-1 - OTP - 5.000', $available[0]['label']);
        $otpId = $available[0]['id'];

        // purchase B claims OTP only
        $b = $this->createReceipt();
        $this->addToCart($this->purchaser, [$b->details[0]->id], [$b->details[0]->id => '50.000']);
        // plus a direct potongan 1.000 on B itself
        $this->storePurchase(null, ['order_number' => 'PL-B', 'potongan' => '1.000', 'apply_deductions' => [$otpId]])->assertRedirect(route('pembelian.index'));
        $purchaseB = Purchase::where('order_number', 'PL-B')->firstOrFail();
        $this->assertSame(6000, (int) $purchaseB->potongan);
        $this->assertSame(94000, (int) $purchaseB->grand_total);
        $this->actingAs($this->purchaser)->getJson(route('api.pembelian.potongan', ['supplier_id' => $this->supplier->id]))->assertJsonCount(1);

        // the same deduction cannot be claimed twice
        $c = $this->createReceipt();
        $this->addToCart($this->purchaser, [$c->details[0]->id], [$c->details[0]->id => '50.000']);
        $this->storePurchase(null, ['order_number' => 'PL-C', 'apply_deductions' => [$otpId]])->assertSessionHasErrors('error');
        $this->assertNull(Purchase::where('order_number', 'PL-C')->first());

        // A cannot be deleted while B uses its deduction; deleting B releases it
        $this->actingAs($this->purchaser)->delete(route('pembelian.destroy', $purchaseA->id))->assertSessionHasErrors('error');
        $this->assertNotNull($purchaseA->fresh());
        $this->actingAs($this->purchaser)->delete(route('pembelian.destroy', $purchaseB->id));
        $this->assertNull($purchaseB->fresh());
        $this->actingAs($this->purchaser)->getJson(route('api.pembelian.potongan', ['supplier_id' => $this->supplier->id]))->assertJsonCount(2);
    }

    public function test_purchase_detail_returns_the_receipt_behind_each_line(): void
    {
        $receipt = $this->createReceipt();
        $minyak = $receipt->details[1];
        $this->addToCart($this->purchaser, [$minyak->id]);
        PurchaseCart::where('goods_receipt_detail_id', $minyak->id)->update(['quantity' => 6]);
        $this->storePurchase();
        $this->allow($this->purchaser, 'baca pembelian');
        $this->purchaser->assignRole(Role::firstOrCreate(['name' => 'kasir', 'guard_name' => 'web']));
        $url = route('pembelian.show', Purchase::firstOrFail()->id);

        $detail = $this->actingAs($this->purchaser)->getJson($url)->assertOk()
            ->assertJsonPath('user.name', $this->purchaser->name)
            ->assertJsonPath('applied_deductions', [])
            ->assertJsonPath('details.0.product.name', 'Minyak')
            ->assertJsonPath('details.0.unit.name', 'Pcs')
            ->assertJsonPath('details.0.goods_receipt_detail.goods_receipt.receipt_number', $receipt->receipt_number)
            ->assertJsonPath('details.0.goods_receipt_detail.goods_receipt.delivery_note', 'SJ-001')
            ->assertJsonPath('details.0.goods_receipt_detail.goods_receipt.user.name', $this->gudang->name)
            ->json('details.0');
        $this->assertSame([6.0, 7.0], [(float) $detail['quantity'], (float) $detail['goods_receipt_detail']['quantity']]);

        // the purchase return page still gets a plain list of lines
        $this->getJson($url.'?details_only=true')->assertOk()->assertJsonCount(1)->assertJsonPath('0.product.name', 'Minyak');
    }

    public function test_purchase_rejects_cart_lines_not_from_a_receipt(): void
    {
        $receipt = $this->createReceipt();
        $this->addToCart($this->purchaser, [$receipt->details[0]->id]);
        PurchaseCart::create([
            'user_id' => $this->purchaser->id, 'product_id' => $this->kopi->id, 'unit_id' => $this->dus->id,
            'quantity' => 1, 'discount_fix' => 0, 'discount_percent' => 0, 'price_unit' => 1000, 'total_price' => 1000,
        ]);

        $this->storePurchase()->assertSessionHasErrors('error');
        $this->assertSame(0, Purchase::count());
        $this->assertSame(10.0, $this->stock($this->kopi));
    }

    public function test_purchase_draft_with_receipt_lines_is_rejected(): void
    {
        $receipt = $this->createReceipt();
        $this->addToCart($this->purchaser, [$receipt->details[0]->id]);

        $this->storePurchase(extra: ['status' => 'draft'])->assertSessionHasErrors('error');
        $this->assertSame(0, Purchase::count());
    }

    public function test_purchase_supplier_must_match_receipt_supplier(): void
    {
        $receipt = $this->createReceipt();
        $otherSupplier = Supplier::create(['name' => 'Lain', 'address' => '-', 'phone' => '-']);
        $this->addToCart($this->purchaser, [$receipt->details[0]->id]);

        $this->storePurchase(extra: ['supplier_id' => $otherSupplier->id])->assertSessionHasErrors('supplier_id');
        $this->assertSame(0, Purchase::count());
    }

    public function test_deleting_pending_receipt_reverses_stock(): void
    {
        $receipt = $this->createReceipt();

        $this->actingAs($this->gudang)->delete(route('penerimaan-barang.destroy', $receipt->id))
            ->assertRedirect(route('penerimaan-barang.index'));

        $this->assertNull($receipt->fresh());
        $this->assertSame(0.0, $this->stock($this->gula));
        $this->assertSame(0.0, $this->stock($this->kopi));
    }

    private function createReceipt(): GoodsReceipt
    {
        $this->actingAs($this->gudang)->post(route('penerimaan-barang.store'), $this->payload([
            ['product_id' => $this->gula->id, 'unit_id' => $this->dus->id, 'quantity' => 2],
            ['product_id' => $this->minyak->id, 'unit_id' => $this->pcs->id, 'quantity' => 7],
            ['product_id' => $this->kopi->id, 'unit_id' => $this->dus->id, 'quantity' => 1],
        ]))->assertSessionHasNoErrors();

        return GoodsReceipt::with('details')->latest('id')->firstOrFail();
    }

    private function addToCart(User $user, array $detailIds, ?array $prices = null)
    {
        return $this->actingAs($user)->post(route('pembelian.addCartFromReceipt'), [
            'detail_ids' => $detailIds,
            'prices' => $prices ?? array_fill_keys($detailIds, 12000),
        ]);
    }

    private function payload(array $items): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'receipt_date' => '2026-12-13',
            'delivery_note' => 'SJ-001',
            'items' => $items,
        ];
    }

    private function storePurchase(?User $user = null, array $extra = [])
    {
        $user ??= $this->purchaser;
        $total = (int) PurchaseCart::where('user_id', $user->id)->sum('total_price');

        return $this->actingAs($user)->from(route('pembelian.create'))->post(route('pembelian.store'), array_merge([
            'supplier_id' => $this->supplier->id,
            'order_number' => 'PL-TEST-'.$user->id,
            'reciept_date' => '13/12/2026',
            'invoice' => 'INV-1',
            'subtotal' => $total,
            'grand_total' => $total,
            'tax' => 0,
        ], $extra));
    }

    private function stock(Product $product): float
    {
        return (float) Inventory::where('product_id', $product->id)->value('quantity');
    }
}
