@extends('layouts.dashboard')

@section('title', 'Pembelian')
@section('menu-title', 'Pembelian')

@push('addon-style')
<link href="assets/plugins/custom/datatables/datatables.bundle.css" rel="stylesheet" type="text/css" />
<style>
    ::-webkit-scrollbar-thumb {
        -webkit-border-radius: 10px;
        border-radius: 10px;
        background: rgba(192, 192, 192, 0.3);
        -webkit-box-shadow: inset 0 0 6px rgba(0, 0, 0, 0.5);
        background-color: #818B99;
    }

    /* Detail Pembelian */
    #kt_modal_1 .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    #kt_modal_1 .totals { display: grid; grid-template-columns: 1fr auto; gap: .65rem 2rem; margin: 0; }
    #kt_modal_1 .totals dt { font-weight: 400; }
    #kt_modal_1 .totals dd { margin: 0; }
    #kt_modal_1 .summary { position: sticky; top: 0; }
    #kt_modal_1 .fold-head { position: sticky; top: calc(var(--bs-modal-padding) * -1); z-index: 2; cursor: pointer; }
    #kt_modal_1 .fold-head .btn-icon i { transition: transform 200ms cubic-bezier(.23, 1, .32, 1); }
    #kt_modal_1 .fold:not(.is-closed) .fold-head .btn-icon i { transform: rotate(180deg); }
    #kt_modal_1 .fold-body { display: grid; grid-template-rows: 1fr; transition: grid-template-rows 250ms cubic-bezier(.23, 1, .32, 1), visibility 250ms; }
    #kt_modal_1 .fold.is-closed .fold-body { grid-template-rows: 0fr; visibility: hidden; }
    #kt_modal_1 .fold-body > div { overflow: hidden; min-height: 0; }
    #purchase-detail-retur { scroll-margin-top: 1.75rem; }
    @media (max-width: 991.98px) {
        #kt_modal_1 .summary { position: static; }
    }
    @media (prefers-reduced-motion: reduce) {
        #kt_modal_1 .fold-body, #kt_modal_1 .fold-head .btn-icon i { transition: none; }
    }
</style>
@endpush

@include('includes.datatable-pagination')

@section('content')
<div class="mt-5 border-0 card card-p-0 card-flush">
    <div class="gap-2 py-5 card-header align-items-center gap-md-5">
        <div class="card-title">
            <!--begin::Search-->
            <div class="my-1 d-flex align-items-center position-relative">
                <i class="ki-duotone ki-magnifier fs-1 position-absolute ms-4"><span class="path1"></span><span
                        class="path2"></span></i> <input type="text" data-kt-filter="search"
                    class="form-control form-control-solid w-250px ps-14" placeholder="Cari data pembelian">
            </div>
            <!--end::Search-->
            @role('master')
            <div class="ms-2">
                <select id="warehouseFilter" class="form-select" aria-label="Warehouse filter" data-control="select2">
                    <option value="">All Cabang</option>
                    @foreach ($warehouses as $warehouse)
                    <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                    @endforeach
                </select>
            </div>
            @else
            <div class="ms-2">
                <input type="text" id="warehouseFilter" class="form-control" value="{{ auth()->user()->warehouse_id }}"
                    disabled hidden>
                <input type="text" class="form-control" value="{{ auth()->user()->warehouse?->name ?? '-' }}" disabled>
            </div>
            @endrole
            @role('master')
            <div class="ms-3">
                <select id="userFilter" class="form-select" aria-label="User filter" data-control="select2">
                    <option value="">All Users</option>
                    @foreach ($users as $user)
                    <option value="{{ $user->id }}">{{ $user->name }}</option>
                    @endforeach
                </select>
            </div>
            @else
            <div class="ms-3">
                <input type="text" id="userFilter" class="form-control" value="{{ auth()->id() }}" disabled hidden>
                <input type="text" class="form-control" value="{{ auth()->user()->name }}" disabled>
            </div>
            @endrole
            <div class="my-1 d-flex align-items-center position-relative">
                <i class="ki-duotone ki-calendar fs-1 position-absolute ms-4"></i>
                <input type="date" id="fromDateFilter" class="form-control form-control-solid ms-2"
                    data-kt-filter="date" placeholder="Dari Tanggal">
                <input type="date" id="toDateFilter" class="form-control form-control-solid ms-2" data-kt-filter="date"
                    placeholder="Ke Tanggal">
            </div>
        </div>
        <div class="gap-5 card-toolbar flex-row-fluid justify-content-end">
            <!--begin::Export dropdown-->
            <button type="button" class="btn btn-light-primary" data-kt-menu-trigger="click"
                data-kt-menu-placement="bottom-end">
                <i class="ki-duotone ki-exit-down fs-2"><span class="path1"></span><span class="path2"></span></i>
                Export Data
            </button>
            @can('simpan pembelian')
            <a href="{{ route('pembelian.create') }}" type="button" class="btn btn-primary">
                Tambah Pembelian
            </a>
            @endcan
            @canany(['baca pembelian', 'simpan pembelian', 'baca draft'])
            <a href="{{ route('pembelian-draft.index') }}" type="button" class="btn btn-light-primary">
                Draft Pembelian
            </a>
            @endcanany
            <!--begin::Menu-->
            <div id="kt_datatable_example_export_menu"
                class="py-4 menu menu-sub menu-sub-dropdown menu-column menu-rounded menu-gray-600 menu-state-bg-light-primary fw-semibold fs-7 w-200px"
                data-kt-menu="true">
                <!--begin::Menu item-->
                <div class="px-3 menu-item">
                    <a href="#" class="px-3 menu-link" data-kt-export="copy">
                        Copy to clipboard
                    </a>
                </div>
                <!--end::Menu item-->
                <!--begin::Menu item-->
                <div class="px-3 menu-item">
                    <a href="#" class="px-3 menu-link" data-kt-export="excel">
                        Export as Excel
                    </a>
                </div>
                <!--end::Menu item-->
                <!--begin::Menu item-->
                <div class="px-3 menu-item">
                    <a href="#" class="px-3 menu-link" data-kt-export="csv">
                        Export as CSV
                    </a>
                </div>
                <!--end::Menu item-->
                <!--begin::Menu item-->
                <div class="px-3 menu-item">
                    <a href="#" class="px-3 menu-link" data-kt-export="pdf">
                        Export as PDF
                    </a>
                </div>
                <!--end::Menu item-->
            </div>
            <div id="kt_datatable_example_buttons" class="d-none"></div>
        </div>
    </div>
    <div class="card-body">
        <div id="kt_datatable_example_wrapper dt-bootstrap4 no-footer" class="datatables_wrapper">
            <div class="table-responsive">
                <table class="table align-middle rounded border table-row-dashed fs-6 g-5 dataTable no-footer"
                    id="kt_datatable_example">
                    <thead>
                        <tr class="text-gray-400 text-start fw-bold fs-7 text-uppercase">
                            <th>Faktur Supplier</th>
                            <th>No. Order</th>
                            <th>Tanggal Terima</th>
                            <th>Kasir</th>
                            <th>Supplier</th>
                            <th>Cabang</th>
                            <th>Kas</th>
                            <th>Metode Bayar</th>
                            <th>Cash</th>
                            <th>Transfer</th>
                            <th>Subtotal</th>
                            <th>PPN</th>
                            <th>Potongan</th>
                            <th>Grand Total</th>
                            <th>Bayar</th>
                            <th>Deskripsi</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="text-gray-900 fw-semibold">
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@includeIf('pages.purchase.modal')
@endsection

@push('addon-script')
<script>
    "use strict";

        // Class definition
        var KTDatatablesExample = function() {
            // Shared variables
            var table;
            var datatable;

            // Private functions
            var initDatatable = function() {
                // Set date data order
                const tableRows = table.querySelectorAll('tbody tr');

                // Init datatable --- more info on datatables: https://datatables.net/manual/
                datatable = $(table).DataTable({
                    "info": false,
                    'order': [],
                    'pageLength': 10,
                    "fixedColumns": {
                        "rightColumns": 1
                    },
                    "dom": '<"top"lp>rt<"bottom"lp><"clear">',
                    "ajax": {
                        url: '{{ route('api.pembelian') }}',
                        type: 'GET',
                        dataSrc: '',
                    },
                    "columns": [{
                            "data": "invoice"
                        },
                        {
                            "data": "order_number"
                        },
                        {
                            "data": "reciept_date",
                        },
                        {
                            "data": "user.name",
                            defaultContent: '-'
                        },
                        {
                            "data": "supplier.name"
                        },
                        {
                            "data": "warehouse.name",
                            defaultContent: '-'
                        },
                        {
                            "data": "treasury.name",
                            defaultContent: '-'
                        },
                        {
                            "data": "payment_method",
                            defaultContent: '-'
                        },
                        {
                            "data": "cash",
                            render: function(data, type, row) {
                                var formattedPrice = new Intl.NumberFormat('id-ID', {
                                    style: 'currency',
                                    currency: 'IDR'
                                }).format(  data);
                                formattedPrice = formattedPrice.replace(",00", "");
                                return formattedPrice;
                            }
                        },
                        {
                            "data": "transfer",
                            render: function(data, type, row) {
                                var formattedPrice = new Intl.NumberFormat('id-ID', {
                                    style: 'currency',
                                    currency: 'IDR'
                                }).format(data);
                                formattedPrice = formattedPrice.replace(",00", "");
                                return formattedPrice;
                            }
                        },
                        {
                            "data": "subtotal",
                            render: function(data, type, row) {
                                var formattedPrice = new Intl.NumberFormat('id-ID', {
                                    style: 'currency',
                                    currency: 'IDR'
                                }).format(data);
                                formattedPrice = formattedPrice.replace(",00", "");
                                return formattedPrice;
                            }
                        },
                        {
                            "data": "tax",
                            render: function(data, type, row) {
                                return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR' }).format(data || 0).replace(",00", "");
                            }
                        },
                        {
                            "data": "potongan",
                            render: function(data, type, row) {
                                var formattedPrice = new Intl.NumberFormat('id-ID', {
                                    style: 'currency',
                                    currency: 'IDR'
                                }).format(data);
                                formattedPrice = formattedPrice.replace(",00", "");
                                return formattedPrice;
                            }
                        },
                        {
                            "data": "grand_total",
                            render: function(data, type, row) {
                                var formattedPrice = new Intl.NumberFormat('id-ID', {
                                    style: 'currency',
                                    currency: 'IDR'
                                }).format(data);
                                formattedPrice = formattedPrice.replace(",00", "");
                                return formattedPrice;
                            }
                        },
                        {
                            "data": "pay",
                            render: function(data, type, row) {
                                var formattedPrice = new Intl.NumberFormat('id-ID', {
                                    style: 'currency',
                                    currency: 'IDR'
                                }).format(data);
                                formattedPrice = formattedPrice.replace(",00", "");
                                return formattedPrice;
                            }
                        },
                        {
                            "data": "description",
                            "render": function(data, type, row) {
                                return data ? escapeHtml(data) : '-';
                            }
                        },
                        {
                            "data": "status",
                            "render": function(data, type, row) {
                                if (data == 'hutang') {
                                    return `<span class="badge badge-light-danger">Hutang</span>`;
                                } else {
                                    return `<span class="badge badge-light-primary">Lunas</span>`;
                                }
                            }
                        },
                        {
                            "data": "id",
                            "render": function(data, type, row) {
                                return `
                                    <a href="#" class="btn btn-sm btn-primary" onclick="openModal(${data})">Detail</a>
                                    @can('update pembelian')
                                        <a href="/pembelian/${data}/edit" class="btn btn-sm btn-warning">Edit</a>
                                    @endcan
                                    @can('hapus pembelian')
                                    <form action="/pembelian/${data}" method="POST" class="d-inline">
                                        @csrf
                                        @method('delete')
                                        <button class="btn btn-sm btn-danger" onclick="return confirm('Yakin ingin menghapus data?')">Hapus</button>
                                    </form>
                                    @endcan
                                `;
                            }
                        },

                    ],
                    columnDefs: [{
                        targets: -1,
                        className: 'min-w-250px'
                    }, ],
                });

                $('#fromDateFilter, #toDateFilter, #warehouseFilter, #userFilter').on('change', function() {
                    var fromDate = $('#fromDateFilter').val();
                    var toDate = $('#toDateFilter').val();
                    var warehouse_id = $('#warehouseFilter').val();
                    var user_id = $('#userFilter').val();

                    // Update the URL based on selected filters
                    var url = '{{ route('api.pembelian') }}';
                    var params = [];

                    if (fromDate) {
                        params.push('from_date=' + fromDate);
                    }

                    if (toDate) {
                        params.push('to_date=' + toDate);
                    }

                    if (warehouse_id) {
                        params.push('warehouse=' + warehouse_id);
                    }

                    if (user_id) {
                        params.push('user_id=' + user_id);
                    }

                    if (params.length > 0) {
                        url += '?' + params.join('&');
                    }

                    // Load data with updated URL
                    datatable.ajax.url(url).load();
                });
            }

            // Hook export buttons
            var exportButtons = () => {
                const documentTitle = 'Purchase Data Report';
                var buttons = new $.fn.dataTable.Buttons(table, {
                    buttons: [{
                            extend: 'copyHtml5',
                            title: documentTitle
                        },
                        {
                            extend: 'excelHtml5',
                            title: documentTitle
                        },
                        {
                            extend: 'csvHtml5',
                            title: documentTitle
                        },
                        {
                            extend: 'pdfHtml5',
                            title: documentTitle
                        }
                    ]
                }).container().appendTo($('#kt_datatable_example_buttons'));

                // Hook dropdown menu click event to datatable export buttons
                const exportButtons = document.querySelectorAll(
                    '#kt_datatable_example_export_menu [data-kt-export]');
                exportButtons.forEach(exportButton => {
                    exportButton.addEventListener('click', e => {
                        e.preventDefault();

                        // Get clicked export value
                        const exportValue = e.target.getAttribute('data-kt-export');

                        // Get current filter values
                        var fromDate = $('#fromDateFilter').val();
                        var toDate = $('#toDateFilter').val();
                        var warehouse_id = $('#warehouseFilter').val();
                        var user_id = $('#userFilter').val();
                        var searchValue = $('input[data-kt-filter="search"]').val();

                        // Log filter values for debugging
                        console.log('Export with filters:', {
                            from_date: fromDate,
                            to_date: toDate,
                            warehouse: warehouse_id,
                            user_id: user_id,
                            search: searchValue
                        });

                        // Build URL with filters and export flag
                        var url = '{{ route('api.pembelian') }}';
                        var params = ['export=true'];

                        if (fromDate) {
                            params.push('from_date=' + fromDate);
                        }

                        if (toDate) {
                            params.push('to_date=' + toDate);
                        }

                        if (warehouse_id) {
                            params.push('warehouse=' + warehouse_id);
                        }

                        if (user_id) {
                            params.push('user_id=' + user_id);
                        }

                        if (params.length > 0) {
                            url += '?' + params.join('&');
                        }

                        // Fetch all filtered data for export
                        $.ajax({
                            url: url,
                            type: 'GET',
                            success: function(response) {
                                // Log the response data count
                                console.log('Data received for export:', response.length);

                                // Create a temporary table with the filtered data
                                var tempTable = $('<table>').addClass('d-none');
                                var tempTableId = 'temp_export_table';
                                tempTable.attr('id', tempTableId);
                                $('body').append(tempTable);

                                // Initialize DataTable on the temporary table with the same columns
                                var exportDatatable = $('#' + tempTableId).DataTable({
                                    data: response,
                                    columns: datatable.settings().init().columns,
                                    buttons: [{
                                        extend: exportValue + 'Html5',
                                        title: documentTitle
                                    }]
                                });

                                // Trigger the export on the temporary table
                                exportDatatable.button('.buttons-' + exportValue).trigger();

                                // Destroy the temporary table after export
                                setTimeout(function() {
                                    exportDatatable.destroy();
                                    $('#' + tempTableId).remove();
                                }, 1000);
                            },
                            error: function(xhr, status, error) {
                                console.error('Error fetching export data:', error);
                            }
                        });
                    });
                });
            }

            // Search Datatable --- official docs reference: https://datatables.net/reference/api/search()
            var handleSearchDatatable = () => {
                const filterSearch = document.querySelector('[data-kt-filter="search"]');
                filterSearch.addEventListener('keyup', function(e) {
                    datatable.search(e.target.value).draw();
                });
            }

            // Public methods
            return {
                init: function() {
                    table = document.querySelector('#kt_datatable_example');

                    if (!table) {
                        return;
                    }

                    initDatatable();
                    exportButtons();
                    handleSearchDatatable();
                }
            };
        }();

        // On document ready
        KTUtil.onDOMContentLoaded(function() {
            KTDatatablesExample.init();
        });
</script>
<script>
    (function() {
        const FOLD_ABOVE = 12; // more lines than this: start folded, so every receipt fits on one screen
        const discountTypes = @json(\App\Services\PurchaseDiscountCalculator::TYPES);
        const canOpenReceipt = @json(auth()->user()->can('baca penerimaan barang'));
        const modal = document.getElementById('kt_modal_1');
        const body = document.getElementById('purchase-detail-body');
        let latestRequest = 0;

        const number = value => Number(value).toLocaleString('id-ID', { maximumFractionDigits: 2 });
        const rupiah = value => 'Rp ' + Math.round(value).toLocaleString('id-ID');
        const minus = value => '−' + rupiah(value);
        const signed = value => (value > 0 ? '+' : '−') + number(Math.abs(value));
        const tanggal = value => value ? moment(value).format('DD/MM/YYYY') : '-';
        const sum = (rows, amount) => rows.reduce((total, row) => total + amount(row), 0);
        const field = (label, value) => `<div><div class="text-muted fs-7">${label}</div><div class="fw-bold">${escapeHtml(value || '-')}</div></div>`;

        function groupBy(rows, key) {
            const groups = new Map();
            rows.forEach(row => groups.set(key(row), [...(groups.get(key(row)) ?? []), row]));
            return [...groups.values()];
        }

        const grossPrice = line => Number(line.gross_price_unit ?? line.price_unit);
        const difference = line => line.goods_receipt_detail ? Number(line.quantity) - Number(line.goods_receipt_detail.quantity) : 0;

        function discountLabels(line) {
            if (line.discounts?.length) {
                return line.discounts.map(d => `${discountTypes[d.type] ?? d.type} ${d.mode === 'percent' ? number(d.value) + '%' : rupiah(d.value)}`);
            }
            // purchases from before stacked discounts
            const labels = [];
            if (Number(line.discount_fix) > 0) labels.push('Diskon ' + rupiah(line.discount_fix));
            if (Number(line.discount_percent) > 0) labels.push('Diskon ' + number(line.discount_percent) + '%');
            return labels;
        }

        function fold({ title, meta, badge = '', count, total, closed, content, attributes = '' }) {
            return `<section class="mb-4 border rounded fold ${closed ? 'is-closed' : ''}" ${attributes}>
                <div class="gap-4 px-5 py-4 rounded fold-head bg-light d-flex align-items-center justify-content-between">
                    <div><div class="fs-5 fw-bold">${title}</div><div class="text-muted fs-7">${meta}</div>${badge}</div>
                    <div class="gap-3 d-flex align-items-center">
                        <div class="num"><div class="fw-bold">${rupiah(total)}</div><div class="text-muted fs-7">${count} barang</div></div>
                        <button type="button" class="btn btn-icon btn-sm" aria-expanded="${!closed}" aria-label="Buka atau tutup rincian"><i class="ki-duotone ki-down fs-4"></i></button>
                    </div>
                </div>
                <div class="fold-body"><div>${content}</div></div>
            </section>`;
        }

        function purchaseLine(line) {
            const received = line.goods_receipt_detail;
            const unit = escapeHtml(line.unit?.name);
            const labels = discountLabels(line);
            const discount = Number(line.quantity) * grossPrice(line) - Number(line.total_price);
            let quantity = `${number(line.quantity)} ${unit}`;
            if (received && Number(received.unit_id) === Number(line.unit_id)) {
                quantity = difference(line)
                    ? `Diterima ${number(received.quantity)}, faktur ${number(line.quantity)} ${unit} <span class="badge badge-light-info">Stok disesuaikan ${signed(difference(line))}</span>`
                    : `Diterima ${number(line.quantity)} ${unit}, sesuai faktur`;
            }
            return `<div class="px-5 py-3 border-top">
                <div class="gap-5 d-flex justify-content-between"><div class="fw-semibold">${escapeHtml(line.product?.name)}</div><div class="num fw-bold">${rupiah(line.total_price)}</div></div>
                <div class="gap-4 mt-1 d-flex justify-content-between fs-7 text-muted"><div>${quantity}</div><div class="num">× ${rupiah(grossPrice(line))}</div></div>
                ${labels.length ? `<div class="gap-4 mt-1 d-flex justify-content-between fs-7 text-muted"><div>${escapeHtml(labels.join(' + '))}</div><div class="num">${discount > 0 ? minus(discount) : ''}</div></div>` : ''}
            </div>`;
        }

        function receiptFold(lines, closed) {
            const receipt = lines[0].goods_receipt_detail?.goods_receipt;
            const changed = lines.filter(difference).length;
            const receiptNumber = escapeHtml(receipt?.receipt_number);
            return fold({
                title: !receipt ? 'Tanpa penerimaan barang' : canOpenReceipt ? `<a href="/penerimaan-barang/${receipt.id}">${receiptNumber}</a>` : receiptNumber,
                meta: receipt ? [tanggal(receipt.receipt_date), receipt.delivery_note || 'Tanpa surat jalan', receipt.user?.name].filter(Boolean).map(escapeHtml).join(' · ') : 'Tidak terhubung ke penerimaan.',
                badge: changed ? `<span class="mt-2 badge badge-light-info">${changed} barang selisih</span>` : '',
                count: lines.length,
                total: sum(lines, line => Number(line.total_price)),
                closed,
                content: lines.map(purchaseLine).join(''),
            });
        }

        function returFold(rows, closed) {
            return fold({
                title: `PBR-${moment(rows[0].created_at).format('YYYYMMDD')}-${String(rows[0].id).padStart(4, '0')}`,
                meta: tanggal(rows[0].created_at),
                count: rows.length,
                total: sum(rows, row => row.qty * row.price),
                closed,
                content: rows.map(row => `<div class="gap-5 px-5 py-3 border-top d-flex justify-content-between">
                    <div><div class="fw-semibold">${escapeHtml(row.product?.name)}</div><div class="text-muted fs-7">${number(row.qty)} ${escapeHtml(row.unit?.name)} × ${rupiah(row.price)}</div></div>
                    <div class="num fw-bold">${rupiah(row.qty * row.price)}</div></div>`).join(''),
                attributes: 'data-retur',
            });
        }

        function totals(purchase) {
            const claimed = purchase.applied_deductions;
            const direct = Number(purchase.potongan) - sum(claimed, d => Number(d.amount));
            const row = (label, value, emphasis = '') => `<dt class="${emphasis || 'text-muted'}">${label}</dt><dd class="num ${emphasis || 'fw-semibold'}">${value}</dd>`;
            return `<dl class="totals">
                ${row('Subtotal', rupiah(purchase.subtotal))}
                ${Number(purchase.tax) ? row('PPN', rupiah(purchase.tax)) : ''}
                ${direct > 0 ? row('Potongan', minus(direct)) : ''}
                ${claimed.map(d => row(`Potongan ${escapeHtml(d.name)}<div class="fs-7">dari ${escapeHtml(d.purchase?.invoice || d.purchase?.order_number)}</div>`, minus(d.amount))).join('')}
                ${row('Grand Total', rupiah(purchase.grand_total), 'fw-bold fs-4 text-gray-900')}
                ${row('Dibayar', rupiah(purchase.pay))}
                ${purchase.status === 'hutang' ? row('Sisa Hutang', rupiah(purchase.grand_total - purchase.pay), 'fw-bold text-danger') : ''}
            </dl>`;
        }

        // returs is null when the return data could not be loaded
        function render(purchase, returs) {
            const receipts = groupBy(purchase.details, line => line.goods_receipt_detail?.goods_receipt_id ?? null);
            const returGroups = groupBy(returs ?? [], row => row.id);
            const closed = receipts.length > 1 && purchase.details.length > FOLD_ABOVE;
            const returClosed = closed || (returs ?? []).length > FOLD_ABOVE;

            document.getElementById('purchase-detail-title').textContent = purchase.invoice || purchase.order_number;
            document.getElementById('purchase-detail-subtitle').textContent = [purchase.supplier?.name, purchase.order_number].filter(Boolean).join(' · ');
            document.getElementById('purchase-detail-status').innerHTML = purchase.status === 'hutang'
                ? '<span class="badge badge-light-danger">Hutang</span>'
                : '<span class="badge badge-light-primary">Lunas</span>';

            body.innerHTML = `<div class="row g-10">
                <div class="col-lg-8">
                    <div class="mb-4 d-flex justify-content-between align-items-center"><h4 class="mb-0 fs-5 fw-bold">Penerimaan Barang</h4>
                        ${receipts.length + returGroups.length > 1 ? '<button type="button" class="btn btn-sm btn-light" data-fold-all></button>' : ''}</div>
                    ${receipts.map(lines => receiptFold(lines, closed)).join('')}
                    ${returGroups.length ? `<h4 class="mt-8 mb-4 fs-5 fw-bold" id="purchase-detail-retur">Barang Diretur</h4>${returGroups.map(rows => returFold(rows, returClosed)).join('')}` : ''}
                </div>
                <div class="col-lg-4"><div class="summary">
                    ${totals(purchase)}
                    ${returs === null ? '<div class="my-6 separator"></div><div class="text-danger">Data retur gagal dimuat. Tutup lalu buka lagi detail ini.</div>' : ''}
                    ${returGroups.length ? `<div class="my-6 separator"></div><div class="d-flex justify-content-between align-items-start">
                        <div><div class="text-muted">Total Retur</div><button type="button" class="p-0 btn btn-link btn-color-primary fs-7" data-show-retur>Lihat ${returs.length} barang</button></div>
                        <span class="num fw-semibold">${rupiah(sum(returs, row => row.qty * row.price))}</span></div>` : ''}
                    <div class="my-6 separator"></div>
                    <div class="gap-4 d-grid">
                        ${field('Tanggal Terima', tanggal(purchase.reciept_date))}
                        ${field('Cabang', purchase.warehouse?.name)}
                        ${field('Kasir', purchase.user?.name)}
                        ${purchase.description ? field('Catatan', purchase.description) : ''}
                    </div>
                </div></div>
            </div>`;
            syncFoldAll();
        }

        function setFold(section, closed) {
            section.classList.toggle('is-closed', closed);
            section.querySelector('.fold-head button').setAttribute('aria-expanded', !closed);
        }

        function syncFoldAll() {
            const button = body.querySelector('[data-fold-all]');
            if (button) button.textContent = body.querySelector('.fold.is-closed') ? 'Buka semua' : 'Tutup semua';
        }

        body.addEventListener('click', function(e) {
            const head = e.target.closest('.fold-head');
            if (head && !e.target.closest('a')) {
                const section = head.closest('.fold');
                const closing = !section.classList.contains('is-closed');
                // folding from a stuck header: bring the section back to the top so the reader keeps their place
                const above = section.getBoundingClientRect().top - body.getBoundingClientRect().top;
                if (closing && above < 0) body.scrollTop += above;
                setFold(section, closing);
            }
            if (e.target.closest('[data-fold-all]')) {
                const closing = !body.querySelector('.fold.is-closed');
                body.querySelectorAll('.fold').forEach(section => setFold(section, closing));
            }
            if (e.target.closest('[data-show-retur]')) {
                body.querySelectorAll('[data-retur]').forEach(section => setFold(section, false));
                const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
                // wait for the unfold, otherwise there is not enough height to scroll to
                setTimeout(() => document.getElementById('purchase-detail-retur')?.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' }), calm ? 0 : 260);
            }
            syncFoldAll();
        });

        window.openModal = async function(id) {
            const request = ++latestRequest;
            const returRequest = Promise.resolve($.getJSON('/pembelian-retur/api/dataByPurchaseId/' + id)).catch(() => null);
            try {
                const purchase = await $.getJSON('/pembelian/' + id);
                const returs = await returRequest;
                if (request !== latestRequest) return; // another row was opened meanwhile
                render(purchase, returs);
                $(modal).modal('show');
                body.scrollTop = 0;
            } catch (error) {
                console.error(error);
                if (request === latestRequest) Swal.fire({ text: 'Detail pembelian gagal dimuat. Coba lagi.', icon: 'error' });
            }
        };
    })();
</script>
@endpush