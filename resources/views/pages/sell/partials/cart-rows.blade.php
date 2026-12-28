{{-- Baris keranjang untuk penjualan baru dan draft. Juga dirender ulang oleh SellCartService::cartPayload(). --}}
@inject('cartService', 'App\Services\SellCartService')
@foreach ($cart as $item)
<tr class="odd" data-cart-id="{{ $item->id }}">
    <td>{{ $loop->iteration }}</td>
    <td>{{ $item->product->group }}</td>
    <td>
        {{ $item->product->name }}
        @if ($cartService->isBelowCost($item))
        <span class="badge badge-light-danger">Di bawah modal</span>
        @endif
    </td>
    <td>
        <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-light-primary btn-icon qty-decrease" data-cart-id="{{ $item->id }}">
                <i class="bi bi-dash"></i>
            </button>
            <input type="number" class="form-control form-control-sm text-center qty-input" value="{{ $item->quantity }}" step="0.01" min="0.01" style="width: 80px;">
            <button type="button" class="btn btn-sm btn-light-primary btn-icon qty-increase" data-cart-id="{{ $item->id }}">
                <i class="bi bi-plus"></i>
            </button>
        </div>
    </td>
    <td>{{ $item->unit->name }}</td>
    <td>{{ $item->diskon ?? 0 }}</td>
    <td class="cart-subtotal">
        {{ number_format($item->price * $item->quantity - $item->diskon) }}
    </td>
    <td>
        <form class="cart-delete-form" action="{{ route($destroyRoute, $item->id) }}" method="POST">
            @csrf
            @method('delete')
            <input type="hidden" name="product_id" value="{{ $item->product_id }}">
            <button class="btn btn-sm btn-danger">
                Hapus
            </button>
        </form>
    </td>
</tr>
@endforeach
