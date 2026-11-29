<?php

use App\Models\Category;
use App\Models\MenuRule;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->products = [];
    foreach (['main' => 1500, 'side' => 400, 'dessert' => 600] as $code => $price) {
        $category = Category::create(['name' => 'Catégorie '.$code, 'code' => $code]);
        $this->products[$code] = Product::create(['name' => 'Produit '.$code, 'price' => $price, 'category_id' => $category->id]);
    }
    $this->classic = MenuRule::create(['name' => 'Formule midi', 'category_key' => 'main,dessert', 'price' => 2000]);

    // Menu made of steps, with the kids categories created by the migration.
    $kids = Category::query()->whereIn('name', ['Plat enfant', 'Accompagnement enfant'])->get()->keyBy('name');
    $this->riz = Product::create(['name' => 'Riz cantonnais', 'price' => 0, 'category_id' => $kids['Plat enfant']->id]);
    $this->nems = Product::create(['name' => 'Mini nems', 'price' => 0, 'category_id' => $kids['Accompagnement enfant']->id, 'menu_supplement' => 100]);
    $this->riz->update(['compatible_side_ids' => [$this->nems->id]]);
    $this->kidsMenu = MenuRule::create(['name' => 'Menu enfant', 'category_key' => '', 'uses_steps' => true, 'price' => 750]);
    $this->dishStep = $this->kidsMenu->menuSteps()->create(['category_id' => $kids['Plat enfant']->id, 'position' => 0]);
    $this->sideStep = $this->kidsMenu->menuSteps()->create(['category_id' => $kids['Accompagnement enfant']->id, 'position' => 1, 'depends_on' => 1]);

    $this->base = ['customer_name' => 'Mme Durand', 'slot_id' => app(SlotService::class)->forDate('2026-09-18')[0]['id'], 'idempotency_key' => (string) Str::uuid()];
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('the quick telephone order lists the formulas to compose', function () {
    $this->actingAs($this->admin)->get(route('admin.orders.phone', ['date' => '2026-09-18']))->assertOk()
        ->assertSee('Formule midi')->assertSee('Menu enfant')->assertSee('data-compose="'.$this->classic->id.'"', false)
        ->assertSee('Riz cantonnais')->assertSee('Mini nems');
});

test('classic formulas and menus made of steps are ordered by telephone with the dishes', function () {
    $this->actingAs($this->admin)->post(route('admin.orders.phone.store'), [...$this->base,
        'items' => ['product:'.$this->products['dessert']->id => 1],
        'formulas' => [
            ['rule_id' => $this->classic->id, 'choices' => ['main' => [$this->products['main']->id], 'side' => [$this->products['side']->id], 'dessert' => [$this->products['dessert']->id]]],
            ['rule_id' => $this->kidsMenu->id, 'choices' => [$this->dishStep->id => [$this->riz->id], $this->sideStep->id => [$this->nems->id]]],
            ['rule_id' => $this->kidsMenu->id, 'choices' => [$this->dishStep->id => [$this->riz->id], $this->sideStep->id => [$this->nems->id]]],
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $order = Order::sole();
    // 6 € dessert + 20 € formula + 2 × (7,50 € menu + 1 € supplement).
    expect($order->total)->toBe(600 + 2000 + 2 * 850)->and($order->source)->toBe('phone')->and($order->payment_method)->toBe('onsite')
        ->and($order->items()->where('item_type', 'dynamic_menu')->count())->toBe(3)
        ->and($order->items()->where('name', 'Formule midi')->sole()->composition)->toHaveCount(3);
});

test('an incomplete formula is refused and nothing is ordered', function () {
    $this->actingAs($this->admin);
    // The dish takes a side: it cannot be left out.
    $this->post(route('admin.orders.phone.store'), [...$this->base,
        'formulas' => [['rule_id' => $this->classic->id, 'choices' => ['main' => [$this->products['main']->id], 'dessert' => [$this->products['dessert']->id]]]],
    ])->assertSessionHasErrors('cart');
    $this->post(route('admin.orders.phone.store'), [...$this->base,
        'formulas' => [['rule_id' => $this->kidsMenu->id, 'choices' => [$this->sideStep->id => [$this->nems->id]]]],
    ])->assertSessionHasErrors('cart');
    $this->post(route('admin.orders.phone.store'), [...$this->base, 'formulas' => [['rule_id' => 999999]]])->assertSessionHasErrors('formulas');
    expect(Order::count())->toBe(0);
});
