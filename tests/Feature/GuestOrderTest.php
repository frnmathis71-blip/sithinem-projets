<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\PersonalDataService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['services.twilio.enabled' => false, 'services.stripe.enabled' => false]);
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
        ->assertSee('Confirmer ma commande');
});

test('a guest can order with their name and phone, then follow it through its link', function () {
    $response = $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['first_name' => ' Marie ', 'last_name' => ' Dupont ']))
        ->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->user_id)->toBeNull()->and($order->customer_name)->toBe('Marie Dupont')->and($order->phone)->toBe('+33612345678')
        ->and($order->status)->toBe('received')->and($order->guest_token)->toHaveLength(48)
        ->and(User::query()->count())->toBe(0)
        ->and(DB::table('order_status_histories')->where('order_id', $order->id)->value('user_id'))->toBeNull()
        ->and(DB::table('notification_outbox')->where('order_id', $order->id)->exists())->toBeTrue();
    $response->assertRedirect($order->customerUrl());
    $this->get($order->customerUrl())->assertOk()->assertSee('Marie Dupont')->assertSee('Nems')->assertSee('Gardez le lien');
    $this->getJson(route('orders.guest.tracking', [$order, $order->guest_token]))->assertOk()->assertJsonPath('status', 'received');
    // The home page reminds the guest of their order during the visit.
    $this->get(route('home'))->assertOk()->assertSee('Commande #'.$order->id)->assertSee($order->customerUrl(), false);
});

test('first name, last name and phone are required to order without an account', function (string $field) {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)([$field => '']))
        ->assertSessionHasErrors($field)->assertSessionHas('cart', $this->cart);
    expect(Order::query()->count())->toBe(0);
})->with(['first_name', 'last_name', 'phone']);

test('a guest order cannot be seen without its secret link', function () {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->firstOrFail();
    $this->get(route('orders.guest', [$order, Str::random(48)]))->assertNotFound();
    $this->getJson(route('orders.guest.tracking', [$order, Str::random(48)]))->assertNotFound();
    $this->post(route('orders.guest.pay', [$order, Str::random(48)]))->assertNotFound();
    $this->get(route('orders.show', $order))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('orders.show', $order))->assertForbidden();
    $this->getJson(route('orders.tracking', $order))->assertForbidden();
});

test('an account order cannot be reached through the guest link', function () {
    $client = User::factory()->create();
    $this->actingAs($client)->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)())->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->user_id)->toBe($client->id)->and($order->guest_token)->toBeNull()->and($order->customer_name)->toBe(trim($client->first_name.' '.$client->name));
    $this->get('/suivi/'.$order->id.'/'.Str::random(48))->assertNotFound();
});

test('a guest cannot pay on site while SMS verification is on', function () {
    config(['services.twilio.enabled' => true]);
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()->assertDontSee('name="first_name"', false)->assertSee('Me connecter');
    $this->post(route('orders.store'), ($this->order)())->assertSessionHasErrors('phone');
    expect(Order::query()->count())->toBe(0);
});

test('placing the same guest checkout twice keeps one order', function () {
    $data = ($this->order)();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), $data);
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), $data);
    expect(Order::query()->count())->toBe(1);
});

test('anonymising an old guest order also disables its link', function () {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->firstOrFail();
    $url = $order->customerUrl();
    $order->update(['status' => 'completed']);
    $this->travel(5)->years();
    app(PersonalDataService::class)->purge();
    expect($order->fresh()->customer_name)->toBe(PersonalDataService::ERASED_NAME)->and($order->fresh()->guest_token)->toBeNull();
    $this->get($url)->assertNotFound();
});
