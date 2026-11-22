<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Opening hours from the migration: Friday and Saturday, 18:00 to 23:00 (Europe/Paris). 2026-09-18 is a Friday.
beforeEach(function () {
    config(['services.phone_verification.enabled' => false]);
    $this->starters = Category::query()->create(['name' => 'Entrées', 'code' => 'starter', 'position' => 1]);
    $this->desserts = Category::query()->create(['name' => 'Desserts', 'code' => 'dessert', 'position' => 2]);
    $this->nems = Product::query()->create(['name' => 'Nems', 'price' => 650, 'available' => true, 'category_id' => $this->starters->id]);
    $this->mochi = Product::query()->create(['name' => 'Mochi', 'price' => 450, 'available' => true, 'veggie' => true, 'category_id' => $this->desserts->id]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function openingAt(string $utc): array
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));

    return app(SlotService::class)->openingStatus(RestaurantSetting::query()->findOrFail(1));
}

test('the home page says whether the restaurant is open and when the first pickup is', function () {
    expect(openingAt('2026-09-18 15:00:00'))->toBe(['state' => 'today', 'title' => 'Ouvre ce soir à 18 h', 'detail' => 'Commandez dès maintenant · retrait dès 18 h'])
        ->and(openingAt('2026-09-18 17:00:00'))->toBe(['state' => 'open', 'title' => 'Ouvert ce soir', 'detail' => 'Retrait possible dès 19 h 40'])
        ->and(openingAt('2026-09-18 21:00:00'))->toBe(['state' => 'later', 'title' => 'Service terminé pour aujourd’hui', 'detail' => 'Commandez dès maintenant pour demain · retrait dès 18 h'])
        ->and(openingAt('2026-09-20 10:00:00'))->toBe(['state' => 'later', 'title' => 'Fermé aujourd’hui', 'detail' => 'Commandez dès maintenant pour vendredi 25 septembre · retrait dès 18 h']);
    DB::table('opening_hours')->update(['is_open' => false]);
    expect(openingAt('2026-09-18 15:00:00')['state'])->toBe('closed');

    RestaurantSetting::query()->whereKey(1)->update(['contact_phone' => '0972156819']);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    DB::table('opening_hours')->update(['is_open' => true]);
    $this->get(route('home'))->assertOk()->assertSee('Ouvre ce soir à 18 h')->assertSee('09 72 15 68 19')->assertSee('href="tel:0972156819"', false);
    $this->get(route('contact'))->assertOk()->assertSee('09 72 15 68 19');
});

test('« Tout voir » lists the menu by category sections, a chosen category does not', function () {
    $this->get(route('menu'))->assertOk()
        ->assertSee('id="rubrique-'.$this->starters->id.'"', false)->assertSee('id="rubrique-'.$this->desserts->id.'"', false)
        ->assertSee('data-product-sheet', false)->assertSee('Filtrer · végétarien, allergènes', false);
    $this->get(route('menu', ['category' => $this->starters->id]))->assertOk()->assertDontSee('data-catalog-group', false)->assertSee('Nems');
});

test('the three most ordered dishes get a « Populaire » badge', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
    app(OrderService::class)->placeAsGuest('Marie', 'Dupont', $slot, '0612345678', (string) Str::uuid(), ['product:'.$this->nems->id => 5]);
    $html = $this->get(route('menu'))->assertOk()->getContent();
    expect(substr_count($html, '★ Populaire'))->toBe(1);
});

test('the cart offers − and + steppers, pickup days as chips, the earliest slot chosen and desserts to add', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $html = $this->withSession(['cart' => ['product:'.$this->nems->id => 2]])->get(route('cart'))->assertOk()
        ->assertSee('name="quantity" value="1"', false)->assertSee('name="quantity" value="3"', false)
        ->assertSee('class="day-chip active"', false)->assertSee('Aujourd’hui')->assertSee('Au plus tôt')
        ->assertSee('Pour accompagner votre commande')->assertSee('Ajouter Mochi au panier')->getContent();
    expect(substr_count($html, 'checked required'))->toBe(1);

    // A dessert already in the cart is not suggested again; one tap on « + » adds one and comes back.
    $this->from(route('cart'))->post(route('cart.update'), ['type' => 'product', 'id' => $this->mochi->id, 'quantity' => 1, 'mode' => 'add'])
        ->assertRedirect(route('cart'))->assertSessionHas('cart', ['product:'.$this->nems->id => 2, 'product:'.$this->mochi->id => 1]);
    $this->get(route('cart'))->assertOk()->assertDontSee('Pour accompagner votre commande');
});

test('the phone cart bar shows the subtotal, and an add from the menu returns it', function () {
    $this->withSession(['cart' => ['product:'.$this->nems->id => 2]])->get(route('menu'))->assertOk()
        ->assertSee('data-mobile-cart', false)->assertSee('13,00 €');
    $this->postJson(route('cart.update'), ['type' => 'product', 'id' => $this->mochi->id, 'quantity' => 1, 'mode' => 'add'])
        ->assertOk()->assertJsonPath('count', 3)->assertJsonPath('total', 1750);
});

test('a signed-in customer can take their last collected order again from the home page', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $client = User::factory()->create(['phone' => '+33612345678']);
    $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
    $order = app(OrderService::class)->place($client, $slot, '0612345678', (string) Str::uuid(), ['product:'.$this->nems->id => 2]);
    $this->actingAs($client)->get(route('home'))->assertOk()->assertDontSee('Reprendre ma dernière commande');
    Order::query()->whereKey($order->id)->update(['status' => 'completed']);
    $this->actingAs($client)->get(route('home'))->assertOk()->assertSee('Reprendre ma dernière commande')->assertSee('2 × Nems')
        ->assertSee(route('orders.reorder', $order), false);
});

test('the order page gives the pickup date in words and a calendar file while it is to come', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $this->withSession(['cart' => ['product:'.$this->nems->id => 1]])->post(route('orders.store'), [
        'slot_id' => $slot->id, 'first_name' => 'Marie', 'last_name' => 'Dupont', 'phone' => '06 12 34 56 78', 'idempotency_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();
    $order = Order::query()->sole();
    $this->get(route('orders.confirmation', $order))->assertOk()
        ->assertSee('Vendredi 18 septembre')->assertSee('à 18 h')->assertSee('Ajouter à mon agenda')
        ->assertSee('download="retrait-sithinem-'.$order->id.'.ics"', false)->assertSee('DTSTART%3A20260918T160000Z', false);
});

test('the cookie notice is a slim bar closed with « Compris »', function () {
    $this->get(route('home'))->assertOk()->assertSee('Compris')->assertSee('cookies nécessaires');
    $this->from(route('home'))->post(route('cookies.save'), ['choice' => 'rejected'])->assertRedirect(route('home'))->assertCookie('site_cookie_choice', 'v1:rejected');
});

test('the account page shows the customer, their figures, their current order and their last orders', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $client = User::factory()->create(['first_name' => 'Marie', 'name' => 'Dupont', 'phone' => '+33612345678']);
    $this->actingAs($client)->get(route('account'))->assertOk()
        ->assertSee('Bonjour Marie')->assertSee('MD')->assertSee('Vous n’avez pas encore commandé en ligne.')
        ->assertSee('Double authentification')->assertSee('Non activée')->assertSee('Aucune clé enregistrée')->assertSee('Supprimer mon compte');

    $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
    $done = app(OrderService::class)->place($client, $slot, '0612345678', (string) Str::uuid(), ['product:'.$this->nems->id => 3]);
    Order::query()->whereKey($done->id)->update(['status' => 'completed']);
    $current = app(OrderService::class)->place($client, $slot, '0612345678', (string) Str::uuid(), ['product:'.$this->mochi->id => 1]);
    $this->actingAs($client)->get(route('account'))->assertOk()
        ->assertSee('24,00 €')->assertSee('Nems')
        ->assertSee('Commande '.$current->label().' · Reçue')->assertSee(route('orders.show', $current), false)
        ->assertSee(route('orders.reorder', $done), false);
});
