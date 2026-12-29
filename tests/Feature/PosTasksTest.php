<?php

namespace Tests\Feature;

use App\Models\Cashflow;
use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Kas;
use App\Models\Product;
use App\Models\ProductReport;
use App\Models\Sell;
use App\Models\SellCart;
use App\Models\SellCartDraft;
use App\Models\Settlement;
use App\Models\TreasuryMutation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosTasksTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'kasir', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'master', 'guard_name' => 'web']);

        $this->warehouse = $this->warehouse('Cabang A');
        $this->customer = Customer::create(['name' => 'Budi']);
        $this->product = $this->product('Kopi');
        Inventory::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $this->product->id, 'quantity' => 1000]);
    }

    // ---------------------------------------------------------------
    // Nomor nota
    // ---------------------------------------------------------------

    public function test_completing_another_cashiers_old_drafts_keeps_numbers_unique(): void
    {
        $a = $this->user('kasir');
        $b = $this->user('kasir');
        $yesterday = now()->subDay();
        $first = $this->draft($b, 'PJ-'.$yesterday->format('ymd').'-'.$this->warehouse->id.$b->id.'-0003', $yesterday);
        $second = $this->draft($b, 'PJ-'.$yesterday->format('ymd').'-'.$this->warehouse->id.$b->id.'-0004', $yesterday);

        $this->completeDraft($a, $first)->assertOk();
        $this->completeDraft($a, $second)->assertOk();
        $this->sell($a);

        $prefix = Sell::orderNumberPrefix($this->warehouse->id, $a->id);
        $this->assertSame(
            [$prefix.'0001', $prefix.'0002', $prefix.'0003'],
            Sell::orderBy('id')->pluck('order_number')->all()
        );

        $first->refresh();
        $this->assertTrue($first->created_at->isToday());
        $this->assertSame(now()->toDateString(), (string) $first->transaction_date);
    }

    public function test_draft_resaved_by_another_cashier_is_renumbered_when_completed(): void
    {
        $a = $this->user('kasir');
        $b = $this->user('kasir');
        $draft = $this->draft($b, Sell::orderNumberPrefix($this->warehouse->id, $b->id).'0007', now());

        $this->actingAs($a)->put(route('penjualan-draft.update', $draft), $this->form(['status' => 'draft', 'keterangan' => 'titip']))
            ->assertRedirect(route('penjualan-draft.index'));
        $this->assertSame('titip', $draft->refresh()->keterangan);

        $this->completeDraft($a, $draft)->assertOk();

        $this->assertSame(Sell::orderNumberPrefix($this->warehouse->id, $a->id).'0001', $draft->refresh()->order_number);
    }

    public function test_completing_a_draft_twice_does_not_record_payment_twice(): void
    {
        $a = $this->user('kasir');
        $draft = $this->draft($a, Sell::orderNumberPrefix($this->warehouse->id, $a->id).'0001', now());

        $this->completeDraft($a, $draft)->assertOk();
        $this->completeDraft($a, $draft)->assertRedirect(route('penjualan.index'));

        $this->assertDatabaseCount('cashflows', 1);
        $this->assertSame(Sell::orderNumberPrefix($this->warehouse->id, $a->id).'0001', $draft->refresh()->order_number);
    }

    // ---------------------------------------------------------------
    // Keterangan penjualan
    // ---------------------------------------------------------------

    public function test_sale_note_reaches_cashflow_and_product_report(): void
    {
        $a = $this->user('kasir');

        $this->sell($a, ['keterangan' => 'ambil besok']);
        $this->sell($a);

        [$noted, $plain] = Sell::orderBy('id')->get()->all();
        $this->assertSame('ambil besok', $noted->keterangan);
        $this->assertSame(
            ["Penjualan {$noted->order_number} Customer Budi - ambil besok", "Penjualan {$plain->order_number} Customer Budi"],
            Cashflow::orderBy('id')->pluck('description')->all()
        );
        $this->assertSame(
            ["Penjualan {$noted->order_number} - ambil besok", "Penjualan {$plain->order_number}"],
            ProductReport::orderBy('id')->pluck('description')->all()
        );
    }

    public function test_draft_note_reaches_transfer_and_split_cashflows(): void
    {
        $a = $this->user('kasir');
        $transfer = $this->draft($a, 'PJ-OLD-1', now());
        $split = $this->draft($a, 'PJ-OLD-2', now());

        $this->completeDraft($a, $transfer, ['payment_method' => 'transfer', 'cash' => '', 'transfer' => '10,000', 'keterangan' => 'BCA'])->assertOk();
        $this->completeDraft($a, $split, ['payment_method' => 'split', 'cash' => '4,000', 'transfer' => '6,000', 'keterangan' => 'campur'])->assertOk();

        $this->assertSame(2, Cashflow::where('description', 'like', 'Penjualan % Customer Budi - BCA')->count());
        $this->assertSame(3, Cashflow::where('description', 'like', 'Penjualan % Customer Budi - campur')->count());
    }

    public function test_saving_as_draft_keeps_note_and_gets_a_server_number(): void
    {
        $a = $this->user('kasir');
        $this->cart($a);

        $this->actingAs($a)->post(route('penjualan.store'), $this->form(['status' => 'draft', 'keterangan' => 'ditaruh dulu']));

        $this->assertDatabaseHas('sells', [
            'status' => 'draft',
            'keterangan' => 'ditaruh dulu',
            'order_number' => Sell::orderNumberPrefix($this->warehouse->id, $a->id).'0001',
        ]);
        $this->assertDatabaseCount('cashflows', 0);

        $draft = Sell::first();
        $this->completeDraft($a, $draft, ['keterangan' => 'ditaruh dulu'])->assertOk();
        $this->assertSame("Penjualan {$draft->order_number} - ditaruh dulu", ProductReport::first()->description);
    }

    public function test_deleting_a_draft_keeps_the_cashflow_of_a_sale_that_mentions_it(): void
    {
        $a = $this->user('kasir');
        $draft = $this->draft($a, Sell::orderNumberPrefix($this->warehouse->id, $a->id).'0001', now());
        $this->sell($a, ['keterangan' => "ganti {$draft->order_number}"]);

        $this->actingAs($a)->delete(route('penjualan-draft.destroy', $draft))->assertSessionHas('success');

        $this->assertDatabaseMissing('sells', ['id' => $draft->id]);
        $this->assertDatabaseCount('cashflows', 1);
    }

    public function test_note_longer_than_100_characters_is_rejected(): void
    {
        $a = $this->user('kasir');
        $this->cart($a);

        $this->actingAs($a)->post(route('penjualan.store'), $this->form(['keterangan' => str_repeat('x', 101)]))
            ->assertSessionHasErrors('keterangan');

        $this->assertDatabaseCount('sells', 0);
    }

    public function test_deleting_sale_cashflows_ignores_order_number_in_another_sales_note(): void
    {
        $service = app(CashflowService::class);
        $this->actingAs($this->user('kasir'));
        $service->handleSalePayment($this->warehouse->id, 'PJ-1', 'Budi', 'cash', 1000);
        $service->handleSalePayment($this->warehouse->id, 'PJ-2', 'Budi', 'cash', 1000, 0, 0, 'ganti PJ-1 rusak');

        $this->assertSame(1, $service->deleteSaleCashflows('PJ-1'));
        $this->assertSame(1, Cashflow::where('description', 'like', 'Penjualan PJ-2 %')->count());
    }

    // ---------------------------------------------------------------
    // Kas
    // ---------------------------------------------------------------

    public function test_editing_and_deleting_kas_only_touches_its_own_cashflow(): void
    {
        $master = $this->user('master');
        $other = $this->warehouse('Cabang B');
        $payload = ['type' => 'Kas Masuk', 'date' => now()->toDateString(), 'amount' => 5000, 'description' => 'parkir', 'warehouse_id' => $this->warehouse->id];

        $this->actingAs($master)->post(route('simpan-kas'), [...$payload, 'invoice' => 'KAS.1']);
        $this->actingAs($master)->post(route('simpan-kas'), [...$payload, 'invoice' => 'KAS.2']);
        [$first, $second] = Kas::orderBy('id')->get()->all();

        $this->actingAs($master)->put(route('kas.update', $second), [
            'type' => 'Kas Keluar', 'date' => now()->toDateString(), 'amount' => 7000, 'description' => 'bensin', 'warehouse_id' => $other->id,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('cashflows', ['kas_id' => $first->id, 'for' => 'Kas Masuk', 'in' => '5000', 'out' => '0', 'description' => 'parkir']);
        $this->assertDatabaseHas('cashflows', ['kas_id' => $second->id, 'for' => 'Kas Keluar', 'in' => '0', 'out' => '7000', 'description' => 'bensin', 'warehouse_id' => $other->id]);

        $this->actingAs($master)->delete(route('kas.destroy', $second))->assertSessionHas('success');

        $this->assertSame([$first->id], Cashflow::pluck('kas_id')->all());
    }

    public function test_old_kas_without_linked_cashflow_warns_instead_of_guessing(): void
    {
        $master = $this->user('master');
        $kas = Kas::create(['type' => 'Kas Masuk', 'date' => now()->toDateString(), 'amount' => 5000, 'description' => 'parkir', 'invoice' => 'KAS.1', 'warehouse_id' => $this->warehouse->id]);
        Cashflow::create(['warehouse_id' => $this->warehouse->id, 'for' => 'Kas Masuk', 'description' => 'parkir', 'in' => 5000, 'out' => 0]);

        $this->actingAs($master)->put(route('kas.update', $kas), ['type' => 'Kas Masuk', 'date' => now()->toDateString(), 'amount' => 9000, 'description' => 'parkir'])
            ->assertSessionHas('warning');
        $this->actingAs($master)->delete(route('kas.destroy', $kas))->assertSessionHas('warning');

        $this->assertDatabaseHas('cashflows', ['in' => '5000', 'description' => 'parkir']);
    }

    // ---------------------------------------------------------------
    // Settlement
    // ---------------------------------------------------------------

    public function test_settlement_exposes_cashflow_note_and_deletes_its_cashflow(): void
    {
        $master = $this->user('master');
        $mutation = TreasuryMutation::create([
            'from_warehouse' => $this->warehouse->id,
            'output_cashier' => $master->id,
            'from_treasury' => 'Kas Besar',
            'amount' => 10000, 'description' => 'catatan mutasi', 'input_date' => now()->toDateString(),
        ]);

        $this->actingAs($master)->post(url('settlement/simpan'), [
            'mutation_id' => $mutation->id, 'amount' => 4000, 'output_cashier' => $master->id,
            'from_warehouse' => $this->warehouse->id, 'from_treasury' => 'Kas Kecil', 'description' => 'bayar supplier',
        ])->assertSessionHas('success');

        $this->getJson(route('api.settlement'))
            ->assertJsonPath('0.cashflow.description', 'bayar supplier')
            ->assertJsonPath('0.mutation.description', 'catatan mutasi');
        $this->postJson(route('settlement.serverside'), ['draw' => 1, 'start' => 0, 'length' => 10])
            ->assertJsonPath('data.0.description', 'catatan mutasi');

        $this->delete(route('settlement.destroy', Settlement::first()));
        $this->assertDatabaseCount('settlements', 0);
        $this->assertDatabaseCount('cashflows', 0);
    }

    public function test_bulk_settlement_saves_and_links_its_cashflow(): void
    {
        $master = $this->user('master');
        $mutation = TreasuryMutation::create([
            'from_warehouse' => $this->warehouse->id,
            'output_cashier' => $master->id,
            'from_treasury' => 'Kas Kecil',
            'amount' => 20650000, 'description' => 'catatan mutasi', 'input_date' => now()->toDateString(),
        ]);

        $this->actingAs($master)->postJson(route('settlement.store'), [
            'requests' => [['mutation_id' => $mutation->id, 'total_received' => 20000000]],
        ])->assertOk();

        $settlement = Settlement::sole();
        $this->assertEquals(20000000, $settlement->total_received);
        $this->assertEquals(650000, $settlement->outstanding);
        $this->assertEquals(20000000, $settlement->cashflow->in);
    }

    public function test_settlement_cannot_exceed_outstanding(): void
    {
        $master = $this->user('master');
        $mutation = TreasuryMutation::create([
            'from_warehouse' => $this->warehouse->id,
            'output_cashier' => $master->id,
            'from_treasury' => 'Kas Kecil',
            'amount' => 10000, 'description' => 'catatan mutasi', 'input_date' => now()->toDateString(),
        ]);
        $pay = fn (int $amount) => $this->actingAs($master)->post(url('settlement/simpan'), [
            'mutation_id' => $mutation->id, 'amount' => $amount, 'output_cashier' => $master->id,
            'from_warehouse' => $this->warehouse->id, 'from_treasury' => 'Kas Kecil',
        ]);

        $pay(4000)->assertSessionHas('success');
        $pay(6001)->assertSessionHasErrors(['error' => 'Jumlah melebihi outstanding. Maksimal Rp 6.000']);
        $this->postJson(route('settlement.store'), [
            'requests' => [['mutation_id' => $mutation->id, 'total_received' => 6001]],
        ])->assertStatus(422);
        $this->assertDatabaseCount('settlements', 1);
        $this->assertDatabaseCount('cashflows', 1);

        $pay(6000)->assertSessionHasNoErrors();
        $this->assertEquals(10000, Settlement::sum('total_received'));
    }

    // ---------------------------------------------------------------
    // Keranjang tanpa reload
    // ---------------------------------------------------------------

    public function test_cart_endpoints_return_the_redrawn_cart(): void
    {
        $a = $this->user('kasir');
        $request = [
            'product_id' => $this->product->id, 'quantity_eceran' => 2, 'diskon_eceran' => 0,
            'unit_dus' => $this->product->unit_dus, 'unit_pak' => $this->product->unit_pak, 'unit_eceran' => $this->product->unit_eceran,
            'price_eceran' => 10000,
        ];

        $response = $this->actingAs($a)->postJson(route('penjualan.addCart'), ['requests' => [$request]])->assertOk();
        $this->assertSame('20.000', $response->json('cart.subtotal'));
        $this->assertStringContainsString('Kopi', $response->json('cart.html'));
        $this->assertStringNotContainsString('Di bawah modal', $response->json('cart.html'));

        $item = SellCart::first();
        $this->patchJson(route('penjualan.updateCartQuantity', $item), ['quantity' => 3])->assertJsonPath('cart.subtotal', '30.000');
        $this->deleteJson(route('penjualan.destroyCart', $item), ['product_id' => $this->product->id], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJsonPath('cart.subtotal', '0');

        $draft = $this->draft($a, 'PJ-OLD-1', now());
        $this->postJson(route('penjualan-draft.addCart'), ['requests' => [[...$request, 'sell_id' => $draft->id]]])->assertJsonPath('cart.subtotal', '30.000');
        $item = SellCartDraft::first();
        $this->deleteJson(route('penjualan-draft.destroyCart', $item), ['product_id' => $this->product->id], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJsonPath('cart.subtotal', '0');
        $this->deleteJson(route('penjualan-draft.destroyCart', $item), ['product_id' => $this->product->id], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertNotFound();
    }

    public function test_cart_marks_lines_below_cost_after_discount(): void
    {
        $a = $this->user('kasir');
        $this->product->update(['lastest_price_eceran' => 9500]);
        $item = $this->cart($a);

        $this->actingAs($a);
        $service = app(\App\Services\SellCartService::class);
        $this->assertFalse($service->isBelowCost($item->load('product')));

        $item->diskon = 600;
        $this->assertTrue($service->isBelowCost($item));

        $this->product->update(['lastest_price_eceran' => 0]);
        $this->assertFalse($service->isBelowCost($item->load('product')));
    }

    // ---------------------------------------------------------------
    // Stok rendah dan laporan produk
    // ---------------------------------------------------------------

    public function test_low_stock_is_scoped_to_branch_and_skips_products_without_limit(): void
    {
        $other = $this->warehouse('Cabang B');
        $low = $this->product('Gula', ['min_stock' => 5]);
        $hidden = $this->product('Teh', ['min_stock' => 5, 'isShow' => false]);
        foreach ([[$this->warehouse, $low, 5], [$other, $low, 2], [$this->warehouse, $hidden, 0], [$other, $this->product, 0]] as [$warehouse, $product, $quantity]) {
            Inventory::create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => $quantity]);
        }

        $this->actingAs($this->user('kasir'))->getJson(route('api.low-stock'))
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.product', 'Gula')
            ->assertJsonPath('items.0.warehouse', 'Cabang A');

        $this->actingAs($this->user('master'))->getJson(route('api.low-stock'))
            ->assertJsonPath('total', 2)
            ->assertJsonPath('items.0.warehouse', 'Cabang B');
    }

    public function test_low_stock_page_follows_the_users_branch_and_bell_is_capped(): void
    {
        // The navbar looks these up by name and fails when they do not exist.
        foreach (['baca absensi', 'baca gaji', 'baca hutang', 'baca inventory', 'baca kas', 'baca mutasi', 'baca pembelian', 'baca penerimaan barang', 'baca penjualan', 'baca pindah stok', 'baca piutang', 'baca retur', 'hapus gaji', 'kelola absensi', 'simpan gaji', 'update gaji'] as $permission) {
            \Spatie\Permission\Models\Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $other = $this->warehouse('Cabang B');
        foreach (range(1, 12) as $i) {
            $product = $this->product("Barang $i", ['min_stock' => 5]);
            Inventory::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $product->id, 'quantity' => $i === 1 ? -3 : 1]);
        }
        Inventory::create(['warehouse_id' => $other->id, 'product_id' => $this->product('Khusus B', ['min_stock' => 5])->id, 'quantity' => 0]);

        $this->actingAs($this->user('kasir'));
        $this->getJson(route('api.low-stock'))->assertJsonPath('total', 12)->assertJsonCount(10, 'items')->assertJsonPath('items.0.quantity', -3);
        // A cashier cannot reach another branch through the filter.
        $this->get(route('stok-rendah', ['warehouse_id' => $other->id]))->assertOk()->assertSee('Barang 12')->assertDontSee('Khusus B');

        $this->actingAs($this->user('master'));
        $this->get(route('stok-rendah'))->assertSee('Barang 12')->assertSee('Khusus B');
        $this->get(route('stok-rendah', ['warehouse_id' => $other->id]))->assertSee('Khusus B')->assertDontSee('Barang 12');
        $this->get(route('stok-rendah', ['search' => 'khusus']))->assertSee('Khusus B')->assertDontSee('Barang 12');
    }

    public function test_product_report_includes_branch_name(): void
    {
        $a = $this->user('kasir');
        $this->sell($a);

        $this->actingAs($a)->getJson(route('api.laporan-produk'))->assertJsonPath('data.0.warehouse.name', 'Cabang A');
    }

    public function test_product_report_loads_one_page_but_totals_every_row(): void
    {
        $user = $this->user('master');
        foreach (['DUS' => 1, 'PAK' => 2, 'ECERAN' => 3] as $unitType => $qty) {
            ProductReport::create([
                'product_id' => $this->product("Barang $unitType")->id, 'warehouse_id' => $this->warehouse->id, 'user_id' => $user->id,
                'unit' => 'X', 'unit_type' => $unitType, 'qty' => $qty, 'price' => 1000,
                'type' => 'PENJUALAN', 'for' => 'KELUAR', 'description' => '<b>x</b>',
            ]);
        }

        // Same columns the page sends.
        $columns = [['data' => '', 'searchable' => 'false', 'orderable' => 'false']];
        foreach (['product.name' => '', 'unit_type' => '', 'total_qty' => 'qty', 'price' => '', 'total_value' => '', 'warehouse.name' => '',
            'user.name' => '', 'customer.name' => '', 'supplier.name' => '', 'type' => '', 'for' => '', 'description' => ''] as $data => $name) {
            $columns[] = ['data' => $data, 'name' => $name, 'searchable' => $data === 'total_value' ? 'false' : 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']];
        }
        $load = fn (array $params) => $this->actingAs($user)->getJson(route('api.laporan-produk', $params + ['draw' => 1, 'start' => 0, 'length' => 1, 'columns' => $columns]))
            ->assertOk()->assertJsonMissingPath('error')->assertJsonCount(1, 'data')->assertJsonPath('recordsTotal', 3)
            ->assertJsonPath('totalDus', 1)->assertJsonPath('totalPak', 2)->assertJsonPath('totalEceran', 3)->assertJsonPath('totalNilai', 6000);

        $load([])->assertJsonPath('data.0.product.name', 'Barang DUS')->assertJsonPath('data.0.description', '&lt;b&gt;x&lt;/b&gt;');
        $load(['search' => ['value' => 'Barang PAK', 'regex' => 'false']])->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.product.name', 'Barang PAK');

        foreach (range(1, 12) as $column) {
            $load(['order' => [['column' => $column, 'dir' => 'desc']]]);
        }
        $load(['order' => [['column' => 5, 'dir' => 'desc']]])->assertJsonPath('data.0.product.name', 'Barang ECERAN');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function user(string $role): User
    {
        $user = User::factory()->create(['warehouse_id' => $this->warehouse->id]);
        $user->assignRole($role);

        foreach (['baca penjualan', 'simpan penjualan', 'baca draft', 'baca produk', 'baca settlement', 'simpan settlement', 'hapus settlement', 'simpan kas', 'update kas', 'hapus kas'] as $permission) {
            $user->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        return $user;
    }

    private function warehouse(string $name): Warehouse
    {
        return Warehouse::create(['name' => $name, 'address' => 'Jl. Tes', 'phone' => '0812']);
    }

    private function product(string $name, array $attributes = []): Product
    {
        return Product::create([
            'group' => 'Tes',
            'name' => $name,
            'unit_dus' => Unit::firstOrCreate(['name' => 'Dus'])->id,
            'unit_pak' => Unit::firstOrCreate(['name' => 'Pak'])->id,
            'unit_eceran' => Unit::firstOrCreate(['name' => 'Pcs'])->id,
            'dus_to_eceran' => 10,
            'pak_to_eceran' => 5,
            'price_sell_eceran' => 10000,
            'isShow' => true,
            ...$attributes,
        ]);
    }

    private function cart(User $cashier): SellCart
    {
        return SellCart::create([
            'cashier_id' => $cashier->id, 'product_id' => $this->product->id, 'unit_id' => $this->product->unit_eceran,
            'quantity' => 1, 'price' => 10000, 'diskon' => 0,
        ]);
    }

    private function draft(User $cashier, string $orderNumber, $createdAt): Sell
    {
        $sell = new Sell([
            'cashier_id' => $cashier->id, 'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'order_number' => $orderNumber, 'subtotal' => 10000, 'grand_total' => 10000, 'pay' => 0, 'change' => 0, 'payment_method' => 'cash', 'status' => 'draft',
            'transaction_date' => $createdAt->toDateString(),
        ]);
        $sell->created_at = $createdAt;
        $sell->save();

        SellCartDraft::create([
            'cashier_id' => $cashier->id, 'sell_id' => $sell->id, 'product_id' => $this->product->id,
            'unit_id' => $this->product->unit_eceran, 'quantity' => 1, 'price' => 10000, 'diskon' => 0,
        ]);

        return $sell;
    }

    private function form(array $overrides = []): array
    {
        return [
            'order_number' => 'PJ-FORM-STALE', 'customer' => $this->customer->id, 'subtotal' => '10.000', 'grand_total' => '10.000',
            'cash' => '10,000', 'transfer' => '', 'change' => '0', 'transaction_date' => now()->format('d/m/Y'), 'payment_method' => 'cash',
            ...$overrides,
        ];
    }

    private function completeDraft(User $cashier, Sell $draft, array $overrides = [])
    {
        return $this->actingAs($cashier)->put(route('penjualan-draft.update', $draft), $this->form($overrides));
    }

    private function sell(User $cashier, array $overrides = []): void
    {
        $this->cart($cashier);
        $this->actingAs($cashier)->post(route('penjualan.store'), $this->form($overrides))->assertOk();
    }
}
