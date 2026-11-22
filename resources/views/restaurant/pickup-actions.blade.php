{{-- Customer order page, pickup panel: the date in words, then « Ajouter à mon agenda », « Itinéraire » and « Appeler ». --}}
@php($pickupStart = \Carbon\CarbonImmutable::parse($order->slot->date->format('Y-m-d').' '.$order->slot->starts_at, 'Europe/Paris'))
@php($pickupEnd = \Carbon\CarbonImmutable::parse($order->slot->date->format('Y-m-d').' '.$order->slot->ends_at, 'Europe/Paris'))
@php($restaurant = \App\Models\RestaurantSetting::query()->find(1))
<h2 class="pickup-when">{{ ucfirst($pickupStart->locale('fr')->translatedFormat('l j F')) }}<span>à {{ \App\Services\SlotService::clock($pickupStart) }}</span></h2>
@if(($order->isActive() || $order->status === 'awaiting_payment') && $pickupEnd->isFuture())
@php($utc = fn (\Carbon\CarbonImmutable $moment) => $moment->utc()->format('Ymd\THis\Z'))
@php($ics = implode("\r\n", array_filter(['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Sithinem//Commande//FR', 'BEGIN:VEVENT', 'UID:commande-'.$order->id.'@sithinem', 'DTSTAMP:'.$utc(\Carbon\CarbonImmutable::now()), 'DTSTART:'.$utc($pickupStart), 'DTEND:'.$utc($pickupEnd), 'SUMMARY:Retrait de la commande '.$order->label().' · Sithinem', config('site.address') ? 'LOCATION:'.str_replace([',', ';'], ['\,', '\;'], config('site.address')) : null, 'END:VEVENT', 'END:VCALENDAR']))."\r\n")
<div class="pickup-actions">
<a class="button secondary small" href="data:text/calendar;charset=utf-8,{{ rawurlencode($ics) }}" download="retrait-sithinem-{{ $order->id }}.ics"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16v14H4zM4 10h16M8 3v4M16 3v4"/></svg>Ajouter à mon agenda</a>
@if(config('site.address'))<a class="button secondary small" href="https://www.google.com/maps/dir/?api=1&amp;destination={{ rawurlencode(config('site.address')) }}" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>Itinéraire</a>@endif
@if($restaurant?->contact_phone)<a class="button secondary small" href="{{ $restaurant->contactPhoneLink() }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h3l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v3a2 2 0 0 1-2 2A16 16 0 0 1 4 5a2 2 0 0 1 2-2z"/></svg>Appeler le restaurant</a>@endif
</div>
@endif
