{{-- Script keranjang untuk penjualan baru dan draft. Perlu: $quantityUrl, $isOutOfTown, dan fungsi calculateTotal() di halaman. --}}
<script>
    "use strict";

        const isOutOfTown = @json((bool) $isOutOfTown);

        // Harga di tabel produk, merah + ikon bila di bawah harga modal. Harga atau modal 0 berarti belum diisi.
        function renderSellPrice(price, product, eceranPerUnit) {
            const formattedPrice = new Intl.NumberFormat('id-ID', {
                style: 'currency',
                currency: 'IDR'
            }).format(price).replace(",00", "");
            const costEceran = (isOutOfTown && product.lastest_price_eceran_out_of_town) || product.lastest_price_eceran || 0;

            if (price > 0 && price < costEceran * eceranPerUnit) {
                return `<span class="text-danger fw-bold" title="Harga jual di bawah modal">${formattedPrice} <i class="fas fa-exclamation-triangle text-danger" role="img" aria-label="Harga jual di bawah modal"></i></span>`;
            }

            return formattedPrice;
        }

        function showPromoToast(product) {
            const promo = (isOutOfTown && product.promo_out_of_town) || product.promo;
            if (promo) {
                toastr.info(`${product.name}: ${promo}`, 'Promo', { escapeHtml: true, timeOut: 8000 });
            }
        }

        // Ganti isi keranjang dari respons server tanpa reload, supaya customer dan isian pembayaran tetap.
        function renderCart(cart, keepPage) {
            $('#kt_datatable_cart').DataTable()
                .clear()
                .rows.add($($.parseHTML(cart.html)).filter('tr'))
                .draw(!keepPage);

            // Subtotal dari server: baris di halaman tabel lain tidak ada di DOM.
            $('#subtotal').val(cart.subtotal);
            calculateTotal();
        }

        function cartErrorMessage(xhr, fallback) {
            return xhr.responseJSON?.errors?.[0] || xhr.responseJSON?.message || fallback;
        }

        let isAddingToCart = false;

        // Kirim semua baris tabel produk yang jumlahnya terisi.
        function addToCart(datatable, extraFields) {
            if (isAddingToCart) {
                return;
            }

            const tableNode = $(datatable.table().body());
            const requests = [];
            const products = [];

            tableNode.find('tr').each(function() {
                const row = $(this);
                const rowData = datatable.row(this).data();
                if (!rowData) {
                    return;
                }

                const request = { product_id: rowData.product.id, ...extraFields };
                let hasQuantity = false;
                ['dus', 'pak', 'eceran'].forEach(function(unit) {
                    ['quantity', 'diskon', 'unit', 'price'].forEach(function(field) {
                        request[`${field}_${unit}`] = row.find(`input[name="${field}_${unit}"]`).val();
                    });
                    hasQuantity = hasQuantity || Boolean(request[`quantity_${unit}`]);
                });

                if (hasQuantity) {
                    requests.push(request);
                    products.push(rowData.product);
                }
            });

            if (requests.length === 0) {
                toastr.warning('Isi jumlah barang dulu.');
                return;
            }

            isAddingToCart = true;
            tableNode.find('.btn-submit').prop('disabled', true);

            $.ajax({
                url: @json($addUrl),
                type: 'POST',
                data: { requests: requests },
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                },
                success: function(response) {
                    // Kosongkan jumlah lebih dulu: baris yang masih terisi akan ikut terkirim lagi di klik berikutnya.
                    tableNode.find('input[name^="quantity_"], input[name^="diskon_"]').val('');
                    renderCart(response.cart, false);
                    products.forEach(showPromoToast);
                    $('#searchInput').val('').trigger('focus');
                    datatable.search('').draw();
                },
                error: function(xhr) {
                    toastr.error(cartErrorMessage(xhr, 'Gagal menambahkan item ke keranjang.'));
                },
                complete: function() {
                    isAddingToCart = false;
                    tableNode.find('.btn-submit').prop('disabled', false);
                }
            });
        }

        $(document).on('submit', '.cart-delete-form', function(event) {
            event.preventDefault();
            const form = $(this);
            const button = form.find('button').prop('disabled', true);

            $.ajax({
                url: form.attr('action'),
                type: 'POST',
                data: form.serialize(),
                success: function(response) {
                    renderCart(response.cart, true);
                },
                error: function(xhr) {
                    button.prop('disabled', false);
                    toastr.error(cartErrorMessage(xhr, 'Gagal menghapus item dari keranjang.'));
                }
            });
        });

        // On document ready
        KTUtil.onDOMContentLoaded(function() {
            $('#kt_datatable_cart').DataTable({
                "info": false,
                'order': [],
                'pageLength': 10,
            });
            // Ensure totals are correct on initial load
            setTimeout(function() {
                calculateTotal();
            }, 100); // Small delay to ensure DOM is fully ready
        });

        // Cart quantity update handlers
        function updateCartQuantity(row, newQty, oldQty) {
            const cartId = row.data('cart-id');
            const input = row.find('.qty-input');
            const controls = row.find('.qty-increase, .qty-decrease, .qty-input');
            const normalizedQty = Number(newQty);
            const fallbackQty = Number(oldQty);

            if (!Number.isFinite(normalizedQty) || normalizedQty < 0.01) {
                input.val(fallbackQty);
                toastr.error('Quantity minimal 0.01');
                return;
            }

            if (normalizedQty === fallbackQty) {
                return;
            }

            controls.prop('disabled', true);

            $.ajax({
                url: `${@json($quantityUrl)}/${cartId}/quantity`,
                method: 'PATCH',
                data: {
                    quantity: normalizedQty,
                    _token: '{{ csrf_token() }}'
                },
                success: function(response) {
                    renderCart(response.cart, true);
                    toastr.success('Quantity updated successfully');
                },
                error: function(xhr) {
                    toastr.error(cartErrorMessage(xhr, 'Failed to update quantity'));
                    input.val(fallbackQty);
                },
                complete: function() {
                    controls.prop('disabled', false);
                }
            });
        }

        $(document).on('click', '.qty-increase, .qty-decrease', function() {
            const button = $(this);
            const cartId = button.data('cart-id');
            const row = $(`tr[data-cart-id="${cartId}"]`);
            const input = row.find('.qty-input');
            const currentQty = parseFloat(String(input.val()).replace(',', '.')) || 0.01;
            const isIncrease = button.hasClass('qty-increase');
            const step = 1;
            const minQty = 0.01;
            const newQty = isIncrease ? currentQty + step : Math.max(minQty, currentQty - step);

            updateCartQuantity(row, newQty, currentQty);
        });

        $(document).on('focus', '.qty-input', function() {
            $(this).data('last-value', parseFloat(String($(this).val()).replace(',', '.')) || 0.01);
        });

        $(document).on('keydown', '.qty-input', function(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                $(this).trigger('change');
            }
        });

        $(document).on('change', '.qty-input', function() {
            const input = $(this);
            const row = input.closest('tr[data-cart-id]');
            const previousQty = Number(input.data('last-value')) || 0.01;
            const enteredQty = parseFloat(String(input.val()).replace(',', '.'));
            const newQty = Math.max(0.01, Number.isFinite(enteredQty) ? enteredQty : previousQty);

            updateCartQuantity(row, newQty, previousQty);
        });
</script>
