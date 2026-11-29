<?php

use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['services.phone_verification.enabled' => true]);
    $this->admin = User::factory()->create(['role' => 'admin', 'phone' => '+33699999999', 'phone_verified_at' => null]);
    $this->product = Product::create(['name' => 'Curry de poulet', 'price' => 1200]);
    $this->cart = ['product:'.$this->product->id => 2];
    $this->data = [
        'customer_name' => 'Client téléphone', 'phone' => '0612345678', 'source' => 'phone',
        'slot_id' => app(SlotService::class)->forDate('2026-09-18')[0]['id'],
        'idempotency_key' => (string) Str::uuid(), 'expected_total' => 2400,
        'customer_message' => 'Sans oignons',
    ];
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('only administrators can enter telephone and counter orders', function () {
    $this->get(route('admin.orders.create'))->assertRedirect(route('login'));
    $customer = User::factory()->create();
    $this->actingAs($customer)->get(route('admin.orders.create'))->assertForbidden();
    $this->withSession(['cart' => $this->cart])->post(route('admin.orders.store'), $this->data)->assertForbidden();
    expect(Order::count())->toBe(0);
});

test('staff checkout reuses the cart without SMS and records the customer and actor separately', function () {
    $this->actingAs($this->admin)->withSession(['cart' => $this->cart])
        ->get(route('admin.orders.create', ['date' => '2026-09-18']))
        ->assertOk()->assertSee('Nom du client')->assertSee('name="expected_total" value="2400"', false)
        ->assertDontSee('Vérifiez votre téléphone par SMS');
    $this->post(route('admin.orders.store'), $this->data)->assertSessionHasNoErrors()->assertRedirect();
    $order = Order::sole();
    expect($order->customer_name)->toBe('Client téléphone')
        ->and($order->source)->toBe('phone')->and($order->phone)->toBe('+33612345678')
        ->and($order->user_id)->toBe($this->admin->id)->and($order->total)->toBe(2400)
        ->and($order->items()->sole()->quantity)->toBe(2)
        ->and($order->customer_message)->toBe('Sans oignons')
        ->and($this->admin->fresh()->phone)->toBe('+33699999999')
        ->and(DB::table('order_status_histories')->value('user_id'))->toBe($this->admin->id);
    $this->post(route('admin.orders.store'), $this->data)->assertSessionHasNoErrors();
    expect(Order::count())->toBe(1);
    $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('Téléphone');
    foreach (['preparing', 'ready', 'completed'] as $status) {
        $this->patch(route('admin.orders.status', $order), ['status' => $status])->assertRedirect();
    }
    expect($order->fresh()->status)->toBe('completed');
});

test('staff orders cannot bypass changed prices or closed capacity', function () {
    $this->actingAs($this->admin)->withSession(['cart' => $this->cart]);
    $this->post(route('admin.orders.store'), [...$this->data, 'expected_total' => 1])->assertSessionHasErrors('cart');
    TimeSlot::findOrFail($this->data['slot_id'])->update(['amount_capacity_override' => 0]);
    $this->post(route('admin.orders.store'), $this->data)->assertSessionHasErrors('slot_id');
    expect(Order::count())->toBe(0);
});

test('counter orders are supported and ordinary online checkout still requires SMS verification', function () {
    $this->actingAs($this->admin)->withSession(['cart' => $this->cart])
        ->post(route('admin.orders.store'), [...$this->data, 'source' => 'counter'])->assertSessionHasNoErrors();
    expect(Order::sole()->source)->toBe('counter');
    expect(fn () => app(OrderService::class)->place($this->admin, $this->data['slot_id'], '0612345678', (string) Str::uuid(), $this->cart))
        ->toThrow(ValidationException::class);
});

test('the board offers a quick telephone order with only the name and the slot, paid on site', function () {
    $offer = Offer::create(['name' => 'Offre duo', 'price' => 1500, 'starts_at' => now()->subDay()]);
    $hidden = Product::create(['name' => 'Plat retiré', 'price' => 900, 'available' => false]);
    $this->actingAs($this->admin)->get(route('admin.orders'))->assertOk()->assertSee(route('admin.orders.phone'), false);
    $this->get(route('admin.orders.phone', ['date' => '2026-09-18']))->assertOk()
        ->assertSee('Curry de poulet')->assertSee('Nom du client')->assertSee('Paiement sur place lors du retrait.')
        ->assertDontSee('Plat retiré')->assertDontSee('name="phone"', false)->assertDontSee('name="payment_method"', false);

    $key = (string) Str::uuid();
    $data = ['customer_name' => ' M. Martin ', 'slot_id' => $this->data['slot_id'], 'idempotency_key' => $key,
        'items' => ['product:'.$this->product->id => 2, 'product:'.$hidden->id => 0, 'offer:'.$offer->id => 0]];
    $this->post(route('admin.orders.phone.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
    $order = Order::sole();
    expect($order->customer_name)->toBe('M. Martin')->and($order->source)->toBe('phone')->and($order->phone)->toBe('')
        ->and($order->payment_method)->toBe('onsite')->and($order->status)->toBe('preparing')
        ->and($order->user_id)->toBe($this->admin->id)->and($order->total)->toBe(2400)
        ->and($order->items()->sole()->quantity)->toBe(2);
    $this->post(route('admin.orders.phone.store'), $data)->assertSessionHasNoErrors();
    expect(Order::count())->toBe(1);
    $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('M. Martin')->assertDontSee('href="tel:"', false);
});

test('the quick telephone order needs a name, a slot and at least one available item', function () {
    $this->actingAs($this->admin);
    $base = ['customer_name' => 'Martin', 'slot_id' => $this->data['slot_id'], 'idempotency_key' => (string) Str::uuid()];
    $this->post(route('admin.orders.phone.store'), [...$base, 'items' => ['product:'.$this->product->id => 0]])->assertSessionHasErrors('items');
    $this->post(route('admin.orders.phone.store'), [...$base, 'customer_name' => '', 'items' => ['product:'.$this->product->id => 1]])->assertSessionHasErrors('customer_name');
    $this->post(route('admin.orders.phone.store'), [...$base, 'slot_id' => null, 'items' => ['product:'.$this->product->id => 1]])->assertSessionHasErrors('slot_id');
    $this->product->update(['available' => false]);
    $this->post(route('admin.orders.phone.store'), [...$base, 'items' => ['product:'.$this->product->id => 1]])->assertSessionHasErrors('cart');
    expect(Order::count())->toBe(0);
    $customer = User::factory()->create();
    $this->actingAs($customer)->get(route('admin.orders.phone'))->assertForbidden();
    $this->post(route('admin.orders.phone.store'), [...$base, 'items' => ['product:'.$this->product->id => 1]])->assertForbidden();
});

test('the telephone order shows each dish once, with its variants side by side in their order', function () {
    $ramen = Product::create(['name' => 'NOUILLES RAMEN', 'price' => 1200, 'has_variants' => true, 'position' => 1]);
    $chicken = Product::create(['name' => 'NOUILLES RAMEN', 'variant_label' => 'Poulet', 'price' => 1200, 'parent_id' => $ramen->id, 'position' => 0]);
    $beef = Product::create(['name' => 'NOUILLES RAMEN', 'variant_label' => 'Bœuf', 'price' => 1300, 'parent_id' => $ramen->id, 'position' => 1]);
    $other = Product::create(['name' => 'POULET FRIT DU CHEF', 'price' => 1200, 'position' => 2]);

    $html = $this->actingAs($this->admin)->get(route('admin.orders.phone', ['date' => '2026-09-18']))->assertOk()
        ->assertSeeInOrder(['NOUILLES RAMEN', 'Poulet', 'Bœuf', 'POULET FRIT DU CHEF'])
        ->assertSee('name="items[product:'.$beef->id.']"', false)->assertDontSee('name="items[product:'.$ramen->id.']"', false)
        ->getContent();
    expect(substr_count($html, '<p class="phone-order-group-name">NOUILLES RAMEN</p>'))->toBe(1);

    $this->post(route('admin.orders.phone.store'), ['customer_name' => 'Martin', 'slot_id' => $this->data['slot_id'], 'idempotency_key' => (string) Str::uuid(),
        'items' => ['product:'.$chicken->id => 1, 'product:'.$beef->id => 2, 'product:'.$other->id => 0]])->assertSessionHasNoErrors();
    expect(Order::sole()->total)->toBe(1200 + 2 * 1300);
});
