<?php

use App\Jobs\SendOrderPush;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\CatalogManagementService;
use App\Services\CatalogService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $this->client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->product = Product::query()->create(['name' => 'Nems', 'price' => 650, 'available' => true]);
    $this->slots = app(SlotService::class)->forDate('2026-09-18');
    $this->slot = TimeSlot::query()->findOrFail($this->slots[0]['id']);
    $this->cart = ['product:'.$this->product->id => 2];
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function restaurantPlace($test, ?string $key = null): Order
{
    return app(OrderService::class)->place($test->client, $test->slot->id, '06 12 34 56 78', $key ?? (string) Str::uuid(), $test->cart);
}

test('checkout saves the customer message and shows it safely on the board and live feed', function () {
    $message = "Allergie aux arachides.\nSans oignons <script>alert(1)</script>";
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])
        ->get(route('cart'))->assertOk()->assertSee('name="customer_message"', false);
    $this->post(route('orders.store'), ['slot_id' => $this->slot->id, 'phone' => '0612345678', 'idempotency_key' => (string) Str::uuid(), 'customer_message' => $message])
        ->assertSessionHasNoErrors()->assertRedirect();
    $order = Order::firstOrFail();
    expect($order->customer_message)->toBe($message);
    $this->get(route('orders.show', $order))->assertOk()->assertSee($message)->assertDontSee('<script>alert(1)</script>', false);
    $this->actingAs($this->admin)->get(route('admin.orders'))->assertOk()->assertSee($message)->assertDontSee('<script>alert(1)</script>', false);
    $html = $this->getJson(route('admin.feed'))->assertOk()->json('pending_html');
    expect($html)->toContain(e($message))->not->toContain('<script>alert(1)</script>');
    $this->get(route('admin.orders.show', $order))->assertOk()->assertSee($message);
});

test('checkout rejects oversized messages and preserves input and cart', function () {
    $message = str_repeat('a', 1001);
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])->from(route('cart'))
        ->post(route('orders.store'), ['slot_id' => $this->slot->id, 'phone' => '0612345678', 'idempotency_key' => (string) Str::uuid(), 'customer_message' => $message])
        ->assertSessionHasErrors('customer_message')->assertSessionHas('cart', $this->cart)->assertSessionHas('_old_input.customer_message', $message);
    expect(Order::count())->toBe(0);
});

test('customer message is optional and duplicate submissions preserve the original message', function () {
    expect(restaurantPlace($this)->customer_message)->toBeNull();
    $key = (string) Str::uuid();
    $service = app(OrderService::class);
    $order = $service->place($this->client, $this->slot->id, '0612345678', $key, $this->cart, customerMessage: 'Sans oignons');
    $duplicate = $service->place($this->client, $this->slot->id, '0612345678', $key, $this->cart, customerMessage: 'Autre message');
    expect($duplicate->id)->toBe($order->id)->and($duplicate->customer_message)->toBe('Sans oignons');
});

test('service board defaults to today and completed orders move to history', function () {
    $order = restaurantPlace($this);
    $tomorrow = app(SlotService::class)->forDate('2026-09-19')[0]['id'];
    $future = app(OrderService::class)->place($this->client, $tomorrow, '0612345678', (string) Str::uuid(), $this->cart);
    $this->actingAs($this->admin)->get('/admin')->assertOk()->assertSee('data-order="'.$order->id.'"', false)->assertDontSee('data-order="'.$future->id.'"', false)->assertSee('Se déconnecter');
    $this->get(route('admin.orders.show', $order))->assertSee('Accepter la commande')->assertDontSee('Terminer · retirée')->assertSee('Nems');
    foreach (['preparing', 'ready', 'completed'] as $status) {
        $this->patch(route('admin.orders.status', $order), ['status' => $status])->assertSessionHasNoErrors();
    }
    $this->get('/admin')->assertDontSee('data-order="'.$order->id.'"', false);
    $this->get(route('admin.orders', ['view' => 'history']))->assertSee('data-order="'.$order->id.'"', false);
    $this->getJson(route('admin.feed'))->assertJsonPath('preparing', 0)->assertJsonPath('date', '2026-09-18');
    expect($order->fresh()->status)->toBe('completed');
});

test('admin has one card page and can log out', function () {
    $this->actingAs($this->admin)->get('/admin/carte')->assertOk()->assertSee('Modifier les catégories')->assertSee('Créer une offre');
    $this->get('/admin/catalogue/product')->assertRedirect(route('admin.card'));
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});

test('variants are saved with their category and only concrete available choices can be ordered', function () {
    $category = Category::create(['name' => 'Plats', 'position' => 1]);
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'product'), ['name' => 'Bo bun', 'available' => 1, 'category_id' => $category->id, 'has_variants' => 1, 'variants' => [
        ['label' => 'Petit', 'price' => '8,50', 'available' => 1], ['label' => 'Grand', 'price' => '12', 'available' => 0],
    ]])->assertSessionHasNoErrors();
    $parent = Product::where('name', 'Bo bun')->whereNull('parent_id')->firstOrFail();
    $child = $parent->variants()->firstOrFail();
    expect($parent->variants)->toHaveCount(2)->and($child->price)->toBe(850)->and($child->category_id)->toBe($category->id);
    $catalog = app(CatalogService::class);
    expect($catalog->available($parent))->toBeFalse()->and($catalog->available($child))->toBeTrue()->and($catalog->available($parent->variants->last()))->toBeFalse();
    $this->get('/menu')->assertSee('data-variant-dialog', false)->assertDontSee('<select name="id"', false)->assertSee('Petit');
    $this->cart = ['product:'.$child->id => 1];
    $order = restaurantPlace($this);
    $parent->update(['available' => false]);
    expect($catalog->available($child->fresh()))->toBeFalse();
    expect($order->items->first()->name)->toBe('Bo bun — Petit')->and($order->total)->toBe(850);
});

test('variant ownership is checked atomically and removed choices are archived', function () {
    $service = app(CatalogManagementService::class);
    $data = ['name' => 'Tailles', 'available' => true, 'has_variants' => true, 'variants' => [['label' => 'Petit', 'price' => 500, 'available' => true], ['label' => 'Grand', 'price' => 800, 'available' => true]]];
    $parent = $service->save('product', null, $data);
    $children = $parent->variants;
    $invalid = $data;
    $invalid['name'] = 'Ne pas enregistrer';
    $invalid['variants'][0]['id'] = $this->product->id;
    expect(fn () => $service->save('product', $parent->id, $invalid))->toThrow(ValidationException::class);
    expect($parent->fresh()->name)->toBe('Tailles');
    $data['variants'] = [['id' => $children[0]->id, 'label' => 'Petit', 'price' => 600, 'available' => true]];
    $service->save('product', $parent->id, $data);
    expect($children[1]->fresh()->trashed())->toBeTrue()->and($children[0]->fresh()->price)->toBe(600);
});

test('offer can create an exclusive product with no end date', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'offer'), ['name' => 'Offre spéciale', 'price' => '10', 'available' => 1, 'starts_at' => '2026-09-18T16:00', 'no_end_date' => 1, 'create_offer_product' => 1, 'offer_product' => ['name' => 'Dessert exclusif', 'price' => '4,50', 'quantity' => 2]])->assertSessionHasNoErrors();
    $offer = Offer::firstOrFail();
    $product = Product::where('name', 'Dessert exclusif')->firstOrFail();
    expect($offer->ends_at)->toBeNull()->and($product->offer_only)->toBeTrue();
    $catalog = app(CatalogService::class);
    expect($catalog->available($offer, CarbonImmutable::parse('2027-01-01')))->toBeTrue()->and($catalog->available($product))->toBeFalse();
    $this->get('/menu')->assertDontSee('Ajouter Dessert exclusif au panier');
    $this->get('/offres')->assertOk()->assertSee('Dessert exclusif');
    $this->post(route('cart.update'), ['type' => 'product', 'id' => $product->id, 'quantity' => 1])->assertSessionHasErrors('cart');
    expect(fn () => $catalog->quote(['product:'.$product->id => 1]))->toThrow(ValidationException::class);
    $this->post(route('admin.catalog.save', 'menu'), ['name' => 'Menu interdit', 'price' => '12', 'available' => 1, 'composition' => [$product->id => 1]])->assertRedirect(route('admin.menu-rules'));
    expect(Menu::count())->toBe(0);
});

test('ordinary offers do not require exclusive product fields and dated offers still require an end', function () {
    $data = ['name' => 'Offre classique', 'price' => '10', 'available' => 1, 'starts_at' => '2026-09-18T16:00', 'no_end_date' => 1, 'create_offer_product' => 0, 'composition' => [$this->product->id => 1]];
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'offer'), $data)->assertSessionHasNoErrors();
    $data['no_end_date'] = 0;
    $this->post(route('admin.catalog.save', 'offer'), $data)->assertSessionHasErrors('ends_at');
    $data['ends_at'] = '2026-09-20T23:00';
    $this->post(route('admin.catalog.save', 'offer'), $data)->assertSessionHasNoErrors();
});

test('booking date list follows weekly hours and exceptions and rejects closed days', function () {
    $slots = app(SlotService::class);
    $dates = $slots->bookingDates(RestaurantSetting::find(1));
    foreach ($dates as $day) {
        expect(CarbonImmutable::parse($day['date'])->isoWeekday())->toBeIn([5, 6]);
    }
    $this->withSession(['cart' => $this->cart])->get('/panier')->assertOk()->assertSee('Vendredi 18 septembre')->assertDontSee('date=2026-09-20', false);
    $this->get('/panier?date=2026-09-20')->assertRedirect(route('cart'))->assertSessionHasErrors('date');
    $this->actingAs($this->admin)->post(route('admin.exceptions'), ['date' => '2026-09-20', 'is_open' => 1, 'starts_at' => '18:00', 'ends_at' => '23:00'])->assertSessionHasNoErrors();
    $this->post(route('admin.exceptions'), ['date' => '2026-09-18', 'is_open' => 0, 'starts_at' => '18:00', 'ends_at' => '23:00'])->assertSessionHasNoErrors();
    $dates = array_column($slots->bookingDates(RestaurantSetting::find(1)), 'date');
    expect($dates)->toContain('2026-09-20')->not->toContain('2026-09-18');
    $this->getJson(route('slots', ['date' => '2026-09-18']))->assertJsonPath('slots', []);
});

test('no open dates never falls back to a closed selectable date', function () {
    DB::table('opening_hours')->update(['is_open' => false]);
    expect(app(SlotService::class)->bookingDates(RestaurantSetting::find(1)))->toBe([]);
    $this->withSession(['cart' => $this->cart])->get('/panier')->assertOk()->assertSee('Aucune date ouverte')->assertDontSee('name="slot_id"', false);
});

test('default opening creates fifteen twenty minute slots ending at closing', function () {
    expect($this->slots)->toHaveCount(15);
    expect($this->slots[0]['start'])->toBe('18:00');
    expect($this->slots[14]['start'])->toBe('22:40');
    expect($this->slots[14]['end'])->toBe('23:00');
    expect(app(SlotService::class)->forDate('2026-09-20'))->toBe([]);
});

test('exact thirty minute cutoff uses seconds and Paris timezone', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:30:00', 'UTC'));
    expect(app(SlotService::class)->describe($this->slot, RestaurantSetting::find(1))['selectable'])->toBeTrue();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:30:01', 'UTC'));
    expect(app(SlotService::class)->describe($this->slot, RestaurantSetting::find(1))['selectable'])->toBeFalse();
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
});

test('last place is consumed once and complete slot cannot be booked', function () {
    $this->slot->update(['amount_capacity_override' => 1300]);
    restaurantPlace($this);
    $description = app(SlotService::class)->describe($this->slot, RestaurantSetting::find(1));
    expect($description['count'])->toBe(1)->and($description['remaining'])->toBe(0)->and($description['status'])->toBe('Complet');
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(1);
});

test('lowering capacity preserves eight existing orders and blocks the ninth', function () {
    foreach (range(1, 8) as $i) {
        restaurantPlace($this);
    }
    $this->actingAs($this->admin)->patch(route('admin.slots.update', $this->slot), ['amount_capacity_override' => 5, 'manually_closed' => 0])->assertSessionHasNoErrors();
    expect(Order::where('status', 'received')->count())->toBe(8);
    $description = app(SlotService::class)->describe($this->slot->fresh(), RestaurantSetting::find(1));
    expect($description['remaining'])->toBe(0)->and($description['count'])->toBe(8);
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
});

test('default capacity follows settings but specific overrides are preserved', function () {
    $this->slot->update(['amount_capacity_override' => 800]);
    $this->actingAs($this->admin)->patch(route('admin.settings'), ['default_amount_capacity' => 3])->assertSessionHasNoErrors();
    $slots = app(SlotService::class)->forDate('2026-09-18');
    expect($slots[0]['capacity'])->toBe(800)->and($slots[1]['capacity'])->toBe(300);
    $this->actingAs($this->admin)->patch(route('admin.slots.update', $this->slot), ['amount_capacity_override' => null, 'manually_closed' => 0]);
    expect(app(SlotService::class)->describe($this->slot->fresh(), RestaurantSetting::find(1))['capacity'])->toBe(300);
});

test('manual closure and reopening are enforced on the server', function () {
    $this->slot->update(['manually_closed' => true]);
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    $this->slot->update(['manually_closed' => false]);
    expect(restaurantPlace($this))->toBeInstanceOf(Order::class);
});

test('closing the service closes every slot left today, keeps the orders, and can be undone', function () {
    $order = restaurantPlace($this);
    $this->actingAs($this->admin)->get(route('admin.slots', ['date' => '2026-09-18']))->assertOk()->assertSee('Fermer le service');

    $this->from(route('admin.slots', ['date' => '2026-09-18']))->patch(route('admin.slots.service'), ['date' => '2026-09-18', 'closed' => 1])
        ->assertRedirect(route('admin.slots', ['date' => '2026-09-18']))->assertSessionHasNoErrors()->assertSessionHas('success');
    expect(TimeSlot::query()->whereDate('date', '2026-09-18')->where('manually_closed', false)->count())->toBe(0)
        ->and($order->fresh()->status)->toBe('received');
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    $this->get(route('admin.slots', ['date' => '2026-09-18']))->assertSee('Rouvrir le service')->assertDontSee('>Fermer le service<', false);

    $this->patch(route('admin.slots.service'), ['date' => '2026-09-18', 'closed' => 0])->assertSessionHasNoErrors();
    expect(TimeSlot::query()->whereDate('date', '2026-09-18')->where('manually_closed', true)->count())->toBe(0)
        ->and(restaurantPlace($this))->toBeInstanceOf(Order::class);
});

test('closing the service during the evening leaves the slots already over untouched', function () {
    $first = TimeSlot::query()->whereDate('date', '2026-09-18')->orderBy('starts_at')->firstOrFail();
    $end = CarbonImmutable::parse('2026-09-18 '.$first->ends_at, 'Europe/Paris');
    CarbonImmutable::setTestNow($end->addMinute()->utc());

    $this->actingAs($this->admin)->patch(route('admin.slots.service'), ['date' => '2026-09-18', 'closed' => 1])->assertSessionHasNoErrors();
    expect($first->fresh()->manually_closed)->toBeFalse()
        ->and(TimeSlot::query()->whereDate('date', '2026-09-18')->whereKeyNot($first->id)->where('manually_closed', false)->count())->toBe(0);
});

test('a service already over cannot be closed, and only administrators can close one', function () {
    $this->actingAs($this->admin)->patch(route('admin.slots.service'), ['date' => '2026-09-17', 'closed' => 1])
        ->assertSessionHasErrors(['date' => 'Le service de cette journée est déjà terminé : aucun créneau à modifier.']);
    $this->get(route('admin.slots', ['date' => '2026-09-17']))->assertOk()->assertDontSee('Fermer le service');

    $this->actingAs($this->client)->patch(route('admin.slots.service'), ['date' => '2026-09-18', 'closed' => 1])->assertForbidden();
    expect(TimeSlot::query()->where('manually_closed', true)->count())->toBe(0);
});

test('exceptional closure preserves orders and prevents bookings', function () {
    restaurantPlace($this);
    $this->actingAs($this->admin)->post(route('admin.exceptions'), ['date' => '2026-09-18', 'is_open' => 0, 'starts_at' => '18:00', 'ends_at' => '23:00', 'reason' => 'Fermeture'])->assertSessionHasNoErrors();
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(1);
    $this->get(route('admin.slots', ['date' => '2026-09-18']))->assertOk()->assertSee('Des commandes existent sur ce créneau fermé');
});

test('exceptional opening supersedes a closed weekday', function () {
    $this->actingAs($this->admin)->post(route('admin.exceptions'), ['date' => '2026-09-20', 'is_open' => 1, 'starts_at' => '12:00', 'ends_at' => '13:00'])->assertSessionHasNoErrors();
    expect(app(SlotService::class)->forDate('2026-09-20'))->toHaveCount(3);
});

test('changed hours reject an old slot even when its row still exists', function () {
    DB::table('opening_hours')->where('weekday', 5)->update(['starts_at' => '18:10']);
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    expect(app(SlotService::class)->forDate('2026-09-18')[0]['selectable'])->toBeFalse();
});

test('idempotency returns the same order even after the slot becomes full', function () {
    $this->slot->update(['amount_capacity_override' => 1300]);
    $key = (string) Str::uuid();
    $first = restaurantPlace($this, $key);
    $second = app(OrderService::class)->place($this->client, $this->slot->id, '0612345678', $key, []);
    expect($second->id)->toBe($first->id)->and(Order::count())->toBe(1)->and(DB::table('notification_outbox')->count())->toBe(1);
});

test('failed item validation rolls back the whole reservation', function () {
    $this->product->update(['available' => false]);
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(0)->and(DB::table('notification_outbox')->count())->toBe(0);
    expect(app(SlotService::class)->describe($this->slot, RestaurantSetting::find(1))['count'])->toBe(0);
});

test('cancellation releases capacity and reactivation cannot overbook', function () {
    $this->slot->update(['amount_capacity_override' => 1300]);
    $order = restaurantPlace($this);
    app(OrderService::class)->changeStatus($order, $this->admin, 'cancelled');
    restaurantPlace($this);
    expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, 'preparing'))->toThrow(ValidationException::class);
    expect($order->fresh()->status)->toBe('cancelled');
});

test('collected orders continue consuming capacity and all transitions are recorded', function () {
    $order = restaurantPlace($this);
    foreach (['preparing', 'ready', 'completed'] as $status) {
        app(OrderService::class)->changeStatus($order, $this->admin, $status);
    }
    expect(app(SlotService::class)->describe($this->slot, RestaurantSetting::find(1))['count'])->toBe(1);
    expect(DB::table('order_status_histories')->count())->toBe(4);
    expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, 'preparing'))->toThrow(ValidationException::class);
});

test('prices and order composition are frozen server side', function () {
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])->post(route('orders.store'), ['slot_id' => $this->slot->id, 'phone' => '0612345678', 'idempotency_key' => (string) Str::uuid(), 'total' => 1, 'unit_price' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $order = Order::first();
    $this->product->update(['price' => 9999, 'name' => 'Nouveau nom']);
    expect($order->total)->toBe(1300)->and($order->items->first()->unit_price)->toBe(650)->and($order->items->first()->name)->toBe('Nems');
});

test('menus require available components and snapshot their quantities', function () {
    $menu = Menu::create(['name' => 'Menu', 'price' => 1000, 'available' => true]);
    DB::table('menu_items')->insert(['menu_id' => $menu->id, 'product_id' => $this->product->id, 'quantity' => 3]);
    $this->cart = ['menu:'.$menu->id => 2];
    $order = restaurantPlace($this);
    expect($order->items->first()->composition)->toBe([['name' => 'Nems', 'quantity' => 3, 'product_id' => $this->product->id]]);
    $this->product->delete();
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
});

test('offers must be valid both now and at pickup', function () {
    $offer = Offer::create(['name' => 'Offre', 'price' => 500, 'available' => true, 'starts_at' => now()->subHour(), 'ends_at' => now()->addMinutes(10)]);
    DB::table('offer_items')->insert(['offer_id' => $offer->id, 'product_id' => $this->product->id, 'quantity' => 1]);
    $this->cart = ['offer:'.$offer->id => 1];
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    $offer->update(['ends_at' => now()->addDay()]);
    expect(restaurantPlace($this)->total)->toBe(500);
});

test('admin routes reject clients and unauthenticated users', function () {
    $this->get('/admin')->assertRedirect('/login');
    $this->actingAs($this->client)->get('/admin')->assertForbidden();
    $this->patch(route('admin.slots.update', $this->slot), ['amount_capacity_override' => 999, 'manually_closed' => 0])->assertForbidden();
    $this->post(route('admin.catalog.save', 'product'), ['name' => 'Pirate'])->assertForbidden();
});

test('after login administrators reach their dashboard and clients resume their cart', function () {
    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect('/admin');
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])->get('/dashboard')->assertRedirect('/commande');
});

test('clients cannot read another customers order or elevate their role', function () {
    $order = restaurantPlace($this);
    $other = User::factory()->create();
    $this->actingAs($other)->get(route('orders.show', $order))->assertNotFound();
    $this->patch(route('account.update'), ['name' => 'Client', 'phone' => '0612345678', 'role' => 'admin'])->assertSessionHasNoErrors();
    expect($other->fresh()->role)->toBe('client');
});

test('phone is mandatory and a failed checkout keeps the cart', function () {
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])->post(route('orders.store'), ['slot_id' => $this->slot->id, 'phone' => '', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('phone')->assertSessionHas('cart', $this->cart);
    expect(Order::count())->toBe(0);
});

test('all restaurant screens render with data and empty states', function () {
    foreach (['/', '/menu', '/offres', '/panier'] as $url) {
        $this->get($url)->assertOk();
    }
    $order = restaurantPlace($this);
    $this->actingAs($this->client)->withSession(['cart' => $this->cart]);
    foreach (['/panier?date=2026-09-18', '/mes-commandes', '/mon-compte', '/mes-commandes/'.$order->id] as $url) {
        $this->get($url)->assertOk();
    }
    $this->actingAs($this->admin);
    $this->get('/admin/catalogue/menu/nouveau')->assertRedirect(route('admin.menu-rules'));
    foreach (['/admin', '/admin/commandes', '/admin/commandes/'.$order->id, '/admin/statistiques', '/admin/creneaux?date=2026-09-18', '/admin/calendrier', '/admin/carte', '/admin/menus-personnalisables', '/admin/catalogue/offer/nouveau', '/admin/catalogue/product/'.$this->product->id] as $url) {
        $this->get($url)->assertOk();
    }
});

test('admin creates edits and archives products with integer cents', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'product'), ['name' => 'Dessert', 'price' => '4,05', 'available' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $product = Product::where('name', 'Dessert')->firstOrFail();
    expect($product->price)->toBe(405);
    $this->delete(route('admin.catalog.archive', ['product', $product->id]))->assertRedirect();
    expect($product->fresh()->trashed())->toBeTrue();
});

test('invalid capacities and reversed hours are rejected', function () {
    $this->actingAs($this->admin)->patch(route('admin.settings'), ['default_amount_capacity' => -1])->assertSessionHasErrors('default_amount_capacity');
    $this->post(route('admin.hours'), ['weekday' => 5, 'is_open' => 1, 'starts_at' => '23:00', 'ends_at' => '18:00'])->assertSessionHasErrors('ends_at');
});

test('push failure never rolls back a saved order', function () {
    $order = restaurantPlace($this);
    config(['restaurant.vapid.private_key' => null]);
    (new SendOrderPush(DB::table('notification_outbox')->value('id')))->handle();
    expect($order->fresh())->not->toBeNull();
    expect(DB::table('notification_outbox')->value('attempts'))->toBe(1);
    expect(DB::table('notification_outbox')->value('retry_at'))->not->toBeNull();
});

test('push endpoints cannot point at an arbitrary server', function () {
    $this->actingAs($this->admin)->postJson(route('admin.push.store'), ['endpoint' => 'https://127.0.0.1/private', 'keys' => ['p256dh' => str_repeat('A', 87), 'auth' => str_repeat('B', 22)]])->assertUnprocessable();
    expect(DB::table('push_subscriptions')->count())->toBe(0);
});

test('web push encrypts and signs the payload and records successful delivery without network', function () {
    // The real Web Push implementation runs against an in-memory HTTP transport.
    $keys = VAPID::createVapidKeys();
    $device = VAPID::createVapidKeys();
    config(['restaurant.vapid.private_key' => $keys['privateKey'], 'restaurant.vapid.public_key' => $keys['publicKey'], 'restaurant.vapid.subject' => 'https://restaurant.example']);
    $endpoint = 'https://fcm.googleapis.com/fcm/send/test-device';
    DB::table('push_subscriptions')->insert(['user_id' => $this->admin->id, 'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint), 'public_key' => $device['publicKey'], 'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]);
    restaurantPlace($this);
    $history = [];
    $handler = HandlerStack::create(new MockHandler([new Response(201)]));
    $handler->push(Middleware::history($history));
    $transport = new WebPush(['VAPID' => ['subject' => 'https://restaurant.example', 'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']]], [], new Client(['handler' => $handler]));
    $job = new class(DB::table('notification_outbox')->value('id'), $transport) extends SendOrderPush
    {
        public function __construct(int $id, private WebPush $transport)
        {
            parent::__construct($id);
        }

        protected function makeWebPush(): WebPush
        {
            return $this->transport;
        }
    };
    $job->handle();
    expect(DB::table('notification_outbox')->value('sent_at'))->not->toBeNull();
    expect($history)->toHaveCount(1);
    expect($history[0]['request']->getHeaderLine('Content-Encoding'))->toBe('aes128gcm');
    expect($history[0]['request']->getHeaderLine('Authorization'))->toContain('vapid');
    expect((string) $history[0]['request']->getBody())->not->toContain('Nouvelle commande');
    $job->handle();
    expect($history)->toHaveCount(1);
});

test('orders move one step at a time, never back to received, and the website has no cash-in button', function () {
    $order = restaurantPlace($this);
    $this->actingAs($this->admin)->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('encaissement')
        ->assertSee('Modifier la commande')->assertDontSee('<details class="panel order-edit" open', false);
    foreach (['ready', 'completed'] as $skipped) {
        expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, $skipped))->toThrow(ValidationException::class);
    }
    app(OrderService::class)->changeStatus($order, $this->admin, 'preparing');
    expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, 'received'))->toThrow(ValidationException::class);
    expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, 'completed'))->toThrow(ValidationException::class);
    $this->get(route('admin.orders.show', $order))->assertSee('Marquer comme prête')->assertDontSee('Terminer · retirée');
    app(OrderService::class)->changeStatus($order, $this->admin, 'ready');
    $this->get(route('admin.orders.show', $order))->assertSee('Terminer · retirée');
    app(OrderService::class)->changeStatus($order, $this->admin, 'cancelled');
    // A cancelled order stays cancelled.
    expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, 'preparing'))->toThrow(ValidationException::class);
    expect($order->fresh()->status)->toBe('cancelled');
});

test('amount capacity admits many small orders but rejects a large order before the ceiling is reached', function () {
    $this->slot->update(['amount_capacity_override' => 20000]);
    $this->product->update(['price' => 500]);
    $this->cart = ['product:'.$this->product->id => 1];
    foreach (range(1, 20) as $i) {
        restaurantPlace($this);
    }
    $description = app(SlotService::class)->describe($this->slot, RestaurantSetting::findOrFail(1), 10001);
    expect($description['used'])->toBe(10000)->and($description['remaining'])->toBe(10000)->and($description['selectable'])->toBeFalse();
    $this->product->update(['price' => 10001]);
    expect(fn () => restaurantPlace($this))->toThrow(ValidationException::class);
    $this->product->update(['price' => 10000]);
    restaurantPlace($this);
    expect(Order::count())->toBe(21);
    expect(app(SlotService::class)->describe($this->slot, RestaurantSetting::findOrFail(1))['remaining'])->toBe(0);
});

test('cart and live availability consider its actual amount', function () {
    $this->slot->update(['amount_capacity_override' => 1299]);
    $this->actingAs($this->client)->withSession(['cart' => $this->cart]);
    // A slot that cannot take the cart is not offered at all; the others still are.
    $this->get(route('cart', ['date' => '2026-09-18']))->assertOk()->assertDontSee('Capacité insuffisante pour votre panier')
        ->assertDontSee('data-slot="'.$this->slot->id.'"', false)->assertSee('data-slot="'.$this->slots[1]['id'].'"', false);
    $response = $this->getJson(route('slots', ['date' => '2026-09-18', 'total' => 1]))->assertOk();
    expect($response->json('slots.0.selectable'))->toBeFalse();
    $this->post(route('orders.store'), ['slot_id' => $this->slot->id, 'phone' => '0612345678', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('slot_id');
    expect(Order::count())->toBe(0);
});

test('capacity settings convert euros exactly and reject sub-cent precision', function () {
    $this->actingAs($this->admin)->patch(route('admin.settings'), ['default_amount_capacity' => '123.45'])->assertSessionHasNoErrors();
    expect(RestaurantSetting::findOrFail(1)->default_amount_capacity)->toBe(12345);
    $this->patch(route('admin.slots.update', $this->slot), ['amount_capacity_override' => '12.34', 'manually_closed' => 0])->assertSessionHasNoErrors();
    expect($this->slot->fresh()->amount_capacity_override)->toBe(1234);
    $this->patch(route('admin.settings'), ['default_amount_capacity' => '12.345'])->assertSessionHasErrors('default_amount_capacity');
    $this->get(route('admin.slots', ['date' => '2026-09-18']))->assertOk()->assertSee('Montant maximal par créneau')->assertSee('12,34');
});

test('customers can order and edit their phone without SMS when verification is disabled', function () {
    config(['services.phone_verification.enabled' => false]);
    Http::preventStrayRequests();
    $this->client->forceFill(['phone' => null, 'phone_verified_at' => null])->save();
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()->assertSee('Téléphone pour le retrait')->assertSee('Confirmer ma commande')->assertDontSee('Vérifier mon téléphone');
    $this->post(route('orders.store'), ['slot_id' => $this->slot->id, 'phone' => '0612345678', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
    expect(Order::count())->toBe(1)->and($this->client->fresh()->phone)->toBe('+33612345678')->and($this->client->fresh()->phone_verified_at)->toBeNull();
    $this->patch(route('account.update'), ['name' => 'Client', 'phone' => '0677777777'])->assertSessionHasNoErrors();
    expect($this->client->fresh()->phone)->toBe('+33677777777');
    $this->get(route('phone.show'))->assertNotFound();
    $this->post(route('phone.send'), ['phone' => '0612345678'])->assertNotFound();
    $this->post(route('phone.check'), ['code' => '123456'])->assertNotFound();
    Http::assertNothingSent();
});

test('the cart shows only bookable slots and says when none is left that day', function () {
    TimeSlot::query()->whereDate('date', '2026-09-18')->update(['manually_closed' => true]);
    $this->actingAs($this->client)->withSession(['cart' => $this->cart])
        ->get(route('cart', ['date' => '2026-09-18']))->assertOk()->assertDontSee('class="slot-option', false)
        ->assertSee('Plus aucun créneau disponible à cette date. Choisissez un autre jour.');
});

test('orders are numbered from 1 each pickup day and keep their number when rescheduled', function () {
    $first = restaurantPlace($this);
    $second = restaurantPlace($this);
    $tomorrow = app(SlotService::class)->forDate('2026-09-19')[0]['id'];
    $nextDay = app(OrderService::class)->place($this->client, $tomorrow, '0612345678', (string) Str::uuid(), $this->cart);
    expect($first->number)->toBe('1-180926')->and($second->number)->toBe('2-180926')->and($nextDay->number)->toBe('1-190926');

    app(OrderService::class)->reschedule($first, $this->admin, $tomorrow);
    expect($first->fresh()->number)->toBe('1-180926');
    $later = app(OrderService::class)->place($this->client, $tomorrow, '0612345678', (string) Str::uuid(), $this->cart);
    expect($later->number)->toBe('2-190926');
});

test('the admin quick search finds orders by daily number, day, name and phone', function () {
    $first = restaurantPlace($this);
    $tomorrow = app(SlotService::class)->forDate('2026-09-19')[0]['id'];
    $nextDay = app(OrderService::class)->place($this->client, $tomorrow, '0612345678', (string) Str::uuid(), $this->cart);
    $found = fn (string $term) => collect($this->actingAs($this->admin)->getJson(route('admin.search', ['q' => $term]))->assertOk()->json('results'))->pluck('number')->all();

    expect($found('1'))->toBe(['1-190926', '1-180926'])
        ->and($found('N°1'))->toBe(['1-190926', '1-180926'])
        ->and($found('1-180926'))->toBe(['1-180926'])
        ->and($found('190926'))->toBe(['1-190926'])
        ->and($found(mb_strtolower(explode(' ', $first->customer_name)[0])))->toContain('1-180926')
        ->and($found('06 12 34'))->toContain('1-190926')
        ->and($found('#'.$nextDay->id))->toBe(['1-190926'])
        ->and($found('inconnu'))->toBe([]);
    $this->get(route('admin.search', ['q' => '1-180926']))->assertOk()->assertSee('N°1')->assertSee('1-180926');
    $this->actingAs($this->client)->getJson(route('admin.search', ['q' => '1']))->assertForbidden();
});

test('a slot nearly full is offered as « Bientôt complet »', function () {
    // 4 orders of 13 € on 65 €: 13 € left (20 %), just enough for the cart.
    $this->slot->update(['amount_capacity_override' => 6500]);
    foreach (range(1, 4) as $order) {
        restaurantPlace($this);
    }
    $this->actingAs($this->client)->withSession(['cart' => $this->cart]);
    $html = $this->get(route('cart', ['date' => '2026-09-18']))->assertOk()->getContent();
    expect($html)->toMatch('/class="slot-option almost-full" data-slot="'.$this->slot->id.'"/')
        ->and(substr_count($html, 'Bientôt complet'))->toBe(1);
});

test('a customer can put a past order back in the cart, at today’s prices, without what is no longer sold', function () {
    $other = Product::query()->create(['name' => 'Bobun', 'price' => 900, 'available' => true]);
    $order = app(OrderService::class)->place($this->client, $this->slot->id, '0612345678', (string) Str::uuid(), [...$this->cart, 'product:'.$other->id => 1]);
    $order->update(['status' => 'completed']);
    $other->update(['available' => false]);
    $this->product->update(['price' => 700]);

    $this->actingAs($this->client)->get(route('orders.index'))->assertSee(route('orders.reorder', $order))->assertSee('Recommander');
    $this->withSession(['cart' => ['product:'.$this->product->id => 1]])->post(route('orders.reorder', $order))
        ->assertRedirect(route('cart'))->assertSessionHas('success', fn (string $message) => str_contains($message, 'Plus disponible : Bobun'));
    expect(session('cart'))->toBe(['product:'.$this->product->id => 3]);

    $this->actingAs(User::factory()->create())->post(route('orders.reorder', $order))->assertNotFound();
});

test('adding from the menu card answers with the side panel instead of a new page', function () {
    $other = Product::query()->create(['name' => 'Bobun', 'price' => 900, 'available' => true]);
    $this->withSession(['cart' => $this->cart]);
    $response = $this->postJson(route('cart.update'), ['type' => 'product', 'id' => $other->id, 'quantity' => 1, 'mode' => 'add'])->assertOk();
    expect($response->json('count'))->toBe(3)->and($response->json('added'))->toBe('Bobun')
        ->and($response->json('html'))->toContain('Ajouté à votre panier')->toContain('Bobun')->toContain('22,00 €')->toContain('class="just-added"');
    expect(session('cart'))->toBe([...$this->cart, 'product:'.$other->id => 1]);

    $other->update(['available' => false]);
    $this->postJson(route('cart.update'), ['type' => 'product', 'id' => $other->id, 'quantity' => 1, 'mode' => 'add'])->assertStatus(422)->assertJson(['message' => 'Cet article n’est plus disponible.']);
    $this->get(route('menu'))->assertSee('data-cart-drawer', false);
});

test('allergens are filled in on the dish, shown on the menu card and used by its filters', function () {
    $this->product->update(['allergens' => ['soy', 'gluten']]);
    $unknown = Product::query()->create(['name' => 'Bobun', 'price' => 900, 'available' => true]);
    $html = $this->get(route('menu'))->assertOk()->getContent();
    expect($html)->toContain('data-catalog-filters')->toContain('Sans gluten')->toContain('Sans soja')->not->toContain('Sans lait')
        ->toContain('data-allergens="gluten soy"')->toContain('Allergènes : gluten, soja');
    // The second card (no information) carries no data-allergens attribute: the filters hide it.
    expect(substr_count($html, 'data-allergens='))->toBe(1);

    $this->actingAs($this->admin)->get(route('admin.catalog.edit', ['product', $unknown->id]))->assertOk()->assertSee('Allergènes renseignés pour ce plat');
    $form = ['name' => 'Bobun', 'price' => '9,00', 'available' => 1];
    $this->post(route('admin.catalog.save', ['product', $unknown->id]), [...$form, 'allergens_known' => 1, 'allergens' => ['peanuts', 'gluten']])->assertSessionHasNoErrors();
    expect($unknown->fresh()->allergenCodes())->toBe(['gluten', 'peanuts']);
    $this->post(route('admin.catalog.save', ['product', $unknown->id]), [...$form, 'allergens_known' => 1])->assertSessionHasNoErrors();
    expect($unknown->fresh()->allergens)->toBe([]);
    $this->post(route('admin.catalog.save', ['product', $unknown->id]), [...$form, 'allergens_known' => 0, 'allergens' => ['gluten']])->assertSessionHasNoErrors();
    expect($unknown->fresh()->allergens)->toBeNull();
    $this->post(route('admin.catalog.save', ['product', $unknown->id]), [...$form, 'allergens_known' => 1, 'allergens' => ['tomate']])->assertSessionHasErrors('allergens.0');
});

test('the week of opening hours is saved in one form', function () {
    $days = collect(range(1, 7))->mapWithKeys(fn (int $day) => [$day => ['is_open' => $day >= 5 ? '1' : '0', 'starts_at' => '18:30', 'ends_at' => '22:30']])->all();
    $this->actingAs($this->admin)->post(route('admin.hours'), ['days' => $days])->assertSessionHasNoErrors();
    expect(DB::table('opening_hours')->orderBy('weekday')->pluck('is_open')->map(fn ($open) => (bool) $open)->all())->toBe([false, false, false, false, true, true, true])
        ->and(DB::table('opening_hours')->where('weekday', 6)->value('starts_at'))->toStartWith('18:30');
    $days[3]['ends_at'] = '17:00';
    $this->post(route('admin.hours'), ['days' => $days])->assertSessionHasErrors('days.3.ends_at');
    $this->get(route('admin.calendar'))->assertOk()->assertSee('name="days[7][is_open]"', false)->assertSee('Copier sur les autres jours')->assertSee('data-unsaved-warning', false);
});

test('one click closes or opens a single date, back to the usual hours without leaving an exception', function () {
    // 18/09/2026 is a Friday, open by default.
    $this->actingAs($this->admin)->post(route('admin.calendar.toggle', '2026-09-18'))->assertSessionHas('success', fn ($message) => str_contains($message, 'restaurant fermé'));
    expect(app(SlotService::class)->hours('2026-09-18')['open'])->toBeFalse();
    $this->post(route('admin.calendar.toggle', '2026-09-18'));
    expect(app(SlotService::class)->hours('2026-09-18')['open'])->toBeTrue()->and(DB::table('opening_exceptions')->count())->toBe(0);
    $this->get(route('admin.calendar', ['month' => '2026-09']))->assertSee(route('admin.calendar.toggle', '2026-09-25'), false)->assertDontSee(route('admin.calendar.toggle', '2026-09-17'), false);
    $this->post('/admin/calendrier/2026-02-31/basculer')->assertNotFound();
});

test('the service board shows the next pickup in large with its orders', function () {
    $order = restaurantPlace($this);
    $this->actingAs($this->admin)->get(route('admin.orders'))->assertOk()
        ->assertSee('data-next-pickup="2026-09-18T18:00:00+02:00"', false)->assertSee('Prochain retrait')->assertSee('dans 60 min')->assertSee($order->label())
        ->assertSee('data-kitchen-screen', false);
    $this->getJson(route('admin.feed'))->assertOk()->assertJsonPath('html', fn (string $html) => str_contains($html, 'Prochain retrait'));
    $this->get(route('admin.orders', ['date' => '2026-09-19']))->assertDontSee('Prochain retrait');
});

test('orders not accepted yet wait beside the board, apart from the accepted ones', function () {
    $waiting = restaurantPlace($this);
    $accepted = restaurantPlace($this);
    $accepted->update(['status' => 'preparing']);

    $page = $this->actingAs($this->admin)->get(route('admin.orders'))->assertOk()->getContent();
    $board = Str::between($page, 'data-board-orders', 'class="board-side"');
    $side = Str::after($page, 'data-pending-orders');
    expect($board)->toContain('data-order="'.$accepted->id.'"')->not->toContain('data-order="'.$waiting->id.'"')
        ->and($side)->toContain('data-order="'.$waiting->id.'"')->toContain('À accepter')->not->toContain('data-order="'.$accepted->id.'"');

    $feed = $this->getJson(route('admin.feed'))->assertOk();
    expect($feed->json('html'))->toContain('data-order="'.$accepted->id.'"')->not->toContain('data-order="'.$waiting->id.'"')
        ->and($feed->json('pending_html'))->toContain('data-order="'.$waiting->id.'"')->not->toContain('data-order="'.$accepted->id.'"');

    // Accepting it moves it to the board and changes the signature the page compares.
    $signature = $feed->json('signature');
    $waiting->update(['status' => 'preparing']);
    $feed = $this->getJson(route('admin.feed'))->assertOk();
    expect($feed->json('signature'))->not->toBe($signature)
        ->and($feed->json('html'))->toContain('data-order="'.$waiting->id.'"')
        ->and($feed->json('pending_html'))->toContain('Aucune commande en attente d’acceptation');
});

test('dishes are ordered by drag and drop and switched out of stock from the menu card list', function () {
    $category = Category::query()->create(['name' => 'Entrées', 'code' => 'starter']);
    $this->product->update(['category_id' => $category->id]);
    $other = Product::query()->create(['name' => 'Bobun', 'price' => 900, 'available' => true, 'category_id' => $category->id]);
    $this->actingAs($this->admin)->get(route('admin.card'))->assertOk()->assertSee('data-sortable', false)->assertSeeInOrder(['Bobun', 'Nems']);

    $this->postJson(route('admin.card.reorder'), ['ids' => [$this->product->id, $other->id]])->assertOk();
    $this->get(route('admin.card'))->assertSeeInOrder(['Nems', 'Bobun']);
    $this->get(route('menu', ['category' => $category->id]))->assertSeeInOrder(['Nems', 'Bobun']);
    $this->get(route('menu'))->assertSeeInOrder(['Nems', 'Bobun']);

    $this->patchJson(route('admin.card.availability', $other), ['available' => 0])->assertOk()->assertJson(['available' => false]);
    expect($other->fresh()->available)->toBeFalse();
    $this->patch(route('admin.card.availability', $other), ['available' => 1])->assertSessionHas('success');
    expect($other->fresh()->available)->toBeTrue();
    $this->actingAs($this->client)->postJson(route('admin.card.reorder'), ['ids' => [$other->id]])->assertForbidden();
});
