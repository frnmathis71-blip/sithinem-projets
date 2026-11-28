{{-- Back from SumUp: nothing is confirmed by the redirection itself, the status is read from SumUp by the server. --}}
@php($messages = [
    'pending' => ['Paiement en cours de vérification…', 'Nous vérifions votre paiement auprès de SumUp. Cette page se met à jour toute seule, ne la fermez pas.'],
    'paid' => ['Paiement confirmé, merci !', 'Votre commande est transmise au restaurant.'],
    'failed' => ['Le paiement n’a pas abouti', 'Aucun montant n’a été débité. Vous pouvez réessayer tant que votre créneau est réservé.'],
    'cancelled' => ['Commande annulée', 'Le délai de paiement est dépassé : la commande a été annulée et le créneau libéré. Si un montant a été débité, il vous est remboursé automatiquement.'],
])
<x-restaurant-layout title="Paiement de votre commande">
<section class="panel payment-return" data-payment-state="{{ $state }}" data-status-url="{{ route('orders.payment.status', $order) }}" aria-live="polite">
    <p class="eyebrow">COMMANDE {{ $order->label() }} · {{ number_format($order->total / 100, 2, ',', ' ') }} €</p>
    <h1 data-payment-title>{{ $messages[$state][0] }}</h1>
    <p data-payment-text>{{ $messages[$state][1] }}</p>
    @if($state === 'failed')
        <form method="post" action="{{ route('orders.pay', $order) }}">@csrf<button class="button">Réessayer le paiement</button></form>
    @endif
    <p><a href="{{ $orderUrl }}" data-payment-link @class(['button' => $state === 'paid', 'text-button' => $state !== 'paid'])>{{ $state === 'paid' ? 'Voir ma commande' : 'Revenir à ma commande' }}</a></p>
</section>
@if($state === 'pending')
<script nonce="{{ Vite::cspNonce() }}">
(() => {
    const box = document.querySelector('[data-payment-state]');
    let tries = 0;
    const check = async () => {
        tries++;
        try {
            const response = await fetch(box.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await response.json();
            if (data.state !== 'pending') { window.location.reload(); return; }
        } catch (error) { /* network hiccup: try again */ }
        if (tries < 60) { setTimeout(check, tries < 10 ? 2000 : 5000); }
        else { box.querySelector('[data-payment-text]').textContent = 'La vérification prend plus de temps que prévu. Votre commande sera mise à jour dès que SumUp nous confirmera le paiement : vous pouvez revenir à votre commande.'; }
    };
    setTimeout(check, 2000);
})();
</script>
@endif
</x-restaurant-layout>
