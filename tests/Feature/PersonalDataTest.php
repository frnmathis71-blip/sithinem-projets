<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PersonalDataService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    // Friday 18 September 2026, 17:00 in Paris; the restaurant opens on Fridays and Saturdays by default.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['site.force_https' => false]);
    $this->client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $this->admin = User::factory()->create(['role' => 'admin']);
    $slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $nems = Product::create(['name' => 'Nems', 'price' => 650]);
    $this->order = app(OrderService::class)->place($this->client, $slot->id, '06 12 34 56 78', (string) Str::uuid(), ['product:'.$nems->id => 2]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('a customer with a finished order can delete their account, and their details leave the order', function () {
    $this->order->update(['status' => 'completed', 'customer_message' => 'Sans coriandre']);
    $email = $this->client->email;
    $this->actingAs($this->client);

    Livewire::test('pages::settings.delete-user-modal')->set('password', 'password')->call('deleteUser')
        ->assertHasNoErrors()->assertRedirect('/');

    $user = $this->client->fresh();
    expect(Auth::check())->toBeFalse()
        ->and($user->anonymized_at)->not->toBeNull()
        ->and($user->email)->not->toBe($email)
        ->and($user->phone)->toBeNull();
    $order = $this->order->fresh();
    expect($order->customer_name)->toBe(PersonalDataService::ERASED_NAME)
        ->and($order->phone)->toBe('')
        ->and($order->customer_message)->toBeNull()
        ->and($order->total)->toBe(1300);
});

test('an account cannot be deleted while an order is still in progress', function () {
    $this->actingAs($this->client);

    Livewire::test('pages::settings.delete-user-modal')->set('password', 'password')->call('deleteUser')
        ->assertHasErrors('password');

    expect($this->client->fresh()->anonymized_at)->toBeNull();
});

test('the purge anonymises old orders and erases inactive customers only', function () {
    $this->order->update(['status' => 'completed']);
    $recent = User::factory()->create(['last_login_at' => now()->subMonths(2)]);
    $inactive = User::factory()->create(['created_at' => now()->subYears(5), 'last_login_at' => now()->subYears(4)]);

    CarbonImmutable::setTestNow(now()->addMonths(37));
    $this->artisan('restaurant:purge-personal-data')->assertSuccessful();

    expect($this->order->fresh()->customer_name)->toBe(PersonalDataService::ERASED_NAME)
        ->and($this->client->fresh()->anonymized_at)->not->toBeNull()
        ->and($this->admin->fresh()->anonymized_at)->toBeNull()
        ->and($recent->fresh())->toBeNull()
        ->and(User::query()->find($inactive->id))->toBeNull();
});

test('the purge keeps customers active within the retention period', function () {
    $this->order->update(['status' => 'completed']);
    $this->client->forceFill(['last_login_at' => now()])->save();

    $this->artisan('restaurant:purge-personal-data')->assertSuccessful();

    expect($this->client->fresh()->anonymized_at)->toBeNull()
        ->and($this->order->fresh()->customer_name)->not->toBe(PersonalDataService::ERASED_NAME);
});

test('a staff order keeps the phone customer details when the staff account is erased', function () {
    $staffOrder = Order::query()->whereKey($this->order->id)->firstOrFail();
    $staffOrder->update(['user_id' => $this->admin->id, 'source' => 'phone', 'status' => 'completed', 'customer_name' => 'Mme Dupont']);

    app(PersonalDataService::class)->erase($this->admin);

    expect($staffOrder->fresh()->customer_name)->toBe('Mme Dupont')
        ->and($this->admin->fresh()->role)->toBe('client');
});

test('signing in records the last login', function () {
    $this->post(route('login.store'), ['email' => $this->client->email, 'password' => 'password']);

    expect($this->client->fresh()->last_login_at)->not->toBeNull();
});

test('the legal notice is published and linked, and security headers are sent', function () {
    config(['site.siret' => null]);
    $this->get(route('legal-notice'))->assertOk()->assertSee('Directeur de la publication')->assertSee('Document en cours de finalisation');
    $this->get(route('home'))->assertSee(route('legal-notice'))
        ->assertHeader('Content-Security-Policy')
        ->assertHeader('Permissions-Policy');
    $this->get('/sitemap.xml')->assertSee('/mentions-legales');
});

test('the purge removes the e-mail address of old guest orders', function () {
    $slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $guest = app(OrderService::class)->placeAsGuest('Marie', 'Dupont', 'marie@example.com', $slot->id, '06 12 34 56 78', (string) Str::uuid(), ['product:'.Product::query()->value('id') => 1]);
    $guest->update(['status' => 'completed']);
    expect($guest->fresh()->customer_email)->toBe('marie@example.com');

    CarbonImmutable::setTestNow(now()->addMonths(37));
    $this->artisan('restaurant:purge-personal-data')->assertSuccessful();

    expect($guest->fresh())->customer_name->toBe(PersonalDataService::ERASED_NAME)->customer_email->toBeNull();
});
