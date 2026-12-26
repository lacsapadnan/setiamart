<!--begin::Global Javascript Bundle(mandatory for all pages)-->
<script src="{{ URL::asset('assets/plugins/global/plugins.bundle.js') }}"></script>
<script src="{{ URL::asset('assets/js/scripts.bundle.js') }}"></script>
<!--begin::DataTables Bundle(used by many pages)-->
<script src="{{ URL::asset('assets/plugins/custom/datatables/datatables.bundle.js') }}"></script>
<!--end::DataTables Bundle-->
<script>
    window.escapeHtml = value => $('<div>').text(value ?? '').html();

    // DataTables inserts cell values as HTML. Escape them by default, so a customer or product name cannot run a script.
    // A column with its own render must call escapeHtml() itself. Tables built from HTML on the page (no string "data") are left alone.
    // Tables fed by Yajra are already escaped by the server and opt out with columnDefs.
    $.fn.dataTable.defaults.column.mRender = function(data, type, row, meta) {
        const fromJson = meta && typeof meta.settings.aoColumns[meta.col].mData === 'string';
        return type === 'display' && fromJson && typeof data === 'string' ? escapeHtml(data) : data;
    };
</script>
