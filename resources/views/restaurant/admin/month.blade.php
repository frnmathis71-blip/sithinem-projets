<section class="panel month-panel">
    <div class="section-heading">
        <h2>{{ ucfirst($month->locale('fr')->translatedFormat('F Y')) }}</h2>
        <div class="inline-form">
            <a class="button small secondary" href="{{ route('admin.calendar', ['month' => $month->subMonth()->format('Y-m')]) }}" aria-label="Mois précédent">←</a>
            <a class="button small secondary" href="{{ route('admin.calendar', ['month' => $month->addMonth()->format('Y-m')]) }}" aria-label="Mois suivant">→</a>
        </div>
    </div>
    <div class="month-grid">
        @foreach(['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'] as $weekday)<span class="weekday">{{ $weekday }}</span>@endforeach
        @php($today = now('Europe/Paris')->format('Y-m-d'))
        @foreach($days as $day)
            <div @class(['month-day', 'open' => $day['hours']['open'], 'outside' => !$day['in_month'], 'past' => $day['date'] < $today, 'today' => $day['date'] === $today])>
                <a class="month-day-link" href="{{ route('admin.slots', ['date' => $day['date']]) }}" aria-label="{{ $day['date'] }} : {{ $day['hours']['open'] ? 'ouvert '.$day['hours']['start'].' à '.$day['hours']['end'] : 'fermé' }}, voir les créneaux">
                    <strong>{{ $day['number'] }}</strong>
                    <span>{{ $day['hours']['open'] ? 'Ouvert' : 'Fermé' }}</span>
                    @if($day['hours']['open'])<small>{{ $day['hours']['start'] }}–{{ $day['hours']['end'] }}</small>@endif
                </a>
                @if($day['date'] >= $today)<form method="post" action="{{ route('admin.calendar.toggle', $day['date']) }}" class="month-day-toggle">@csrf<button type="submit" title="{{ $day['hours']['open'] ? 'Fermer' : 'Ouvrir' }} ce jour" aria-label="{{ $day['hours']['open'] ? 'Fermer' : 'Ouvrir' }} le {{ \Carbon\CarbonImmutable::parse($day['date'])->format('d/m/Y') }}">{{ $day['hours']['open'] ? 'Fermer' : 'Ouvrir' }}</button></form>@endif
            </div>
        @endforeach
    </div>
    <p class="muted">Cliquez sur une journée pour voir ses créneaux et ses commandes, ou sur « Fermer » / « Ouvrir » pour changer cette seule date (les commandes déjà passées sont conservées).</p>
</section>
