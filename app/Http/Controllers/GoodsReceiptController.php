<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptDetail;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Services\AuthorizationService;
use App\Services\GoodsReceiptStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GoodsReceiptController extends Controller
{
    public function __construct(
        private GoodsReceiptStockService $stock,
        private AuthorizationService $authorization,
    ) {}

    public function index()
    {
        return view('pages.goods-receipt.index');
    }

    public function data()
    {
        $receipts = GoodsReceipt::with('supplier:id,name', 'warehouse:id,name', 'user:id,name')
            ->withCount(['details', 'details as consumed_count' => fn ($q) => $q->has('purchaseDetail')])
            ->when(! $this->authorization->isMaster(), fn ($q) => $q->where('warehouse_id', $this->authorization->getUserWarehouseId()))
            ->orderByDesc('id')
            ->get();

        return response()->json($receipts);
    }

    public function create()
    {
        return view('pages.goods-receipt.form', [
            'receipt' => null,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'unitOptions' => Unit::pluck('name', 'id'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateReceipt($request);

        $receipt = DB::transaction(function () use ($data) {
            $receipt = GoodsReceipt::create([
                'warehouse_id' => auth()->user()->warehouse_id,
                'supplier_id' => $data['supplier_id'],
                'user_id' => auth()->id(),
                'receipt_date' => $data['receipt_date'],
                'delivery_note' => $data['delivery_note'] ?? null,
                'description' => $data['description'] ?? null,
                'status' => 'pending',
            ]);
            $receipt->update(['receipt_number' => 'PB-'.now()->format('ymd').'-'.str_pad($receipt->id, 5, '0', STR_PAD_LEFT)]);

            foreach ($data['items'] as $item) {
                $line = $receipt->details()->create($this->lineAttributes($item));
                $this->stock->adjust($line, (float) $line->quantity, 'PENERIMAAN BARANG', 'Penerimaan '.$receipt->receipt_number);
            }

            return $receipt;
        });

        return redirect()->route('penerimaan-barang.show', $receipt->id)->with('success', 'Penerimaan barang berhasil disimpan, stok sudah bertambah');
    }

    public function show(string $id)
    {
        $receipt = $this->findReceipt($id)->load('supplier', 'warehouse', 'user', 'details.product', 'details.unit', 'details.purchaseDetail.purchase');

        return view('pages.goods-receipt.show', compact('receipt'));
    }

    public function edit(string $id)
    {
        $receipt = $this->findReceipt($id)->load('details.product', 'details.unit', 'details.purchaseDetail.purchase');

        return view('pages.goods-receipt.form', [
            'receipt' => $receipt,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'unitOptions' => Unit::pluck('name', 'id'),
        ]);
    }

    public function update(Request $request, string $id)
    {
        $receipt = $this->findReceipt($id);
        $data = $this->validateReceipt($request);

        DB::transaction(function () use ($receipt, $data) {
            $lines = GoodsReceiptDetail::where('goods_receipt_id', $receipt->id)->withCount('purchaseDetail')->lockForUpdate()->get()->keyBy('id');
            $hasConsumed = $lines->contains(fn ($line) => $line->purchase_detail_count > 0);

            if ($hasConsumed && (int) $data['supplier_id'] !== (int) $receipt->supplier_id) {
                throw ValidationException::withMessages(['supplier_id' => 'Supplier tidak bisa diubah karena sebagian barang sudah masuk pembelian.']);
            }

            $receipt->update([
                'supplier_id' => $data['supplier_id'],
                'receipt_date' => $data['receipt_date'],
                'delivery_note' => $data['delivery_note'] ?? null,
                'description' => $data['description'] ?? null,
            ]);

            $description = 'Edit Penerimaan '.$receipt->receipt_number;
            $keptIds = [];

            foreach ($data['items'] as $item) {
                if (empty($item['id'])) {
                    $line = $receipt->details()->create($this->lineAttributes($item));
                    $this->stock->adjust($line, (float) $line->quantity, 'PENERIMAAN BARANG', $description);

                    continue;
                }

                $line = $lines->get($item['id']);
                if (! $line || $line->purchase_detail_count > 0) {
                    throw ValidationException::withMessages(['items' => 'Barang yang sudah masuk pembelian tidak bisa diubah.']);
                }
                $keptIds[] = $line->id;

                $attributes = $this->lineAttributes($item);
                $sameUnit = (int) $line->product_id === (int) $attributes['product_id'] && (int) $line->unit_id === (int) $attributes['unit_id'];

                if ($sameUnit) {
                    $delta = (float) $attributes['quantity'] - (float) $line->quantity;
                    $line->update($attributes);
                    $this->stock->adjust($line, $delta, 'PENYESUAIAN PENERIMAAN', $description);
                } else {
                    $this->stock->adjust($line, -(float) $line->quantity, 'PENYESUAIAN PENERIMAAN', $description);
                    $line->update($attributes);
                    $line->unsetRelation('product')->unsetRelation('unit');
                    $this->stock->adjust($line, (float) $line->quantity, 'PENYESUAIAN PENERIMAAN', $description);
                }
            }

            // pending lines left out of the form were removed by the user
            foreach ($lines as $line) {
                if ($line->purchase_detail_count === 0 && ! in_array($line->id, $keptIds, true)) {
                    $this->stock->adjust($line, -(float) $line->quantity, 'PENYESUAIAN PENERIMAAN', $description);
                    $line->delete();
                }
            }

            $receipt->recalculateStatus();
        });

        return redirect()->route('penerimaan-barang.show', $receipt->id)->with('success', 'Penerimaan barang berhasil diubah, stok sudah disesuaikan');
    }

    public function destroy(string $id)
    {
        $receipt = $this->findReceipt($id);

        try {
            DB::transaction(function () use ($receipt) {
                $lines = GoodsReceiptDetail::where('goods_receipt_id', $receipt->id)->withCount('purchaseDetail')->lockForUpdate()->get();

                if ($lines->contains(fn ($line) => $line->purchase_detail_count > 0)) {
                    throw new \RuntimeException('Penerimaan tidak bisa dihapus karena sebagian barang sudah masuk pembelian.');
                }

                foreach ($lines as $line) {
                    $this->stock->adjust($line, -(float) $line->quantity, 'HAPUS PENERIMAAN', 'Hapus Penerimaan '.$receipt->receipt_number);
                }

                $receipt->delete();
            });
        } catch (\RuntimeException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('penerimaan-barang.index')->with('success', 'Penerimaan barang berhasil dihapus, stok sudah dikurangi');
    }

    private function findReceipt(string $id): GoodsReceipt
    {
        $receipt = GoodsReceipt::findOrFail($id);
        abort_unless($this->authorization->isMaster() || (int) $receipt->warehouse_id === (int) $this->authorization->getUserWarehouseId(), 404);

        return $receipt;
    }

    private function validateReceipt(Request $request): array
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'receipt_date' => ['required', 'date'],
            'delivery_note' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'exists:units,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
        ], [
            'supplier_id.required' => 'Supplier wajib dipilih.',
            'receipt_date.required' => 'Tanggal terima wajib diisi.',
            'items.required' => 'Minimal satu barang wajib diisi.',
            'items.*.product_id.required' => 'Produk wajib dipilih.',
            'items.*.unit_id.required' => 'Satuan wajib dipilih.',
            'items.*.quantity.min' => 'Jumlah harus lebih dari 0.',
        ]);

        $products = Product::whereIn('id', collect($data['items'])->pluck('product_id'))->get()->keyBy('id');
        foreach ($data['items'] as $item) {
            $product = $products[$item['product_id']];
            $allowed = array_filter([$product->unit_dus, $product->unit_pak, $product->unit_eceran]);
            if (! in_array((int) $item['unit_id'], array_map('intval', $allowed), true)) {
                throw ValidationException::withMessages(['items' => "Satuan tidak valid untuk produk {$product->name}."]);
            }
        }

        return $data;
    }

    private function lineAttributes(array $item): array
    {
        return [
            'product_id' => $item['product_id'],
            'unit_id' => $item['unit_id'],
            'quantity' => round((float) $item['quantity'], 2),
        ];
    }
}
