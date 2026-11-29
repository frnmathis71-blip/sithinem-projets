<?php

use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $this->admin = User::factory()->create(['role' => 'admin']);
    $customer = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->lao = Product::create(['name' => 'Soupe pho', 'name_lo' => 'ເຝີ', 'price' => 1200]);
    $plain = Product::create(['name' => 'Nems au porc', 'price' => 600]);
    $this->order = app(OrderService::class)->place(
        $customer, app(SlotService::class)->forDate('2026-09-18')[0]['id'], '0612345678',
        (string) Str::uuid(), ['product:'.$this->lao->id => 2, 'product:'.$plain->id => 1]
    );
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('the order page offers a Lao ticket with the Lao names and the French name as fallback', function () {
    $this->actingAs($this->admin)->get(route('admin.orders.show', $this->order))
        ->assertOk()->assertSee(route('admin.orders.ticket-lao', [$this->order, 'print' => 1]), false);
    $this->actingAs($this->admin)->get(route('admin.orders.ticket-lao', $this->order))
        ->assertOk()->assertSee('data-lao-ticket', false)
        ->assertSee('<span class="dish-name">ເຝີ<span class="fr-name">Soupe pho</span></span>', false)
        ->assertSee('<span class="dish-name">Nems au porc</span>', false)
        ->assertSee('ຄົວ · CUISINE');
    // The normal ticket is unchanged.
    $this->get(route('admin.orders.ticket', $this->order))->assertOk()->assertDontSee('ເຝີ')->assertDontSee('data-lao-ticket', false);
});

test('the Lao ticket button can be switched off in the settings and is admin only', function () {
    $this->get(route('admin.orders.ticket-lao', $this->order))->assertRedirect(route('login'));
    $this->actingAs($this->admin)->patch(route('admin.settings'), ['default_amount_capacity' => '200', 'print_lead_minutes' => 30, 'lao_ticket_button' => '0'])->assertRedirect();
    expect(RestaurantSetting::query()->findOrFail(1)->lao_ticket_button)->toBeFalse();
    $this->get(route('admin.orders.show', $this->order))->assertOk()->assertDontSee('Ticket en laotien');
    $this->get(route('admin.orders.ticket-lao', $this->order))->assertNotFound();
});

test('the Lao name is saved with the dish and copied to its variants', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', ['product', null]), [
        'name' => 'Curry', 'name_lo' => 'ແກງ', 'available' => 1, 'has_variants' => 1,
        'variants' => [['label' => 'Poulet', 'price' => '12', 'available' => 1]],
    ])->assertSessionHasNoErrors();
    $curry = Product::query()->where('name', 'Curry')->whereNull('parent_id')->firstOrFail();
    expect($curry->name_lo)->toBe('ແກງ')->and($curry->variants()->first()->name_lo)->toBe('ແກງ');
});
