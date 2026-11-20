<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the allergen table is public and linked from every customer page', function () {
    $this->get(route('allergens'))->assertOk()
        ->assertSee('Tableau des allergènes')
        ->assertSee('Poké bowl saumon')->assertSee('Crousty poulet')
        ->assertSee('Tiramisu framboise')->assertSee('Fruits à coque')
        ->assertSee('Contient : Arachides')
        ->assertSee('céleri, moutarde, sulfites, lupin, mollusques');

    $this->get(route('terms'))->assertSee(route('allergens'));
    $this->get('/sitemap.xml')->assertSee('/allergenes');
});

test('every dish of the allergen table has one value per allergen', function () {
    foreach (config('allergens.tables') as $table) {
        foreach ($table['dishes'] as $dish => $present) {
            expect($present)->toHaveCount(count($table['allergens']), $dish);
        }
    }
});
