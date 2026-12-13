@extends('layouts.dashboard')

@section('title', $receipt ? 'Edit Penerimaan Barang' : 'Tambah Penerimaan Barang')
@section('menu-title', $receipt ? 'Edit Penerimaan '.$receipt->receipt_number : 'Tambah Penerimaan Barang')

@php
    $editableLines = $receipt ? $receipt->details->filter(fn ($line) => ! $line->purchaseDetail) : collect();
    $lockedLines = $receipt ? $receipt->details->filter(fn ($line) => $line->purchaseDetail) : collect();
    $oldItems = old('items');
    if ($oldItems) {
        // re-attach product names/units so rows render again after a validation error
        $oldProducts = \App\Models\Product::whereIn('id', collect($oldItems)->pluck('product_id')->filter())->get()->keyBy('id');
        $oldItems = collect($oldItems)->map(fn ($item) => array_merge($item, $oldProducts->has($item['product_id'] ?? null) ? [
            'product_name' => $oldProducts[$item['product_id']]->name,
            'unit_dus' => $oldProducts[$item['product_id']]->unit_dus,
            'unit_pak' => $oldProducts[$item['product_id']]->unit_pak,
            'unit_eceran' => $oldProducts[$item['product_id']]->unit_eceran,
        ] : []))->values();
    }
    $initialRows = $oldItems ?? $editableLines->map(fn ($line) => [
        'id' => $line->id,
        'product_id' => $line->product_id,
        'product_name' => $line->product->name,
        'unit_dus' => $line->product->unit_dus,
        'unit_pak' => $line->product->unit_pak,
        'unit_eceran' => $line->product->unit_eceran,
        'unit_id' => $line->unit_id,
        'quantity' => (float) $line->quantity,
    ])->values();
    $isEdit = (bool) $receipt;
@endphp

@section('content')
@include('components.alert')
<div class="mt-5 border-0 card card-p-5 card-flush">
    <div class="card-body">
        <form action="{{ $receipt ? route('penerimaan-barang.update', $receipt->id) : route('penerimaan-barang.store') }}"
            method="POST" id="receipt-form">
            @csrf
            @if ($receipt)
            @method('PUT')
            @endif
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="col-form-label required">Supplier</label>
                    <select name="supplier_id" class="form-select" data-control="select2" data-placeholder="Pilih Supplier"
                        @disabled($lockedLines->isNotEmpty())>
                        <option></option>
                        @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}" @selected(old('supplier_id', $receipt?->supplier_id) == $supplier->id)>
                            {{ $supplier->name }}
                        </option>
                        @endforeach
                    </select>
                    @if ($lockedLines->isNotEmpty())
                    <input type="hidden" name="supplier_id" value="{{ $receipt->supplier_id }}">
                    @endif
                </div>
                <div class="col-md-3 mb-3">
                    <label class="col-form-label required">Tanggal Terima</label>
                    <input type="date" name="receipt_date" class="form-control"
                        value="{{ old('receipt_date', $receipt?->receipt_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="col-form-label">No. Surat Jalan</label>
                    <input type="text" name="delivery_note" class="form-control" placeholder="Opsional"
                        value="{{ old('delivery_note', $receipt?->delivery_note) }}">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="col-form-label">Catatan</label>
                    <input type="text" name="description" class="form-control" placeholder="Opsional"
                        value="{{ old('description', $receipt?->description) }}">
                </div>
            </div>

            <h3 class="mt-8 mb-4">Barang Diterima</h3>
            <div class="table-responsive">
                <table class="table table-bordered align-middle" id="items-table">
                    <thead>
                        <tr class="fw-bold">
                            <th style="min-width: 260px;">Produk</th>
                            <th style="width: 160px;">Satuan</th>
                            <th style="width: 120px;">Jumlah</th>
                            <th style="width: 60px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lockedLines as $line)
                        <tr class="bg-light">
                            <td>{{ $line->product->name }}
                                <span class="badge badge-light-success">Sudah di pembelian {{ $line->purchaseDetail->purchase?->order_number }}</span>
                            </td>
                            <td>{{ $line->unit->name }}</td>
                            <td>{{ (float) $line->quantity }}</td>
                            <td></td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <button type="button" class="btn btn-light-primary btn-sm" id="add-row">+ Tambah Barang</button>

            <div class="mt-10">
                <a href="{{ route('penerimaan-barang.index') }}" class="btn btn-light">Batal</a>
                <button type="submit" class="btn btn-primary">
                    {{ $receipt ? 'Simpan Perubahan' : 'Simpan Penerimaan' }}
                </button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('addon-script')
<script>
    const unitOptions = @json($unitOptions);
    const initialRows = @json($initialRows);
    let rowIndex = 0;

    function fillUnits($unit, product, selected) {
        $unit.empty().append(new Option('', '', false, false));
        [product.unit_dus, product.unit_pak, product.unit_eceran].filter(Boolean).forEach(id => {
            if (unitOptions[id] !== undefined) {
                $unit.append(new Option(unitOptions[id], id, false, Number(id) === Number(selected)));
            }
        });
        $unit.trigger('change');
    }

    function addRow(item = {}) {
        const i = rowIndex++;
        const $row = $(`
            <tr>
                <td>
                    <input type="hidden" name="items[${i}][id]" value="${item.id ?? ''}">
                    <select name="items[${i}][product_id]" class="form-select product-select" data-placeholder="Cari produk / barcode"></select>
                </td>
                <td><select name="items[${i}][unit_id]" class="form-select unit-select" data-placeholder="Satuan"></select></td>
                <td><input type="number" name="items[${i}][quantity]" class="form-control" min="0.01" step="0.01" value="${item.quantity ?? ''}" required></td>
                <td><button type="button" class="btn btn-sm btn-icon btn-light-danger remove-row">&times;</button></td>
            </tr>`);
        $('#items-table tbody').append($row);

        const $product = $row.find('.product-select');
        const $unit = $row.find('.unit-select');
        $unit.select2({ width: '100%', placeholder: 'Satuan' });
        $product.select2({
            width: '100%',
            placeholder: 'Cari produk / barcode',
            ajax: {
                url: '{{ route('api.produk-select2') }}',
                dataType: 'json',
                delay: 250,
                data: params => ({ q: params.term, page: params.page || 1 }),
                processResults: data => data,
                cache: true
            }
        });

        if (item.product_id) {
            const option = new Option(item.product_name ?? 'Produk #' + item.product_id, item.product_id, true, true);
            $product.append(option).trigger('change');
            fillUnits($unit, item, item.unit_id);
        }

        $product.on('select2:select', e => fillUnits($unit, e.params.data, null));
    }

    $(document).ready(function() {
        if (initialRows.length) {
            initialRows.forEach(addRow);
        } else if (!@json($isEdit)) {
            addRow();
        }

        $('#add-row').on('click', () => addRow());
        $(document).on('click', '.remove-row', function() {
            $(this).closest('tr').remove();
        });
    });
</script>
@endpush
