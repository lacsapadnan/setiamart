@extends('layouts.dashboard')

@section('title', 'Stok Rendah')
@section('menu-title', 'Stok Rendah')

@section('content')
<div class="mt-5 border-0 card card-p-0 card-flush">
    <form method="GET" action="{{ route('stok-rendah') }}" class="gap-3 py-5 d-flex flex-wrap align-items-center">
        <input type="search" name="search" value="{{ $search }}" class="form-control form-control-solid w-250px"
            placeholder="Cari produk" aria-label="Cari produk">
        @if ($isMaster)
        <select name="warehouse_id" class="form-select w-200px" aria-label="Cabang" onchange="this.form.submit()">
            <option value="">Semua Cabang</option>
            @foreach ($warehouses as $warehouse)
            <option value="{{ $warehouse->id }}" @selected($warehouse->id === $warehouseId)>{{ $warehouse->name }}</option>
            @endforeach
        </select>
        @endif
        <button type="submit" class="btn btn-primary">Cari</button>
    </form>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle rounded border table-row-dashed fs-6 g-5">
                <thead>
                    <tr class="text-gray-400 text-start fw-bold fs-7 text-uppercase">
                        <th>No.</th>
                        <th>Produk</th>
                        @if ($isMaster)
                        <th>Cabang</th>
                        @endif
                        <th>Stok (Eceran)</th>
                        <th>Batas</th>
                    </tr>
                </thead>
                <tbody class="text-gray-900 fw-semibold">
                    @forelse ($items as $item)
                    <tr>
                        <td>{{ $items->firstItem() + $loop->index }}</td>
                        <td>{{ $item->product }}</td>
                        @if ($isMaster)
                        <td>{{ $item->warehouse }}</td>
                        @endif
                        <td class="{{ $item->quantity <= 0 ? 'text-danger' : '' }}">{{ $item->quantity }}</td>
                        <td>{{ $item->min_stock }}</td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="{{ $isMaster ? 5 : 4 }}" class="text-center text-muted">Tidak ada stok rendah.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $items->links('pagination::bootstrap-5') }}
    </div>
</div>
@endsection
