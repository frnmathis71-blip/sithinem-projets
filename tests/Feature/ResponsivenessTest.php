<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\FeaturedProductService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

test('category codes are read once per request and follow category changes at once', function () {
    $main = Category::create(['name' => 'Plats', 'code' => 'main']);
    $products = collect(range(1, 5))->map(fn ($i) => Product::create(['name' => "Plat $i", 'price' => 900, 'category_id' => $main->id]));

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $products->each(fn (Product $product) => expect($product->categoryCode())->toBe('main'));
    $products->each(fn (Product $product) => $product->requiresSide());
    expect($queries)->toBe(1);

    $main->update(['code' => 'chef_main']);
    expect($products->first()->categoryCode())->toBe('chef_main');
});

test('the home page needs a bounded number of queries whatever the size of the menu', function () {
    foreach (['starter', 'main', 'side', 'chef_main', 'dessert', 'drink'] as $code) {
        $category = Category::create(['name' => $code, 'code' => $code]);
        foreach (range(1, 6) as $i) {
            Product::create(['name' => "$code $i", 'price' => 500, 'category_id' => $category->id]);
        }
    }
    $this->get('/')->assertOk();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $this->get('/')->assertOk();

    expect($queries)->toBeLessThan(25);
});

test('popular dishes are counted once, then recounted when an order changes', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    try {
        $category = Category::create(['name' => 'Entrées', 'code' => 'starter']);
        $product = Product::create(['name' => 'Nems', 'price' => 500, 'category_id' => $category->id]);
        $service = app(FeaturedProductService::class);
        expect($service->unitsSold())->toBe([])->and(Cache::has(FeaturedProductService::CACHE_KEY))->toBeTrue();

        $user = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
        $slot = app(SlotService::class)->forDate('2026-09-18')[0]['id'];
        $order = app(OrderService::class)->place($user, $slot, '0612345678', (string) Str::uuid(), ['product:'.$product->id => 3]);
        expect($service->unitsSold())->toBe([$product->id => 3]);

        $order->update(['status' => 'cancelled']);
        expect($service->unitsSold())->toBe([]);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('the committed Livewire and Flux scripts are exactly what PHP would serve', function () {
    // Committed so that hosts deployed without Composer serve them as plain files (see restaurant:publish-assets).
    expect(File::get(public_path('flux/flux.min.js')))->toBe($this->get('/flux/flux.min.js')->streamedContent())
        ->and(File::get(public_path('flux/flux.js')))->toBe($this->get('/flux/flux.js')->streamedContent())
        ->and(File::get(public_path('vendor/livewire/livewire.min.js')))->toBe(File::get(base_path('vendor/livewire/livewire/dist/livewire.min.js')))
        ->and(File::get(public_path('vendor/livewire/livewire.js')))->toBe(File::get(base_path('vendor/livewire/livewire/dist/livewire.js')))
        ->and(File::get(public_path('vendor/livewire/manifest.json')))->toBe(File::get(base_path('vendor/livewire/livewire/dist/manifest.json')));

    // The password "eye" needs fluxInputViewable, defined by the script Flux serves.
    expect(File::get(public_path('flux/flux.min.js')))->toContain('fluxInputViewable');
    $this->get('/login')->assertOk()->assertSee('/vendor/livewire/livewire', false)->assertSee('/flux/flux', false);
});

test('the publish command rebuilds the same files', function () {
    $before = File::get(public_path('flux/flux.min.js')).File::get(public_path('vendor/livewire/livewire.min.js'));
    $this->artisan('restaurant:publish-assets')->assertSuccessful();

    expect(File::get(public_path('flux/flux.min.js')).File::get(public_path('vendor/livewire/livewire.min.js')))->toBe($before);
});

test('the leaked-password check gives up after a few seconds instead of thirty', function () {
    $verifier = app(UncompromisedVerifier::class);

    expect((new ReflectionProperty($verifier, 'timeout'))->getValue($verifier))->toBe(AppServiceProvider::PWNED_TIMEOUT)
        ->and(AppServiceProvider::PWNED_TIMEOUT)->toBeLessThanOrEqual(5);
});

test('phones get a one-line header with a menu button, a short banner and a slim cookie notice', function () {
    $html = $this->get(route('home'))->assertOk()->getContent();
    expect($html)->toContain('data-nav-toggle aria-expanded="false" aria-controls="main-nav"')
        ->toContain('id="main-nav"')
        ->toContain('class="announcement-short"')
        ->toContain('<aside class="cookie-banner" aria-label="Cookies">')
        ->not->toContain('Vos préférences de cookies');
});
