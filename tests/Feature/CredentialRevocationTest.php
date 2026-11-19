<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

function grantDesktopToken(User $user): void
{
    DB::table('desktop_tokens')->insert(['user_id' => $user->id, 'name' => 'Caisse', 'token_hash' => hash('sha256', Str::random(64)), 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
}

test('resetting a forgotten password signs the Windows workstations out', function () {
    Notification::fake();
    $user = User::factory()->create(['role' => 'admin']);
    $other = User::factory()->create(['role' => 'admin']);
    grantDesktopToken($user);
    grantDesktopToken($other);

    $this->post(route('password.request'), ['email' => $user->email]);
    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $this->post(route('password.update'), ['token' => $notification->token, 'email' => $user->email, 'password' => 'password', 'password_confirmation' => 'password'])
            ->assertSessionHasNoErrors();

        return true;
    });

    expect(DB::table('desktop_tokens')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('desktop_tokens')->where('user_id', $other->id)->count())->toBe(1);
});

test('changing the password signs the Windows workstations out', function () {
    $user = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
    grantDesktopToken($user);
    $this->actingAs($user);

    Livewire::test('pages::settings.security')
        ->set('current_password', 'password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('updatePassword')
        ->assertHasNoErrors();

    expect(DB::table('desktop_tokens')->where('user_id', $user->id)->count())->toBe(0);
});

test('a browser session opened with the old password is closed after a password change', function () {
    $user = User::factory()->create(['password' => Hash::make('old-password')]);
    $oldHash = Auth::guard('web')->hashPasswordForCookie($user->password);
    $this->actingAs($user)->withSession(['password_hash_web' => $oldHash])->get(route('account'))->assertOk();

    $user->forceFill(['password' => Hash::make('new-password')])->save();
    Auth::forgetGuards();

    $this->actingAs($user->refresh())->withSession(['password_hash_web' => $oldHash])->get(route('account'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('the session that changed the password stays signed in', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);

    $this->actingAs($user)->get(route('account'))->assertOk();
    Livewire::test('pages::settings.security')
        ->set('current_password', 'password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('updatePassword')
        ->assertHasNoErrors();

    $this->get(route('account'))->assertOk();
});

test('password reset links use APP_URL, not a forged Host header', function () {
    Notification::fake();
    config(['app.url' => 'https://sithinem.test', 'site.force_https' => true]);
    (new AppServiceProvider(app()))->boot();
    $user = User::factory()->create();

    // With HTTPS enforced, a foreign host never reaches the application: it is sent to APP_URL.
    $this->withServerVariables(['HTTPS' => 'on', 'HTTP_HOST' => 'attaquant.example'])
        ->post('https://attaquant.example/forgot-password', ['email' => $user->email])->assertStatus(308)->assertRedirect('https://sithinem.test/forgot-password');
    Notification::assertNothingSent();

    config(['site.force_https' => false]);
    $this->withServerVariables(['HTTPS' => 'on', 'HTTP_HOST' => 'attaquant.example'])
        ->post('https://attaquant.example/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $url = $notification->toMail($user)->actionUrl;
        expect($url)->toStartWith('https://sithinem.test/reset-password/')->not->toContain('attaquant.example');

        return true;
    });
});
