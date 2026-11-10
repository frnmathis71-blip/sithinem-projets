<?php

use App\Models\User;
use App\Services\RecaptchaService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Cache::flush();
    config(['site.force_https' => false]);
});

function enableRecaptcha(bool $googleSays = true): void
{
    config(['services.recaptcha.site_key' => 'site-key-test', 'services.recaptcha.secret_key' => 'secret-key-test']);
    Http::fake([RecaptchaService::VERIFY_URL => Http::response(['success' => $googleSays])]);
}

test('without keys there is no reCAPTCHA and the forms work as before', function () {
    $this->get(route('login'))->assertOk()->assertDontSee('g-recaptcha');
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
    $this->assertAuthenticated();
});

test('with keys the box is shown on sign-in, sign-up and forgotten password', function () {
    enableRecaptcha();
    foreach (['login', 'register', 'password.request'] as $route) {
        $this->get(route($route))->assertOk()->assertSee('data-sitekey="site-key-test"', false)->assertSee('recaptcha/api.js?hl=fr', false);
    }
});

test('a missing or refused reCAPTCHA blocks sign-in, sign-up and reset emails', function () {
    enableRecaptcha(googleSays: false);
    $user = User::factory()->create();

    $this->from(route('login'))->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('login'))->assertSessionHasErrors('captcha');
    $this->assertGuest();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'g-recaptcha-response' => 'robot'])->assertSessionHasErrors('captcha');
    $this->assertGuest();

    $this->post(route('register.store'), ['name' => 'Bot', 'email' => 'bot@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'g-recaptcha-response' => 'robot'])
        ->assertSessionHasErrors('captcha');
    expect(User::where('email', 'bot@example.com')->exists())->toBeFalse();

    Notification::fake();
    $this->post(route('password.email'), ['email' => $user->email, 'g-recaptcha-response' => 'robot'])->assertSessionHasErrors('captcha');
    Notification::assertNothingSent();
});

test('a solved reCAPTCHA is checked with Google and lets the visitor in', function () {
    enableRecaptcha();
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'g-recaptcha-response' => 'human-token'])
        ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticated();
    Http::assertSent(fn (HttpRequest $request) => $request['secret'] === 'secret-key-test' && $request['response'] === 'human-token');
});

test('if Google cannot be reached, customers are not locked out', function () {
    config(['services.recaptcha.site_key' => 'k', 'services.recaptcha.secret_key' => 's']);
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect(app(RecaptchaService::class)->passes('token', '1.2.3.4'))->toBeTrue()
        ->and(app(RecaptchaService::class)->passes('', '1.2.3.4'))->toBeFalse();
});

test('the hidden trap field stops robots on the sign-in form too', function () {
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'website_url' => 'https://spam.example'])->assertStatus(422);
    $this->assertGuest();
});

test('the password reset email is written in French', function () {
    Notification::fake();
    $user = User::factory()->create();
    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $mail = $notification->toMail($user);
        expect($mail->subject)->toBe('Réinitialisation de votre mot de passe')
            ->and($mail->actionText)->toBe('Choisir un nouveau mot de passe')
            ->and($mail->greeting ?? __('Hello!'))->toBe('Bonjour,');

        return true;
    });
});

test('the test-mail command explains when emails are only written to the log', function () {
    config(['mail.default' => 'log']);
    $this->artisan('restaurant:test-mail', ['email' => 'moi@example.com'])->expectsOutputToContain('MAIL_MAILER=log')->assertFailed();

    config(['mail.default' => 'array']);
    $this->artisan('restaurant:test-mail', ['email' => 'moi@example.com'])->assertFailed();
});
