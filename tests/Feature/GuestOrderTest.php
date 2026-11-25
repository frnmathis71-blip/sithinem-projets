<?php

use App\Mail\OrderConfirmed;
use App\Mail\PickupTimeChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\CustomerNotifier;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['services.phone_verification.enabled' => false]);
    $this->product = Product::query()->create(['name' => 'Nems', 'price' => 650, 'available' => true]);
    $this->slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $this->cart = ['product:'.$this->product->id => 2];
    $this->order = fn (array $data = []) => ['slot_id' => $this->slot->id, 'first_name' => 'Marie', 'last_name' => 'Dupont', 'email' => 'marie@example.com', 'phone' => '06 12 34 56 78', 'idempotency_key' => (string) Str::uuid(), ...$data];
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('the checkout asks a guest for their first name, last name, e-mail and phone', function () {
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()
        ->assertSee('name="first_name"', false)->assertSee('name="last_name"', false)->assertSee('name="email"', false)->assertSee('name="phone"', false)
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
        ->assertSee('votre commande '.$order->label().' est enregistrée')->assertSee('Marie Dupont')->assertSee('Nems')
        ->assertSee('ne peut pas être suivie en ligne')
        ->assertDontSee('SUIVI EN DIRECT')->assertDontSee('data-order-tracking', false)->assertDontSee('Historique');
    // No banner on the home page either.
    $this->get(route('home'))->assertOk()->assertDontSee('Commande '.$order->label());
});

test('first name, last name, e-mail and phone are required to order without an account', function (string $field) {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)([$field => '']))
        ->assertSessionHasErrors($field)->assertSessionHas('cart', $this->cart);
    expect(Order::query()->count())->toBe(0);
})->with(['first_name', 'last_name', 'email', 'phone']);

test('a guest order is refused with an invalid e-mail address', function () {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['email' => 'marie@']))
        ->assertSessionHasErrors(['email' => 'Cette adresse e-mail n’est pas valide.']);
    expect(Order::query()->count())->toBe(0);
});

test('a guest paying on site gets the order confirmation by e-mail, at the address they gave', function () {
    Mail::fake();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['email' => ' Marie.Dupont@Example.COM ']))->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->customer_email)->toBe('marie.dupont@example.com');
    Mail::assertSent(OrderConfirmed::class, 1);
    Mail::assertSent(OrderConfirmed::class, function (OrderConfirmed $mail) use ($order) {
        $html = $mail->render();

        return $mail->hasTo('marie.dupont@example.com') && $mail->hasSubject('Votre commande '.$order->number.' est confirmée')
            && str_contains($html, '2 × Nems') && str_contains($html, '13,00 €') && str_contains($html, 'Paiement sur place')
            // Guests have no online tracking: no link to it.
            && ! str_contains($html, route('orders.show', $order));
    });
});

test('the order confirmation goes through the Brevo template when one is set up', function () {
    config(['services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sender_email' => 'commandes@example.com', 'services.brevo.templates.order_confirmed' => 12]);
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)())->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/smtp/email') && $request['templateId'] === 12
        && $request['to'][0]['email'] === 'marie@example.com' && $request['params']['order_number'] === $order->number
        && $request['params']['total'] === '13,00 €' && $request['params']['items'][0]['label'] === '2 × Nems');
});

test('a failing confirmation e-mail does not stop the order', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP down'));
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)())->assertSessionHasNoErrors();
    expect(Order::query()->sole()->status)->toBe('received');
});

test('a signed-in customer gets the order confirmation at their account address, with the tracking link', function () {
    Mail::fake();
    $user = User::factory()->create(['email' => 'lea@example.com', 'phone' => '+33612345678']);
    $this->actingAs($user)->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['email' => 'autre@example.com']))->assertSessionHasNoErrors();
    $order = Order::query()->sole();
    expect($order->customer_email)->toBeNull();
    Mail::assertSent(OrderConfirmed::class, 1);
    Mail::assertSent(OrderConfirmed::class, fn (OrderConfirmed $mail) => $mail->hasTo('lea@example.com') && ! $mail->hasTo('autre@example.com')
        && str_contains($mail->render(), route('orders.show', $order)) && str_contains($mail->render(), 'Suivre ma commande'));
});

test('orders taken by the staff send no confirmation e-mail', function () {
    Mail::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    app(OrderService::class)->placeForStaff($admin, $this->slot->id, '0612345678', (string) Str::uuid(), $this->cart, 'Client téléphone', 'phone', 1300);
    expect(Order::query()->sole()->source)->toBe('phone');
    Mail::assertNotSent(OrderConfirmed::class);
});

test('a guest whose pickup time changes is told by e-mail, without a tracking link', function () {
    Mail::fake();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->with('slot')->firstOrFail();
    app(CustomerNotifier::class)->pickupChanged($order, $this->slot);
    Mail::assertSent(PickupTimeChanged::class, fn (PickupTimeChanged $mail) => $mail->hasTo('marie@example.com') && ! str_contains($mail->render(), 'Suivre ma commande'));
});

test('the confirmation of a guest order is only shown to the session that placed it', function () {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->firstOrFail();
    $this->flushSession();
    $this->get(route('orders.confirmation', $order))->assertNotFound();
    $this->get(route('orders.show', $order))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('orders.show', $order))->assertNotFound();
    $this->getJson(route('orders.tracking', $order))->assertNotFound();
});

test('an account order keeps its tracking and has no guest confirmation page', function () {
    $client = User::factory()->create();
    $this->actingAs($client)->withSession(['cart' => $this->cart, 'guest_orders' => [1, 2, 3]])->post(route('orders.store'), ($this->order)())->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->user_id)->toBe($client->id)->and($order->isGuest())->toBeFalse();
    $this->get(route('orders.show', $order))->assertOk()->assertSee('SUIVI EN DIRECT');
    $this->get(route('orders.confirmation', $order))->assertNotFound();
});

test('without online payment, a guest verifies their phone by SMS in the checkout to pay on site', function () {
    config(['services.phone_verification.enabled' => true, 'services.phone_verification.simulate' => false,
        'services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sms_sender' => 'Sithinem']);
    Cache::flush();
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $sentCode = fn () => (string) Http::recorded()->map(fn ($pair) => preg_match('/\b(\d{6})\b/', (string) $pair[0]['content'], $m) ? $m[1] : null)->filter()->last();
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()
        ->assertSee('name="first_name"', false)->assertSee('Recevoir un code par SMS')->assertSee(route('checkout-phone.send'), false)
        ->assertSee('Vérifiez votre numéro par SMS pour payer sur place.')->assertDontSee('Me connecter');
    // Not verified yet: refused.
    $this->post(route('orders.store'), ($this->order)())->assertSessionHasErrors('payment_method');

    // The code is sent from the checkout form, which comes back filled in.
    $this->post(route('checkout-phone.send'), [...($this->order)(), 'date' => '2026-09-18', 'payment_method' => 'onsite'])
        ->assertRedirect(route('cart', ['date' => '2026-09-18']))->assertSessionHasNoErrors()
        ->assertSessionHasInput('first_name', 'Marie')->assertSessionHasInput('payment_method', 'onsite');
    expect(session('guest_pending_phone'))->toBe('+33612345678');
    $this->get(route('cart'))->assertSee('Code reçu sur +33612345678')->assertSee('Vérifier mon numéro');
    $code = $sentCode();
    $this->post(route('checkout-phone.check'), ['code' => $code === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
    expect(session('verified_guest_phones'))->toBeNull();
    $this->post(route('checkout-phone.check'), ['code' => $code, 'first_name' => 'Marie'])->assertSessionHasNoErrors()
        ->assertSessionHasInput('first_name', 'Marie')->assertSessionHasInput('phone', '+33612345678');
    expect(session('verified_guest_phones'))->toHaveKey('+33612345678')->and(session('guest_pending_phone'))->toBeNull();
    $this->get(route('cart'))->assertSee('Numéro vérifié : +33612345678')->assertDontSee('Recevoir un code par SMS');

    // Another number is still refused; the verified one orders, paid on site.
    $this->post(route('orders.store'), ($this->order)(['phone' => '06 99 99 99 99', 'payment_method' => 'onsite']))->assertSessionHasErrors('payment_method');
    $this->post(route('orders.store'), ($this->order)(['payment_method' => 'onsite']))->assertSessionHasNoErrors();
    $order = Order::query()->firstOrFail();
    expect($order->isGuest())->toBeTrue()->and($order->payment_method)->toBe('onsite')->and($order->status)->toBe('received')
        ->and($order->phone_verified_at)->not->toBeNull();
});

test('the checkout phone verification is closed when SMS checks are off, and to foreign numbers', function () {
    $this->post(route('checkout-phone.send'), ['phone' => '0612345678'])->assertNotFound();
    config(['services.phone_verification.enabled' => true]);
    Http::fake();
    $this->post(route('checkout-phone.send'), ['phone' => '+44 7700 900123'])->assertSessionHasErrors('phone');
    $this->post(route('checkout-phone.check'), ['code' => '123456'])->assertSessionHasErrors('code');
    Http::assertNothingSent();
});

test('a signed-in customer with an unverified phone verifies it in the checkout to pay on site', function () {
    config(['services.phone_verification.enabled' => true, 'services.phone_verification.simulate' => false,
        'services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sms_sender' => 'Sithinem']);
    Cache::flush();
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $sentCode = fn () => (string) Http::recorded()->map(fn ($pair) => preg_match('/\b(\d{6})\b/', (string) $pair[0]['content'], $m) ? $m[1] : null)->filter()->last();
    $client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => null]);
    $order = fn (array $data = []) => ['slot_id' => $this->slot->id, 'phone' => '06 12 34 56 78', 'idempotency_key' => (string) Str::uuid(), 'payment_method' => 'onsite', ...$data];

    $this->actingAs($client)->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()
        ->assertSee('Recevoir un code par SMS')->assertSee(route('checkout-phone.send'), false)
        ->assertSee('Vérifiez votre numéro par SMS pour payer sur place.')->assertDontSee('name="first_name"', false);
    $this->post(route('orders.store'), $order())->assertSessionHasErrors('payment_method');

    $this->post(route('checkout-phone.send'), [...$order(), 'date' => '2026-09-18', 'customer_message' => 'Sans oignons'])
        ->assertRedirect(route('cart', ['date' => '2026-09-18']))->assertSessionHasNoErrors()
        ->assertSessionHasInput('customer_message', 'Sans oignons')->assertSessionHasInput('payment_method', 'onsite');
    expect($client->fresh()->pending_phone)->toBe('+33612345678')->and(session('guest_pending_phone'))->toBeNull();
    $this->get(route('cart'))->assertSee('Code reçu sur +33612345678');
    $code = $sentCode();
    $this->post(route('checkout-phone.check'), ['code' => $code === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
    expect($client->fresh()->phone_verified_at)->toBeNull();
    $this->post(route('checkout-phone.check'), ['code' => $code])->assertSessionHasNoErrors();
    $client->refresh();
    expect($client->phone_verified_at)->not->toBeNull()->and($client->phone)->toBe('+33612345678')->and($client->pending_phone)->toBeNull()
        ->and(session('verified_guest_phones'))->toBeNull();
    $this->get(route('cart'))->assertSee('Téléphone vérifié : +33612345678')->assertDontSee('Recevoir un code par SMS');

    $this->post(route('orders.store'), $order())->assertSessionHasNoErrors();
    $placed = Order::query()->firstOrFail();
    expect($placed->user_id)->toBe($client->id)->and($placed->payment_method)->toBe('onsite')->and($placed->status)->toBe('received');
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
    config(['services.sms.enabled' => true, 'services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sms_sender' => 'Sithinem']);
    Http::fake();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)());
    $order = Order::query()->with('slot')->firstOrFail();
    app(CustomerNotifier::class)->pickupChanged($order, $this->slot);
    Http::assertSent(fn ($request) => str_contains($request['content'], $order->number) && ! str_contains($request['content'], 'Suivi'));
});
