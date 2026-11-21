<x-restaurant-layout title="Calendrier d’ouverture" :admin="true">
<div class="section-heading"><div><p class="eyebrow">LE RYTHME DU RESTAURANT</p><h1>Calendrier d’ouverture</h1></div><a href="{{ route('admin.slots') }}">Consulter les créneaux →</a></div>
<div class="notice">Les exceptions remplacent les horaires habituels. La fermeture d’une journée ne supprime aucune commande.</div>
@include('restaurant.admin.month')
<form class="panel weekly-hours" method="post" action="{{ route('admin.hours') }}" data-unsaved-warning>@csrf
<div class="panel-head"><div><h2>Horaires habituels</h2><p class="muted">Activez les jours de service puis réglez l’heure d’ouverture et de fermeture. Un seul enregistrement pour toute la semaine.</p></div></div>
@foreach($weekly as $day)
@php($old = old('days.'.$day->weekday))
<div class="hours-row" data-hours-row>
<strong>{{ [1 => 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'][$day->weekday] }}</strong>
<input type="hidden" name="days[{{ $day->weekday }}][is_open]" value="0"><label class="switch-row compact"><input type="checkbox" role="switch" name="days[{{ $day->weekday }}][is_open]" value="1" @checked($old ? ($old['is_open'] ?? '0') === '1' : $day->is_open)><span class="switch-state"><span class="when-on">Ouvert</span><span class="when-off">Fermé</span></span></label>
<div class="hours-times"><label><span class="sr-only">Heure d’ouverture</span><input name="days[{{ $day->weekday }}][starts_at]" type="time" value="{{ $old['starts_at'] ?? substr($day->starts_at, 0, 5) }}" required></label><span aria-hidden="true">→</span><label><span class="sr-only">Heure de fermeture</span><input name="days[{{ $day->weekday }}][ends_at]" type="time" value="{{ $old['ends_at'] ?? substr($day->ends_at, 0, 5) }}" required></label></div>
<button type="button" class="text-button" data-copy-hours title="Appliquer ces horaires et cet état aux autres jours">Copier sur les autres jours</button>
@error('days.'.$day->weekday.'.ends_at')<p class="hours-error">{{ $message }}</p>@enderror
</div>
@endforeach
<div class="form-savebar"><button class="button">Enregistrer les horaires de la semaine</button></div>
</form>
<div class="checkout-grid mt-6">
<form class="panel exception-form" method="post" action="{{ route('admin.exceptions') }}">@csrf<h2>Ouverture ou fermeture exceptionnelle</h2>
<label>Date<input type="date" name="date" value="{{ old('date') }}" required></label>
<fieldset class="segmented-choice"><legend>Ce jour-là, le restaurant est…</legend>
<label><input type="radio" name="is_open" value="0" @checked(old('is_open', '0') === '0')> Fermé</label>
<label><input type="radio" name="is_open" value="1" @checked(old('is_open') === '1')> Ouvert exceptionnellement</label></fieldset>
<div class="two-fields exception-times"><label>Début<input type="time" name="starts_at" value="{{ old('starts_at', '18:00') }}" required></label><label>Fin<input type="time" name="ends_at" value="{{ old('ends_at', '23:00') }}" required></label></div>
<label>Motif (facultatif)<input name="reason" maxlength="255" value="{{ old('reason') }}" placeholder="Vacances, événement…"></label>
<button class="button">Enregistrer l’exception</button><p class="muted">Saisir une date déjà présente remplace son exception.</p></form>
<section class="panel"><h2>Exceptions enregistrées</h2>
@forelse($exceptions as $exception)
@php($exceptionDate = \Carbon\CarbonImmutable::parse($exception->date)->locale('fr'))
<div class="exception-row"><a class="date-chip" href="{{ route('admin.slots', ['date' => $exception->date]) }}" aria-label="Voir les créneaux du {{ $exceptionDate->format('d/m/Y') }}"><small>{{ $exceptionDate->translatedFormat('D') }}</small><strong>{{ $exceptionDate->format('j') }}</strong><small>{{ $exceptionDate->translatedFormat('M') }}</small></a>
<div class="exception-info"><span @class(['status-pill', 'ok' => $exception->is_open, 'off' => !$exception->is_open])>{{ $exception->is_open ? 'Ouvert '.substr($exception->starts_at, 0, 5).' – '.substr($exception->ends_at, 0, 5) : 'Fermé' }}</span>@if($exception->reason)<p>{{ $exception->reason }}</p>@endif<p class="muted">{{ ucfirst($exceptionDate->translatedFormat('l j F Y')) }}</p></div>
<form method="post" action="{{ route('admin.exceptions.delete', $exception->id) }}">@csrf @method('DELETE')<button class="text-button">Rétablir les horaires habituels</button></form></div>
@empty<p class="muted">Aucune exception enregistrée.</p>@endforelse
</section></div>
</x-restaurant-layout>
