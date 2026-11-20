<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\CustomerNotifier;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['services.twilio.enabled' => false]);
    $this->product = Product::query()->create(['name' => 'Nems', 'price' => 650, 'available' => true]);
    $this->slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $this->cart = ['product:'.$this->product->id => 2];
    $this->order = fn (array $data = []) => ['slot_id' => $this->slot->id, 'first_name' => 'Marie', 'last_name' => 'Dupont', 'phone' => '06 12 34 56 78', 'idempotency_key' => (string) Str::uuid(), ...$data];
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('the checkout asks a guest for their first name, last name and phone', function () {
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()
        ->assertSee('name="first_name"', false)->assertSee('name="last_name"', false)->assertSee('name="phone"', false)
        ->assertSee('Confirmer ma commande')->assertDontSee('Connectez-vous pour confirmer votre commande');
});

test('a guest can order with their name and phone and gets a confirmation without tracking', function () {
    $response = $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['first_name' => ' Marie ', 'last_name' => ' Dupont ']))
        ->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->user_id)->toBeNull()->and($order->isGuest())->toBeTrue()
        ->and($order->customer_name)->toBe('Marie Dupont')->and($order->phone)->toBe('+33612345678')->and($order->status)->toBe('received')
        ->and(User::query()->count())->toBe(0)
        ->and(DB::table('order_status_histories')->where('order_id', $order->id)->value('user_id'))->toBeNull()
        ->and(DB::table('notification_outbox')->where('order_id', $order->id)->exists())->toBeTrue();
    $response->assertRedirect(route('orders.confirmation', $order));
    $this->get(route('orders.confirmation', $order))->assertOk()
        ->assertSee('votre commande #'.$order->id.' est enregistrée')->assertSee('Marie Dupont')->assertSee('Nems')
        ->assertSee('ne peut pas être suivie en ligne')
        ->assertDontSee('SUIVI EN DIRECT')->assertDontSee('data-order-tracking', false)->assertDontSee('Historique');
    // No banner on the home page either.
    $this->get(route('home'))->assertOk()->assertDontSee('Commande #'.$order->id);
});

test('first name, last name and phone are required to order without an account', function (string $field) {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)([$field => '']))
        ->assertSessionHasErrors($field)->assertSessionHas('cart', $this->cart);
    expect(Order::query()->count())->toBe(0);
})->with(['first_name', 'last_name', 'phone']);

test('the confirmation of a guest order is only shown to the session that placed it', function () {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->firstOrFail();
    $this->flushSession();
    $this->get(route('orders.confirmation', $order))->assertNotFound();
    $this->get(route('orders.show', $order))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('orders.show', $order))->assertForbidden();
    $this->getJson(route('orders.tracking', $order))->assertForbidden();
});

test('an account order keeps its tracking and has no guest confirmation page', function () {
    $client = User::factory()->create();
    $this->actingAs($client)->withSession(['cart' => $this->cart, 'guest_orders' => [1, 2, 3]])->post(route('orders.store'), ($this->order)())->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->user_id)->toBe($client->id)->and($order->isGuest())->toBeFalse();
    $this->get(route('orders.show', $order))->assertOk()->assertSee('SUIVI EN DIRECT');
    $this->get(route('orders.confirmation', $order))->assertNotFound();
});

test('without online payment, a guest cannot order while SMS verification is on', function () {
    config(['services.twilio.enabled' => true]);
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()->assertDontSee('name="first_name"', false)->assertSee('Me connecter');
    $this->post(route('orders.store'), ($this->order)())->assertSessionHasErrors('payment_method');
    expect(Order::query()->count())->toBe(0);
});

test('online payment switched off is shown as unavailable and refused', function () {
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()
        ->assertSee('value="online"', false)->assertSee('Le paiement en ligne est momentanément indisponible.')->assertSee('Paiement sur place lors du retrait.');
    $this->post(route('orders.store'), ($this->order)(['payment_method' => 'online']))->assertSessionHasErrors('payment_method');
    expect(Order::query()->count())->toBe(0);
    $this->post('/api/stripe/webhook')->assertNotFound();
});

test('placing the same guest checkout twice keeps one order', function () {
    $data = ($this->order)();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), $data);
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), $data);
    expect(Order::query()->count())->toBe(1);
});

test('the pickup change text message sends a guest no tracking link', function () {
    config(['services.sms.enabled' => true, 'services.sms.from' => '+33700000000', 'services.twilio.account_sid' => 'AC123', 'services.twilio.auth_token' => 'secret']);
    Http::fake();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->with('slot')->firstOrFail();
    app(CustomerNotifier::class)->pickupChanged($order, $this->slot);
    Http::assertSent(fn ($request) => str_contains($request['Body'], $order->number) && ! str_contains($request['Body'], 'Suivi'));
});
