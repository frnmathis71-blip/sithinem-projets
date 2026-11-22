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

test('the consumer mediator is shown when configured, flagged as missing otherwise', function () {
    config(['site.mediator' => null]);
    $this->get(route('sales-terms'))->assertSee('médiateur de la consommation à renseigner');

    config(['site.mediator' => 'CM2C', 'site.mediator_url' => 'https://www.cm2c.net']);
    $this->get(route('sales-terms'))->assertSee('CM2C')->assertSee('https://www.cm2c.net')
        ->assertDontSee('à renseigner');
});
