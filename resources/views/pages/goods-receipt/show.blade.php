@extends('layouts.dashboard')

@section('title', 'Detail Penerimaan Barang')
@section('menu-title', 'Penerimaan '.$receipt->receipt_number)

@section('content')
@include('components.alert')
<div class="mt-5 border-0 card card-p-5 card-flush">
    <div class="card-body">
        <div class="row mb-8">
            <div class="col-md-3"><div class="text-muted">Supplier</div><div class="fw-bold">{{ $receipt->supplier?->name }}</div></div>
            <div class="col-md-3"><div class="text-muted">Tanggal Terima</div><div class="fw-bold">{{ $receipt->receipt_date->format('d/m/Y') }}</div></div>
            <div class="col-md-2"><div class="text-muted">No. Surat Jalan</div><div class="fw-bold">{{ $receipt->delivery_note ?: '-' }}</div></div>
            <div class="col-md-2"><div class="text-muted">Cabang</div><div class="fw-bold">{{ $receipt->warehouse?->name }}</div></div>
            <div class="col-md-2"><div class="text-muted">Petugas</div><div class="fw-bold">{{ $receipt->user?->name }}</div></div>
            @if ($receipt->description)
            <div class="col-12 mt-4"><div class="text-muted">Catatan</div><div>{{ $receipt->description }}</div></div>
            @endif
        </div>

        <table class="table table-bordered align-middle">
            <thead>
                <tr class="fw-bold">
                    <th>Produk</th>
                    <th>Satuan</th>
                    <th class="text-end">Jumlah</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($receipt->details as $line)
                <tr>
                    <td>{{ $line->product?->name }}</td>
                    <td>{{ $line->unit?->name }}</td>
                    <td class="text-end">{{ (float) $line->quantity }}</td>
                    <td>
                        @if ($line->purchaseDetail)
                        <span class="badge badge-light-success">Pembelian {{ $line->purchaseDetail->purchase?->order_number }}
                            ({{ (float) $line->purchaseDetail->quantity }})</span>
                        @else
                        <span class="badge badge-light-warning">Menunggu pembelian</span>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <div class="mt-8">
            <a href="{{ route('penerimaan-barang.index') }}" class="btn btn-light">Kembali</a>
            @can('update penerimaan barang')
            @if ($receipt->status !== 'done')
            <a href="{{ route('penerimaan-barang.edit', $receipt->id) }}" class="btn btn-warning">Edit</a>
            @endif
            @endcan
        </div>
    </div>
</div>
@endsection
