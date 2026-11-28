<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    // 23:30 UTC on 17 September is already 18 September in Paris: "today" follows the restaurant's time zone.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-17 23:30:00', 'UTC'));
    $this->client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->product = Product::query()->create(['name' => 'Nems', 'price' => 650, 'available' => true]);
    $this->cart = ['product:'.$this->product->id => 2];
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function orderModePlace($test, string $date): Order
{
    $slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate($date)[0]['id']);

    return app(OrderService::class)->place($test->client, $slot->id, '06 12 34 56 78', (string) Str::uuid(), $test->cart, customerMessage: 'Sans coriandre');
}

test('the orders board shows the order mode switch, its state left to the script', function () {
    $this->actingAs($this->admin)->get(route('admin.orders'))->assertOk()
        ->assertSee('Mode commande')
        ->assertSee('data-order-mode', false)
        ->assertSee('autocomplete="off"', false)
        ->assertDontSee('data-order-mode checked', false)
        ->assertSee('sounds/nouvelle-commande.wav', false)
        ->assertSee('Nouvelle commande !');
    expect(file_exists(public_path('sounds/nouvelle-commande.wav')))->toBeTrue();
});

test('the feed lists only today’s orders still waiting to be accepted, and only when asked', function () {
    $today = orderModePlace($this, '2026-09-18');
    $accepted = orderModePlace($this, '2026-09-18');
    app(OrderService::class)->changeStatus($accepted, $this->admin, 'preparing');
    orderModePlace($this, '2026-09-19');

    $this->actingAs($this->admin)->getJson(route('admin.feed'))->assertOk()->assertJsonMissingPath('incoming');

    // Even while the board shows another day, the alert is about today's orders.
    $incoming = $this->getJson(route('admin.feed', ['incoming' => 1, 'date' => '2026-09-19', 'view' => 'history']))->assertOk()->json('incoming');
    expect($incoming)->toHaveCount(1)
        ->and($incoming[0]['id'])->toBe($today->id)
        ->and($incoming[0]['customer_name'])->toBe($today->customer_name)
        ->and($incoming[0]['total'])->toBe(1300)
        ->and($incoming[0]['customer_message'])->toBe('Sans coriandre')
        ->and($incoming[0]['slot']['date'])->toBe('2026-09-18')
        ->and($incoming[0]['items'][0])->toMatchArray(['name' => 'Nems', 'quantity' => 2]);
});

test('the alert accepts or refuses an order through the JSON status endpoint', function () {
    $accepted = orderModePlace($this, '2026-09-18');
    $refused = orderModePlace($this, '2026-09-18');
    $this->actingAs($this->admin);

    $this->patchJson(route('admin.orders.status', $accepted), ['status' => 'preparing'])->assertOk()->assertJson(['status' => 'preparing', 'status_label' => 'Acceptée']);
    $this->patchJson(route('admin.orders.status', $refused), ['status' => 'cancelled'])->assertOk()->assertJson(['status' => 'cancelled']);
    expect($accepted->fresh()->status)->toBe('preparing')->and($refused->fresh()->status)->toBe('cancelled');
    $this->getJson(route('admin.feed', ['incoming' => 1]))->assertJsonCount(0, 'incoming');

    // Handled meanwhile on another screen: a clear error instead of a silent redirect.
    $this->patchJson(route('admin.orders.status', $refused), ['status' => 'ready'])->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('order mode is reserved to admins', function () {
    $order = orderModePlace($this, '2026-09-18');
    $this->actingAs($this->client)->getJson(route('admin.feed', ['incoming' => 1]))->assertForbidden();
    $this->patchJson(route('admin.orders.status', $order), ['status' => 'preparing'])->assertForbidden();
    expect($order->fresh()->status)->toBe('received');
});

test('the published script remembers on the device the orders already seen, so a reload does not announce them again', function () {
    // Bug of 28/11/2026: switched on at 20:30, the tablet reloaded the board later and asked again to accept the 21:00 orders.
    $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
    $script = (string) file_get_contents(public_path('build/'.$manifest['resources/js/app.js']['file']));

    expect(file_get_contents(resource_path('js/app.js')))->toContain('sithinem.order-mode.seen')
        ->and($script)->toContain('sithinem.order-mode.seen');
});
