{{-- One line of the telephone order: a dish (or one variant of a dish) with its price and quantity. --}}
@php($quantity = max(0, min(50, (int) ($quantities[$item['key']] ?? 0))))
@php($id = 'qty-'.str_replace(':', '-', $item['key']))
<li @class(['phone-order-row', 'selected' => $quantity > 0]) data-phone-item data-price="{{ $item['price'] }}">
    <label for="{{ $id }}"><span>{{ $label }}</span><small>{{ number_format($item['price'] / 100, 2, ',', ' ') }} €</small></label>
    <span class="phone-order-stepper">
        <button type="button" class="button secondary small icon-only" data-step="-1" aria-label="Retirer un « {{ $item['name'] }} »">−</button>
        <input id="{{ $id }}" type="number" name="items[{{ $item['key'] }}]" value="{{ $quantity }}" min="0" max="50" inputmode="numeric" aria-label="Quantité de « {{ $item['name'] }} »">
        <button type="button" class="button secondary small icon-only" data-step="1" aria-label="Ajouter un « {{ $item['name'] }} »">+</button>
    </span>
</li>
