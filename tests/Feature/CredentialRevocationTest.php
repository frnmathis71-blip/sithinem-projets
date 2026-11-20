<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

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
