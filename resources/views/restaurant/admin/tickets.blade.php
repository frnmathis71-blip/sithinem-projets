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
        header { text-align: center; border-bottom: 1px dashed #000; padding-bottom: 10px; }
        ul { list-style: none; padding: 0; margin: 10px 0; }
        li { margin: 8px 0; break-inside: avoid; }
        li ul { padding-left: 10px; margin: 4px 0; }
        li li { margin: 3px 0; }
        .number { font-size: 14px; font-weight: 700; }
        .pickup { font-size: 26px; font-weight: 800; line-height: 1.2; margin: 6px 0; }
        .dish { font-size: 14px; font-weight: 700; }
        .payment { font-size: 14px; border: 1px solid #000; padding: 4px; margin-top: 8px; }
        .comment { border-top: 1px dashed #000; padding-top: 8px; white-space: pre-wrap; }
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
            <label>Largeur du ticket <select name="width" onchange="this.form.submit()"><option value="80" @selected($width === 80)>80 mm</option><option value="58" @selected($width === 58)>58 mm</option></select></label>
            <button type="button" onclick="window.print()" @disabled($orders->isEmpty())>Imprimer les tickets</button>
        </form>
        <p>Sélectionnez l’imprimante thermique et son format rouleau, avec une échelle de 100 %, sans en-têtes ni pieds de page.</p>
        <p>Sur téléphone, si l’aperçu reste en A4, choisissez « {{ $width }} mm » ou « Rouleau » dans « Format du papier » de la fenêtre d’impression.</p>
        @if($orders->isEmpty())<p>Aucune commande à imprimer aujourd’hui.</p>@endif
    </div>
    @foreach($orders as $order)
        <article class="ticket" data-ticket="{{ $order->id }}">
            <header>
                <strong>SITHINEM</strong>
                <h1>Commande {{ $order->label() }}</h1>
                <p class="number">{{ $order->number }}</p>
                <p><strong>{{ $order->slot->date->format('d/m/Y') }}</strong></p>
                <p class="pickup">Retrait {{ substr($order->slot->starts_at, 0, 5) }}</p>
                <p>{{ $order->customer_name }}</p>
                <strong>{{ \App\Models\Order::STATUSES[$order->status] }}</strong>
                @foreach(app(\App\Services\PaymentService::class)->summary($order)['lines'] as $line)<p class="payment"><strong>{{ mb_strtoupper($line) }}</strong></p>@endforeach
            </header>
            <ul>
                @foreach($order->items as $item)
                    @if($item->item_type === 'promotion')<li><em>{{ $item->name }} : {{ number_format($item->unit_price / 100, 2, ',', ' ') }} €</em></li>@continue @endif
                    <li class="dish"><strong>{{ $item->quantity }} × {{ $item->name }}</strong>
                        @if($item->item_type !== 'product' && $item->composition)
                            <ul>@foreach($item->composition as $part)<li>{{ $part['quantity'] }} × {{ $part['name'] }} (par menu)</li>@endforeach</ul>
                        @endif
                    </li>
                @endforeach
            </ul>
            <h2>Commentaire client</h2>
            <p class="comment">{{ $order->customer_message ?: 'Aucun commentaire.' }}</p>
        </article>
    @endforeach
    <script>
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
        <script>window.addEventListener('load', () => window.print(), { once: true });</script>
    @endif
</body>
</html>
