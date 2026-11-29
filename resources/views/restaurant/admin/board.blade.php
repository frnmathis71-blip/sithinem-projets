@php($day = \Carbon\CarbonImmutable::parse($date))
@php($today = now('Europe/Paris')->format('Y-m-d'))
<x-restaurant-layout title="Commandes" :admin="true">
<div class="admin-page-head">
    <div><p class="eyebrow">LE SERVICE</p><h1>{{ $scope === 'active' ? 'En préparation' : ($scope === 'history' ? 'Historique des commandes' : 'Toutes les commandes') }}</h1><p class="admin-date" data-board-date>{{ $day->locale('fr')->translatedFormat('l j F Y') }}</p><a class="button small board-phone-order" style="margin-top:14px" href="{{ route('admin.orders.phone') }}">+ Commande téléphone</a></div>
    <div class="board-head-actions">
        {{-- Remembered on this device by app.js (localStorage) until switched off; autocomplete="off" leaves that to the script. --}}
        <button type="button" class="button secondary small kitchen-toggle" data-kitchen-screen aria-pressed="false">Écran cuisine</button>
        <label class="order-mode-switch"><input type="checkbox" role="switch" autocomplete="off" data-order-mode data-sound="{{ asset('sounds/nouvelle-commande.wav') }}" data-status-url="{{ route('admin.orders.status', '__ORDER__') }}"><span class="order-mode-track" aria-hidden="true"></span><span>Mode commande</span></label>
    <div class="admin-toolbar">
        <form class="day-picker" method="get" action="{{ route('admin.orders') }}" aria-label="Consulter une autre journée">
            <input type="hidden" name="view" value="{{ $scope }}">
            <a class="button secondary small icon-only" href="{{ route('admin.orders', ['date' => $day->subDay()->format('Y-m-d'), 'view' => $scope]) }}" aria-label="Jour précédent">←</a>
            <label><span class="sr-only">Date du service</span><input type="date" name="date" value="{{ $date }}" required></label>
            <button class="button secondary small">Afficher</button>
            <a class="button secondary small icon-only" href="{{ route('admin.orders', ['date' => $day->addDay()->format('Y-m-d'), 'view' => $scope]) }}" aria-label="Jour suivant">→</a>
            @if($date !== $today)<a class="button small" href="{{ route('admin.orders', ['view' => $scope]) }}">Aujourd’hui</a>@endif
        </form>
        <nav class="segmented" aria-label="Commandes affichées">
            @foreach(['active' => 'En préparation', 'history' => 'Historique', 'all' => 'Toutes'] as $view => $label)
                <a href="{{ route('admin.orders', ['date' => $date, 'view' => $view]) }}" @class(['active' => $scope === $view]) @if($scope === $view) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    </div>
    </div>
</div>
<div class="board-layout">
    <section class="board-feed" data-feed-url="{{ route('admin.feed', request()->only('date', 'view', 'slot')) }}">
        <div class="live-strip">
            <p class="live-status" data-feed-message aria-live="polite">Actualisation automatique toutes les 3 secondes.</p>
            <p class="muted order-mode-status" data-order-mode-status aria-live="polite" hidden></p>
            @if($scope === 'active')
                <div class="sound-control"><button type="button" class="button secondary small" data-order-sound aria-pressed="false">Activer le son</button><p class="muted" data-order-sound-status aria-live="polite">Activez le son pour entendre les nouvelles commandes de la journée affichée. Gardez cette page ouverte.</p></div>
            @endif
        </div>
        @if(request()->filled('slot'))<p class="notice">Commandes d’un seul créneau. <a href="{{ route('admin.orders', ['date' => $date, 'view' => $scope]) }}">Afficher tous les créneaux</a></p>@endif
        <div class="rush-board" data-board-orders>@include('restaurant.admin.order-cards')</div>
    </section>
    <aside class="board-side">
        <section class="panel pending-orders" aria-labelledby="pending-heading" data-pending-orders>@include('restaurant.admin.pending-orders')</section>
        @foreach($printIssues as $issue)
            <div class="notice error"><strong>Ticket #{{ $issue->order_id }} : envoi à vérifier</strong><p>{{ $issue->error }}</p>
                <form method="post" action="{{ route('admin.printing.retry', $issue->id) }}">@csrf<button class="button secondary small">J’ai vérifié l’imprimante : relancer ce ticket</button></form>
            </div>
        @endforeach
        <details class="panel print-panel" @if($errors->has('printer')) open @endif>
            <summary>Impression des commandes</summary>
            @if($printingConfigured)
                <p>Chaque commande du jour est imprimée automatiquement {{ $printLead }} min avant son heure de retrait (réglable dans <a href="{{ route('admin.slots') }}">Créneaux & capacité</a>), lorsque le poste d’impression est connecté. <strong>{{ $printPending }} ticket(s)</strong> en attente ou en cours d’envoi.</p>
                <form method="post" action="{{ route('admin.orders.print') }}">@csrf<input type="hidden" name="batch" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="button full">Imprimer toutes les commandes du jour</button></form>
                <p class="muted">Cette action imprime aussi les commandes déjà imprimées et les commandes annulées, identifiées comme telles.</p>
            @else
                <p>Connectez le poste d’impression pour activer l’envoi automatique à votre imprimante Wi-Fi.</p>
                <a class="button full" href="{{ route('admin.orders.tickets', ['print' => 1]) }}" target="_blank" rel="noopener">Imprimer toutes les commandes du jour</a>
            @endif
            <a class="text-button" href="{{ route('admin.orders.tickets') }}" target="_blank" rel="noopener">Aperçu des tickets · 58 / 80 mm</a>
            @if($printingConfigured)
                <form method="post" action="{{ route('admin.printing.printer') }}" class="printer-choice">@csrf @method('PUT')
                    <p @class(['muted' => ! $printer['connected']])>{{ $printer['connected'] ? 'Poste d’impression connecté.' : 'Poste d’impression non connecté : lancez-le sur l’ordinateur du restaurant.' }}</p>
                    @if($printer['printers'])
                        <label for="printer">Imprimante utilisée</label>
                        <select id="printer" name="printer" required>
                            @if($printer['printer'] === null)<option value="" selected disabled>Choisir une imprimante</option>@endif
                            @foreach($printer['printers'] as $name)<option value="{{ $name }}" @selected($printer['printer'] === $name)>{{ $name }}</option>@endforeach
                            @if($printer['printer'] !== null && ! in_array($printer['printer'], $printer['printers'], true))<option value="{{ $printer['printer'] }}" selected disabled>{{ $printer['printer'] }} (introuvable)</option>@endif
                        </select>
                        <label for="printer-width">Largeur du rouleau</label>
                        <select id="printer-width" name="width"><option value="80" @selected($printer['width'] === 80)>80 mm</option><option value="58" @selected($printer['width'] === 58)>58 mm</option></select>
                        @error('printer')<p class="notice error">{{ $message }}</p>@enderror
                        <button class="button secondary full">Enregistrer l’imprimante</button>
                    @else
                        <p class="muted">La liste des imprimantes apparaîtra dès que le poste d’impression sera connecté.</p>
                    @endif
                </form>
            @endif
        </details>
        <details class="panel"><summary>Notifications sur cet appareil</summary><button class="button secondary full" data-enable-push data-key="{{ config('restaurant.vapid.public_key') }}" data-url="{{ route('admin.push.store') }}" @disabled(!$pushConfigured)>Activer les notifications sur cet appareil</button><p data-push-status aria-live="polite"></p></details>
    </aside>
</div>
<div class="order-alert" data-order-alert hidden role="alertdialog" aria-modal="true" aria-labelledby="order-alert-title">
    <button type="button" class="order-alert-call" data-order-alert-call>
        <span id="order-alert-title" class="order-alert-title">Nouvelle commande !</span>
        <span class="order-alert-hint">Touchez l’écran pour voir la commande</span>
    </button>
    <div class="order-alert-detail" data-order-alert-detail hidden>
        <div class="order-alert-card">
            <p class="eyebrow">Nouvelle commande · <span data-order-alert-source></span></p>
            <h2><span class="order-number" data-order-alert-number></span> <span data-order-alert-customer></span></h2>
            <p class="order-alert-meta"><span>Retrait souhaité à <strong data-order-alert-time></strong></span><a data-order-alert-phone></a></p>
            <div class="notice" data-order-alert-message hidden><strong>Message du client · À lire avant préparation</strong><p></p></div>
            <ul class="rush-items" data-order-alert-items></ul>
            <div class="total-row"><span>Total</span><strong data-order-alert-total></strong></div>
            <p class="notice error" data-order-alert-error hidden role="alert"></p>
            <div class="order-alert-actions" data-order-alert-choice>
                <button type="button" class="order-alert-button refuse" data-order-alert-refuse>Refuser</button>
                <button type="button" class="order-alert-button accept" data-order-alert-accept>Accepter</button>
            </div>
            <div class="order-alert-confirm" data-order-alert-confirm hidden>
                <p><strong>Refuser cette commande ?</strong> Elle passera au statut « Annulée » et le montant du créneau sera libéré.</p>
                <div class="order-alert-actions">
                    <button type="button" class="order-alert-button back" data-order-alert-back>Retour</button>
                    <button type="button" class="order-alert-button refuse" data-order-alert-refuse-confirm>Oui, refuser</button>
                </div>
            </div>
            <button type="button" class="button secondary full" data-order-alert-close hidden>Fermer</button>
        </div>
    </div>
</div>
</x-restaurant-layout>
