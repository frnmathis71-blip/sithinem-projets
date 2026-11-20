<x-mail::message>
# {{ \App\Mail\PaymentAlert::SUBJECTS[$event] ?? 'Paiement en ligne' }}

Commande **#{{ $payment->order_id }}** ({{ $payment->order->number }}) · {{ $payment->order->customer_name }}

- Montant : {{ number_format($payment->amount / 100, 2, ',', ' ') }} €
- Référence SumUp : {{ $payment->checkout_reference }}{{ $payment->transaction_code ? ' · transaction '.$payment->transaction_code : '' }}
- Statut : {{ \App\Models\Payment::STATUSES[$payment->status] ?? $payment->status }}{{ $payment->mode === 'test' ? ' (mode test)' : '' }}
@if($refund)
- Remboursement de {{ number_format($refund->amount / 100, 2, ',', ' ') }} € : {{ $refund->error }}
@endif

@if($event === 'refund_failed')
Le remboursement n’a pas abouti. Ouvrez la commande pour le relancer, ou remboursez depuis le tableau de bord SumUp.
@elseif($event === 'late')
Le client a payé alors que sa commande était déjà annulée (délai de paiement dépassé) : il est remboursé automatiquement.
@elseif($event === 'mismatch')
Le montant reçu ne correspond pas au total de la commande : il est remboursé automatiquement et la commande n’est pas transmise à la cuisine.
@endif

<x-mail::button :url="route('admin.orders.show', $payment->order_id)">
Voir la commande
</x-mail::button>
</x-mail::message>
