<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;

beforeEach(function () {
    $this->chef = Category::create(['name' => 'Plats du chef', 'code' => 'chef_main', 'position' => 1]);
    $this->desserts = Category::create(['name' => 'Desserts', 'code' => 'dessert', 'position' => 2]);
    $this->admin = User::factory()->create(['role' => 'admin']);
});

test('a dish keeps its type but is listed under the category chosen for display', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'product'), ['name' => 'Mochi du chef', 'price' => '6,50', 'available' => 1, 'category_id' => $this->chef->id, 'display_category_id' => $this->desserts->id])
        ->assertSessionHasNoErrors();
    $mochi = Product::query()->where('name', 'Mochi du chef')->firstOrFail();
    Product::create(['name' => 'Tempura du chef', 'price' => 1400, 'category_id' => $this->chef->id]);

    expect($mochi->categoryCode())->toBe('chef_main')->and($mochi->includesSide())->toBeTrue()->and($mochi->displayCategoryId())->toBe($this->desserts->id);
    // The page also embeds every product as JSON for its dialogs: check the listed dishes, not the raw HTML.
    $listed = fn (array $names) => fn ($items) => $items->pluck('name')->all() === $names;
    $this->get(route('menu', ['category' => $this->desserts->id]))->assertOk()->assertViewHas('items', $listed(['Mochi du chef']));
    $this->get(route('menu', ['category' => $this->chef->id]))->assertOk()->assertViewHas('items', $listed(['Tempura du chef']));
    $this->get(route('menu'))->assertOk()->assertViewHas('items', $listed(['Tempura du chef', 'Mochi du chef']));
    $this->get(route('admin.card'))->assertOk()->assertSeeInOrder(['Plats du chef', 'Tempura du chef', 'Desserts', 'Mochi du chef']);
    $this->get(route('admin.catalog.edit', ['product', $mochi->id]))->assertOk()->assertSee('Afficher dans la catégorie');
});

test('variants follow the display category of their dish', function () {
    $parent = Product::create(['name' => 'Bubble tea', 'price' => 400, 'has_variants' => true, 'category_id' => $this->chef->id, 'display_category_id' => $this->desserts->id]);
    $variant = Product::create(['name' => 'Bubble tea', 'variant_label' => 'Grand', 'parent_id' => $parent->id, 'price' => 500, 'category_id' => $this->chef->id]);

    expect($variant->displayCategoryId())->toBe($this->desserts->id);
});

test('clearing the display category lists the dish under its type again', function () {
    $mochi = Product::create(['name' => 'Mochi du chef', 'price' => 650, 'category_id' => $this->chef->id, 'display_category_id' => $this->desserts->id]);
    $this->actingAs($this->admin)->post(route('admin.catalog.save', ['product', $mochi->id]), ['name' => 'Mochi du chef', 'price' => '6,50', 'available' => 1, 'category_id' => $this->chef->id, 'display_category_id' => ''])
        ->assertSessionHasNoErrors();

    expect($mochi->fresh()->display_category_id)->toBeNull()->and($mochi->fresh()->displayCategoryId())->toBe($this->chef->id);
});

test('an unknown display category is refused', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'product'), ['name' => 'Mochi', 'price' => '6,50', 'available' => 1, 'category_id' => $this->chef->id, 'display_category_id' => 999999])
        ->assertSessionHasErrors('display_category_id');
});

test('deleting the display category keeps the dish on sale under its type', function () {
    $mochi = Product::create(['name' => 'Mochi du chef', 'price' => 650, 'category_id' => $this->chef->id, 'display_category_id' => $this->desserts->id]);
    $this->actingAs($this->admin)->delete(route('admin.categories.delete', $this->desserts))->assertSessionHasNoErrors();

    $fresh = $mochi->fresh();
    expect($fresh->display_category_id)->toBeNull()->and($fresh->available)->toBeTrue()->and($fresh->displayCategoryId())->toBe($this->chef->id);
});
