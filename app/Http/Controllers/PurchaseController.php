<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptDetail;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductReport;
use App\Models\Purchase;
use App\Models\PurchaseCart;
use App\Models\PurchaseDeduction;
use App\Models\PurchaseDetail;
use App\Models\PurchaseRetur;
use App\Models\PurchaseReturDetail;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashflowService;
use App\Services\GoodsReceiptStockService;
use App\Services\ProductUnitConverter;
use App\Services\PurchaseDiscountCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    protected $cashflowService;

    public function __construct(
        CashflowService $cashflowService,
        private GoodsReceiptStockService $receiptStock,
        private PurchaseDiscountCalculator $discountCalculator,
    ) {
        $this->cashflowService = $cashflowService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $masters = User::role('master')->get();
        $warehouses = Warehouse::all();
        $users = User::all();

        return view('pages.purchase.index', compact('masters', 'warehouses', 'users'));
    }

    public function data(Request $request)
    {
        try {
            $role = auth()->user()->getRoleNames();
            $user_id = $request->input('user_id');
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $warehouse = $request->input('warehouse');
            $isExport = $request->input('export', false);

            $defaultDate = now()->format('Y-m-d');

            if (! $fromDate) {
                $fromDate = $defaultDate;
            }

            if (! $toDate) {
                $toDate = $defaultDate;
            }

            if ($role->first() == 'master') {
                $purchases = Purchase::with('details.product.unit_dus', 'details.product.unit_pak', 'details.product.unit_eceran', 'treasury', 'supplier', 'warehouse', 'user')
                    ->orderBy('id', 'desc');
            } else {
                $purchases = Purchase::with('details.product.unit_dus', 'details.product.unit_pak', 'details.product.unit_eceran', 'treasury', 'supplier', 'warehouse', 'user')
                    ->where('warehouse_id', auth()->user()->warehouse_id)
                    ->where('user_id', auth()->id())
                    ->orderBy('id', 'desc');
            }

            if ($warehouse) {
                $purchases->where('warehouse_id', $warehouse);
            }

            if ($user_id) {
                $purchases->where('user_id', $user_id);
            }

            if ($fromDate && $toDate) {
                $endDate = Carbon::parse($toDate)->endOfDay();

                $purchases->whereDate('created_at', '>=', $fromDate)
                    ->whereDate('created_at', '<=', $endDate);
            }

            $purchases = $purchases->get();

            return response()->json($purchases);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'error' => true,
                'message' => 'Terjadi kesalahan saat mengambil data pembelian.',
            ], 500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $suppliers = Supplier::all();
        $today = date('Ymd');
        $year = substr($today, 2, 2);
        $today = substr($today, 2);
        $warehouseId = auth()->user()->warehouse_id;
        $userId = auth()->id();

        $lastOrder = Purchase::where('user_id', $userId)
            ->where('warehouse_id', $warehouseId)
            ->whereDate('created_at', Carbon::today())
            ->orderBy('created_at', 'desc')
            ->first();

        if ($lastOrder) {
            // Extract the numerical part of the order number and increment it
            $lastOrderNumberPart = explode('-', $lastOrder->order_number);
            $lastOrderNumber = intval(end($lastOrderNumberPart));
            $newOrderNumber = $lastOrderNumber + 1;
        } else {
            // Reset the order number to 1
            $newOrderNumber = 1;
        }

        // Format the new order number with leading zeros
        $formattedOrderNumber = str_pad($newOrderNumber, 4, '0', STR_PAD_LEFT);

        // Generate the order number string with warehouseId in the middle
        $orderNumber = 'PL-'.$today.'-'.$warehouseId.auth()->id().'-'.$formattedOrderNumber;
        $cart = PurchaseCart::with('product.unit_dus', 'product.unit_pak', 'product.unit_eceran', 'goodsReceiptDetail.goodsReceipt')->where('user_id', auth()->id())->get();
        $subtotal = 0;
        foreach ($cart as $c) {
            $subtotal += $c->total_price;
        }
        $receiptSupplierId = $cart->first(fn ($c) => $c->goodsReceiptDetail)?->goodsReceiptDetail->goodsReceipt->supplier_id;

        return view('pages.purchase.create', compact('suppliers', 'cart', 'subtotal', 'orderNumber', 'receiptSupplierId'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'order_number' => ['required', 'string', 'max:255'],
            'reciept_date' => ['required', 'string'],
            'invoice' => ['required', 'string', 'max:255'],
        ], [
            'supplier_id.required' => 'Supplier wajib dipilih.',
            'supplier_id.exists' => 'Supplier yang dipilih tidak valid.',
            'order_number.required' => 'Nomor order wajib diisi.',
            'reciept_date.required' => 'Tanggal terima wajib diisi.',
            'invoice.required' => 'No. Faktur Supplier wajib diisi.',
        ]);

        $existingCart = PurchaseCart::with('goodsReceiptDetail.goodsReceipt')->where('user_id', auth()->id())->get();
        $linkedCart = $existingCart->whereNotNull('goods_receipt_detail_id');

        // all purchased goods must come from a goods receipt (stock is entered by gudang)
        if ($existingCart->isEmpty() || $linkedCart->count() !== $existingCart->count()) {
            return redirect()->back()->withInput()->withErrors(['error' => $existingCart->isEmpty()
                ? 'Keranjang kosong. Ambil barang dari Penerimaan Barang.'
                : 'Ada barang di keranjang yang bukan dari Penerimaan Barang. Hapus barang tersebut lalu ambil dari Penerimaan Barang.']);
        }

        if ($request->status === 'draft') {
            return redirect()->back()->withInput()->withErrors(['error' => 'Pembelian dari penerimaan barang tidak bisa disimpan sebagai draft.']);
        }

        $receiptSupplierIds = $linkedCart->map(fn ($c) => (int) $c->goodsReceiptDetail->goodsReceipt->supplier_id)->unique();
        if ($receiptSupplierIds->count() > 1 || $receiptSupplierIds->first() !== (int) $request->supplier_id) {
            return redirect()->back()->withInput()->withErrors(['supplier_id' => 'Supplier harus sama dengan supplier di penerimaan barang.']);
        }

        // potongan = deductions recorded on earlier purchases of this supplier, each claimed once
        $applyIds = collect($request->input('apply_deductions', []))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $appliedDeductions = PurchaseDeduction::available()->where('supplier_id', $request->supplier_id)->whereIn('id', $applyIds)->get();
        if ($appliedDeductions->count() !== $applyIds->count()) {
            return redirect()->back()->withInput()->withErrors(['error' => 'Potongan yang dipilih sudah dipakai atau bukan milik supplier ini.']);
        }
        $newDeductions = $this->newDeductions($request);

        try {

            // totals come from the cart, not the browser
            $subtotal = (int) $existingCart->sum('total_price');
            $remaint = (int) str_replace([',', '.'], '', $request->remaint ?? 0);
            // direct potongan on this invoice + deductions carried over from earlier purchases
            $potongan = (int) preg_replace('/\D/', '', (string) $request->potongan) + (int) round($appliedDeductions->sum('amount'));
            $tax = $this->taxAmount($request);
            $grandTotal = $subtotal + $tax - $potongan;
            if ($grandTotal < 0) {
                return redirect()->back()->withInput()->withErrors(['error' => 'Potongan melebihi total pembelian.']);
            }

            // Get payment method first
            $paymentMethod = $request->payment_method;
            $cash = (int) str_replace([',', '.'], '', $request->cash ?? 0);
            $transfer = (int) str_replace([',', '.'], '', $request->transfer ?? 0);
            $bayar = (int) str_replace([',', '.'], '', $request->pay ?? 0);

            // Calculate actual payment amount based on payment method
            $pay = 0;
            if ($paymentMethod === 'cash' && $cash > 0) {
                $pay = $cash;
            } elseif ($paymentMethod === 'transfer' && $transfer > 0) {
                $pay = $transfer;
            } elseif ($paymentMethod === 'split' && ($cash > 0 || $transfer > 0)) {
                $pay = $cash + $transfer;
            } elseif ($bayar > 0) {
                $pay = $bayar;
            }

            // Auto-detect payment method if not set
            if (empty($paymentMethod)) {
                if ($cash > 0 && $transfer > 0) {
                    $paymentMethod = 'split';
                    $pay = $cash + $transfer;
                } elseif ($cash > 0) {
                    $paymentMethod = 'cash';
                    $pay = $cash;
                } elseif ($transfer > 0) {
                    $paymentMethod = 'transfer';
                    $pay = $transfer;
                } elseif ($bayar > 0) {
                    $pay = $bayar;
                }
            }

            if ($pay < $grandTotal) {
                $status = 'hutang';
            } else {
                $status = 'lunas';
            }

            DB::beginTransaction();
            $touchedReceiptIds = [];

            $purchase = Purchase::create([
                'user_id' => auth()->id(),
                'supplier_id' => $request->supplier_id,
                'treasury_id' => $request->treasury_id,
                'warehouse_id' => auth()->user()->warehouse_id,
                'order_number' => $request->order_number,
                'invoice' => $request->invoice,
                'subtotal' => $subtotal,
                'potongan' => $potongan,
                'grand_total' => $grandTotal,
                'pay' => $pay,
                'reciept_date' => Carbon::createFromFormat('d/m/Y', $request->reciept_date)->format('Y-m-d'),
                'description' => $request->description,
                'tax' => $tax,
                'status' => $status,
                'payment_method' => $paymentMethod,
                'cash' => $cash,
                'transfer' => $transfer,
            ]);

            $supplier = Supplier::find($request->supplier_id);

            foreach ($existingCart as $cart) {
                $receiptLine = GoodsReceiptDetail::with('goodsReceipt')->withCount('purchaseDetail')->lockForUpdate()->find($cart->goods_receipt_detail_id);
                if (! $receiptLine || $receiptLine->purchase_detail_count > 0 || (int) $receiptLine->goodsReceipt->warehouse_id !== (int) auth()->user()->warehouse_id) {
                    throw ValidationException::withMessages(['error' => 'Barang penerimaan untuk '.$cart->product->name.' sudah diproses di pembelian lain. Hapus dari keranjang lalu ambil ulang.']);
                }
                if ((int) $receiptLine->product_id !== (int) $cart->product_id || (int) $receiptLine->unit_id !== (int) $cart->unit_id) {
                    throw ValidationException::withMessages(['error' => 'Penerimaan untuk '.$cart->product->name.' sudah diubah gudang. Hapus dari keranjang lalu ambil ulang.']);
                }

                PurchaseDetail::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $cart->product_id,
                    'goods_receipt_detail_id' => $cart->goods_receipt_detail_id,
                    'unit_id' => $cart->unit_id,
                    'quantity' => $cart->quantity,
                    'discount_fix' => $cart->discount_fix,
                    'discount_percent' => $cart->discount_percent,
                    'price_unit' => $cart->price_unit,
                    'gross_price_unit' => $cart->gross_price_unit,
                    'discounts' => $cart->discounts,
                    'total_price' => $cart->total_price,
                ]);

                // update product price
                $product = Product::find($cart->product_id);

                // Get the warehouse to check if it's out of town
                $warehouse = auth()->user()->warehouse;

                try {
                    if ($cart->unit_id == $product->unit_dus) {
                        if ($warehouse && $warehouse->isOutOfTown) {
                            if ($product->dus_to_eceran <= 0) {
                                Log::error('DivisionByZeroError: Product ID '.$product->id.' has dus_to_eceran = '.$product->dus_to_eceran.' (Product: '.$product->name.')');
                                throw new \DivisionByZeroError('Product '.$product->name.' (ID: '.$product->id.') has invalid dus_to_eceran value: '.$product->dus_to_eceran);
                            }
                            $product->lastest_price_eceran_out_of_town = $cart->price_unit / $product->dus_to_eceran;
                        } else {
                            if ($product->dus_to_eceran <= 0) {
                                Log::error('DivisionByZeroError: Product ID '.$product->id.' has dus_to_eceran = '.$product->dus_to_eceran.' (Product: '.$product->name.')');
                                throw new \DivisionByZeroError('Product '.$product->name.' (ID: '.$product->id.') has invalid dus_to_eceran value: '.$product->dus_to_eceran);
                            }
                            $product->lastest_price_eceran = $cart->price_unit / $product->dus_to_eceran;
                        }
                    } elseif ($cart->unit_id == $product->unit_pak) {
                        if ($warehouse && $warehouse->isOutOfTown) {
                            if ($product->pak_to_eceran <= 0) {
                                Log::error('DivisionByZeroError: Product ID '.$product->id.' has pak_to_eceran = '.$product->pak_to_eceran.' (Product: '.$product->name.')');
                                throw new \DivisionByZeroError('Product '.$product->name.' (ID: '.$product->id.') has invalid pak_to_eceran value: '.$product->pak_to_eceran);
                            }
                            $product->lastest_price_eceran_out_of_town = $cart->price_unit / $product->pak_to_eceran;
                        } else {
                            if ($product->pak_to_eceran <= 0) {
                                Log::error('DivisionByZeroError: Product ID '.$product->id.' has pak_to_eceran = '.$product->pak_to_eceran.' (Product: '.$product->name.')');
                                throw new \DivisionByZeroError('Product '.$product->name.' (ID: '.$product->id.') has invalid pak_to_eceran value: '.$product->pak_to_eceran);
                            }
                            $product->lastest_price_eceran = $cart->price_unit / $product->pak_to_eceran;
                        }
                    } elseif ($cart->unit_id == $product->unit_eceran) {
                        if ($warehouse && $warehouse->isOutOfTown) {
                            $product->lastest_price_eceran_out_of_town = $cart->price_unit;
                        } else {
                            $product->lastest_price_eceran = $cart->price_unit;
                        }
                    }
                } catch (\DivisionByZeroError $e) {
                    Log::error('DivisionByZeroError in PurchaseController::store: '.$e->getMessage());
                    throw $e;
                }
                $product->update();

                // stock already entered at goods receipt: only book the difference against the invoice qty
                $this->receiptStock->adjust($receiptLine, (float) $cart->quantity - (float) $receiptLine->quantity, 'PENYESUAIAN PENERIMAAN', 'Pembelian '.$request->order_number, (float) $cart->price_unit);
                $touchedReceiptIds[] = $receiptLine->goods_receipt_id;
            }

            // claim atomically: a deduction taken by another purchase in the meantime fails the whole save
            if ($applyIds->isNotEmpty()
                && PurchaseDeduction::available()->whereIn('id', $applyIds)->update(['applied_purchase_id' => $purchase->id]) !== $applyIds->count()) {
                throw ValidationException::withMessages(['error' => 'Potongan yang dipilih sudah dipakai di pembelian lain.']);
            }
            foreach ($newDeductions as $deduction) {
                $purchase->deductions()->create($deduction + ['supplier_id' => $purchase->supplier_id]);
            }

            // clear the cart
            PurchaseCart::where('user_id', auth()->id())->delete();

            // Fix: Check if we have any payment amount, not just the generic pay field

            if ($pay > 0) {

                if ($paymentMethod) {
                    // Change back to using handlePurchasePayment
                    $this->cashflowService->handlePurchasePayment(
                        warehouseId: auth()->user()->warehouse_id,
                        orderNumber: $request->order_number,
                        supplierName: $supplier->name,
                        paymentMethod: $paymentMethod,
                        cash: $cash,
                        transfer: $transfer,
                        grandTotal: $grandTotal  // Pass grand total
                    );
                } else {
                }
            } else {
            }

            GoodsReceipt::whereIn('id', array_unique($touchedReceiptIds))->get()->each->recalculateStatus();

            DB::commit();

            return redirect()->route('pembelian.index')->with('success', 'Pembelian berhasil ditambahkan');
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            return redirect()->back()->withErrors(['error' => 'Terjadi kesalahan saat menyimpan pembelian.']);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        $userRoles = auth()->user()->getRoleNames();

        $query = Purchase::with([
            'supplier',
            'warehouse',
            'details.product.unit_dus',
            'details.product.unit_pak',
            'details.product.unit_eceran',
            'details.unit',
        ]);

        // Apply warehouse filter for non-master users
        if ($userRoles->first() != 'master') {
            $query->where('warehouse_id', auth()->user()->warehouse_id);
        }

        $purchase = $query->find($id);

        if (! $purchase) {
            return response()->json(['error' => 'Data pembelian tidak ditemukan atau Anda tidak memiliki akses'], 404);
        }

        // If 'details_only' parameter is present, return only details array
        if ($request->has('details_only')) {
            return response()->json($purchase->details);
        }

        // Otherwise, return the full purchase for the purchase and debt detail modals
        return response()->json($purchase->loadMissing([
            'user:id,name',
            'details.goodsReceiptDetail.goodsReceipt.user:id,name',
            'appliedDeductions.purchase:id,invoice,order_number',
        ]));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        // Optimized query with only necessary relationships
        $purchase = Purchase::with([
            'details.product:id,name,price_sell_dus,unit_dus,unit_pak,unit_eceran,dus_to_eceran,pak_to_eceran',
            'details.unit:id,name',
            'supplier:id,name',
            'warehouse:id,name',
        ])->findOrFail($id);

        // Only get suppliers for the dropdown
        $suppliers = Supplier::select('id', 'name')->orderBy('name', 'asc')->get();

        // Get all units for the select dropdowns
        $units = Unit::select('id', 'name')->orderBy('name', 'asc')->get();

        // Pre-build unit options for better performance
        $unitOptions = $units->mapWithKeys(function ($unit) {
            return [$unit->id => $unit->name];
        });

        return view('pages.purchase.edit', compact('purchase', 'suppliers', 'unitOptions'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        DB::beginTransaction();
        try {
            // 1. Get original purchase details for reversal
            $purchase = Purchase::with(['details.product', 'details.unit'])->findOrFail($id);

            $product_ids = $request->input('product_id', []);
            $unit_ids = $request->input('unit_id', []);
            $quantities = $request->input('qty', []);
            $discount_fixes = $request->input('discount_fix', []);
            $discount_percents = $request->input('discount_percent', []);
            $price_units = $request->input('price_unit', []);
            $tax = $this->taxAmount($request);

            foreach ($purchase->details as $index => $detail) {
                if ($detail->goods_receipt_detail_id
                    && ((int) ($product_ids[$index] ?? 0) !== (int) $detail->product_id || (int) ($unit_ids[$index] ?? 0) !== (int) $detail->unit_id)) {
                    DB::rollBack();

                    return redirect()->back()->withErrors(['error' => 'Produk/satuan dari penerimaan barang tidak bisa diganti. Ubah jumlahnya saja.']);
                }
            }

            // Validate inputs
            foreach ($quantities as $qty) {
                if ($qty <= 0) {
                    throw new \Exception('Quantity must be greater than 0');
                }
            }

            // 2. Calculate each line and the new subtotal
            $lineValues = [];
            foreach ($purchase->details as $index => $detail) {
                $formPrice = (int) str_replace(['Rp. ', '.', ','], '', $price_units[$index]);
                $qty = (float) $quantities[$index];

                if ($detail->gross_price_unit !== null) {
                    // price input holds the invoice (gross) price; stacked discounts stay as entered
                    $totals = $this->discountCalculator->lineTotals($formPrice, $qty, $detail->discounts ?? []);
                    $lineValues[$index] = [
                        'price_unit' => $totals['price_unit'],
                        'gross_price_unit' => $formPrice,
                        'discount_fix' => $totals['discount_total'],
                        'discount_percent' => 0,
                        'total_price' => $totals['total'],
                    ];
                } else {
                    $lineValues[$index] = [
                        'price_unit' => $formPrice,
                        'gross_price_unit' => null,
                        'discount_fix' => $discount_fixes[$index],
                        'discount_percent' => $discount_percents[$index],
                        'total_price' => ($formPrice - $discount_fixes[$index]) * (1 - $discount_percents[$index] / 100) * $qty,
                    ];
                }
            }
            $subtotal = array_sum(array_column($lineValues, 'total_price'));
            $grand_total = $subtotal + $tax - (int) $purchase->potongan;

            // 3. For each detail, reverse old inventory and create new
            foreach ($purchase->details as $index => $detail) {
                // Reverse old inventory
                $this->reverseInventoryChange($detail, $purchase->warehouse_id);

                $numericPriceUnit = $lineValues[$index]['price_unit'];

                // Apply new inventory
                $this->applyNewInventoryChange(
                    $product_ids[$index],
                    $unit_ids[$index],
                    $quantities[$index],
                    $purchase->warehouse_id,
                    $purchase->order_number,
                    $numericPriceUnit
                );
            }

            // 4. Update purchase record
            $purchase->update([
                'invoice' => $request->invoice,
                'supplier_id' => $request->supplier_id,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'grand_total' => $grand_total,
            ]);

            // 5. Update purchase details
            foreach ($purchase->details as $index => $detail) {
                $detail->update(array_merge($lineValues[$index], [
                    'product_id' => $product_ids[$index],
                    'unit_id' => $unit_ids[$index],
                    'quantity' => $quantities[$index],
                ]));
            }

            DB::commit();

            return redirect()->route('pembelian.index')->with('success', 'Pembelian berhasil diupdate');
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return redirect()->back()->withErrors(['error' => 'Gagal mengupdate pembelian.']);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        DB::beginTransaction();
        try {
            $purchase = Purchase::with(['details.product', 'details.unit', 'details.goodsReceiptDetail'])->find($id);

            if (! $purchase) {
                DB::rollBack();

                return redirect()->route('pembelian.index')->with('error', 'Data pembelian tidak ditemukan');
            }

            $usedBy = $purchase->deductions()->whereNotNull('applied_purchase_id')->with('appliedPurchase:id,order_number')->first();
            if ($usedBy) {
                DB::rollBack();

                return redirect()->back()->withErrors(['error' => 'Potongan dari pembelian ini sudah dipakai di pembelian '.$usedBy->appliedPurchase?->order_number.'. Hapus pembelian itu dulu.']);
            }

            $receiptIds = [];

            // Decrease stock for each purchase detail
            foreach ($purchase->details as $detail) {
                $receiptLine = $detail->goodsReceiptDetail;
                if ($receiptLine) {
                    // goods stay in the warehouse: undo only the invoice-vs-receipt difference, line goes back to pending
                    $this->receiptStock->adjust($receiptLine, (float) $receiptLine->quantity - (float) $detail->quantity, 'PENYESUAIAN PENERIMAAN', 'Hapus Pembelian '.$purchase->order_number, (float) $detail->price_unit);
                    $receiptIds[] = $receiptLine->goods_receipt_id;

                    continue;
                }

                $this->reverseInventoryChange($detail, $purchase->warehouse_id, true);
            }

            // Delete the purchase (this will also cascade delete the details)
            $purchase->delete();

            GoodsReceipt::whereIn('id', array_unique($receiptIds))->get()->each->recalculateStatus();

            DB::commit();
            $message = 'Pembelian berhasil dihapus';

            return redirect()->route('pembelian.index')->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return redirect()->back()->withErrors(['error' => 'Gagal menghapus pembelian.']);
        }
    }

    public function addCart(Request $request)
    {
        $request->validate(['requests' => 'required|array'], ['requests.required' => 'Tidak ada barang yang dipilih']);

        $userId = auth()->id();
        $requests = $request->input('requests');

        foreach ($requests as $inputRequest) {
            $productId = $inputRequest['product_id'];

            // Process quantity_dus if it exists
            if (isset($inputRequest['quantity_dus']) && $inputRequest['quantity_dus']) {
                $this->processCartItem($userId, $productId, $inputRequest['quantity_dus'], $inputRequest['unit_dus'], $inputRequest['price_dus'], $inputRequest['discount_fix_dus'] ?? 0, $inputRequest['discount_percent_dus'] ?? 0);
            }

            // Process quantity_pak if it exists
            if (isset($inputRequest['quantity_pak']) && $inputRequest['quantity_pak']) {
                $this->processCartItem($userId, $productId, $inputRequest['quantity_pak'], $inputRequest['unit_pak'], $inputRequest['price_pak'], $inputRequest['discount_fix_pak'] ?? 0, $inputRequest['discount_percent_pak'] ?? 0);
            }

            // Process quantity_eceran if it exists
            if (isset($inputRequest['quantity_eceran']) && $inputRequest['quantity_eceran']) {
                $this->processCartItem($userId, $productId, $inputRequest['quantity_eceran'], $inputRequest['unit_eceran'], $inputRequest['price_eceran'], $inputRequest['discount_fix_eceran'] ?? 0, $inputRequest['discount_percent_eceran'] ?? 0);
            }
        }

        return redirect()->back();
    }

    private function processCartItem($userId, $productId, $quantity, $unitId, $price, $discountFix, $discountPercent)
    {
        $quantity = round((float) $quantity, 2);
        $price = (float) str_replace(',', '', $price);
        $discountFix = (float) str_replace(',', '', $discountFix);
        $discountPercent = (float) str_replace(',', '', $discountPercent);
        $totalPrice = 0;

        // calculated total price if discount_fix or discount_percent exists or both exists
        if ($discountFix && $discountPercent) {
            $totalPrice = ($price * $quantity) - $discountFix - ($price * $quantity * $discountPercent / 100);
        } elseif ($discountFix) {
            $totalPrice = ($price * $quantity) - $discountFix;
        } elseif ($discountPercent) {
            $totalPrice = ($price * $quantity) - ($price * $quantity * $discountPercent / 100);
        } else {
            $totalPrice = $price * $quantity;
        }

        $existingCart = PurchaseCart::where('user_id', $userId)
            ->where('product_id', $productId)
            ->where('unit_id', $unitId)
            ->whereNull('goods_receipt_detail_id')
            ->first();

        if ($existingCart) {
            $existingCart->quantity = round((float) $existingCart->quantity + $quantity, 2);
            $existingCart->update();
        } else {
            PurchaseCart::create([
                'user_id' => $userId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'quantity' => $quantity,
                'discount_fix' => $discountFix,
                'discount_percent' => $discountPercent,
                'price_unit' => $totalPrice / $quantity,
                'total_price' => $totalPrice,
            ]);
        }
    }

    /**
     * Goods receipts of the user's warehouse that still have lines waiting for a purchase.
     */
    /** deductions from earlier purchases of a supplier that can still be claimed */
    public function availableDeductions(Request $request)
    {
        $request->validate(['supplier_id' => 'required|integer']);

        return response()->json(PurchaseDeduction::available()
            ->where('supplier_id', $request->supplier_id)
            ->with('purchase:id,invoice,order_number')
            ->orderBy('id')
            ->get()
            ->map(fn (PurchaseDeduction $d) => ['id' => $d->id, 'label' => $d->label(), 'amount' => (float) $d->amount]));
    }

    public function receiptsForCart()
    {
        $inCart = PurchaseCart::where('user_id', auth()->id())->whereNotNull('goods_receipt_detail_id')->pluck('goods_receipt_detail_id');

        $receipts = GoodsReceipt::with([
            'supplier:id,name',
            'details' => fn ($q) => $q->pending()->whereNotIn('id', $inCart)->with('product', 'unit:id,name'),
        ])
            ->where('warehouse_id', auth()->user()->warehouse_id)
            ->whereIn('status', ['pending', 'partial'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn ($receipt) => $receipt->details->isNotEmpty())
            ->values();

        // suggest the last purchase price (per line unit) as the starting value of the price input
        $outOfTown = (bool) auth()->user()->warehouse?->isOutOfTown;
        $converter = app(ProductUnitConverter::class);

        return response()->json($receipts->map(fn ($receipt) => [
            'id' => $receipt->id,
            'receipt_number' => $receipt->receipt_number,
            'receipt_date' => $receipt->receipt_date,
            'delivery_note' => $receipt->delivery_note,
            'supplier' => $receipt->supplier,
            'details' => $receipt->details->map(fn ($line) => [
                'id' => $line->id,
                'quantity' => $line->quantity,
                'product' => ['name' => $line->product->name],
                'unit' => ['name' => $line->unit->name],
                'suggested_price' => round($converter->convertPriceFromEceran(
                    (float) ($outOfTown ? $line->product->lastest_price_eceran_out_of_town : $line->product->lastest_price_eceran),
                    $line->unit_id,
                    $line->product
                )),
            ]),
        ]));
    }

    /**
     * Put checked goods-receipt lines into the purchase cart, one cart row per line (never merged).
     */
    public function addCartFromReceipt(Request $request)
    {
        $request->validate([
            'detail_ids' => ['required', 'array', 'min:1'],
            'detail_ids.*' => ['integer'],
            'prices' => ['required', 'array'],
        ], [
            'detail_ids.required' => 'Pilih minimal satu barang dari penerimaan.',
        ]);

        foreach ($request->detail_ids as $detailId) {
            $price = PurchaseDiscountCalculator::parseRupiah($request->input("prices.$detailId"));
            if (! $price) {
                return redirect()->back()->withErrors(['error' => 'Harga beli wajib diisi untuk setiap barang yang dicentang.']);
            }
        }

        $ids = array_unique(array_map('intval', $request->detail_ids));
        $lines = GoodsReceiptDetail::with('goodsReceipt')
            ->pending()
            ->whereIn('id', $ids)
            ->whereHas('goodsReceipt', fn ($q) => $q->where('warehouse_id', auth()->user()->warehouse_id))
            ->get();

        if ($lines->count() !== count($ids)) {
            return redirect()->back()->withErrors(['error' => 'Sebagian barang sudah diproses di pembelian lain atau bukan milik cabang Anda.']);
        }

        $cart = PurchaseCart::with('goodsReceiptDetail.goodsReceipt')->where('user_id', auth()->id())->get();
        $supplierIds = $lines->map(fn ($line) => (int) $line->goodsReceipt->supplier_id)
            ->merge($cart->filter(fn ($c) => $c->goodsReceiptDetail)->map(fn ($c) => (int) $c->goodsReceiptDetail->goodsReceipt->supplier_id))
            ->unique();

        if ($supplierIds->count() > 1) {
            return redirect()->back()->withErrors(['error' => 'Barang dari supplier berbeda tidak bisa digabung dalam satu pembelian.']);
        }

        $lineRows = [];
        foreach ($lines as $line) {
            $line->loadMissing('product');
            $discounts = $this->discountCalculator->normalize($request->input("discounts.{$line->id}"), $line->product->name);
            $gross = PurchaseDiscountCalculator::parseRupiah($request->input("prices.{$line->id}"));
            $totals = $this->discountCalculator->lineTotals($gross, (float) $line->quantity, $discounts);
            if ($totals['total'] <= 0) {
                return redirect()->back()->withErrors(['error' => "Total diskon {$line->product->name} melebihi harga."]);
            }
            $lineRows[] = [$line, $gross, $discounts, $totals];
        }

        $inCart = $cart->pluck('goods_receipt_detail_id')->filter();
        foreach ($lineRows as [$line, $gross, $discounts, $totals]) {
            if ($inCart->contains($line->id)) {
                continue;
            }

            PurchaseCart::create([
                'user_id' => auth()->id(),
                'product_id' => $line->product_id,
                'goods_receipt_detail_id' => $line->id,
                'unit_id' => $line->unit_id,
                'quantity' => round((float) $line->quantity, 2),
                'discount_fix' => $totals['discount_total'],
                'discount_percent' => 0,
                'price_unit' => $totals['price_unit'],
                'gross_price_unit' => $gross,
                'discounts' => $discounts,
                'total_price' => $totals['total'],
            ]);
        }

        return redirect()->back()->with('success', 'Barang dari penerimaan berhasil dimasukkan ke keranjang. Sesuaikan jumlahnya bila berbeda dengan faktur.');
    }

    public function destroyCart($id)
    {
        PurchaseCart::find($id)?->delete(); // already gone (double click, old tab) is fine

        return redirect()->back();
    }

    public function updateCartQuantity(Request $request, $id)
    {
        $request->validate([
            'quantity' => 'required|numeric|decimal:0,2|min:0.01',
        ]);

        $purchaseCart = PurchaseCart::findOrFail($id);
        $newQuantity = round((float) $request->quantity, 2);

        if ($purchaseCart->gross_price_unit !== null) {
            $totals = $this->discountCalculator->lineTotals((float) $purchaseCart->gross_price_unit, $newQuantity, $purchaseCart->discounts ?? []);
            $purchaseCart->update([
                'quantity' => $newQuantity,
                'price_unit' => $totals['price_unit'],
                'discount_fix' => $totals['discount_total'],
                'total_price' => $totals['total'],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Quantity updated successfully',
                'data' => [
                    'quantity' => round((float) $purchaseCart->quantity, 2),
                    'subtotal' => round((float) $purchaseCart->total_price, 2),
                ],
            ]);
        }

        // Recalculate total price based on new quantity
        $totalPrice = 0;
        $priceUnit = $purchaseCart->price_unit;

        if ($purchaseCart->discount_fix && $purchaseCart->discount_percent) {
            $totalPrice = ($priceUnit * $newQuantity) - $purchaseCart->discount_fix - ($priceUnit * $newQuantity * $purchaseCart->discount_percent / 100);
        } elseif ($purchaseCart->discount_fix) {
            $totalPrice = ($priceUnit * $newQuantity) - $purchaseCart->discount_fix;
        } elseif ($purchaseCart->discount_percent) {
            $totalPrice = ($priceUnit * $newQuantity) - ($priceUnit * $newQuantity * $purchaseCart->discount_percent / 100);
        } else {
            $totalPrice = $priceUnit * $newQuantity;
        }

        // Update cart
        $purchaseCart->quantity = $newQuantity;
        $purchaseCart->total_price = $totalPrice;
        $purchaseCart->save();

        return response()->json([
            'success' => true,
            'message' => 'Quantity updated successfully',
            'data' => [
                'quantity' => round((float) $purchaseCart->quantity, 2),
                'subtotal' => round((float) $purchaseCart->total_price, 2),
            ],
        ]);
    }

    public function debt()
    {
        $warehouses = Warehouse::all();
        $users = User::all();

        return view('pages.purchase.debt', compact('warehouses', 'users'));
    }

    public function dataDebt(Request $request)
    {
        $userRoles = auth()->user()->getRoleNames();
        $user_id = $request->input('user_id');
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $warehouse = $request->input('warehouse');

        if ($userRoles->first() == 'master') {
            $purchases = Purchase::with('supplier', 'treasury', 'warehouse')
                ->where('status', 'hutang');
        } else {
            $purchases = Purchase::with('supplier', 'treasury', 'warehouse')
                ->where('warehouse_id', auth()->user()->warehouse_id)
                ->where('status', 'hutang');
        }

        if ($warehouse) {
            $purchases->where('warehouse_id', $warehouse);
        }

        if ($user_id) {
            $purchases->where('user_id', $user_id);
        }

        if ($fromDate && $toDate) {
            $endDate = Carbon::parse($toDate)->endOfDay();

            $purchases->whereDate('created_at', '>=', $fromDate)
                ->whereDate('created_at', '<=', $endDate);
        }

        $purchases = $purchases->orderBy('id', 'desc')->get();

        return response()->json($purchases);
    }

    public function payDebtPage(string $id)
    {
        $debt = Purchase::with('supplier', 'treasury', 'warehouse')->findOrFail($id);
        $purchaseReturs = PurchaseRetur::with(['details' => function ($query) {
            $query->where('status', '!=', 'clearance')
                ->orWhereNull('status');
        }, 'details.product', 'details.unit'])
            ->whereHas('purchase', function ($query) use ($debt) {
                $query->where('supplier_id', $debt->supplier_id);
            })
            ->whereHas('details', function ($query) {
                $query->where('status', '!=', 'clearance')
                    ->orWhereNull('status');
            })
            ->get();

        return view('pages.purchase.payDebt', compact('debt', 'purchaseReturs'));
    }

    public function payDebt(Request $request)
    {
        // Sanitize the inputs
        $retur = intval(str_replace(',', '', $request->input('retur')));
        $potongan = intval(str_replace(',', '', $request->input('potongan')));
        $bayarHutang = intval(str_replace(',', '', $request->input('bayar_hutang')));
        $selectedReturs = array_map('intval', $request->input('selected_returs', []));

        DB::beginTransaction();
        try {
            // Fetch debt
            $debt = Purchase::with('supplier')->find($request->debt_id);
            if (! $debt) {
                DB::rollBack();

                return redirect()->back()->withErrors('Debt not found.');
            }

            // Update grand total and payment
            $debt->grand_total -= $retur;
            $debt->pay += $bayarHutang;

            // Update status to 'lunas' if fully paid
            if ($debt->pay >= $debt->grand_total) {
                $debt->status = 'lunas';
            }

            $debt->save();

            // Update selected return products
            $this->updateSelectedReturs($selectedReturs);

            // Create cash flow records
            $this->createCashflow($debt, $bayarHutang, $potongan, $request->payment_method);

            DB::commit();

            return redirect()->route('hutang')->withSuccess('Berhasil bayar hutang');
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);

            return redirect()->back()->withErrors('Terjadi kesalahan saat membayar hutang.');
        }
    }

    private function updateSelectedReturs(array $selectedReturs)
    {
        foreach ($selectedReturs as $returProduct) {
            $purchaseReturs = PurchaseReturDetail::find($returProduct);
            if ($purchaseReturs) {
                $purchaseReturs->status = 'clearance';
                $purchaseReturs->save();
            } else {
                return redirect()->back()->withErrors("Retur product with ID {$returProduct} not found.");
            }
        }
    }

    private function createCashflow($debt, $bayarHutang, $potongan, $paymentMethod)
    {
        // Map payment method ID to string
        $paymentMethodString = $this->mapPaymentMethod($paymentMethod);

        // Handle debt payment using service
        $this->cashflowService->handleDebtPayment(
            warehouseId: $debt->warehouse_id,
            orderNumber: $debt->order_number,
            supplierName: $debt->supplier->name,
            bayarHutang: $bayarHutang,
            potongan: $potongan,
            paymentMethod: $paymentMethodString
        );
    }

    /**
     * Map payment method ID to string representation
     */
    private function mapPaymentMethod($paymentMethodId)
    {
        switch ($paymentMethodId) {
            case 1:
                return 'kas kecil';
            case 2:
                return 'kas besar';
            case 'transfer':
                return 'transfer';
            case 'cash':
                return 'cash';
            default:
                return 'kas kecil'; // Default fallback
        }
    }

    private function convertToBaseUnit($quantity, $unitId, $product)
    {
        if ($unitId == $product->unit_dus) {
            return $quantity * $product->dus_to_eceran;
        } elseif ($unitId == $product->unit_pak) {
            return $quantity * $product->pak_to_eceran;
        }

        return $quantity; // Already in eceran
    }

    private function getUnitType($unitId, $product)
    {
        if ($unitId == $product->unit_dus) {
            return 'DUS';
        } elseif ($unitId == $product->unit_pak) {
            return 'PAK';
        }

        return 'ECERAN';
    }

    private function reverseInventoryChange($detail, $warehouseId, $isDeletion = false)
    {
        // Convert quantity to base unit (eceran)
        $baseQuantity = $this->convertToBaseUnit($detail->quantity, $detail->unit_id, $detail->product);

        // Update inventory
        $inventory = Inventory::where('warehouse_id', $warehouseId)
            ->where('product_id', $detail->product_id)
            ->first();

        if ($inventory) {
            $inventory->decrement('quantity', $baseQuantity);
        }

        // Create reversal product report with appropriate type based on context
        $type = $isDeletion ? 'PEMBELIAN_HAPUS' : 'PEMBELIAN_EDIT_REVERSAL';
        $description = $isDeletion ?
            'Hapus Pembelian '.$detail->purchase->order_number :
            'Reversal Pembelian Edit '.$detail->purchase->order_number;

        ProductReport::create([
            'product_id' => $detail->product_id,
            'warehouse_id' => $warehouseId,
            'user_id' => auth()->id(),
            'unit' => $detail->unit->name,
            'unit_type' => $this->getUnitType($detail->unit_id, $detail->product),
            'qty' => -$detail->quantity, // Negative to indicate reversal
            'price' => $detail->price_unit,
            'for' => 'KELUAR',
            'type' => $type,
            'description' => $description,
        ]);
    }

    private function applyNewInventoryChange($productId, $unitId, $quantity, $warehouseId, $orderNumber, $priceUnit)
    {
        $product = Product::findOrFail($productId);
        $unit = Unit::findOrFail($unitId);

        // Convert quantity to base unit (eceran)
        $baseQuantity = $this->convertToBaseUnit($quantity, $unitId, $product);

        // Update inventory
        $inventory = Inventory::firstOrCreate(
            ['warehouse_id' => $warehouseId, 'product_id' => $productId],
            ['quantity' => 0]
        );

        $inventory->increment('quantity', $baseQuantity);

        // Create new product report
        ProductReport::create([
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'user_id' => auth()->id(),
            'unit' => $unit->name,
            'unit_type' => $this->getUnitType($unitId, $product),
            'qty' => $quantity,
            'price' => $priceUnit,
            'for' => 'MASUK',
            'type' => 'PEMBELIAN_EDIT',
            'description' => 'Update Pembelian '.$orderNumber,
        ]);
    }

    /**
     * PPN is entered as the invoice's tax amount (rupiah), only when the PPN box is checked.
     */
    private function taxAmount(Request $request): int
    {
        return $request->boolean('has_tax') ? (int) preg_replace('/\D/', '', (string) $request->tax) : 0;
    }

    /**
     * Deductions typed on this purchase (name + amount) for the supplier's next purchase.
     *
     * @return array<int, array{name: string, amount: int}>
     */
    private function newDeductions(Request $request): array
    {
        $rows = [];
        foreach ((array) $request->input('deductions', []) as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $amount = (int) preg_replace('/\D/', '', (string) ($row['amount'] ?? ''));
            if ($name === '' && $amount === 0) {
                continue;
            }
            if ($name === '' || $amount <= 0 || mb_strlen($name) > 50) {
                throw ValidationException::withMessages(['error' => 'Potongan untuk pembelian berikutnya perlu nama (maks. 50 huruf) dan nominal.']);
            }
            $rows[] = ['name' => $name, 'amount' => $amount];
        }

        return $rows;
    }
}
