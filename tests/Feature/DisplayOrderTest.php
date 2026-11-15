<?php

use App\Models\Category;
use App\Models\MenuRule;
use App\Models\User;
use App\Support\DisplayOrder;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'admin']));
});

function categoryNames(): array
{
    return Category::query()->orderBy('position')->orderBy('id')->pluck('name')->all();
}

test('rank labels read as positions', function () {
    expect(DisplayOrder::label(0, 3))->toBe('1re position (en premier)')
        ->and(DisplayOrder::label(1, 3))->toBe('2e position')
        ->and(DisplayOrder::label(2, 3))->toBe('3e position (en dernier)')
        ->and(DisplayOrder::label(0, 1))->toBe('1re position');
});

test('saving a category at a position shifts the others and removes ties', function () {
    foreach (['Entrée', 'Dessert', 'Boisson', 'Plat du chef'] as $name) {
        Category::create(['name' => $name, 'position' => 0]);
    }
    $chef = Category::query()->where('name', 'Plat du chef')->firstOrFail();

    $this->post(route('admin.categories.save'), ['id' => $chef->id, 'name' => 'Plat du chef', 'position' => 0])->assertSessionHasNoErrors();
    expect(categoryNames())->toBe(['Plat du chef', 'Entrée', 'Dessert', 'Boisson'])
        ->and(Category::query()->orderBy('position')->pluck('position')->all())->toBe([0, 1, 2, 3]);

    $this->post(route('admin.categories.save'), ['name' => 'Les classiques', 'position' => 1])->assertSessionHasNoErrors();
    expect(categoryNames())->toBe(['Plat du chef', 'Les classiques', 'Entrée', 'Dessert', 'Boisson']);

    $this->get(route('admin.card'))->assertOk()->assertSee('1re position (en premier)')->assertSee('5e position (en dernier)');
});

test('categories move one position up or down', function () {
    foreach (['A', 'B', 'C'] as $name) {
        Category::create(['name' => $name, 'position' => 0]);
    }
    $c = Category::query()->where('name', 'C')->firstOrFail();
    $this->post(route('admin.categories.move', $c), ['direction' => 'up'])->assertRedirect(route('admin.card').'#categories');
    expect(categoryNames())->toBe(['A', 'C', 'B']);
    $this->post(route('admin.categories.move', $c), ['direction' => 'up']);
    $this->post(route('admin.categories.move', $c), ['direction' => 'up']);
    expect(categoryNames())->toBe(['C', 'A', 'B']);
    $this->post(route('admin.categories.move', Category::query()->where('name', 'A')->firstOrFail()), ['direction' => 'down']);
    expect(categoryNames())->toBe(['C', 'B', 'A']);
    $this->post(route('admin.categories.move', $c), ['direction' => 'sideways'])->assertSessionHasErrors('direction');
});

test('deleting a category renumbers the remaining ones', function () {
    foreach (['A', 'B', 'C'] as $i => $name) {
        Category::create(['name' => $name, 'position' => $i * 5]);
    }
    $this->delete(route('admin.categories.delete', Category::query()->where('name', 'B')->firstOrFail()));
    expect(Category::query()->orderBy('position')->pluck('position', 'name')->all())->toBe(['A' => 0, 'C' => 1]);
});

test('customers cannot reorder categories', function () {
    $category = Category::create(['name' => 'A']);
    $this->actingAs(User::factory()->create())->post(route('admin.categories.move', $category), ['direction' => 'up'])->assertForbidden();
});

test('menu formulas are placed at the chosen position', function () {
    $first = MenuRule::create(['name' => 'Premier', 'category_key' => 'main,dessert', 'price' => 2000, 'position' => 0]);
    $second = MenuRule::create(['name' => 'Second', 'category_key' => 'starter,main', 'price' => 2000, 'position' => 0]);
    $this->post(route('admin.menu-rules.save', $second->id), ['name' => 'Second', 'categories' => ['starter', 'main'], 'price' => '20', 'available' => 1, 'visible' => 1, 'position' => 0])->assertSessionHasNoErrors();
    expect(MenuRule::query()->orderBy('position')->pluck('id')->all())->toBe([$second->id, $first->id]);
    $this->get(route('admin.menu-rules.edit', $first))->assertOk()->assertSee('2e position (en dernier)');
});

test('the position field keeps its own label next to the product types', function () {
    Category::create(['name' => 'Boissons', 'code' => 'drink']);
    $html = $this->get(route('admin.card'))->assertOk()->getContent();
    expect(substr_count($html, '<label>Position<select name="position">'))->toBe(2);
});
