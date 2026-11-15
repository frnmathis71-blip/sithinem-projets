<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\DynamicMenuService;

beforeEach(function () {
    $this->category = Category::create(['name' => 'Plats', 'code' => 'main']);
    $this->admin = User::factory()->create(['role' => 'admin']);
});

test('the footer shows the halal logo and the site no longer mentions ordering 30 minutes ahead', function () {
    foreach ([route('home'), route('menu'), route('cart')] as $url) {
        $this->get($url)->assertOk()->assertSee('images/halal.svg', false)->assertDontSee('30 min')->assertDontSee('30 minutes');
    }
    // The three promises under the home banner were removed too.
    $this->get(route('home'))->assertOk()->assertDontSee('Préparé pour vous')->assertDontSee('Paiement au retrait');
});

test('a dish ticked veggie shows the veggie logo in its description', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'product'), ['name' => 'Bo bun tofu', 'description' => 'Tofu sauté et vermicelles.', 'price' => '12', 'available' => 1, 'category_id' => $this->category->id, 'veggie' => 1])
        ->assertSessionHasNoErrors();
    $this->post(route('admin.catalog.save', 'product'), ['name' => 'Bo bun bœuf', 'description' => 'Bœuf sauté.', 'price' => '13', 'available' => 1, 'category_id' => $this->category->id, 'veggie' => 0])
        ->assertSessionHasNoErrors();

    expect(Product::query()->where('name', 'Bo bun tofu')->value('veggie'))->toBeTrue()
        ->and(Product::query()->where('name', 'Bo bun bœuf')->value('veggie'))->toBeFalse();
    $this->get(route('menu'))->assertOk()
        ->assertSeeInOrder(['Bo bun bœuf', 'Bœuf sauté.', 'Bo bun tofu', 'alt="Veggie"', 'Tofu sauté et vermicelles.'], false);
    expect(substr_count($this->get(route('menu'))->getContent(), 'alt="Veggie"'))->toBe(1);
    $this->get(route('admin.catalog.edit', ['product', Product::query()->where('name', 'Bo bun tofu')->value('id')]))->assertOk()->assertSee('Plat veggie');
});

test('variants can be ticked veggie one by one', function () {
    $this->actingAs($this->admin)->post(route('admin.catalog.save', 'product'), ['name' => 'Riz sauté', 'available' => 1, 'category_id' => $this->category->id, 'has_variants' => 1, 'variants' => [
        ['label' => 'Légumes', 'price' => '9', 'available' => 1, 'veggie' => 1],
        ['label' => 'Poulet', 'price' => '10', 'available' => 1, 'veggie' => 0],
    ]])->assertSessionHasNoErrors();
    $dish = Product::query()->where('name', 'Riz sauté')->whereNull('parent_id')->firstOrFail();
    $vegetables = $dish->variants->firstWhere('variant_label', 'Légumes');

    expect($vegetables->veggie)->toBeTrue()->and($dish->variants->firstWhere('variant_label', 'Poulet')->veggie)->toBeFalse()
        ->and($dish->isVeggie())->toBeFalse();
    $options = collect(app(DynamicMenuService::class)->options())->keyBy('id');
    expect($options[$vegetables->id]['veggie_logo'])->toEndWith('images/veggie.svg')
        ->and($options[$dish->variants->firstWhere('variant_label', 'Poulet')->id]['veggie_logo'])->toBeNull();

    $dish->variants->firstWhere('variant_label', 'Poulet')->update(['veggie' => true]);
    expect($dish->fresh()->isVeggie())->toBeTrue();
});
