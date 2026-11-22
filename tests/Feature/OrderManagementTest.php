<?php

use App\Mail\PickupTimeChanged;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    // Friday 18 September 2026, 17:00 in Paris; the restaurant opens on Fridays and Saturdays by default.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $this->client = User::factory()->create(['email' => 'client@example.com', 'phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->nems = Product::create(['name' => 'Nems', 'price' => 650]);
    $this->rice = Product::create(['name' => 'Riz', 'price' => 300]);
    $this->friday = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $this->saturday = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-19')[2]['id']);
    $this->order = app(OrderService::class)->place($this->client, $this->friday->id, '06 12 34 56 78', (string) Str::uuid(), ['product:'.$this->nems->id => 2]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('a new order is received, then the restaurant accepts it, marks it ready and completes it', function () {
    expect($this->order->status)->toBe('received');
    $this->actingAs($this->admin);
    foreach (['preparing', 'ready', 'completed'] as $status) {
        $this->from(route('admin.orders.show', $this->order))->patch(route('admin.orders.status', $this->order), ['status' => $status])
            ->assertRedirect(route('admin.orders.show', $this->order))->assertSessionHasNoErrors();
        expect($this->order->fresh()->status)->toBe($status);
    }
    expect(DB::table('order_status_histories')->where('order_id', $this->order->id)->pluck('to_status')->all())->toBe(['received', 'preparing', 'ready', 'completed']);
    $this->patch(route('admin.orders.status', $this->order), ['status' => 'received'])->assertSessionHasErrors('status');
});

test('the customer follows the progress of the order from their account', function () {
    foreach (['preparing', 'ready'] as $status) {
        $this->actingAs($this->admin)->patch(route('admin.orders.status', $this->order), ['status' => $status]);
    }

    $this->actingAs($this->client)->get(route('orders.show', $this->order))->assertOk()
        ->assertSee('SUIVI EN DIRECT')->assertSee('aria-current="step"', false)->assertSee('vous pouvez venir la retirer')
        ->assertSee('data-order-tracking', false);
    $this->get(route('orders.index'))->assertOk()->assertSee('Prête');
    $this->getJson(route('orders.tracking', $this->order))->assertOk()->assertJsonPath('status', 'ready');

    $this->actingAs(User::factory()->create())->getJson(route('orders.tracking', $this->order))->assertNotFound();
});

test('the restaurant adds and removes articles, and the total follows', function () {
    $this->actingAs($this->admin)->get(route('admin.orders.show', $this->order))->assertOk()
        ->assertSee('Modifier la commande')->assertSee('AJOUTER UN ARTICLE')->assertSee('data-confirm', false)->assertSee('Heure de retrait');

    $this->post(route('admin.orders.items.add', $this->order), ['item' => 'product:'.$this->rice->id, 'quantity' => 2])->assertSessionHasNoErrors();
    $this->post(route('admin.orders.items.add', $this->order), ['item' => 'product:'.$this->nems->id, 'quantity' => 1])->assertSessionHasNoErrors();
    $order = $this->order->fresh('items');
    expect($order->total)->toBe(3 * 650 + 2 * 300)->and($order->items)->toHaveCount(2)
        ->and($order->items->firstWhere('item_id', $this->nems->id)->quantity)->toBe(3);

    $rice = $order->items->firstWhere('item_id', $this->rice->id);
    $this->delete(route('admin.orders.items.remove', [$order, $rice->id]))->assertSessionHasNoErrors();
    expect($order->fresh()->total)->toBe(3 * 650);

    $last = $order->fresh('items')->items->first();
    $this->delete(route('admin.orders.items.remove', [$order, $last->id]))->assertSessionHasErrors('item');
    $this->rice->update(['available' => false]);
    $this->post(route('admin.orders.items.add', $order), ['item' => 'product:'.$this->rice->id, 'quantity' => 1])->assertSessionHasErrors('item');
    expect(DB::table('order_status_histories')->where('order_id', $order->id)->where('to_status', 'edited')->count())->toBe(3);
});

test('only an order in progress can be edited, and only by the restaurant', function () {
    $this->actingAs($this->client)->post(route('admin.orders.items.add', $this->order), ['item' => 'product:'.$this->rice->id, 'quantity' => 1])->assertForbidden();

    foreach (['preparing', 'ready', 'completed'] as $status) {
        app(OrderService::class)->changeStatus($this->order, $this->admin, $status);
    }
    expect(fn () => app(OrderService::class)->addItem($this->order, $this->admin, 'product:'.$this->rice->id, 1))->toThrow(ValidationException::class);
    expect(fn () => app(OrderService::class)->reschedule($this->order, $this->admin, $this->saturday->id))->toThrow(ValidationException::class);
});

test('a new pickup time is emailed to the customer and texted when SMS is set up', function () {
    Mail::fake();
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    config(['services.sms.enabled' => true, 'services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sms_sender' => 'Sithinem']);

    $this->actingAs($this->admin)->patch(route('admin.orders.reschedule', $this->order), ['slot_id' => $this->saturday->id])
        ->assertRedirect(route('admin.orders.show', $this->order))->assertSessionHasNoErrors();

    expect($this->order->fresh()->time_slot_id)->toBe($this->saturday->id)
        ->and(DB::table('order_status_histories')->where('order_id', $this->order->id)->where('to_status', 'rescheduled')->exists())->toBeTrue();
    Mail::assertSent(PickupTimeChanged::class, fn (PickupTimeChanged $mail) => $mail->hasTo('client@example.com') && $mail->previous->is($this->friday));
    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.brevo.com/v3/transactionalSMS/sms' && $request->hasHeader('api-key', 'xkeysib-test') && $request['recipient'] === '33612345678' && $request['sender'] === 'Sithinem' && $request['type'] === 'transactional' && str_contains($request['content'], $this->saturday->date->format('d/m')));
});

test('without an SMS provider only the email is sent, and staff orders get no email', function () {
    Mail::fake();
    Http::fake();
    $this->actingAs($this->admin)->patch(route('admin.orders.reschedule', $this->order), ['slot_id' => $this->saturday->id]);
    Mail::assertSent(PickupTimeChanged::class);
    Http::assertNothingSent();

    Mail::fake();
    $phoneOrder = app(OrderService::class)->placeForStaff($this->admin, $this->friday->id, '0611223344', (string) Str::uuid(), ['product:'.$this->nems->id => 1], 'Client au téléphone', 'phone', 650);
    app(OrderService::class)->reschedule($phoneOrder, $this->admin, $this->saturday->id);
    Mail::assertNothingSent();
});

test('a pickup cannot be moved to a slot that has already started', function () {
    $started = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[1]['id']);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 '.$started->starts_at, 'Europe/Paris')->addMinutes(5));

    expect(fn () => app(OrderService::class)->reschedule($this->order, $this->admin, $started->id))->toThrow(ValidationException::class);
    expect($this->order->fresh()->time_slot_id)->toBe($this->friday->id);
});

test('the home page shows the order on its way at the top, until it is completed', function () {
    $this->get(route('home'))->assertOk()->assertDontSee('Votre commande en cours');

    $this->actingAs($this->client)->get(route('home'))->assertOk()
        ->assertSeeInOrder(['Votre commande en cours', 'Commande '.$this->order->label(), 'Reçue', 'Retrait aujourd’hui à', 'Suivre ma commande', 'VOTRE RENDEZ-VOUS GOURMAND'])
        ->assertSee('data-order-tracking', false);

    app(OrderService::class)->changeStatus($this->order, $this->admin, 'preparing');
    app(OrderService::class)->changeStatus($this->order, $this->admin, 'ready');
    $this->get(route('home'))->assertSee('vous pouvez venir la retirer');

    app(OrderService::class)->changeStatus($this->order, $this->admin, 'completed');
    $this->get(route('home'))->assertDontSee('Votre commande en cours');
});

test('the order banner belongs to its customer only', function () {
    $this->actingAs(User::factory()->create())->get(route('home'))->assertDontSee('Votre commande en cours');
    app(OrderService::class)->placeForStaff($this->admin, $this->friday->id, '0611223344', (string) Str::uuid(), ['product:'.$this->nems->id => 1], 'Client au téléphone', 'phone', 650);
    $this->actingAs($this->admin)->get(route('home'))->assertDontSee('Votre commande en cours');
});

test('the customer pages follow their orders live, every change giving a new signature', function () {
    $this->actingAs($this->client);
    $live = route('orders.live');
    foreach ([route('home'), route('orders.index'), route('orders.show', $this->order)] as $url) {
        $this->get($url)->assertOk()->assertSee('data-live-region', false)->assertSee('data-order-tracking="'.$live.'"', false);
    }

    $signature = $this->getJson($live)->assertOk()->assertHeader('Cache-Control')->json('signature');
    expect($this->getJson($live)->json('signature'))->toBe($signature);
    app(OrderService::class)->changeStatus($this->order, $this->admin, 'preparing');
    $preparing = $this->getJson($live)->json('signature');
    expect($preparing)->not->toBe($signature);
    app(OrderService::class)->reschedule($this->order->fresh(), $this->admin, $this->saturday->id);
    expect($this->getJson($live)->json('signature'))->not->toBe($preparing);

    // Another customer's orders never change this customer's signature.
    $other = User::factory()->create(['phone' => '+33698765432', 'phone_verified_at' => now()]);
    $mine = $this->getJson($live)->json('signature');
    app(OrderService::class)->place($other, $this->friday->id, '06 98 76 54 32', (string) Str::uuid(), ['product:'.$this->rice->id => 1]);
    expect($this->actingAs($this->client)->getJson($live)->json('signature'))->toBe($mine);

    // Once collected, the order page stops asking.
    app(OrderService::class)->changeStatus($this->order->fresh(), $this->admin, 'ready');
    app(OrderService::class)->changeStatus($this->order->fresh(), $this->admin, 'completed');
    $this->get(route('orders.show', $this->order))->assertOk()->assertDontSee('data-order-tracking', false);
});

test('guests cannot read the live order signature', function () {
    $this->getJson(route('orders.live'))->assertUnauthorized();
});
