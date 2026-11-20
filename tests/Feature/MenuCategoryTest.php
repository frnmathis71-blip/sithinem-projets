<?php

use App\Models\Category;
use App\Models\MenuCategory;
use App\Models\MenuRule;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    foreach (['starter' => 700, 'main' => 1600, 'chef_main' => 1800, 'side' => 300, 'dessert' => 600] as $code => $price) {
        $category = Category::create(['name' => $code, 'code' => $code]);
        Product::create(['name' => 'Produit '.$code, 'price' => $price, 'category_id' => $category->id]);
    }
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->formula = ['description' => '', 'categories' => ['starter', 'main'], 'price' => '20', 'available' => 1, 'visible' => 1, 'position' => 0];
});

test('without menu categories the formulas are listed directly as before', function () {
    MenuRule::create(['name' => 'Formule historique', 'category_key' => 'main,dessert']);
    $this->get(route('menus.index'))->assertOk()->assertSee('Formule historique')->assertDontSee('menu-tile', false)->assertDontSee('Retour aux catégories');
});

test('customers see category tiles first, then the formulas of the chosen one, with a way back', function () {
    $classic = MenuCategory::create(['name' => 'Formules classiques', 'position' => 1]);
    $chef = MenuCategory::create(['name' => 'Formules plat du chef', 'position' => 0, 'image' => 'catalog/chef.webp']);
    MenuCategory::create(['name' => 'Catégorie vide', 'position' => 2]);
    MenuRule::create(['name' => 'Entrée + Plat', 'category_key' => 'starter,main', 'menu_category_id' => $classic->id]);
    MenuRule::create(['name' => 'Plat du chef + Dessert', 'category_key' => 'chef_main,dessert', 'menu_category_id' => $chef->id]);
    MenuRule::create(['name' => 'Formule masquée', 'category_key' => 'main,dessert', 'menu_category_id' => $classic->id, 'visible' => false]);
    $old = MenuRule::create(['name' => 'Ancienne formule', 'category_key' => 'main,dessert']);

    $this->get(route('menus.index'))->assertOk()
        // Formulas without a category appear directly, after the category tiles, with no "Autres" tile.
        ->assertSeeInOrder(['Formules plat du chef', 'Formules classiques', 'Ancienne formule'])
        ->assertSee(route('menus.show', $old), false)->assertDontSee('>Autres<', false)
        ->assertSee('/storage/catalog/chef.webp')->assertSee('menu-tile-art', false)
        ->assertSee(route('menus.index', ['categorie' => $classic->id]), false)
        ->assertDontSee('Catégorie vide')->assertDontSee('Entrée + Plat');

    $this->get(route('menus.index', ['categorie' => $classic->id]))->assertOk()
        ->assertSee('Entrée + Plat')->assertSee('Retour aux catégories')
        ->assertDontSee('Plat du chef + Dessert')->assertDontSee('Formule masquée')->assertDontSee('Ancienne formule');
    // The former "Autres" link brings back to the tab, where these formulas are listed directly.
    $this->get(route('menus.index', ['categorie' => 'autres']))->assertRedirect(route('menus.index'));
    // An emptied or deleted category brings back to the tiles.
    $this->get(route('menus.index', ['categorie' => 999]))->assertRedirect(route('menus.index'));
    $this->get(route('menus.index', ['categorie' => 'n’importe quoi']))->assertRedirect(route('menus.index'));
});

test('the formula page leads back to its category', function () {
    $classic = MenuCategory::create(['name' => 'Formules classiques']);
    $rule = MenuRule::create(['name' => 'Entrée + Plat', 'category_key' => 'starter,main', 'menu_category_id' => $classic->id]);
    $old = MenuRule::create(['name' => 'Ancienne formule', 'category_key' => 'starter,main']);
    $this->get(route('menus.show', $rule))->assertOk()->assertSee(route('menus.index', ['categorie' => $classic->id]), false);
    $this->get(route('menus.show', $old))->assertOk()->assertSee('href="'.route('menus.index').'"', false);
});

test('the manager creates a category from the formula form, with an optional photo', function () {
    Storage::fake('public');
    $this->actingAs($this->admin)->get(route('admin.menu-rules.create'))->assertOk()->assertSee('+ Nouvelle catégorie')->assertSee('Aucune : directement dans l’onglet Menus');

    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Entrée + Plat', 'menu_category' => 'new', 'new_category_name' => '  Formules classiques ', 'new_category_image' => UploadedFile::fake()->image('tuile.jpg', 800, 600)])->assertSessionHasNoErrors();
    $category = MenuCategory::query()->sole();
    expect($category->name)->toBe('Formules classiques')->and($category->image)->not->toBeNull();
    Storage::disk('public')->assertExists($category->image);
    expect(MenuRule::where('name', 'Entrée + Plat')->sole()->menu_category_id)->toBe($category->id);

    // Without photo, then reusing an existing category.
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Plat du chef + Dessert', 'categories' => ['chef_main', 'dessert'], 'menu_category' => 'new', 'new_category_name' => 'Formules plat du chef'])->assertSessionHasNoErrors();
    $chef = MenuCategory::where('name', 'Formules plat du chef')->sole();
    expect($chef->image)->toBeNull()->and($chef->position)->toBe(1);
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Plat + Dessert', 'categories' => ['main', 'dessert'], 'menu_category' => (string) $category->id])->assertSessionHasNoErrors();
    expect(MenuRule::where('menu_category_id', $category->id)->count())->toBe(2);

    // The form preselects the requested category, or else the first one.
    $this->get(route('admin.menu-rules.create', ['categorie' => $chef->id]))->assertOk()->assertSee('<option value="'.$chef->id.'" selected', false);
    $this->get(route('admin.menu-rules.create'))->assertOk()->assertSee('<option value="'.$category->id.'" selected', false);
});

test('a new category needs a free name and a formula can leave its category', function () {
    $classic = MenuCategory::create(['name' => 'Formules classiques']);
    $this->actingAs($this->admin);
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Sans nom', 'menu_category' => 'new', 'new_category_name' => ''])->assertSessionHasErrors('new_category_name');
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Doublon', 'menu_category' => 'new', 'new_category_name' => 'Formules classiques'])->assertSessionHasErrors('new_category_name');
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Réservé', 'menu_category' => 'new', 'new_category_name' => 'Autres'])->assertSessionHasErrors('new_category_name');
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Disparue', 'menu_category' => '999'])->assertSessionHasErrors('menu_category');
    expect(MenuRule::count())->toBe(0)->and(MenuCategory::count())->toBe(1);

    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'Entrée + Plat', 'menu_category' => (string) $classic->id])->assertSessionHasNoErrors();
    $rule = MenuRule::sole();
    // A form without the field keeps the category; an empty choice moves the formula to "Autres".
    $this->post(route('admin.menu-rules.save', $rule), [...$this->formula, 'name' => 'Entrée + Plat'])->assertSessionHasNoErrors();
    expect($rule->fresh()->menu_category_id)->toBe($classic->id);
    $this->post(route('admin.menu-rules.save', $rule), [...$this->formula, 'name' => 'Entrée + Plat', 'menu_category' => ''])->assertSessionHasNoErrors();
    expect($rule->fresh()->menu_category_id)->toBeNull();
});

test('formula positions are ranks within their category', function () {
    $classic = MenuCategory::create(['name' => 'Formules classiques']);
    $chef = MenuCategory::create(['name' => 'Formules plat du chef', 'position' => 1]);
    $this->actingAs($this->admin);
    foreach (['A', 'B'] as $name) {
        $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => $name, 'menu_category' => (string) $classic->id, 'position' => 9])->assertSessionHasNoErrors();
    }
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'C', 'menu_category' => (string) $chef->id, 'position' => 9])->assertSessionHasNoErrors();
    $this->post(route('admin.menu-rules.save'), [...$this->formula, 'name' => 'D', 'menu_category' => (string) $classic->id, 'position' => 0])->assertSessionHasNoErrors();
    expect(MenuRule::where('menu_category_id', $classic->id)->orderBy('position')->pluck('name')->all())->toBe(['D', 'A', 'B'])
        ->and(MenuRule::where('name', 'C')->sole()->position)->toBe(0);
    $this->get(route('menus.index', ['categorie' => $classic->id]))->assertSeeInOrder(['D', 'A', 'B']);
});

test('the manager renames, illustrates and reorders categories from the formulas page', function () {
    Storage::fake('public');
    $first = MenuCategory::create(['name' => 'Formules classiques', 'position' => 0]);
    $second = MenuCategory::create(['name' => 'Formules plat du chef', 'position' => 1]);
    MenuRule::create(['name' => 'Entrée + Plat', 'category_key' => 'starter,main', 'menu_category_id' => $first->id]);
    MenuRule::create(['name' => 'Ancienne formule', 'category_key' => 'starter,main']);
    $this->actingAs($this->admin)->get(route('admin.menu-rules'))->assertOk()
        ->assertSeeInOrder(['Formules classiques', 'Entrée + Plat', 'Formules plat du chef', 'Aucune formule dans cette catégorie', 'Directement dans l’onglet Menus', 'Ancienne formule']);

    $this->post(route('admin.menu-categories.save', $second), ['name' => 'Les formules du chef', 'image' => UploadedFile::fake()->image('chef.png', 600, 400)])->assertSessionHasNoErrors();
    $second->refresh();
    expect($second->name)->toBe('Les formules du chef')->and($second->image)->not->toBeNull()->and($second->position)->toBe(1);
    $this->post(route('admin.menu-categories.save', $second), ['name' => 'Formules classiques'])->assertSessionHasErrors('name');
    $this->post(route('admin.menu-categories.save', $second), ['name' => 'Les formules du chef', 'remove_image' => 1])->assertSessionHasNoErrors();
    expect($second->fresh()->image)->toBeNull();

    $this->post(route('admin.menu-categories.move', $second), ['direction' => 'up'])->assertSessionHasNoErrors();
    expect(MenuCategory::orderBy('position')->pluck('id')->all())->toBe([$second->id, $first->id]);
    $this->post(route('admin.menu-categories.save', $second), ['name' => 'Les formules du chef', 'position' => 1])->assertSessionHasNoErrors();
    expect(MenuCategory::orderBy('position')->pluck('id')->all())->toBe([$first->id, $second->id]);
});

test('deleting a category that still has formulas asks for a confirmation and keeps the formulas', function () {
    $category = MenuCategory::create(['name' => 'Formules classiques']);
    $empty = MenuCategory::create(['name' => 'Vide', 'position' => 1]);
    $rule = MenuRule::create(['name' => 'Entrée + Plat', 'category_key' => 'starter,main', 'menu_category_id' => $category->id]);
    $archived = MenuRule::create(['name' => 'Archivée', 'category_key' => 'starter,main', 'menu_category_id' => $category->id]);
    $archived->delete();
    $this->actingAs($this->admin)->get(route('admin.menu-categories.edit', $category))->assertOk()->assertSee('Oui, supprimer « Formules classiques »');
    $this->get(route('admin.menu-categories.edit', $empty))->assertOk()->assertDontSee('Oui, supprimer');

    $this->delete(route('admin.menu-categories.delete', $category))->assertSessionHasErrors('menu_category');
    expect($category->fresh())->not->toBeNull();

    $this->delete(route('admin.menu-categories.delete', $category), ['confirmed' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');
    expect(MenuCategory::find($category->id))->toBeNull()
        ->and($rule->fresh()->menu_category_id)->toBeNull()
        ->and(MenuRule::withTrashed()->find($archived->id)->menu_category_id)->toBeNull();
    // An empty category goes without confirmation.
    $this->delete(route('admin.menu-categories.delete', $empty))->assertSessionHasNoErrors();
    expect(MenuCategory::count())->toBe(0);
    $this->get(route('menus.index'))->assertSee('Entrée + Plat');
});

test('menu categories are reserved to administrators', function () {
    $category = MenuCategory::create(['name' => 'Formules classiques']);
    $client = User::factory()->create();
    $this->actingAs($client)->post(route('admin.menu-categories.save', $category), ['name' => 'Piraté'])->assertForbidden();
    $this->delete(route('admin.menu-categories.delete', $category), ['confirmed' => 1])->assertForbidden();
    expect($category->fresh()->name)->toBe('Formules classiques');
});

test('inactive or hidden formulas are flagged in red on the formulas page', function () {
    MenuRule::create(['name' => 'Formule visible', 'category_key' => 'starter,main']);
    MenuRule::create(['name' => 'Formule masquée', 'category_key' => 'starter,main', 'available' => false, 'visible' => false]);
    $this->actingAs($this->admin)->get(route('admin.menu-rules'))->assertOk()
        ->assertSee('<span class="badge">Active</span>', false)
        ->assertSee('<span class="badge">Visible dans Menus</span>', false)
        ->assertSee('<span class="badge danger">Inactive</span>', false)
        ->assertSee('<span class="badge danger">Masquée dans Menus</span>', false);
});

test('each category has a visible button leading to its edit page, where a photo can be added', function () {
    Storage::fake('public');
    $category = MenuCategory::create(['name' => 'Formule : Les classiques']);
    $this->actingAs($this->admin)->get(route('admin.menu-rules'))->assertOk()
        ->assertSee(route('admin.menu-categories.edit', $category), false)->assertSee('Modifier · ajouter une photo');
    $this->get(route('admin.menu-categories.edit', $category))->assertOk()
        ->assertSee('Ajouter une photo')->assertSee('name="image"', false)->assertSee('enctype="multipart/form-data"', false);
    $this->from(route('admin.menu-categories.edit', $category))
        ->post(route('admin.menu-categories.save', $category), ['name' => 'Formule : Les classiques', 'position' => 0, 'image' => UploadedFile::fake()->image('tuile.jpg', 800, 600)])
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.menu-rules').'#categorie-'.$category->id);
    expect($category->fresh()->image)->not->toBeNull();
    $this->get(route('admin.menu-rules'))->assertSee('Modifier (nom, photo)')->assertSee(Storage::disk('public')->url($category->fresh()->image));
    $this->get(route('admin.menu-categories.edit', $category))->assertSee('Changer la photo')->assertSee('Retirer la photo');
    $this->get(route('admin.menu-categories.edit', 999))->assertNotFound();
});
