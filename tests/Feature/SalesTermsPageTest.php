<?php

use App\Models\PaymentSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['site.force_https' => false]);
});

test('the sales terms are public, linked from the footer, the terms of use and the sitemap', function () {
    $this->get(route('sales-terms'))->assertOk()
        ->assertSee('Conditions générales de vente')
        ->assertSee('L221-28')
        ->assertSee(route('allergens'))->assertSee(route('privacy'));

    $this->get(route('home'))->assertSee(route('sales-terms'));
    $this->get(route('terms'))->assertSee(route('sales-terms'))
        ->assertDontSee('démonstration')->assertDontSee('à finaliser avant l’ouverture commerciale');
    $this->get('/sitemap.xml')->assertSee('/cgv');
});

test('the sales terms describe only the payment methods that are switched on', function () {
    PaymentSetting::query()->whereKey(1)->update(['onsite_enabled' => true, 'online_enabled' => false]);
    $this->get(route('sales-terms'))->assertSee('Paiement sur place')->assertDontSee('SumUp');

    PaymentSetting::query()->whereKey(1)->update(['online_enabled' => true, 'payment_timeout_minutes' => 15]);
    $this->get(route('sales-terms'))->assertSee('Paiement en ligne')->assertSee('SumUp')->assertSee('15 minutes');
});

test('the sales terms no longer contain a consumer mediation section', function () {
    $this->get(route('sales-terms'))->assertOk()
        ->assertDontSee('Médiation de la consommation')
        ->assertDontSee('médiateur')
        ->assertSee('10. Données personnelles')
        ->assertSee('11. Droit applicable');
});
