<?php

use App\Models\Category;
use App\Models\Product;

test('each dish description carries a toggle to read it in full on a phone', function () {
    $category = Category::create(['name' => 'Plats', 'code' => 'main']);
    Product::create(['name' => 'Bo bun', 'price' => 1400, 'category_id' => $category->id, 'description' => 'Vermicelles de riz, bœuf sauté à la citronnelle et nems croustillants.']);
    Product::create(['name' => 'Riz', 'price' => 300, 'category_id' => $category->id]);

    $this->get(route('menu'))->assertOk()
        ->assertSee('Vermicelles de riz, bœuf sauté à la citronnelle et nems croustillants.')
        ->assertSee('data-description-toggle aria-expanded="false" aria-label="Lire toute la description" hidden', false);
    // A dish without description gets no toggle.
    expect(substr_count($this->get(route('menu'))->getContent(), 'data-description-toggle'))->toBe(1);
});
