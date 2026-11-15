<?php

use App\Models\Category;
use App\Models\MenuRule;
use App\Models\Offer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->category = Category::create(['name' => 'Desserts', 'code' => 'dessert']);
});

function archivedOrderWith(User $user, string $type, int $id): void
{
    // Slots are unique per date and start time: a random minute collided now and then.
    static $minute = 10;
    $slot = DB::table('time_slots')->insertGetId(['date' => '2026-09-18', 'starts_at' => sprintf('12:%02d:00', $minute++), 'ends_at' => '13:00:00', 'created_at' => now(), 'updated_at' => now()]);
    $order = DB::table('orders')->insertGetId(['number' => Str::random(8), 'user_id' => $user->id, 'time_slot_id' => $slot, 'customer_name' => 'Client', 'phone' => '0600000000', 'total' => 500, 'status' => 'completed', 'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('order_items')->insert(['order_id' => $order, 'item_type' => $type, 'item_id' => $id, 'name' => 'Article', 'composition' => '[]', 'quantity' => 1, 'unit_price' => 500, 'created_at' => now(), 'updated_at' => now()]);
}

test('archive page lists archived products offers and formulas with their order count', function () {
    $product = Product::create(['name' => 'Mochi ancien', 'price' => 450, 'category_id' => $this->category->id]);
    $parent = Product::create(['name' => 'Bubble tea', 'price' => 400, 'has_variants' => true, 'category_id' => $this->category->id]);
    $variant = Product::create(['name' => 'Bubble tea', 'variant_label' => 'Grand', 'parent_id' => $parent->id, 'price' => 500, 'category_id' => $this->category->id]);
    $offer = Offer::create(['name' => 'Offre de rentrée', 'price' => 1500, 'available' => true, 'starts_at' => now()->subWeek()]);
    $rule = MenuRule::create(['name' => 'Formule disparue', 'category_key' => 'main,dessert', 'price' => 2100]);
    $active = Product::create(['name' => 'Toujours en vente', 'price' => 300]);
    archivedOrderWith($this->admin, 'product', $product->id);
    archivedOrderWith($this->admin, 'product', $variant->id);
    archivedOrderWith($this->admin, 'product', $variant->id);
    archivedOrderWith($this->admin, 'dynamic_menu', $rule->id);
    foreach ([$product, $parent, $offer, $rule] as $model) {
        $model->delete();
    }

    $this->actingAs($this->admin)->get(route('admin.archives'))->assertOk()
        ->assertSee(['Mochi ancien', 'Bubble tea', 'Offre de rentrée', 'Formule disparue', 'Dans 1 commande', 'Dans 2 commandes', 'Jamais commandé'])
        ->assertDontSee('Toujours en vente')
        ->assertSee(route('admin.archives.show', ['formula', $rule->id]), false)
        ->assertSee(route('admin.archives.show', ['product', $product->id]), false)
        ->assertSee(route('admin.archives.show', ['offer', $offer->id]), false);
});

test('admin archives a formula, which disappears from sale but keeps its data', function () {
    $rule = MenuRule::create(['name' => 'Formule du midi', 'category_key' => 'main,dessert', 'price' => 2000]);
    $this->actingAs($this->admin)->get(route('admin.menu-rules.edit', $rule))->assertOk()->assertSee('Archiver cette formule');
    $this->delete(route('admin.menu-rules.archive', $rule))->assertRedirect(route('admin.menu-rules'));
    expect(MenuRule::withTrashed()->find($rule->id)->trashed())->toBeTrue()->and(MenuRule::query()->find($rule->id))->toBeNull();
    $this->get(route('admin.menu-rules'))->assertDontSee('Formule du midi');
    $this->get(route('menus.show', $rule->id))->assertNotFound();
});

test('restore button opens the edit form of the archived item, which can be changed then restored', function () {
    $product = Product::create(['name' => 'Perles de coco', 'price' => 450, 'category_id' => $this->category->id]);
    $product->delete();
    $this->actingAs($this->admin)->get(route('admin.archives.show', ['product', $product->id]))->assertOk()
        ->assertSee(['Restaurer Perles de coco', 'Enregistrer et restaurer', route('admin.archives.restore', ['product', $product->id])], false)
        ->assertDontSee('Archiver cet article');

    $this->post(route('admin.archives.restore', ['product', $product->id]), ['name' => 'Perles de coco maison', 'price' => '4,90', 'available' => 1, 'category_id' => $this->category->id])
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.card'));
    $fresh = $product->fresh();
    expect($fresh->trashed())->toBeFalse()->and($fresh->name)->toBe('Perles de coco maison')->and($fresh->price)->toBe(490);
    $this->get(route('admin.archives'))->assertDontSee(route('admin.archives.show', ['product', $product->id]), false)->assertSee('Aucun plat archivé.');
});

test('an archived product keeps its variants when restored', function () {
    $parent = Product::create(['name' => 'Bubble tea', 'price' => 400, 'has_variants' => true, 'category_id' => $this->category->id]);
    $variant = Product::create(['name' => 'Bubble tea', 'variant_label' => 'Grand', 'parent_id' => $parent->id, 'price' => 500, 'category_id' => $this->category->id]);
    $parent->delete();
    $this->actingAs($this->admin)->get(route('admin.archives.show', ['product', $parent->id]))->assertOk()->assertSee('Grand');
    $this->post(route('admin.archives.restore', ['product', $parent->id]), ['name' => 'Bubble tea', 'available' => 1, 'category_id' => $this->category->id, 'has_variants' => 1, 'variants' => [['id' => $variant->id, 'label' => 'Grand', 'price' => '5,50', 'available' => 1]]])
        ->assertSessionHasNoErrors();
    expect($parent->fresh()->trashed())->toBeFalse()->and($variant->fresh()->price)->toBe(550)->and($parent->fresh()->variants)->toHaveCount(1);
});

test('an archived offer and formula are restored with their changes', function () {
    $dessert = Product::create(['name' => 'Mochi', 'price' => 400, 'category_id' => $this->category->id]);
    $offer = Offer::create(['name' => 'Offre d’été', 'price' => 1500, 'available' => true, 'starts_at' => now()->subMonth()]);
    DB::table('offer_items')->insert(['offer_id' => $offer->id, 'product_id' => $dessert->id, 'quantity' => 2]);
    $rule = MenuRule::create(['name' => 'Formule soir', 'category_key' => 'main,dessert', 'price' => 2000]);
    $offer->delete();
    $rule->delete();

    $this->actingAs($this->admin)->get(route('admin.archives.show', ['offer', $offer->id]))->assertOk()->assertSee('Enregistrer et restaurer');
    $this->post(route('admin.archives.restore', ['offer', $offer->id]), ['name' => 'Offre d’été', 'price' => '16', 'available' => 1, 'starts_at' => '2026-12-01T11:00', 'no_end_date' => 1, 'composition' => [$dessert->id => 3]])
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.card'));
    expect($offer->fresh()->trashed())->toBeFalse()->and($offer->fresh()->price)->toBe(1600)
        ->and(DB::table('offer_items')->where('offer_id', $offer->id)->value('quantity'))->toBe(3);

    $this->get(route('admin.archives.show', ['formula', $rule->id]))->assertOk()->assertSee(['Restaurer Formule soir', 'Enregistrer et restaurer la formule']);
    $this->post(route('admin.archives.restore', ['formula', $rule->id]), ['name' => 'Formule du soir', 'categories' => ['main', 'dessert'], 'price' => '22,50', 'available' => 1, 'visible' => 1, 'position' => 0])
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.menu-rules'));
    $fresh = $rule->fresh();
    expect($fresh->trashed())->toBeFalse()->and($fresh->name)->toBe('Formule du soir')->and($fresh->price)->toBe(2250)->and($fresh->version)->toBe(2);
});

test('invalid changes leave the item archived', function () {
    $product = Product::create(['name' => 'Ancien plat', 'price' => 900]);
    $product->delete();
    $this->actingAs($this->admin)->post(route('admin.archives.restore', ['product', $product->id]), ['name' => '', 'price' => 'abc', 'available' => 1])->assertSessionHasErrors(['name', 'price']);
    expect($product->fresh()->trashed())->toBeTrue();
});

test('the usual edit routes do not reach archived items, and active items redirect from the archive form', function () {
    $product = Product::create(['name' => 'Archivé', 'price' => 900]);
    $product->delete();
    $this->actingAs($this->admin)->get(route('admin.catalog.edit', ['product', $product->id]))->assertNotFound();
    $this->post(route('admin.catalog.save', ['product', $product->id]), ['name' => 'Archivé', 'price' => '9', 'available' => 1])->assertNotFound();
    expect($product->fresh()->trashed())->toBeTrue();

    $active = Product::create(['name' => 'Actif', 'price' => 900]);
    $this->get(route('admin.archives.show', ['product', $active->id]))->assertRedirect(route('admin.catalog.edit', ['product', $active->id]));
    $variant = Product::create(['name' => 'Actif', 'variant_label' => 'Petit', 'parent_id' => $active->id, 'price' => 700]);
    $variant->delete();
    $this->get(route('admin.archives.show', ['product', $variant->id]))->assertNotFound();
});

test('customers and guests cannot see or restore archives', function () {
    $rule = MenuRule::create(['name' => 'Formule', 'category_key' => 'main,dessert', 'price' => 2000]);
    $rule->delete();
    $this->get(route('admin.archives'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('admin.archives'))->assertForbidden();
    $this->post(route('admin.archives.restore', ['formula', $rule->id]), ['name' => 'X', 'categories' => ['main'], 'price' => '1', 'available' => 1, 'visible' => 1, 'position' => 0])->assertForbidden();
    $this->delete(route('admin.menu-rules.archive', MenuRule::create(['name' => 'Autre', 'category_key' => 'dessert', 'price' => 900])))->assertForbidden();
    expect($rule->fresh()->trashed())->toBeTrue();
});
