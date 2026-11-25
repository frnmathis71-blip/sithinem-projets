<?php

use App\Mail\EmailAddressChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

// Regression tests for the security audit of November 2026.

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['services.phone_verification.enabled' => false]);
    $this->product = Product::query()->create(['name' => 'Nems', 'price' => 1000, 'available' => true]);
    $this->slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $this->guest = fn (array $data = []) => ['slot_id' => $this->slot->id, 'first_name' => 'Marie', 'last_name' => 'Dupont', 'email' => 'marie@example.com', 'phone' => '06 12 34 56 78', 'idempotency_key' => (string) Str::uuid(), ...$data];
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('the Windows application is gone: no desktop API and no desktop tokens', function () {
    $this->postJson('/api/desktop/session', ['email' => 'a@example.com', 'password' => 'x'])->assertNotFound();
    expect(Schema::hasTable('desktop_tokens'))->toBeFalse();
});

test('an e-mail sent as an array is refused, not answered with a server error', function () {
    $this->post('/login', ['email' => ['x@example.com'], 'password' => 'secret'])->assertRedirect()->assertSessionHasErrors('email');
});

test('changing the e-mail address needs the current password and warns the previous address', function () {
    Mail::fake();
    $user = User::factory()->create(['email' => 'avant@example.com']);
    $this->actingAs($user);

    Livewire::test('pages::settings.profile')->set('email', 'pirate@example.com')->call('updateProfileInformation')
        ->assertHasErrors(['current_password' => 'required']);
    Livewire::test('pages::settings.profile')->set('email', 'pirate@example.com')->set('current_password', 'mauvais')->call('updateProfileInformation')
        ->assertHasErrors(['current_password']);
    expect($user->fresh()->email)->toBe('avant@example.com');
    Mail::assertNothingSent();

    Livewire::test('pages::settings.profile')->set('email', 'apres@example.com')->set('current_password', 'password')->call('updateProfileInformation')
        ->assertHasNoErrors();
    expect($user->fresh()->email)->toBe('apres@example.com');
    Mail::assertSent(EmailAddressChanged::class, fn (EmailAddressChanged $mail) => $mail->hasTo('avant@example.com') && $mail->newEmail === 'apres@example.com');
});

test('changing only the name does not ask for the password', function () {
    $user = User::factory()->create();
    Livewire::actingAs($user)->test('pages::settings.profile')->set('name', 'Nouveau')->call('updateProfileInformation')->assertHasNoErrors();
    expect($user->fresh()->name)->toBe('Nouveau');
});

test('verification codes are only sent to French numbers', function () {
    config(['services.phone_verification.enabled' => true, 'services.phone_verification.simulate' => false, 'services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sms_sender' => 'Sithinem']);
    Http::fake(['*' => Http::response(['status' => 'pending'])]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('phone.send'), ['phone' => '+882 1234 5678'])
        ->assertSessionHasErrors(['phone' => 'La vérification par SMS est réservée aux numéros français (métropole et outre-mer).']);
    Http::assertNothingSent();

    $this->actingAs($user)->post(route('phone.send'), ['phone' => '0262 12 34 56'])->assertSessionHasNoErrors();
    Http::assertSentCount(1);
});

test('another browser presenting a guest order key does not get that order', function () {
    $key = (string) Str::uuid();
    $cart = ['product:'.$this->product->id => 1];
    $this->withSession(['cart' => $cart])->post(route('orders.store'), ($this->guest)(['idempotency_key' => $key]))->assertSessionHasNoErrors();
    $order = Order::query()->sole();

    // The same browser submitting twice gets its order back.
    $this->withSession(['cart' => $cart])->post(route('orders.store'), ($this->guest)(['idempotency_key' => $key]))->assertRedirect(route('orders.confirmation', $order));

    $this->flushSession();
    $this->withSession(['cart' => $cart])->post(route('orders.store'), ($this->guest)(['idempotency_key' => $key, 'first_name' => 'Autre']))
        ->assertRedirect(route('cart'))->assertSessionHasErrors('cart');
    $this->get(route('orders.confirmation', $order))->assertNotFound();
    expect(Order::query()->count())->toBe(1);
});

test('removing items judges the order discount again and the total never goes below zero', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $soda = Product::query()->create(['name' => 'Soda', 'price' => 200, 'available' => true]);
    Promotion::create(['name' => '5 € dès 30 €', 'type' => 'order', 'value_type' => 'amount', 'value' => 500, 'min_total' => 3000]);
    $this->withSession(['cart' => ['product:'.$this->product->id => 3, 'product:'.$soda->id => 1]])->post(route('orders.store'), ($this->guest)())->assertSessionHasNoErrors();
    $order = Order::query()->sole();
    expect($order->total)->toBe(3200 - 500);

    $discount = $order->items()->where('item_type', 'promotion')->sole();
    expect(fn () => app(OrderService::class)->removeItem($order, $admin, $discount->id))->toThrow(ValidationException::class);

    $nems = $order->items()->where('item_type', 'product')->where('item_id', $this->product->id)->sole();
    app(OrderService::class)->removeItem($order, $admin, $nems->id);
    $order->refresh();
    // 2 € left: below the 30 € minimum, the 5 € discount is gone.
    expect($order->total)->toBe(200)->and($order->items()->where('item_type', 'promotion')->count())->toBe(0);
});

test('a discount still earned after removing an item is kept', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $soda = Product::query()->create(['name' => 'Soda', 'price' => 200, 'available' => true]);
    Promotion::create(['name' => '5 € dès 30 €', 'type' => 'order', 'value_type' => 'amount', 'value' => 500, 'min_total' => 3000]);
    $this->withSession(['cart' => ['product:'.$this->product->id => 4, 'product:'.$soda->id => 1]])->post(route('orders.store'), ($this->guest)())->assertSessionHasNoErrors();
    $order = Order::query()->sole();

    app(OrderService::class)->removeItem($order, $admin, $order->items()->where('item_id', $soda->id)->where('item_type', 'product')->sole()->id);
    expect($order->fresh()->total)->toBe(4000 - 500)->and($order->items()->where('item_type', 'promotion')->count())->toBe(1);
});

function adminWithTwoFactor(bool $enabled): User
{
    $admin = User::factory()->create(['role' => 'admin']);
    if ($enabled) {
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])), 'two_factor_confirmed_at' => now()])->save();
    }

    return $admin;
}

test('the back-office requires a confirmed two-factor authentication', function () {
    config(['site.admin_two_factor' => true]);
    $admin = adminWithTwoFactor(false);

    $this->actingAs($admin)->get('/admin')->assertRedirect(route('admin.security'));
    $this->actingAs($admin)->get('/admin/paiements')->assertRedirect(route('admin.security'));
    $this->actingAs($admin)->getJson(route('admin.feed'))->assertForbidden();

    // Set up but not confirmed yet: still closed.
    $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();
    $this->actingAs($admin)->get('/admin')->assertRedirect(route('admin.security'));

    $this->actingAs(adminWithTwoFactor(true))->get('/admin')->assertOk();
    // Customers are still simply refused, the security page included.
    $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.security'))->assertForbidden();
});

test('two-factor authentication is optional for administrators by default', function () {
    config(['site.admin_two_factor' => false]);
    $admin = adminWithTwoFactor(false);

    $this->actingAs($admin)->get('/admin')->assertOk();
    $this->actingAs($admin)->getJson(route('admin.feed'))->assertOk();
    // It can still be enabled from the security page, which says it is optional.
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.security'))
        ->assertOk()->assertSee('Facultative, mais recommandée')->assertSee('Commencer l’activation')->assertDontSee('Obligatoire pour accéder');
    // Those who enabled it keep it.
    $this->actingAs(adminWithTwoFactor(true))->get('/admin')->assertOk();
});

test('an administrator enables two-factor authentication from the back-office', function () {
    config(['site.admin_two_factor' => true]);
    $admin = adminWithTwoFactor(false);
    $this->actingAs($admin);

    // The page asks for the password first, like Fortify's own routes.
    $this->get(route('admin.security'))->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->get(route('admin.security'))->assertOk()->assertSee('Obligatoire pour accéder à l’administration')->assertSee('Commencer l’activation');
    $this->post(route('admin.security.enable'))->assertRedirect(route('admin.security'));
    $secret = decrypt($admin->fresh()->two_factor_secret);
    $this->get(route('admin.security'))->assertOk()->assertSee('<svg', false)->assertSee(trim(chunk_split($secret, 4, ' ')));

    $this->post(route('admin.security.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
    expect($admin->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();

    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $this->post(route('admin.security.confirm'), ['code' => $code])->assertRedirect(route('admin.security'));
    expect($admin->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
    // The recovery codes are shown once, right after the activation.
    $codes = $admin->fresh()->recoveryCodes();
    $this->get(route('admin.security'))->assertOk()->assertSee($codes[0])->assertSee('Double authentification active');
    $this->get(route('admin.security'))->assertOk()->assertDontSee($codes[0]);
    $this->get('/admin')->assertOk();

    $this->post(route('admin.security.codes'))->assertRedirect(route('admin.security'));
    $fresh = $admin->fresh()->recoveryCodes();
    expect($fresh)->not->toBe($codes);
    $this->get(route('admin.security'))->assertSee($fresh[0]);

    $this->delete(route('admin.security.disable'))->assertRedirect(route('admin.security'));
    expect($admin->fresh()->two_factor_secret)->toBeNull();
    $this->get('/admin')->assertRedirect(route('admin.security'));
});

test('the account security page sends administrators to the back-office for two-factor authentication', function () {
    $admin = adminWithTwoFactor(true);
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))->assertOk()->assertSee('Gérer la double authentification')->assertSee(route('admin.security'));
    Livewire::actingAs($admin)->test('pages::settings.security')->call('disable')->assertForbidden();
    expect($admin->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    // Customers keep managing it on that page.
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))->assertOk()->assertDontSee('Gérer la double authentification');
});

test('granting the admin role reminds that two-factor authentication is required', function () {
    config(['site.admin_two_factor' => true]);
    User::factory()->create(['email' => 'gerant@example.com']);
    $this->artisan('restaurant:admin', ['email' => 'gerant@example.com'])
        ->expectsOutputToContain('double authentification')->assertSuccessful();
});

test('adding an item judges the order discount again', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    Promotion::create(['name' => '5 € dès 30 €', 'type' => 'order', 'value_type' => 'amount', 'value' => 500, 'min_total' => 3000]);
    $this->withSession(['cart' => ['product:'.$this->product->id => 2]])->post(route('orders.store'), ($this->guest)())->assertSessionHasNoErrors();
    $order = Order::query()->sole();
    expect($order->total)->toBe(2000);

    app(OrderService::class)->addItem($order, $admin, 'product:'.$this->product->id, 1);
    expect($order->fresh()->total)->toBe(3000 - 500)->and($order->items()->where('item_type', 'promotion')->count())->toBe(1);
});
