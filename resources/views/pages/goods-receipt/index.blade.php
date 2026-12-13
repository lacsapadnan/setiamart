@extends('layouts.dashboard')

@section('title', 'Penerimaan Barang')
@section('menu-title', 'Penerimaan Barang')

@push('addon-style')
<link href="assets/plugins/custom/datatables/datatables.bundle.css" rel="stylesheet" type="text/css" />
@endpush

@include('includes.datatable-pagination')

@section('content')
@include('components.alert')
<div class="mt-5 border-0 card card-p-0 card-flush">
    <div class="gap-2 py-5 card-header align-items-center gap-md-5">
        <div class="card-title">
            <div class="my-1 d-flex align-items-center position-relative">
                <i class="ki-duotone ki-magnifier fs-1 position-absolute ms-4"><span class="path1"></span><span
                        class="path2"></span></i>
                <input type="text" data-kt-filter="search" class="form-control form-control-solid w-250px ps-14"
                    placeholder="Cari penerimaan">
            </div>
        </div>
        <div class="gap-5 card-toolbar flex-row-fluid justify-content-end">
            @can('simpan penerimaan barang')
            <a href="{{ route('penerimaan-barang.create') }}" class="btn btn-primary">Tambah Penerimaan</a>
            @endcan
        </div>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle rounded border table-row-dashed fs-6 g-5" id="kt_datatable_receipt">
                <thead>
                    <tr class="text-gray-400 text-start fw-bold fs-7 text-uppercase">
                        <th>No.</th>
                        <th>No. Penerimaan</th>
                        <th>Tanggal Terima</th>
                        <th>Supplier</th>
                        <th>Surat Jalan</th>
                        <th>Cabang</th>
                        <th>Petugas</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody class="text-gray-900 fw-semibold"></tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('addon-script')
<script src="assets/plugins/custom/datatables/datatables.bundle.js"></script>
<script>
    "use strict";

    const statusBadge = {
        pending: '<span class="badge badge-light-warning">Menunggu Pembelian</span>',
        partial: '<span class="badge badge-light-info">Sebagian Dibeli</span>',
        done: '<span class="badge badge-light-success">Selesai</span>',
    };

    KTUtil.onDOMContentLoaded(function() {
        const datatable = $('#kt_datatable_receipt').DataTable({
            info: true,
            order: [],
            dom: '<"top"lp>rt<"bottom"lp><"clear">',
            ajax: {
                url: "{{ route('api.penerimaan-barang') }}",
                type: "GET",
                dataSrc: ""
            },
            columns: [{
                    data: null,
                    sortable: false,
                    render: (data, type, row, meta) => meta.row + meta.settings._iDisplayStart + 1
                },
                { data: 'receipt_number' },
                {
                    data: 'receipt_date',
                    render: data => moment(data).format('DD MMMM YYYY')
                },
                { data: 'supplier.name', defaultContent: '-' },
                { data: 'delivery_note', defaultContent: '-' },
                { data: 'warehouse.name', defaultContent: '-' },
                { data: 'user.name', defaultContent: '-' },
                {
                    data: 'status',
                    render: (data, type, row) => (statusBadge[data] || data) +
                        `<div class="text-muted fs-8">${row.consumed_count}/${row.details_count} barang dibeli</div>`
                },
                {
                    data: 'id',
                    sortable: false,
                    render: function(data, type, row) {
                        let html = `<a href="/penerimaan-barang/${data}" class="btn btn-sm btn-primary">Detail</a> `;
                        @can('update penerimaan barang')
                        if (row.status !== 'done') {
                            html += `<a href="/penerimaan-barang/${data}/edit" class="btn btn-sm btn-warning">Edit</a> `;
                        }
                        @endcan
                        @can('hapus penerimaan barang')
                        if (row.consumed_count === 0) {
                            html += `<button type="button" onclick="deleteReceipt(${data})" class="btn btn-sm btn-danger">Hapus</button>`;
                        }
                        @endcan
                        return html;
                    }
                }
            ],
        });

        document.querySelector('[data-kt-filter="search"]').addEventListener('keyup', function(e) {
            datatable.search(e.target.value).draw();
        });
    });

    function deleteReceipt(id) {
        Swal.fire({
            title: 'Apakah Anda yakin?',
            text: "Penerimaan dihapus dan stok barangnya dikurangi kembali.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Ya, hapus!'
        }).then((result) => {
            if (result.isConfirmed) {
                const form = document.createElement('form');
                form.action = '/penerimaan-barang/' + id;
                form.method = 'POST';
                form.innerHTML = '@csrf @method('delete')';
                document.body.appendChild(form);
                form.submit();
            }
        });
    }
</script>
@endpush
