<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tickets de commande · Sithinem</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eee; color: #000; font: 12px/1.4 monospace; }
        .toolbar { padding: 20px; font-family: system-ui, sans-serif; }
        .toolbar button, .toolbar select { min-height: 44px; padding: 10px 18px; font: inherit; }
        .ticket { width: {{ $width }}mm; padding: 4mm; margin: 20px auto; background: #fff; overflow-wrap: anywhere; }
        h1 { font-size: 26px; font-weight: 800; line-height: 1.2; margin: 8px 0; }
        h2 { font-size: 14px; margin: 12px 0 4px; }
        p { margin: 4px 0; }
        header { text-align: center; }
        ul { list-style: none; padding: 0; margin: 0; }
        .rule { border-top: 2px solid #000; margin: 8px 0; }
        .center { text-align: center; font-weight: 700; }
        .number { font-size: 14px; font-weight: 700; }
        .pickup { font-size: 26px; font-weight: 800; line-height: 1.2; margin: 6px 0; }
        .count { text-align: center; font-size: 14px; font-weight: 700; }
        .dish { display: grid; grid-template-columns: 4.5ch 1fr; column-gap: 4px; padding: 6px 0; border-bottom: 2px solid #000; break-inside: avoid; }
        .dish-qty, .dish-name { font-size: 16px; font-weight: 800; line-height: 1.25; }
        .dish-parts { grid-column: 2; margin-top: 3px; }
        .dish-parts li { font-size: 13px; font-weight: 700; margin: 2px 0; }
        .copy { text-align: center; font-size: 22px; font-weight: 800; border: 2px solid #000; margin: 0 0 6px; }
        .room .dish { grid-template-columns: 1.3em 4.5ch 1fr; }
        .room .dish-parts { grid-column: 3; }
        .box { display: inline-block; width: 0.9em; height: 0.9em; border: 2px solid #000; vertical-align: -0.1em; margin-right: 6px; }
        .dish > .box { margin: 0.2em 0 0; }
        .payment { font-size: 14px; border: 1px solid #000; padding: 4px; margin-top: 8px; }
        .comment { white-space: pre-wrap; }
        .comment.filled { font-size: 14px; font-weight: 700; }
        {{-- On a computer the printer driver's roll paper is used as is: a CSS page size different from it
             makes Chrome/Edge centre the ticket vertically on the paper (white bands above and below).
             Phones have no roll format and fall back to A4, so they alone get an explicit size. --}}
        @page { margin: 0; }
        @media (pointer: coarse) { @page { size: {{ $width }}mm 200mm; margin: 0; } }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .ticket { width: {{ $width }}mm; margin: 0; break-after: page; page-break-after: always; }
            .ticket:last-of-type { break-after: auto; page-break-after: auto; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <form method="get">
            <label>Largeur du ticket <select name="width" data-autosubmit><option value="80" @selected($width === 80)>80 mm</option><option value="58" @selected($width === 58)>58 mm</option></select></label>
            <button type="button" data-print @disabled($orders->isEmpty())>Imprimer les tickets</button>
        </form>
        <p>Sélectionnez l’imprimante thermique et son format rouleau, avec une échelle de 100 %, sans en-têtes ni pieds de page.</p>
        <p>Sur téléphone, si l’aperçu reste en A4, choisissez « {{ $width }} mm » ou « Rouleau » dans « Format du papier » de la fenêtre d’impression.</p>
        @if($orders->isEmpty())<p>Aucune commande à imprimer aujourd’hui.</p>@endif
    </div>
    @foreach($orders as $order)
        {{-- Two copies: the kitchen ticket, then the dining-room ticket with boxes to tick. --}}
        @foreach(['cuisine', 'salle'] as $copy)
        @php($room = $copy === 'salle')
        <article @class(['ticket', 'room' => $room]) data-ticket="{{ $order->id }}" data-copy="{{ $copy }}">
            <p class="copy">{{ mb_strtoupper($copy) }}</p>
            <header>
                <strong>SITHINEM</strong>
                <h1>Commande {{ $order->label() }}</h1>
                <p class="number">{{ $order->number }}</p>
                <div class="rule"></div>
                <p class="pickup">Retrait {{ substr($order->slot->starts_at, 0, 5) }}</p>
                <p><strong>{{ $order->slot->date->format('d/m/Y') }}</strong></p>
                <p><strong>{{ $order->customer_name }}</strong></p>
                <strong>{{ mb_strtoupper(\App\Models\Order::STATUSES[$order->status]) }}</strong>
                @foreach(app(\App\Services\PaymentService::class)->summary($order)['lines'] as $line)<p class="payment"><strong>{{ mb_strtoupper($line) }}</strong></p>@endforeach
            </header>
            @php($dishes = $order->items->where('item_type', '!=', 'promotion'))
            @php($promotions = $order->items->where('item_type', 'promotion'))
            @php($count = (int) $dishes->sum('quantity'))
            <div class="rule"></div>
            <p class="count">{{ $count }} article{{ $count > 1 ? 's' : '' }}</p>
            <div class="rule"></div>
            <ul>
                @foreach($dishes as $item)
                    <li class="dish">@if($room)<span class="box"></span>@endif<span class="dish-qty">{{ $item->quantity }}×</span><span class="dish-name">{{ $item->name }}</span>
                        @if($item->item_type !== 'product' && $item->composition)
                            <ul class="dish-parts">@foreach($item->composition as $part)<li>@if($room)<span class="box"></span>@else- @endif{{ $part['quantity'] }} × {{ $part['name'] }}@if($item->quantity > 1) (par menu)@endif</li>@endforeach</ul>
                        @endif
                    </li>
                @endforeach
            </ul>
            @foreach($promotions as $item)<p><em>{{ $item->name }} : {{ number_format($item->unit_price / 100, 2, ',', ' ') }} €</em></p>@endforeach
            @if($promotions->isNotEmpty())<div class="rule"></div>@endif
            <p class="center">COMMENTAIRE CLIENT</p>
            <p @class(['comment', 'filled' => $order->customer_message])>{{ $order->customer_message ?: 'Aucun commentaire.' }}</p>
        </article>
        @endforeach
    @endforeach
    <script nonce="{{ Vite::cspNonce() }}">
        // The page does not load the site's script: its two buttons are wired here (no inline attributes, CSP).
        document.addEventListener('click', event => { if (event.target.closest('[data-print]')) window.print(); });
        document.addEventListener('change', event => { const field = event.target.closest('[data-autosubmit]'); if (field?.form) field.form.submit(); });
        // On phones only, give every ticket a page exactly as wide as the roll and as tall as its content,
        // so they print at 100 % instead of fitting the ticket on an A4 sheet. On a computer this would
        // centre the ticket on the driver's paper, so the printer's own roll format is kept.
        (() => {
            if (!window.matchMedia('(pointer: coarse)').matches) return;
            const width = {{ $width }};
            const style = document.createElement('style');
            document.head.appendChild(style);
            const fit = () => {
                const tickets = [...document.querySelectorAll('.ticket')];
                const pxToMm = 25.4 / 96;
                let tallest = 0;
                const rules = tickets.map((ticket, index) => {
                    const height = Math.ceil(ticket.scrollHeight * pxToMm) + 4;
                    tallest = Math.max(tallest, height);
                    return `@page ticket-${index} { size: ${width}mm ${height}mm; margin: 0; } .ticket:nth-of-type(${index + 1}) { page: ticket-${index}; }`;
                });
                style.textContent = (tallest ? `@page { size: ${width}mm ${tallest}mm; margin: 0; } ` : '') + rules.join(' ');
            };
            fit();
            window.addEventListener('load', fit);
            window.addEventListener('beforeprint', fit);
        })();
    </script>
    @if(request()->boolean('print') && $orders->isNotEmpty())
        <script nonce="{{ Vite::cspNonce() }}">window.addEventListener('load', () => window.print(), { once: true });</script>
    @endif
</body>
</html>
