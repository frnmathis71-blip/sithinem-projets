<?php

use App\Models\Category;
use App\Models\MenuRule;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use App\Services\CatalogService;
use App\Services\DynamicMenuService;
use App\Services\OrderPrintingService;
use App\Services\PromotionService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    // Friday 18 September 2026, an opening day.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 08:00:00', 'UTC'));
    $this->categories = [];
    $this->products = [];
    foreach (['starter' => ['Entrées', 'Nems', 600], 'main' => ['Plats', 'Curry', 1400], 'side' => ['Accompagnements', 'Riz', 300], 'dessert' => ['Desserts', 'Perles de coco', 500], 'drink' => ['Boissons', 'Thé glacé', 350]] as $code => [$category, $name, $price]) {
        $this->categories[$code] = Category::create(['name' => $category, 'code' => $code]);
        $this->products[$code] = Product::create(['name' => $name, 'price' => $price, 'category_id' => $this->categories[$code]->id]);
    }
    $this->soda = Product::create(['name' => 'Soda', 'price' => 250, 'category_id' => $this->categories['drink']->id]);
    $this->admin = User::factory()->create(['role' => 'admin']);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function promo(array $attributes): Promotion
{
    return Promotion::create([...['name' => 'Offre', 'type' => 'discount', 'value_type' => 'percent', 'value' => 10], ...$attributes]);
}

function quoteCart(array $cart, ?string $day = null): array
{
    return app(CatalogService::class)->quote($cart, $day ? CarbonImmutable::parse($day.' 19:00', 'Europe/Paris') : null);
}

test('a percentage off a category lowers the unit price and keeps the original', function () {
    promo(['name' => 'Desserts -10 %', 'target_type' => 'category', 'target_id' => $this->categories['dessert']->id]);
    $quote = quoteCart(['product:'.$this->products['dessert']->id => 2, 'product:'.$this->products['main']->id => 1]);
    expect($quote['lines'][0]['unit_price'])->toBe(450)
        ->and($quote['lines'][0]['pricing_snapshot'])->toMatchArray(['original_price' => 500, 'promotion' => 'Desserts -10 %'])
        ->and($quote['lines'][1]['unit_price'])->toBe(1400)
        ->and($quote['total'])->toBe(2300)->and($quote['subtotal'])->toBe(2400);
});

test('only the best price cut applies to a dish, never below zero', function () {
    promo(['target_type' => 'all', 'value' => 5]);
    promo(['name' => '1 € sur le curry', 'target_type' => 'product', 'target_id' => $this->products['main']->id, 'value_type' => 'amount', 'value' => 100]);
    promo(['name' => 'Thé offert', 'target_type' => 'product', 'target_id' => $this->products['drink']->id, 'value_type' => 'amount', 'value' => 9900]);
    $quote = quoteCart(['product:'.$this->products['main']->id => 1, 'product:'.$this->products['drink']->id => 1]);
    expect($quote['lines'][0]['unit_price'])->toBe(1300)->and($quote['lines'][1]['unit_price'])->toBe(0)->and($quote['total'])->toBe(1300);
});

test('a starter bought gives a free drink, the cheapest one, once per starter', function () {
    promo(['name' => 'Boisson offerte', 'type' => 'buy_get', 'target_type' => 'category', 'target_id' => $this->categories['starter']->id,
        'reward_target_type' => 'category', 'reward_target_id' => $this->categories['drink']->id, 'value' => 100]);
    $quote = quoteCart(['product:'.$this->products['starter']->id => 1, 'product:'.$this->products['drink']->id => 1, 'product:'.$this->soda->id => 1]);
    $discount = end($quote['lines']);
    expect($discount)->toMatchArray(['item_type' => 'promotion', 'name' => 'Offre : Boisson offerte', 'quantity' => 1, 'unit_price' => -250])
        ->and($discount['composition'])->toBe([['name' => 'Soda (offert)', 'quantity' => 1]])
        ->and($quote['total'])->toBe(600 + 350);

    $two = quoteCart(['product:'.$this->products['starter']->id => 2, 'product:'.$this->products['drink']->id => 3]);
    expect(end($two['lines'])['unit_price'])->toBe(-700)->and($two['total'])->toBe(1200 + 350);
});

test('without the reward in the cart the customer is told what to add', function () {
    promo(['name' => 'Boisson offerte', 'type' => 'buy_get', 'target_type' => 'category', 'target_id' => $this->categories['starter']->id,
        'reward_target_type' => 'category', 'reward_target_id' => $this->categories['drink']->id, 'value' => 100]);
    $quote = quoteCart(['product:'.$this->products['starter']->id => 1]);
    expect($quote['total'])->toBe(600)->and($quote['lines'])->toHaveCount(1)
        ->and($quote['hints'][0])->toContain('Boisson offerte')->toContain('« Boissons »')->toContain('il vous est offert');
});

test('one bought one free, three for two and the second at half price', function () {
    $nems = 'product:'.$this->products['starter']->id;
    $offer = promo(['name' => '1 acheté = 1 offert', 'type' => 'buy_get', 'target_type' => 'product', 'target_id' => $this->products['starter']->id, 'value' => 100]);
    expect(quoteCart([$nems => 1])['total'])->toBe(600)
        ->and(quoteCart([$nems => 1])['hints'][0])->toContain('ajoutez un article de plus')
        ->and(quoteCart([$nems => 2])['total'])->toBe(600)
        ->and(quoteCart([$nems => 3])['total'])->toBe(1200)
        ->and(quoteCart([$nems => 4])['total'])->toBe(1200);

    $offer->update(['buy_quantity' => 2]);
    expect(quoteCart([$nems => 3])['total'])->toBe(1200)->and(quoteCart([$nems => 5])['total'])->toBe(2400)->and(quoteCart([$nems => 6])['total'])->toBe(2400);

    $offer->update(['buy_quantity' => 1, 'value' => 50]);
    $quote = quoteCart([$nems => 2]);
    expect($quote['total'])->toBe(900)->and(end($quote['lines'])['composition'][0]['name'])->toBe('Nems (-50 %)');
});

test('the number of uses per order can be limited', function () {
    promo(['name' => 'Boisson offerte', 'type' => 'buy_get', 'target_type' => 'category', 'target_id' => $this->categories['starter']->id,
        'reward_target_type' => 'category', 'reward_target_id' => $this->categories['drink']->id, 'value' => 100, 'max_per_order' => 1]);
    expect(quoteCart(['product:'.$this->products['starter']->id => 3, 'product:'.$this->products['drink']->id => 3])['total'])->toBe(1800 + 700);
});

test('an order discount needs its minimum and only the best one applies', function () {
    promo(['name' => '-10 % dès 30 €', 'type' => 'order', 'value' => 10, 'min_total' => 3000]);
    promo(['name' => '5 € dès 40 €', 'type' => 'order', 'value_type' => 'amount', 'value' => 500, 'min_total' => 4000]);
    $main = 'product:'.$this->products['main']->id;
    $small = quoteCart([$main => 2]);
    expect($small['total'])->toBe(2800)->and($small['hints'][0])->toBe('Plus que 2,00 € pour profiter de « -10 % dès 30 € ».');
    // 42 €: the 5 € off beats 10 % (4,20 €); 56 €: 10 % (5,60 €) beats 5 €.
    expect(quoteCart([$main => 3])['total'])->toBe(4200 - 500)
        ->and(quoteCart([$main => 4])['total'])->toBe(5600 - 560)
        ->and(end(quoteCart([$main => 4])['lines'])['name'])->toBe('Offre : -10 % dès 30 €');
});

test('promotions follow their dates and weekdays, judged on the pickup day', function () {
    promo(['name' => 'Mardi gourmand', 'target_type' => 'all', 'available_weekdays' => [2]]);
    promo(['name' => 'Fin septembre', 'target_type' => 'all', 'value' => 20, 'starts_on' => '2026-09-25', 'ends_on' => '2026-09-30']);
    $cart = ['product:'.$this->products['main']->id => 1];
    expect(quoteCart($cart)['total'])->toBe(1400)
        ->and(quoteCart($cart, '2026-09-22')['total'])->toBe(1260)
        ->and(quoteCart($cart, '2026-09-25')['total'])->toBe(1120)
        ->and(quoteCart($cart, '2026-10-01')['total'])->toBe(1400);
    Promotion::query()->update(['active' => false]);
    app(PromotionService::class)->forget();
    expect(quoteCart($cart, '2026-09-22')['total'])->toBe(1400);
});

test('a discount on the whole menu lowers menus and formulas, not grouped offers', function () {
    // Bug: the opening -10 % on the whole menu was not applied to the menus.
    promo(['name' => 'Ouverture', 'target_type' => 'all', 'value' => 10]);
    $rule = MenuRule::create(['name' => 'Formule', 'category_key' => 'starter,drink', 'price' => 800]);
    $key = app(DynamicMenuService::class)->key(['starter' => $this->products['starter']->id, 'drink' => $this->products['drink']->id], $rule->id);
    $quote = quoteCart([$key => 2, 'product:'.$this->products['main']->id => 1]);
    expect($quote['lines'][0]['unit_price'])->toBe(720)
        ->and($quote['lines'][0]['pricing_snapshot'])->toMatchArray(['rule_id' => $rule->id, 'original_price' => 800, 'promotion' => 'Ouverture'])
        ->and($quote['lines'][1]['unit_price'])->toBe(1260)
        ->and($quote['total'])->toBe(2700)->and($quote['subtotal'])->toBe(3000);

    $grouped = app(PromotionService::class)->apply([['item_type' => 'offer', 'item_id' => 1, 'name' => 'Duo', 'composition' => [], 'quantity' => 1, 'unit_price' => 1500]]);
    expect($grouped['total'])->toBe(1500)->and(app(PromotionService::class)->menuPrice(1500)['price'])->toBe(1350);

    $this->get(route('menus.index'))->assertOk()->assertSee('<s class="old-price">8,00 €</s>', false)->assertSee('7,20 €');
});

test('the cart page shows menus and formulas at their discounted price', function () {
    // Bug: the menu card showed the -10 % but the cart page dropped it (menus were sent as "other").
    promo(['name' => 'Ouverture', 'target_type' => 'all', 'value' => 10]);
    $rule = MenuRule::create(['name' => 'Formule', 'category_key' => 'starter,drink', 'price' => 800]);
    $formula = app(DynamicMenuService::class)->key(['starter' => $this->products['starter']->id, 'drink' => $this->products['drink']->id], $rule->id);
    $paired = app(DynamicMenuService::class)->key(['main' => $this->products['main']->id, 'side' => $this->products['side']->id]);

    $this->withSession(['cart' => [$formula => 1, $paired => 1]])->get(route('cart'))->assertOk()
        ->assertSee('<s class="old-price">8,00 €</s> 7,20 € / unité', false)
        ->assertSee('<s class="old-price">17,00 €</s> 15,30 € / unité', false)
        ->assertSee('22,50 €');
});

test('a discount on a category or a dish leaves menus and formulas at their price', function () {
    promo(['target_type' => 'category', 'target_id' => $this->categories['starter']->id, 'value' => 50]);
    $rule = MenuRule::create(['name' => 'Formule', 'category_key' => 'starter,drink', 'price' => 800]);
    $key = app(DynamicMenuService::class)->key(['starter' => $this->products['starter']->id, 'drink' => $this->products['drink']->id], $rule->id);
    expect(quoteCart([$key => 1])['total'])->toBe(800);
});

test('dishes reserved to offers are never discounted', function () {
    promo(['target_type' => 'all', 'value' => 50]);
    $this->products['dessert']->update(['offer_only' => true]);
    expect(app(PromotionService::class)->unitPrice($this->products['dessert']->fresh())['price'])->toBe(500);
});

test('a dish ordered with its side keeps the promotional price', function () {
    promo(['target_type' => 'product', 'target_id' => $this->products['main']->id, 'value_type' => 'amount', 'value' => 200]);
    $key = app(DynamicMenuService::class)->key(['main' => $this->products['main']->id, 'side' => $this->products['side']->id]);
    expect(quoteCart([$key => 2])['lines'][0]['unit_price'])->toBe(1500)->and(quoteCart([$key => 2])['total'])->toBe(3000);
});

test('the order keeps the reduced prices and the discount line, the ticket shows it', function () {
    promo(['name' => 'Boisson offerte', 'type' => 'buy_get', 'target_type' => 'category', 'target_id' => $this->categories['starter']->id,
        'reward_target_type' => 'category', 'reward_target_id' => $this->categories['drink']->id, 'value' => 100]);
    promo(['name' => 'Curry -2 €', 'target_type' => 'product', 'target_id' => $this->products['main']->id, 'value_type' => 'amount', 'value' => 200]);
    $cart = ['product:'.$this->products['starter']->id => 1, 'product:'.$this->products['drink']->id => 1, 'product:'.$this->products['main']->id => 1];
    $this->actingAs($this->admin)->withSession(['cart' => $cart])
        ->get(route('admin.orders.create', ['date' => '2026-09-18']))->assertOk()
        ->assertSee('name="expected_total" value="1800"', false)->assertSee('Offre : Boisson offerte')->assertSee('14,00 €');
    $this->post(route('admin.orders.store'), ['customer_name' => 'Client', 'phone' => '0612345678', 'source' => 'phone',
        'slot_id' => app(SlotService::class)->forDate('2026-09-18')[0]['id'], 'idempotency_key' => (string) Str::uuid(), 'expected_total' => 1800])->assertSessionHasNoErrors();
    $order = Order::with('items')->sole();
    expect($order->total)->toBe(1800)
        ->and($order->items->firstWhere('item_type', 'promotion')->unit_price)->toBe(-350)
        ->and($order->items->firstWhere('item_id', $this->products['main']->id)->pricing_snapshot['original_price'])->toBe(1400);
    expect(app(OrderPrintingService::class)->text($order))->toContain('OFFRE : BOISSON OFFERTE : -3,50 EUR');
    $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('au lieu de 14,00 €');
});

test('the menu shows struck prices, badges and the offers page lists the promotions', function () {
    promo(['name' => 'Desserts en fête', 'target_type' => 'category', 'target_id' => $this->categories['dessert']->id, 'value' => 20]);
    promo(['name' => 'Boisson offerte', 'type' => 'buy_get', 'target_type' => 'category', 'target_id' => $this->categories['starter']->id,
        'reward_target_type' => 'category', 'reward_target_id' => $this->categories['drink']->id, 'value' => 100, 'description' => 'Une boisson offerte pour une entrée achetée.']);
    $this->get(route('menu'))->assertOk()
        ->assertSee('<s class="old-price">5,00 €</s>', false)->assertSee('4,00 €')->assertSee('-20 % · Desserts en fête')->assertSee('Boisson offerte');
    $this->get(route('offers'))->assertOk()->assertSee('Une boisson offerte pour une entrée achetée.')->assertDontSee('De nouvelles offres se préparent');
});

test('administrators create every kind of promotional offer from the offers tab', function () {
    $this->actingAs($this->admin)->get(route('admin.card', ['offres' => 'promotions']))->assertOk()->assertSee('Offres promotionnelles · 0');
    $this->get(route('admin.promotions.create'))->assertOk()->assertSee('Acheté = offert')->assertSee('Offre groupée');
    $this->get(route('admin.catalog.create', 'offer'))->assertOk()->assertSee('Offre promotionnelle');

    $this->post(route('admin.promotions.save'), ['name' => 'Boisson offerte', 'type' => 'buy_get', 'target_type' => 'category', 'target_category_id' => $this->categories['starter']->id,
        'reward_target_type' => 'category', 'reward_category_id' => $this->categories['drink']->id, 'buy_quantity' => 1, 'reward_quantity' => 1,
        'value_type' => 'percent', 'value' => '100', 'max_per_order' => '2', 'active' => 1, 'limit_weekdays' => 1, 'available_weekdays' => [5, 6]])
        ->assertRedirect(route('admin.card', ['offres' => 'promotions']).'#offres')->assertSessionHasNoErrors();
    $promotion = Promotion::sole();
    expect($promotion->only(['type', 'target_type', 'target_id', 'reward_target_type', 'reward_target_id', 'value', 'max_per_order', 'available_weekdays']))
        ->toBe(['type' => 'buy_get', 'target_type' => 'category', 'target_id' => $this->categories['starter']->id, 'reward_target_type' => 'category', 'reward_target_id' => $this->categories['drink']->id, 'value' => 100, 'max_per_order' => 2, 'available_weekdays' => [5, 6]]);
    $this->get(route('admin.card', ['offres' => 'promotions']))->assertSee('1 acheté parmi « Entrées » = 1 parmi « Boissons » offert (au plus 2 fois par commande)')->assertSee('En cours');

    $this->post(route('admin.promotions.save', $promotion->id), ['name' => '5 € dès 40 €', 'type' => 'order', 'value_type' => 'amount', 'value' => '5', 'min_total' => '40', 'active' => 1, 'ends_on' => '2026-09-30'])->assertSessionHasNoErrors();
    expect($promotion->fresh()->only(['type', 'value', 'min_total', 'reward_target_type', 'max_per_order']))->toBe(['type' => 'order', 'value' => 500, 'min_total' => 4000, 'reward_target_type' => null, 'max_per_order' => null]);

    $this->post(route('admin.promotions.save'), ['name' => 'X', 'type' => 'discount', 'target_type' => 'category', 'value_type' => 'percent', 'value' => '150', 'active' => 1])
        ->assertSessionHasErrors(['target_category_id']);
    $this->post(route('admin.promotions.save'), ['name' => 'X', 'type' => 'discount', 'target_type' => 'all', 'value_type' => 'percent', 'value' => '150', 'active' => 1])
        ->assertSessionHasErrors(['value']);
    $this->post(route('admin.promotions.save'), ['name' => 'X', 'type' => 'discount', 'target_type' => 'all', 'value_type' => 'percent', 'value' => '10', 'active' => 1, 'starts_on' => '2026-10-02', 'ends_on' => '2026-10-01'])
        ->assertSessionHasErrors(['ends_on']);

    $this->delete(route('admin.promotions.delete', $promotion))->assertRedirect();
    expect(Promotion::count())->toBe(0);
});

test('customers cannot manage promotional offers', function () {
    $this->actingAs(User::factory()->create())->get(route('admin.promotions.create'))->assertForbidden();
    $this->post(route('admin.promotions.save'), ['name' => 'X', 'type' => 'order', 'value_type' => 'percent', 'value' => '50', 'active' => 1])->assertForbidden();
    expect(Promotion::count())->toBe(0);
});

test('the offers tab and links are hidden while there is no offer to show', function () {
    $tab = '>Offres</a>';
    $link = '>Les offres</a>';
    $this->get('/menu')->assertOk()->assertDontSee($tab, false)->assertDontSee($link, false);

    promo(['name' => 'Fin de saison', 'ends_on' => '2026-09-17']);
    $this->get('/menu')->assertDontSee($tab, false);

    $promotion = promo(['name' => '10 % sur tout']);
    $this->get('/menu')->assertSee($tab, false)->assertSee($link, false);

    $promotion->update(['active' => false]);
    $this->get('/menu')->assertDontSee($tab, false);

    $offer = Offer::create(['name' => 'Duo', 'price' => 1500, 'available' => true, 'starts_at' => now()->addDay()]);
    $this->get('/menu')->assertDontSee($tab, false);

    $offer->update(['starts_at' => now()->subDay()]);
    $this->get('/menu')->assertSee($tab, false)->assertSee($link, false);
});
