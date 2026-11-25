@php($money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
<x-mail::message>
# Merci pour votre commande !

Bonjour {{ $order->customer_name }},

Votre commande **{{ $order->label() }}** ({{ $order->number }}) est bien enregistrée.

**Retrait : le {{ $order->slot->date->format('d/m/Y') }} à {{ substr($order->slot->starts_at, 0, 5) }}**

<x-mail::table>
| Article | Montant |
| :------ | ------: |
@foreach($order->items as $item)
| {{ $item->item_type === 'promotion' ? $item->name : $item->quantity.' × '.$item->name }}@if($item->item_type !== 'product' && $item->item_type !== 'promotion' && $item->composition)<br><small>@foreach($item->composition as $part){{ $part['quantity'] }} × {{ $part['name'] }}{{ !$loop->last ? ' · ' : '' }}@endforeach</small>@endif | {{ $money($item->quantity * $item->unit_price) }} |
@endforeach
| **Total** | **{{ $money($order->total) }}** |
</x-mail::table>

{{ implode(' · ', app(\App\Services\PaymentService::class)->summary($order)['lines']) }}.

@if($order->customer_message)
Votre message pour le restaurant : « {{ $order->customer_message }} »
@endif

@unless($order->isGuest())
<x-mail::button :url="route('orders.show', $order)">
Suivre ma commande
</x-mail::button>

@endunless
Présentez-vous au comptoir à l’heure de retrait en donnant le numéro de votre commande. Pour toute question, contactez-nous en indiquant ce numéro.

À bientôt,<br>
Sithinem
</x-mail::message>
