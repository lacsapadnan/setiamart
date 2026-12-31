<!--begin::Global Javascript Bundle(mandatory for all pages)-->
<script src="{{ URL::asset('assets/plugins/global/plugins.bundle.js') }}"></script>
<script src="{{ URL::asset('assets/js/scripts.bundle.js') }}"></script>
<!--begin::DataTables Bundle(used by many pages)-->
<script src="{{ URL::asset('assets/plugins/custom/datatables/datatables.bundle.js') }}"></script>
<!--end::DataTables Bundle-->
<script>
    window.escapeHtml = value => $('<div>').text(value ?? '').html();

    // Tells the user that an AJAX call failed. Only text our controllers wrote is shown (error, or a validation message), never exception text.
    window.showAjaxError = function(xhr, fallback) {
        const expired = 'Sesi sudah habis. Muat ulang halaman, lalu coba lagi.';
        const byStatus = {
            0: 'Tidak bisa terhubung ke server. Periksa koneksi, lalu coba lagi.',
            401: expired,
            403: 'Anda tidak memiliki akses untuk tindakan ini.',
            419: expired,
        };
        const body = xhr.responseJSON || {};
        const reason = xhr.status < 500 && (typeof body.error === 'string' ? body.error : Object.values(body.errors || {}).flat()[0]);
        Swal.fire({ icon: 'error', title: 'Gagal', text: byStatus[xhr.status] || reason || fallback });
    };

    // DataTables inserts cell values as HTML. Escape them by default, so a customer or product name cannot run a script.
    // A column with its own render must call escapeHtml() itself. Tables built from HTML on the page (no string "data") are left alone.
    // Tables fed by Yajra are already escaped by the server and opt out with columnDefs.
    $.fn.dataTable.defaults.column.mRender = function(data, type, row, meta) {
        const fromJson = meta && typeof meta.settings.aoColumns[meta.col].mData === 'string';
        return type === 'display' && fromJson && typeof data === 'string' ? escapeHtml(data) : data;
    };
</script>
