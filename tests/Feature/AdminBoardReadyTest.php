<?php

use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-17 23:30:00', 'UTC'));
    $this->client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->admin = User::factory()->create(['role' => 'admin']);
    $product = Product::query()->create(['name' => 'Nems au porc', 'price' => 650, 'available' => true]);
    $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
    $this->order = app(OrderService::class)->place($this->client, $slot, '06 12 34 56 78', (string) Str::uuid(), ['product:'.$product->id => 2]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('offers "Prête" beside "Voir le détail" on an accepted order of the board', function () {
    app(OrderService::class)->changeStatus($this->order, $this->admin, 'preparing');

    $this->actingAs($this->admin)->get(route('admin.orders', ['date' => '2026-09-18']))
        ->assertOk()
        ->assertSee('data-quick-status', false)
        ->assertSee(route('admin.orders.status', $this->order), false)
        ->assertSee('Voir le détail')
        ->assertSee('Nems au porc');
});

it('does not offer "Prête" on an order still to accept', function () {
    $this->actingAs($this->admin)->get(route('admin.orders', ['date' => '2026-09-18']))
        ->assertOk()
        ->assertDontSee('data-quick-status', false);
});

it('marks an accepted order ready from the board and then shows it small', function () {
    app(OrderService::class)->changeStatus($this->order, $this->admin, 'preparing');

    $this->actingAs($this->admin)->patchJson(route('admin.orders.status', $this->order), ['status' => 'ready'])
        ->assertOk()->assertJson(['status' => 'ready']);
    expect($this->order->fresh()->status)->toBe('ready');

    $this->actingAs($this->admin)->get(route('admin.orders', ['date' => '2026-09-18']))
        ->assertOk()
        ->assertSee('rush-order-compact', false)
        ->assertSee($this->order->fresh()->label())
        ->assertSee($this->order->customer_name)
        ->assertSee('13,00 €')
        ->assertDontSee('Nems au porc')
        ->assertSee('<input type="hidden" name="status" value="completed">', false)
        ->assertSee('Terminée');
});

it('completes a ready order from the board, which then leaves the orders in preparation', function () {
    app(OrderService::class)->changeStatus($this->order, $this->admin, 'preparing');
    app(OrderService::class)->changeStatus($this->order, $this->admin, 'ready');

    $this->actingAs($this->admin)->patchJson(route('admin.orders.status', $this->order), ['status' => 'completed'])
        ->assertOk()->assertJson(['status' => 'completed']);
    expect($this->order->fresh()->status)->toBe('completed');

    $this->actingAs($this->admin)->get(route('admin.orders', ['date' => '2026-09-18']))
        ->assertOk()
        ->assertDontSee('data-order="'.$this->order->id.'"', false);
});
