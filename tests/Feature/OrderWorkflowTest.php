<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\OrderPrintingService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    // 17:00 in Paris, first slot at 18:00.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->product = Product::create(['name' => 'Curry de poulet', 'price' => 1200]);
    $this->slotId = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
    $this->staffOrder = fn (string $source = 'phone') => app(OrderService::class)->placeForStaff($this->admin, $this->slotId, null, (string) Str::uuid(),
        ['product:'.$this->product->id => 1], 'Client '.$source, $source, null);
    $this->onlineOrder = fn () => app(OrderService::class)->place($this->client, $this->slotId, '0612345678', (string) Str::uuid(), ['product:'.$this->product->id => 1]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('an order taken by the staff is already accepted, silently, and printed like any accepted order', function () {
    RestaurantSetting::query()->whereKey(1)->update(['print_lead_minutes' => 240]);
    foreach (['phone', 'counter'] as $source) {
        $order = ($this->staffOrder)($source);
        expect($order->status)->toBe('preparing')
            ->and(DB::table('order_status_histories')->where('order_id', $order->id)->orderBy('id')->pluck('to_status')->all())->toBe(['received', 'preparing'])
            ->and(DB::table('order_status_histories')->where('order_id', $order->id)->pluck('user_id')->unique()->all())->toBe([$this->admin->id]);
    }
    // No alert in "mode commande", no push, nothing waiting for acceptance.
    expect(DB::table('notification_outbox')->count())->toBe(0)
        ->and(app(AdminOperations::class)->incomingOrders())->toBeEmpty()
        ->and(app(OrderPrintingService::class)->dueForPrinting())->toHaveCount(2);
    $feed = $this->actingAs($this->admin)->getJson(route('admin.feed', ['date' => '2026-09-18']))->assertOk()->assertJsonPath('preparing', 2)->assertJsonPath('accepted', 2);
    expect($feed->json('pending_html'))->not->toContain('Client phone')->toContain('Aucune commande en attente')
        ->and($feed->json('html'))->toContain('Client phone')->toContain('Client counter');

    // An online order still waits to be accepted, with its alert.
    $online = ($this->onlineOrder)();
    // The kitchen screen counts the accepted orders only, not the one waiting for acceptance.
    $this->getJson(route('admin.feed', ['date' => '2026-09-18']))->assertJsonPath('preparing', 3)->assertJsonPath('accepted', 2);
    expect($online->status)->toBe('received')->and(DB::table('notification_outbox')->count())->toBe(1)
        ->and(app(AdminOperations::class)->incomingOrders()->modelKeys())->toBe([$online->id]);
});

test('both staff pages confirm that the order goes straight to the kitchen', function () {
    $this->actingAs($this->admin)->post(route('admin.orders.phone.store'), ['customer_name' => 'Martin', 'slot_id' => $this->slotId,
        'idempotency_key' => (string) Str::uuid(), 'items' => ['product:'.$this->product->id => 1]])
        ->assertSessionHas('success', fn (string $message) => str_contains($message, 'directement en cuisine'));
    expect(Order::sole()->status)->toBe('preparing');
});

test('a status change made on an out-of-date screen is refused instead of reopening the order', function () {
    $order = ($this->staffOrder)();
    $this->actingAs($this->admin);
    // Someone marks it ready, then completed.
    $this->patch(route('admin.orders.status', $order), ['status' => 'ready', 'from_status' => 'preparing'])->assertSessionHasNoErrors();
    $this->patch(route('admin.orders.status', $order), ['status' => 'completed', 'from_status' => 'ready'])->assertSessionHasNoErrors();
    // Another person still sees it "Acceptée" and clicks "Prête": completed → ready would be allowed, but not from this screen.
    $this->patch(route('admin.orders.status', $order), ['status' => 'ready', 'from_status' => 'preparing'])
        ->assertSessionHasErrors(['status' => 'Cette commande vient d’être modifiée par quelqu’un d’autre : elle est maintenant « Terminée ». Rechargez la page pour voir son état actuel.']);
    expect($order->fresh()->status)->toBe('completed');
    // Same in JSON ("mode commande").
    $this->patchJson(route('admin.orders.status', $order), ['status' => 'cancelled', 'from_status' => 'received'])->assertUnprocessable()->assertJsonValidationErrors('status');
    // Both clicked the same thing: nothing to refuse.
    $this->patch(route('admin.orders.status', $order), ['status' => 'completed', 'from_status' => 'ready'])->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('completed');
});

test('a ready or completed order steps back once to correct a mistake, never further', function () {
    $order = ($this->staffOrder)();
    $service = app(OrderService::class);
    $service->changeStatus($order, $this->admin, 'ready');
    $service->changeStatus($order, $this->admin, 'preparing', 'ready');
    expect($order->fresh()->status)->toBe('preparing');
    $service->changeStatus($order, $this->admin, 'ready', 'preparing');
    $service->changeStatus($order, $this->admin, 'completed', 'ready');
    $service->changeStatus($order, $this->admin, 'ready', 'completed');
    expect($order->fresh()->status)->toBe('ready');
    $service->changeStatus($order, $this->admin, 'completed', 'ready');
    expect(fn () => $service->changeStatus($order, $this->admin, 'preparing', 'completed'))->toThrow(ValidationException::class);
    expect(DB::table('order_status_histories')->where('order_id', $order->id)->orderBy('id')->pluck('to_status')->all())
        ->toBe(['received', 'preparing', 'ready', 'preparing', 'ready', 'completed', 'ready', 'completed']);
});

test('the status buttons send the status the person saw', function () {
    $order = ($this->staffOrder)();
    $this->actingAs($this->admin)->get(route('admin.orders.show', $order))->assertOk()->assertSee('name="from_status" value="preparing"', false);
    $this->get(route('admin.orders', ['date' => '2026-09-18']))->assertOk()->assertSee('name="from_status" value="preparing"', false);

    $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
    $script = (string) file_get_contents(public_path('build/'.$manifest['resources/js/app.js']['file']));
    expect($script)->toContain('from_status');
});

test('closing the service warns the admin about the orders still in progress, without cancelling them', function () {
    $ready = ($this->staffOrder)();
    app(OrderService::class)->changeStatus($ready, $this->admin, 'ready');
    $received = ($this->onlineOrder)();
    $done = ($this->staffOrder)();
    foreach (['ready', 'completed'] as $status) {
        app(OrderService::class)->changeStatus($done, $this->admin, $status);
    }

    $this->actingAs($this->admin)->get(route('admin.slots', ['date' => '2026-09-18']))->assertOk()
        ->assertSee('2 commande(s) sont encore en cours')->assertDontSee('encore en cours pour ce service');
    $this->from(route('admin.slots', ['date' => '2026-09-18']))->patch(route('admin.slots.service'), ['date' => '2026-09-18', 'closed' => 1])
        ->assertSessionHas('success', fn (string $message) => str_contains($message, '2 commande(s) encore en cours'));
    $this->get(route('admin.slots', ['date' => '2026-09-18']))->assertOk()
        ->assertSee('2 commandes encore en cours pour ce service')
        ->assertSee(route('admin.orders.show', $ready), false)->assertSee(route('admin.orders.show', $received), false)
        ->assertDontSee(route('admin.orders.show', $done), false);
    expect($ready->fresh()->status)->toBe('ready')->and($received->fresh()->status)->toBe('received');
    expect(TimeSlot::query()->whereDate('date', '2026-09-18')->where('manually_closed', false)->count())->toBe(0);
});

test('the kitchen screen hides the orders waiting for acceptance', function () {
    $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
    $css = collect($manifest)->filter(fn ($entry, $key) => str_ends_with($key, '.css'))->map(fn ($entry) => (string) file_get_contents(public_path('build/'.$entry['file'])))->implode('');
    $manifestScript = (string) file_get_contents(public_path('build/'.$manifest['resources/js/app.js']['file']));
    expect($manifestScript)->toContain('à préparer');
    expect(file_get_contents(resource_path('css/restaurant.css')))->toContain('html.kitchen-screen .restaurant :is(.admin-header, .board-side,')
        ->and($css)->toMatch('/html\.kitchen-screen \.restaurant :is\(\.admin-header,\s*\.board-side,/');
});
