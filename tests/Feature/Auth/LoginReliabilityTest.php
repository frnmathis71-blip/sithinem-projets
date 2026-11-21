<?php

use App\Models\User;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    Cache::flush();
    config(['site.force_https' => false]);
});

test('emails are stored in lower case whatever the way the account is saved', function () {
    $user = User::factory()->create(['email' => '  Marie.Dupont@Example.COM ']);

    expect($user->fresh()->email)->toBe('marie.dupont@example.com');
});

test('changing the email with capitals in the profile keeps sign-in and password reset working', function () {
    $user = User::factory()->create(['email' => 'marie@example.com']);

    Livewire::actingAs($user)->test('pages::settings.profile')
        ->set('name', 'Marie')
        ->set('email', 'Marie.Dupont@Example.com')
        ->set('current_password', 'password')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    expect($user->fresh()->email)->toBe('marie.dupont@example.com');
    auth()->logout();

    $this->post(route('login.store'), ['email' => 'Marie.Dupont@Example.com', 'password' => 'password'])
        ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs($user->fresh());
    auth()->logout();

    $this->post(route('password.email'), ['email' => 'Marie.Dupont@Example.com'])->assertSessionHasNoErrors();
});

test('the profile refuses an address already used with another case', function () {
    User::factory()->create(['email' => 'pris@example.com']);
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.profile')
        ->set('name', 'Autre')
        ->set('email', 'PRIS@example.com')
        ->call('updateProfileInformation')
        ->assertHasErrors(['email' => 'unique']);
});

test('the admin console command finds the account whatever the case typed', function () {
    $user = User::factory()->create(['email' => 'gerant@example.com']);

    $this->artisan('restaurant:admin', ['email' => 'Gerant@Example.com'])->assertSuccessful();
    expect($user->fresh()->role)->toBe('admin');
});

test('existing addresses saved with capitals are repaired, duplicates left for a manual decision', function () {
    DB::table('users')->insert(['name' => 'A', 'email' => 'Locked.Out@Example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    // MySQL compares emails without case, so it already refuses such duplicates (production on OVH).
    $caseSensitive = DB::getDriverName() !== 'mysql';
    if ($caseSensitive) {
        DB::table('users')->insert([
            ['name' => 'B', 'email' => 'Twice@example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'C', 'email' => 'twice@example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    (require database_path('migrations/2026_11_09_000000_lowercase_user_emails.php'))->up();

    expect(DB::table('users')->pluck('email')->sort()->values()->all())
        ->toBe($caseSensitive ? ['Twice@example.com', 'locked.out@example.com', 'twice@example.com'] : ['locked.out@example.com']);
});

test('too many sign-in attempts show a French page explaining the wait', function () {
    $user = User::factory()->create();
    for ($i = 0; $i < 5; $i++) {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong']);
    }

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong'])
        ->assertStatus(429)->assertSee('Trop de tentatives')->assertSee('Mot de passe oublié');
});

test('an expired form and a forbidden page are explained in French', function () {
    $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden()->assertSee('Accès réservé');
    expect(view('errors.419')->render())->toContain('Page expirée');
});

test('behind a trusted HTTPS proxy pages are served instead of redirecting forever', function () {
    config(['site.force_https' => true, 'app.url' => 'https://restaurant.test', 'trustedproxy.proxies' => '127.0.0.1']);

    $this->get('http://restaurant.test/contact', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()->assertHeader('Strict-Transport-Security');

    config(['trustedproxy.proxies' => null]);
    TrustProxies::flushState();
    $this->get('http://restaurant.test/contact', ['X-Forwarded-Proto' => 'https'])->assertStatus(308);
});

test('an account whose password was hashed outside Laravel can still sign in, or is refused without a 500', function () {
    $user = User::factory()->create(['email' => 'importe@example.com']);
    $foreign = str_replace('$2y$', '$2b$', password_hash('secret-importe', PASSWORD_BCRYPT));
    DB::table('users')->where('id', $user->id)->update(['password' => $foreign]);

    $this->post(route('login.store'), ['email' => 'importe@example.com', 'password' => 'faux'])->assertSessionHasErrors('email');
    $this->post(route('login.store'), ['email' => 'importe@example.com', 'password' => 'secret-importe'])
        ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));
    expect(DB::table('users')->where('id', $user->id)->value('password'))->toStartWith('$2y$');
    auth()->logout();

    foreach ([md5('secret'), 'secret'] as $invalid) {
        DB::table('users')->where('id', $user->id)->update(['password' => $invalid]);
        $this->post(route('login.store'), ['email' => 'importe@example.com', 'password' => 'secret'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
});

test('a signed-in session lasts a full day of inactivity by default', function () {
    // Staff were signed out after 2 hours idle; a session must now survive a whole day.
    expect(config('session.lifetime'))->toBeGreaterThanOrEqual(1440)
        ->and(config('session.expire_on_close'))->toBeFalse();
});
