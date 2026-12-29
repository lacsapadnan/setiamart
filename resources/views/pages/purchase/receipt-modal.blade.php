<div class="modal fade" tabindex="-1" id="receipt_modal">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <form action="{{ route('pembelian.addCartFromReceipt') }}" method="POST" id="receipt-cart-form">
                @csrf
                <div class="modal-header">
                    <h3 class="modal-title">Ambil dari Penerimaan Barang</h3>
                    <div class="btn btn-icon btn-sm btn-active-light-primary ms-2" data-bs-dismiss="modal" aria-label="Tutup">
                        <i class="ki-duotone ki-cross fs-1"><span class="path1"></span><span class="path2"></span></i>
                    </div>
                </div>
                <div class="modal-body">
                    <div class="mb-5">
                        <label class="form-label">Penerimaan</label>
                        <select id="receipt-select" class="form-select">
                            <option value="">Memuat...</option>
                        </select>
                    </div>
                    <div class="text-muted mb-3">Centang barang yang ada di faktur supplier dan isi harga belinya sesuai faktur. Barang yang tidak dicentang tetap menunggu untuk pembelian berikutnya.</div>
                    <table class="table table-bordered align-middle" id="receipt-lines">
                        <thead>
                            <tr class="fw-bold">
                                <th style="width: 40px;"><input type="checkbox" class="form-check-input" id="receipt-check-all" checked></th>
                                <th>Produk</th>
                                <th>Satuan</th>
                                <th class="text-end">Jumlah Diterima</th>
                                <th style="width: 160px;">Harga Beli / Satuan</th>
                                <th style="min-width: 380px;">Diskon <span class="text-muted fw-normal fs-8">(berurutan, nominal per baris)</span></th>
                                <th class="text-end" style="width: 130px;">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Masukkan ke Keranjang</button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('addon-script')
<script>
    (function() {
        let receipts = [];
        const $select = $('#receipt-select');
        const $body = $('#receipt-lines tbody');
        const escapeHtml = value => $('<div>').text(value ?? '').html();
        // nominal inputs are shown as 52.500; the server strips the separators
        const parseRupiah = value => Number(String(value ?? '').replace(/\D/g, '')) || 0;
        const formatRupiah = value => {
            const digits = String(value ?? '').replace(/\D/g, '');
            return digits === '' ? '' : Number(digits).toLocaleString('id-ID');
        };
        const parsePercent = value => Number(String(value ?? '').replace(',', '.')) || 0;

        function renderLines() {
            const receipt = receipts.find(r => String(r.id) === $select.val());
            $body.empty();
            if (!receipt) {
                $body.append('<tr><td colspan="7" class="text-center text-muted">Tidak ada barang menunggu pembelian.</td></tr>');
                return;
            }
            receipt.details.forEach(line => {
                $body.append(`
                    <tr>
                        <td><input type="checkbox" class="form-check-input receipt-line" name="detail_ids[]" value="${line.id}" checked></td>
                        <td>${escapeHtml(line.product?.name)}</td>
                        <td>${escapeHtml(line.unit?.name)}</td>
                        <td class="text-end">${Number(line.quantity)}</td>
                        <td><input type="text" inputmode="numeric" class="form-control form-control-sm text-end receipt-price" name="prices[${line.id}]" value="${line.suggested_price > 0 ? formatRupiah(line.suggested_price) : ''}" placeholder="Harga faktur" required></td>
                        <td>
                            <div class="discount-list" data-line-id="${line.id}"></div>
                            <button type="button" class="btn btn-sm btn-light-primary py-1 add-discount">+ Diskon</button>
                        </td>
                        <td class="text-end line-subtotal">-</td>
                    </tr>`);
            });
            $('#receipt-check-all').prop('checked', true);
            $body.find('tr').each(function() { recalcRow($(this)); });
        }

        const discountTypes = @json(\App\Services\PurchaseDiscountCalculator::TYPES);
        let discountIndex = 0;

        function addDiscountRow($list) {
            const lineId = $list.data('line-id');
            const k = discountIndex++;
            const typeOptions = Object.entries(discountTypes).map(([value, label]) => `<option value="${value}">${label}</option>`).join('');
            $list.append(`
                <div class="d-flex gap-1 mb-1 discount-row">
                    <select class="form-select form-select-sm discount-type" name="discounts[${lineId}][${k}][type]" style="width: 105px;">${typeOptions}</select>
                    <select class="form-select form-select-sm discount-mode" name="discounts[${lineId}][${k}][mode]" style="width: 70px;">
                        <option value="percent">%</option>
                        <option value="nominal">Rp</option>
                    </select>
                    <input type="text" inputmode="decimal" class="form-control form-control-sm text-end discount-value" name="discounts[${lineId}][${k}][value]" placeholder="0" style="width: 110px;">
                    <button type="button" class="btn btn-sm btn-icon btn-light-danger remove-discount">&times;</button>
                </div>`);
        }

        // mirrors PurchaseDiscountCalculator::lineTotals (server is the source of truth)
        function recalcRow($row) {
            const line = receipts.flatMap(r => r.details).find(d => String(d.id) === String($row.find('.receipt-line').val()));
            if (!line) return;
            let net = parseRupiah($row.find('.receipt-price').val()) * Number(line.quantity);
            $row.find('.discount-row').each(function() {
                const raw = $(this).find('.discount-value').val();
                net -= $(this).find('.discount-mode').val() === 'percent' ? net * parsePercent(raw) / 100 : parseRupiah(raw);
            });
            $row.find('.line-subtotal').text(Math.round(Math.max(net, 0)).toLocaleString('id-ID'));
        }

        $body.on('click', '.add-discount', function() {
            addDiscountRow($(this).siblings('.discount-list'));
            syncPriceInputs();
        });
        $body.on('click', '.remove-discount', function() {
            const $row = $(this).closest('tr');
            $(this).closest('.discount-row').remove();
            recalcRow($row);
        });
        $body.on('input', '.receipt-price', function() {
            this.value = formatRupiah(this.value);
        });
        $body.on('input', '.discount-value', function() {
            if ($(this).siblings('.discount-mode').val() === 'nominal') {
                this.value = formatRupiah(this.value);
            }
        });
        $body.on('change', '.discount-mode', function() {
            const $value = $(this).siblings('.discount-value');
            $value.val(this.value === 'nominal' ? formatRupiah($value.val()) : String($value.val()).replace(/\./g, ''));
        });
        $body.on('input change', '.receipt-price, .discount-value, .discount-mode', function() {
            recalcRow($(this).closest('tr'));
        });

        $('#open-receipt-modal').on('click', function() {
            $select.html('<option value="">Memuat...</option>');
            $body.empty();
            $('#receipt_modal').modal('show');

            $.getJSON('{{ route('api.pembelian.penerimaan') }}', function(data) {
                receipts = data;
                $select.empty();
                if (!receipts.length) {
                    $select.append('<option value="">Tidak ada penerimaan yang menunggu</option>');
                }
                receipts.forEach(r => {
                    const label = `${r.receipt_number} - ${r.supplier?.name ?? '-'} (${moment(r.receipt_date).format('DD/MM/YYYY')}${r.delivery_note ? ', SJ ' + r.delivery_note : ''})`;
                    $select.append(new Option(label, r.id));
                });
                renderLines();
            }).fail(function(xhr) {
                $select.html('<option value="">Gagal memuat penerimaan</option>');
                showAjaxError(xhr, 'Gagal memuat penerimaan barang. Tutup, lalu coba lagi.');
            });
        });

        $select.on('change', renderLines);
        // unchecked lines must not block submit or send a price
        function syncPriceInputs() {
            $('.receipt-line').each(function() {
                $(this).closest('tr').find('.receipt-price, .discount-row select, .discount-row input, .add-discount').prop('disabled', !this.checked);
            });
        }
        $(document).on('change', '.receipt-line', syncPriceInputs);
        $('#receipt-check-all').on('change', function() {
            $('.receipt-line').prop('checked', this.checked);
            syncPriceInputs();
        });
        $('#receipt-cart-form').on('submit', function(e) {
            if (!$('.receipt-line:checked').length) {
                e.preventDefault();
                Swal.fire({ text: 'Centang minimal satu barang.', icon: 'warning' });
            }
        });
    })();
</script>
@endpush
