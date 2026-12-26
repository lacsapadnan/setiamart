<!--begin::Low stock-->
<div class="d-flex align-items-center ms-3 ms-lg-4">
    <button type="button" id="low_stock_toggle" aria-label="Notifikasi stok rendah"
        class="btn btn-icon btn-color-gray-700 btn-active-color-primary btn-outline btn-active-bg-light w-30px h-30px w-lg-40px h-lg-40px position-relative"
        data-kt-menu-trigger="click" data-kt-menu-attach="parent" data-kt-menu-placement="bottom-end">
        <i class="ki-duotone ki-notification fs-1">
            <span class="path1"></span>
            <span class="path2"></span>
            <span class="path3"></span>
        </i>
        <span id="low_stock_badge" style="height: 20px; min-width: 20px"
            class="top-0 position-absolute start-100 translate-middle badge badge-danger rounded-pill justify-content-center fs-9 lh-1 px-1 py-0 d-none"></span>
    </button>
    <div class="menu menu-sub menu-sub-dropdown menu-column w-300px w-lg-350px" data-kt-menu="true">
        <div class="px-5 py-4 fw-bold fs-6 border-bottom">Stok Rendah</div>
        <div id="low_stock_list" class="px-5 py-2 overflow-auto mh-300px"></div>
        <a href="{{ route('stok-rendah') }}" class="px-5 py-3 text-center fw-semibold border-top">Lihat semua</a>
    </div>
</div>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const badge = document.getElementById('low_stock_badge');
        const list = document.getElementById('low_stock_list');
        const showWarehouse = @json(auth()->user()->hasRole('master'));

        function addLine(parent, className, text) {
            const line = document.createElement('div');
            line.className = className;
            line.textContent = text;
            parent.appendChild(line);
        }

        async function loadLowStock() {
            try {
                const response = await fetch('{{ route('api.low-stock') }}', {
                    headers: { 'Accept': 'application/json' }
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const data = await response.json();

                badge.textContent = data.total > 99 ? '99+' : data.total;
                badge.classList.toggle('d-none', data.total === 0);
                list.replaceChildren();

                if (data.total === 0) {
                    addLine(list, 'py-3 text-muted', 'Tidak ada stok rendah.');
                }
                data.items.forEach(function(item) {
                    const row = document.createElement('div');
                    row.className = 'py-2 border-bottom border-gray-200';
                    addLine(row, 'fw-semibold', item.product);
                    addLine(row, 'text-muted fs-7',
                        `${showWarehouse ? item.warehouse + ' · ' : ''}Stok ${item.quantity} (batas ${item.min_stock})`);
                    list.appendChild(row);
                });
                if (data.total > data.items.length) {
                    addLine(list, 'py-3 text-muted fs-7', `Dan ${data.total - data.items.length} lainnya.`);
                }
            } catch (error) {
                list.replaceChildren();
                addLine(list, 'py-3 text-danger', 'Gagal memuat stok rendah.');
            }
        }

        loadLowStock();
        document.getElementById('low_stock_toggle').addEventListener('click', loadLowStock);
    });
</script>
<!--end::Low stock-->
