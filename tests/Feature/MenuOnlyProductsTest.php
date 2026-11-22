<?php

use App\Models\Category;
use App\Models\MenuCategory;
use App\Models\MenuRule;
use App\Models\MenuType;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\CatalogService;
use App\Services\DynamicMenuService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->menus = app(DynamicMenuService::class);
    $this->admin = User::factory()->create(['role' => 'admin']);
    // Created by the migration, reserved for menus.
    $this->kids = Category::query()->whereIn('name', ['Plat enfant', 'Accompagnement enfant', 'Dessert enfant', 'Boisson enfant'])->get()->keyBy('name');
    $this->classic = Category::create(['name' => 'Plats', 'code' => 'main']);
    $this->classicSides = Category::create(['name' => 'Accompagnements', 'code' => 'side']);
    $this->classicDish = Product::create(['name' => 'Bœuf loc lac', 'price' => 1500, 'category_id' => $this->classic->id]);
    $this->classicSide = Product::create(['name' => 'Riz blanc', 'price' => 300, 'category_id' => $this->classicSides->id]);

    $this->riz = Product::create(['name' => 'Riz cantonnais', 'price' => 0, 'category_id' => $this->kids['Plat enfant']->id]);
    $this->nouilles = Product::create(['name' => 'Nouilles', 'price' => 0, 'category_id' => $this->kids['Plat enfant']->id]);
    $this->poulet = Product::create(['name' => 'Poulet frit', 'price' => 0, 'category_id' => $this->kids['Accompagnement enfant']->id]);
    $this->nems = Product::create(['name' => 'Mini nems', 'price' => 0, 'category_id' => $this->kids['Accompagnement enfant']->id, 'menu_supplement' => 100]);
    $this->compote = Product::create(['name' => 'Compote', 'price' => 0, 'category_id' => $this->kids['Dessert enfant']->id]);
    $this->jus = Product::create(['name' => 'Jus de pomme', 'price' => 0, 'category_id' => $this->kids['Boisson enfant']->id]);
    $this->riz->update(['compatible_side_ids' => [$this->poulet->id]]);
    $this->nouilles->update(['compatible_side_ids' => [$this->poulet->id, $this->nems->id]]);

    $this->menu = MenuRule::create(['name' => 'Menu enfant', 'category_key' => '', 'uses_steps' => true, 'price' => 750]);
    $this->steps = collect([
        ['category_id' => $this->kids['Plat enfant']->id, 'label' => 'Choix du plat', 'position' => 0],
        ['category_id' => $this->kids['Accompagnement enfant']->id, 'label' => 'Choix de l’accompagnement', 'position' => 1, 'depends_on' => 1],
        ['category_id' => $this->kids['Dessert enfant']->id, 'position' => 2, 'required' => false],
        ['category_id' => $this->kids['Boisson enfant']->id, 'position' => 3],
    ])->map(fn (array $step) => $this->menu->menuSteps()->create($step))->all();
    $this->choice = fn (array $ids) => $this->menus->stepKey($this->menu->id, array_combine(array_map(fn ($step) => $step->id, array_slice($this->steps, 0, count($ids))), $ids));
});

test('the kids categories are created reserved for menus and their products never reach the menu card', function () {
    expect($this->kids)->toHaveCount(4)->and($this->kids->every(fn (Category $category) => $category->menu_only))->toBeTrue()
        ->and($this->kids['Accompagnement enfant']->code)->toBe('side')
        ->and($this->riz->menuOnly())->toBeTrue()->and($this->classicDish->menuOnly())->toBeFalse();

    foreach ([route('home'), route('menu'), route('menu', ['category' => $this->kids['Plat enfant']->id])] as $url) {
        $this->get($url)->assertOk()->assertDontSee('Riz cantonnais')->assertDontSee('Poulet frit')->assertDontSee('Plat enfant');
    }
    $this->get(route('menu'))->assertSee('Bœuf loc lac');
    // Not in the dish-and-side builder options nor in the classic formulas.
    expect(collect($this->menus->options())->pluck('id'))->not->toContain($this->riz->id)->not->toContain($this->poulet->id);

    $this->post(route('cart.update'), ['type' => 'product', 'id' => $this->riz->id, 'quantity' => 1, 'mode' => 'add'])->assertSessionHasErrors();
    expect(session('cart', []))->toBe([]);
    expect(fn () => app(CatalogService::class)->quote(['product:'.$this->poulet->id => 1]))->toThrow(ValidationException::class);
    $classicPair = $this->menus->key(['main' => $this->classicDish->id, 'side' => $this->poulet->id]);
    expect(fn () => $this->menus->quote($classicPair, 1))->toThrow(ValidationException::class);
});

test('a dish created in a reserved category inherits the status and only accepts reserved sides', function () {
    $form = ['name' => 'Mini bo bun', 'price' => '0', 'available' => 1, 'category_id' => $this->kids['Plat enfant']->id, 'restricted_sides' => 0, 'menu_supplement' => '0,50'];
    $this->actingAs($this->admin)->get(route('admin.catalog.create', 'product'))->assertOk()->assertSee('Réservées aux menus')->assertSee('Poulet frit');
    $this->post(route('admin.catalog.save', 'product'), [...$form, 'compatible_side_ids' => [$this->classicSide->id]])->assertSessionHasErrors('compatible_side_ids');
    $this->post(route('admin.catalog.save', 'product'), [...$form, 'compatible_side_ids' => [$this->poulet->id]])->assertSessionHasNoErrors();
    $dish = Product::query()->where('name', 'Mini bo bun')->firstOrFail();
    expect($dish->menuOnly())->toBeTrue()->and($dish->compatible_side_ids)->toBe([$this->poulet->id])->and($dish->menu_supplement)->toBe(50)
        ->and(app(CatalogService::class)->productAvailable($dish))->toBeFalse()
        ->and(app(CatalogService::class)->productAvailable($dish, false, null, true))->toBeTrue();
    $this->get(route('admin.catalog.edit', ['product', $dish->id]))->assertOk()->assertSee('Uniquement en menu');
    // A classic dish keeps its classic sides only.
    $this->post(route('admin.catalog.save', ['product', $this->classicDish->id]), ['name' => 'Bœuf loc lac', 'price' => '15', 'available' => 1, 'category_id' => $this->classic->id, 'restricted_sides' => 1, 'compatible_side_ids' => [$this->poulet->id]])->assertSessionHasErrors('compatible_side_ids');
    // Reserved products cannot enter a fixed composition either.
    $this->post(route('admin.catalog.save', 'offer'), ['name' => 'Offre', 'price' => '5', 'available' => 1, 'starts_at' => '2026-01-01T10:00', 'no_end_date' => 1, 'composition' => [$this->riz->id => 1]])->assertSessionHasErrors('composition');
});

test('the menu category setting can be switched on and off from the back office', function () {
    $this->actingAs($this->admin)->post(route('admin.categories.save'), ['id' => $this->classic->id, 'name' => 'Plats', 'code' => 'main', 'position' => 0, 'menu_only' => 1])->assertSessionHasNoErrors();
    expect($this->classic->fresh()->menu_only)->toBeTrue();
    $this->get(route('menu'))->assertDontSee('Bœuf loc lac');
    $this->post(route('admin.categories.save'), ['id' => $this->classic->id, 'name' => 'Plats', 'code' => 'main', 'position' => 0, 'menu_only' => 0])->assertSessionHasNoErrors();
    $this->get(route('menu'))->assertSee('Bœuf loc lac');
});

test('only the sides allowed for the chosen dish are offered and accepted', function () {
    $choices = $this->menus->stepChoices($this->menu);
    expect($choices['available'])->toBeTrue();
    $dishes = collect($choices['steps'][0]['options'])->keyBy('name');
    expect($dishes['Riz cantonnais']['allows'])->toBe([$this->poulet->id])
        ->and($dishes['Nouilles']['allows'])->toEqualCanonicalizing([$this->poulet->id, $this->nems->id]);

    expect(($this->choice)([[$this->riz->id], [$this->poulet->id], [$this->compote->id], [$this->jus->id]]))->toBeString();
    expect($this->menus->quote(($this->choice)([[$this->nouilles->id], [$this->nems->id], [], [$this->jus->id]]), 1)['unit_price'])->toBe(850);
    // Mini nems are not allowed with the rice: refused, even crafted by hand.
    expect(fn () => $this->menus->quote(($this->choice)([[$this->riz->id], [$this->nems->id], [], [$this->jus->id]]), 1))->toThrow(ValidationException::class);
    // A product of another category is refused at a step.
    expect(fn () => $this->menus->quote(($this->choice)([[$this->riz->id], [$this->compote->id], [], [$this->jus->id]]), 1))->toThrow(ValidationException::class);

    // A dish whose only allowed side is sold out cannot be chosen while the side step is mandatory.
    $this->poulet->update(['available' => false]);
    expect(collect($this->menus->stepChoices($this->menu)['steps'][0]['options'])->pluck('name')->all())->toBe(['Nouilles']);

    // A kids' dish without any side ticked offers them all.
    $this->riz->update(['compatible_side_ids' => []]);
    expect($this->menus->quote(($this->choice)([[$this->riz->id], [$this->nems->id], [], [$this->jus->id]]), 1)['unit_price'])->toBe(850);
});

test('mandatory steps and the number of choices are enforced', function () {
    $cases = [
        'no dish' => [[], [$this->poulet->id], [], [$this->jus->id]],
        'no drink' => [[$this->riz->id], [$this->poulet->id], [$this->compote->id], []],
        'two dishes' => [[$this->riz->id, $this->nouilles->id], [$this->poulet->id], [], [$this->jus->id]],
    ];
    foreach ($cases as $selection) {
        $steps = [];
        foreach ($selection as $index => $ids) {
            $steps[$this->steps[$index]->id] = $ids;
        }
        expect(fn () => $this->menus->quote($this->menus->stepKey($this->menu->id, $steps), 1))->toThrow(ValidationException::class);
    }
    $this->post(route('menus.add'), ['menu_steps' => 1, 'rule_id' => $this->menu->id, 'steps' => [$this->steps[1]->id => [$this->poulet->id], $this->steps[3]->id => [$this->jus->id]]])
        ->assertSessionHasErrors(['cart' => 'Étape « Choix du plat » : choisissez 1 produit.']);
    expect(session('cart', []))->toBe([]);

    // The dessert step is optional; with two choices allowed, two drinks are accepted.
    $this->steps[3]->update(['max_choices' => 2]);
    $milk = Product::create(['name' => 'Lait fraise', 'price' => 0, 'category_id' => $this->kids['Boisson enfant']->id]);
    $line = $this->menus->quote(($this->choice)([[$this->riz->id], [$this->poulet->id], [], [$this->jus->id, $milk->id]]), 1);
    expect(array_column($line['composition'], 'name'))->toBe(['Riz cantonnais', 'Poulet frit', 'Jus de pomme', 'Lait fraise']);
});

test('a reserved product turned off disappears and a mandatory step without choices makes the menu unavailable', function () {
    $this->nouilles->update(['available' => false]);
    expect(collect($this->menus->stepChoices($this->menu)['steps'][0]['options'])->pluck('name')->all())->toBe(['Riz cantonnais']);
    expect(fn () => $this->menus->quote(($this->choice)([[$this->nouilles->id], [$this->poulet->id], [], [$this->jus->id]]), 1))->toThrow(ValidationException::class);

    // An optional step without choices is simply skipped.
    $this->compote->delete();
    expect(collect($this->menus->stepChoices($this->menu)['steps'])->pluck('rank')->all())->toBe([1, 2, 4]);

    $this->jus->update(['available' => false]);
    expect($this->menus->stepChoices($this->menu)['available'])->toBeFalse();
    $this->get(route('menus.index'))->assertOk()->assertSee('Menu enfant')->assertSee('Momentanément indisponible');
    $this->get(route('menus.show', $this->menu))->assertRedirect(route('menus.index'));
});

test('a kids menu is created in the back office then ordered from start to finish', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    try {
        $form = ['name' => 'Menu Petit Dragon', 'price' => '7,50', 'available' => 1, 'visible' => 1, 'position' => 0, 'menu_category' => '', 'mode' => 'steps', 'steps' => [
            ['category_id' => $this->kids['Plat enfant']->id, 'label' => 'Choix du plat', 'required' => 1, 'min_choices' => 1, 'max_choices' => 1],
            ['category_id' => $this->kids['Accompagnement enfant']->id, 'required' => 1, 'min_choices' => 1, 'max_choices' => 1, 'depends_on' => 1],
            ['category_id' => $this->kids['Dessert enfant']->id, 'required' => 0, 'min_choices' => 1, 'max_choices' => 1],
            ['category_id' => $this->kids['Boisson enfant']->id, 'required' => 1, 'min_choices' => 1, 'max_choices' => 1],
        ]];
        $this->actingAs($this->admin)->get(route('admin.menu-rules.create'))->assertOk()->assertSee('Étapes personnalisées');
        $this->post(route('admin.menu-rules.save'), [...$form, 'steps' => [...$form['steps'], ['category_id' => $this->kids['Dessert enfant']->id, 'required' => 1, 'min_choices' => 1, 'max_choices' => 1, 'depends_on' => 5]]])->assertSessionHasErrors('steps');
        $this->post(route('admin.menu-rules.save'), $form)->assertSessionHasNoErrors();
        $menu = MenuRule::query()->where('name', 'Menu Petit Dragon')->firstOrFail();
        $steps = $menu->menuSteps;
        expect($menu->uses_steps)->toBeTrue()->and($menu->price)->toBe(750)->and($steps)->toHaveCount(4)->and($steps[1]->depends_on)->toBe(1)->and($steps[2]->required)->toBeFalse();
        $this->get(route('admin.menu-rules.edit', $menu))->assertOk()->assertSee('Choix du plat');
        // Editing keeps the step ids, so menus already in a cart stay valid.
        $this->post(route('admin.menu-rules.save', $menu), [...$form, 'steps' => array_map(fn ($step, $row) => [...$row, 'id' => $step->id], $steps->all(), $form['steps'])])->assertSessionHasNoErrors();
        expect($menu->fresh()->menuSteps->modelKeys())->toBe($steps->modelKeys());

        auth()->logout();
        $this->get(route('menus.index'))->assertOk()->assertSee('Menu Petit Dragon')->assertSee('7,50');
        $this->get(route('menus.show', $menu))->assertOk()->assertSeeInOrder(['Choix du plat', 'Nouilles', 'Riz cantonnais', 'Accompagnement enfant', 'Poulet frit', 'Dessert enfant', 'Compote', 'Boisson enfant', 'Jus de pomme']);
        $this->post(route('menus.add'), ['menu_steps' => 1, 'rule_id' => $menu->id, 'steps' => [$steps[0]->id => [$this->nouilles->id], $steps[1]->id => [$this->poulet->id], $steps[2]->id => [$this->compote->id], $steps[3]->id => [$this->jus->id]]])
            ->assertSessionHasNoErrors()->assertRedirect(route('cart'));
        $cart = session('cart');
        expect($cart)->toHaveCount(1);
        $this->get(route('cart'))->assertOk()->assertSee('Menu Petit Dragon')->assertSeeInOrder(['Nouilles', 'Poulet frit', 'Compote', 'Jus de pomme'])->assertSee('7,50');

        $user = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
        $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
        $order = app(OrderService::class)->place($user, $slot, '0612345678', (string) Str::uuid(), $cart, 750);
        $item = $order->items->first();
        expect($order->total)->toBe(750)->and($item->item_type)->toBe('dynamic_menu')->and($item->name)->toBe('Menu Petit Dragon')
            ->and(array_column($item->composition, 'name'))->toBe(['Nouilles', 'Poulet frit', 'Compote', 'Jus de pomme']);

        // Renaming a product afterwards does not change the order.
        $this->nouilles->update(['name' => 'Nouilles sautées']);
        $this->actingAs($user)->get(route('orders.show', $order))->assertOk()->assertSee('Menu Petit Dragon')->assertSeeInOrder(['1 × Nouilles', '1 × Poulet frit', '1 × Compote', '1 × Jus de pomme']);
        $this->actingAs($this->admin)->get(route('admin.orders', ['date' => '2026-09-18']))->assertOk()->assertSee('Menu Petit Dragon')->assertSeeInOrder(['Nouilles', 'Poulet frit', 'Compote', 'Jus de pomme']);
        $this->get(route('admin.orders.ticket', $order))->assertOk()->assertSeeInOrder(['Menu Petit Dragon', 'Nouilles', 'Poulet frit', 'Compote', 'Jus de pomme']);
        expect(Order::query()->count())->toBe(1);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('the supplements of the products chosen are added to the menu price', function () {
    $line = $this->menus->quote(($this->choice)([[$this->nouilles->id], [$this->nems->id], [$this->compote->id], [$this->jus->id]]), 2);
    expect($line['unit_price'])->toBe(850)->and($line['pricing_snapshot']['supplements'])->toBe(100)->and($line['composition'][1]['supplement'])->toBe(100);
    $this->post(route('menus.add'), ['menu_steps' => 1, 'rule_id' => $this->menu->id, 'steps' => [$this->steps[0]->id => [$this->nouilles->id], $this->steps[1]->id => [$this->nems->id], $this->steps[3]->id => [$this->jus->id]]])->assertSessionHasNoErrors();
    $this->get(route('cart'))->assertOk()->assertSee('Mini nems (+1,00 €)')->assertSee('8,50');
});

test('the windows application editing a menu made of steps keeps its steps', function () {
    $this->actingAs($this->admin);
    app(AdminOperations::class)->saveRule(request()->duplicate(['name' => 'Menu enfant', 'price' => '8', 'available' => 1, 'visible' => 1, 'position' => 0]), $this->menu->id);
    expect($this->menu->fresh()->price)->toBe(800)->and($this->menu->fresh()->uses_steps)->toBeTrue()->and($this->menu->fresh()->menuSteps)->toHaveCount(4);
});

test('the kids and student menu types come with their own reserved categories', function () {
    $types = MenuType::query()->with('categories')->orderBy('position')->get();
    expect($types->pluck('name')->all())->toBe(['Menu enfant', 'Menu étudiant'])
        ->and($types[0]->categories->pluck('name')->all())->toBe(['Plat enfant', 'Accompagnement enfant', 'Dessert enfant', 'Boisson enfant'])
        ->and($types[1]->categories->pluck('name')->all())->toBe(['Plat étudiant', 'Accompagnement étudiant', 'Dessert étudiant', 'Boisson étudiant'])
        ->and($types[1]->categories->every(fn (Category $category) => $category->menu_only))->toBeTrue();
    $this->get(route('menu'))->assertDontSee('Plat étudiant');
});

test('the type of a formula is chosen on the formula and gives one article of each of its categories', function () {
    $kids = MenuType::query()->where('name', 'Menu enfant')->firstOrFail();
    $group = MenuCategory::create(['name' => 'Nos menus', 'position' => 0]);
    $this->actingAs($this->admin)->get(route('admin.menu-rules.create'))->assertOk()
        ->assertSee('Un produit par type : entrée, plat, dessert')->assertSee('value="type:'.$kids->id.'"', false)->assertSee('Menu étudiant');

    // Any menu category, or none: the type decides the composition.
    $base = ['name' => 'Menu Enfant', 'price' => '7,50', 'available' => 1, 'visible' => 1, 'position' => 0, 'menu_category' => (string) $group->id];
    $this->post(route('admin.menu-rules.save'), [...$base, 'mode' => 'type:'.$kids->id, 'categories' => ['main']])->assertSessionHasNoErrors();
    $menu = MenuRule::query()->where('name', 'Menu Enfant')->firstOrFail();
    $steps = $menu->menuSteps;
    expect($menu->uses_steps)->toBeTrue()->and($menu->menu_type_id)->toBe($kids->id)
        ->and($steps->pluck('category_id')->all())->toBe($kids->categories->modelKeys())
        ->and($steps->pluck('depends_on')->all())->toBe([null, 1, null, null])
        ->and($steps->every(fn ($step) => $step->required && $step->min_choices === 1 && $step->max_choices === 1))->toBeTrue();
    $this->get(route('admin.menu-rules.edit', $menu))->assertOk()->assertSeeInOrder(['1. Plat enfant', '2. Accompagnement enfant', '3. Dessert enfant', '4. Boisson enfant']);
    // Saving again (or from the Windows application, without the type) keeps the same steps.
    $this->post(route('admin.menu-rules.save', $menu), [...$base, 'mode' => 'type:'.$kids->id, 'price' => '8'])->assertSessionHasNoErrors();
    $this->post(route('admin.menu-rules.save', $menu), [...$base, 'price' => '8', 'menu_category' => ''])->assertSessionHasNoErrors();
    expect($menu->fresh()->menuSteps->modelKeys())->toBe($steps->modelKeys())->and($menu->fresh()->price)->toBe(800)->and($menu->fresh()->menu_type_id)->toBe($kids->id);
    $this->get(route('menus.show', $menu))->assertOk()->assertSeeInOrder(['Plat enfant', 'Accompagnement enfant', 'Dessert enfant', 'Boisson enfant']);

    // Back to a classic formula.
    $this->post(route('admin.menu-rules.save', $menu), [...$base, 'mode' => 'categories', 'categories' => ['main', 'dessert']])->assertSessionHasNoErrors();
    expect($menu->fresh()->uses_steps)->toBeFalse()->and($menu->fresh()->menu_type_id)->toBeNull()->and($menu->fresh()->menuSteps)->toHaveCount(0);
});

test('a new menu type is created with its categories, which only take sides of the same type', function () {
    $this->actingAs($this->admin)->get(route('admin.menu-rules'))->assertOk()->assertSee('Types de menus')->assertSee('Plat étudiant');
    $this->post(route('admin.menu-types.save'), ['name' => 'Menu midi', 'categories' => ['main', 'side', 'drink']])->assertSessionHasNoErrors();
    $midi = MenuType::query()->where('name', 'Menu midi')->firstOrFail();
    expect($midi->categories->pluck('name')->all())->toBe(['Plat midi', 'Accompagnement midi', 'Boisson midi'])
        ->and($midi->categories->every(fn (Category $category) => $category->menu_only))->toBeTrue();
    $this->post(route('admin.menu-types.save'), ['name' => 'Menu midi'])->assertSessionHasErrors('name');

    // A kids' dish cannot take a side of the lunch menu.
    $lunchSide = Product::create(['name' => 'Salade', 'price' => 0, 'category_id' => $midi->categories[1]->id]);
    $this->post(route('admin.catalog.save', ['product', $this->riz->id]), ['name' => 'Riz cantonnais', 'price' => '0', 'available' => 1, 'category_id' => $this->kids['Plat enfant']->id, 'restricted_sides' => 0, 'compatible_side_ids' => [$lunchSide->id]])->assertSessionHasErrors('compatible_side_ids');

    // A category of a type is always reserved for menus.
    $this->post(route('admin.categories.save'), ['id' => $this->classic->id, 'name' => 'Plats', 'code' => 'main', 'position' => 0, 'menu_only' => 0, 'menu_type_id' => $midi->id])->assertSessionHasNoErrors();
    expect($this->classic->fresh()->menu_only)->toBeTrue()->and($this->classic->fresh()->menu_type_id)->toBe($midi->id);

    // Deleting the type keeps its categories reserved and its formulas' steps.
    $this->post(route('admin.menu-rules.save'), ['name' => 'Formule midi', 'price' => '9', 'available' => 1, 'visible' => 1, 'position' => 0, 'menu_category' => '', 'mode' => 'type:'.$midi->id])->assertSessionHasNoErrors();
    $this->delete(route('admin.menu-types.delete', $midi))->assertSessionHasNoErrors();
    $formula = MenuRule::query()->where('name', 'Formule midi')->firstOrFail();
    expect(MenuType::query()->whereKey($midi->id)->exists())->toBeFalse()->and($formula->menu_type_id)->toBeNull()
        ->and($formula->uses_steps)->toBeTrue()->and($formula->menuSteps)->toHaveCount(4)
        ->and(Category::query()->where('name', 'Plat midi')->value('menu_only'))->toBeTruthy();
});

test('a step can include every article of its category instead of offering a choice', function () {
    // The sides are included: the dish brings every side it allows, nothing to choose.
    $this->steps[1]->update(['included' => true]);
    $line = $this->menus->quote(($this->choice)([[$this->nouilles->id], [], [], [$this->jus->id]]), 1);
    expect(array_column($line['composition'], 'name'))->toBe(['Nouilles', 'Mini nems', 'Poulet frit', 'Jus de pomme'])
        ->and($line['unit_price'])->toBe(750)
        ->and($line['composition'][1]['included'])->toBeTrue();
    // A crafted choice at an included step is ignored; the rice only brings the fried chicken it allows.
    $line = $this->menus->quote(($this->choice)([[$this->riz->id], [$this->nems->id], [], [$this->jus->id]]), 1);
    expect(array_column($line['composition'], 'name'))->toBe(['Riz cantonnais', 'Poulet frit', 'Jus de pomme']);

    $this->get(route('menus.show', $this->menu))->assertOk()->assertSee('Inclus dans le menu')
        ->assertDontSee('name="steps['.$this->steps[1]->id.'][]"', false)->assertSee('Étape 1 / 3');
    $this->post(route('menus.add'), ['menu_steps' => 1, 'rule_id' => $this->menu->id, 'steps' => [$this->steps[0]->id => [$this->riz->id], $this->steps[3]->id => [$this->jus->id]]])->assertSessionHasNoErrors();
    $this->get(route('cart'))->assertOk()->assertSeeInOrder(['Riz cantonnais', 'Poulet frit', 'Jus de pomme']);

    // Included articles all sold out: the menu is unavailable while the step is mandatory.
    $this->poulet->update(['available' => false]);
    $this->nems->update(['available' => false]);
    expect($this->menus->stepChoices($this->menu)['available'])->toBeFalse();
});

test('the manager includes a category of a menu type instead of offering a choice', function () {
    $kids = MenuType::query()->with('categories')->where('name', 'Menu enfant')->firstOrFail();
    $side = $this->kids['Accompagnement enfant'];
    $base = ['name' => 'Menu Enfant', 'price' => '8', 'available' => 1, 'visible' => 1, 'position' => 0, 'menu_category' => '', 'mode' => 'type:'.$kids->id];
    $this->actingAs($this->admin)->post(route('admin.menu-rules.save'), [...$base, 'type_included' => [$side->id => 1]])->assertSessionHasNoErrors();
    $menu = MenuRule::query()->where('name', 'Menu Enfant')->firstOrFail();
    expect($menu->menuSteps->pluck('included')->all())->toBe([false, true, false, false]);
    $this->get(route('admin.menu-rules.edit', $menu))->assertOk()->assertSee('Inclus (tous les articles)');
    // Saved again without the field (Windows application): kept.
    $this->post(route('admin.menu-rules.save', $menu), array_diff_key($base, ['mode' => true]))->assertSessionHasNoErrors();
    expect($menu->fresh()->menuSteps->pluck('included')->all())->toBe([false, true, false, false]);
    $this->post(route('admin.menu-rules.save', $menu), [...$base, 'type_included' => [$side->id => 0]])->assertSessionHasNoErrors();
    expect($menu->fresh()->menuSteps->pluck('included')->all())->toBe([false, false, false, false]);
});

test('custom steps are set with a category, what the customer does and how many articles', function () {
    $form = ['name' => 'Menu goûter', 'price' => '6', 'available' => 1, 'visible' => 1, 'position' => 0, 'menu_category' => '', 'mode' => 'steps', 'steps' => [
        ['category_id' => $this->kids['Plat enfant']->id, 'choice' => 'required', 'max_choices' => 1],
        ['category_id' => $this->kids['Accompagnement enfant']->id, 'choice' => 'included', 'max_choices' => 3],
        ['category_id' => $this->kids['Dessert enfant']->id, 'choice' => 'optional', 'max_choices' => 2],
        ['category_id' => $this->kids['Boisson enfant']->id, 'choice' => 'required', 'max_choices' => 1],
    ]];
    $this->actingAs($this->admin)->get(route('admin.menu-rules.create'))->assertOk()->assertSee('reçoit tout, sans choisir')->assertDontSee('Seulement ceux autorisés par le plat de l’étape 9');
    $this->post(route('admin.menu-rules.save'), $form)->assertSessionHasNoErrors();
    $steps = MenuRule::query()->where('name', 'Menu goûter')->firstOrFail()->menuSteps;
    // The side follows the dish of step 1 by itself; an included step has nothing to choose.
    expect($steps->pluck('depends_on')->all())->toBe([null, 1, null, null])
        ->and($steps->pluck('included')->all())->toBe([false, true, false, false])
        ->and($steps->pluck('required')->all())->toBe([true, true, false, true])
        ->and($steps->pluck('max_choices')->all())->toBe([1, 1, 2, 1])
        ->and($steps->pluck('min_choices')->all())->toBe([1, 1, 1, 1]);
});

test('a formula can have a photo, shown on its tile in the Menus tab', function () {
    Storage::fake('public');
    $group = MenuCategory::create(['name' => 'Formules classiques', 'position' => 0]);
    MenuRule::create(['name' => 'Entrée + Plat', 'category_key' => 'starter,main', 'menu_category_id' => $group->id]);
    $base = ['name' => 'Menu enfant', 'price' => '7,50', 'available' => 1, 'visible' => 1, 'position' => 0, 'menu_category' => '', 'mode' => 'type:'.MenuType::query()->where('name', 'Menu enfant')->value('id')];
    $this->actingAs($this->admin)->get(route('admin.menu-rules.edit', $this->menu))->assertOk()->assertSee('Photo de la formule (facultative)');
    $this->post(route('admin.menu-rules.save', $this->menu), [...$base, 'image' => UploadedFile::fake()->image('panda.jpg', 800, 600)])->assertSessionHasNoErrors();
    $image = $this->menu->fresh()->image;
    expect($image)->not->toBeNull();
    Storage::disk('public')->assertExists($image);
    $this->get(route('menus.index'))->assertOk()->assertSee(Storage::disk('public')->url($image), false);

    // Saving without a new photo keeps it; "Retirer la photo" removes it.
    $this->post(route('admin.menu-rules.save', $this->menu), $base)->assertSessionHasNoErrors();
    expect($this->menu->fresh()->image)->toBe($image);
    $this->post(route('admin.menu-rules.save', $this->menu), [...$base, 'remove_image' => 1])->assertSessionHasNoErrors();
    expect($this->menu->fresh()->image)->toBeNull();
});

test('« Recommander » rebuilds a menu made of steps with the same choices', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    $client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
    $order = app(OrderService::class)->place($client, $slot, '0612345678', (string) Str::uuid(), [($this->choice)([[$this->nouilles->id], [$this->nems->id], [], [$this->jus->id]]) => 2]);
    $order->update(['status' => 'completed']);

    $this->actingAs($client)->post(route('orders.reorder', $order))->assertRedirect(route('cart'));
    $cart = session('cart');
    expect($cart)->toHaveCount(1)->and(array_values($cart))->toBe([2]);
    $line = app(CatalogService::class)->quote($cart)['lines'][0];
    expect(collect($line['composition'])->pluck('product_id')->all())->toBe([$this->nouilles->id, $this->nems->id, $this->jus->id])
        ->and($line['unit_price'])->toBe(850);
    CarbonImmutable::setTestNow();
});
