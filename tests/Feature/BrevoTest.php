<?php

use App\Mail\EmailAddressChanged;
use App\Models\User;
use App\Services\BrevoService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sender_email' => 'contact@sithinem.test', 'services.brevo.sender_name' => 'Sithinem']);
});

test('the password reset link uses the Brevo template when one is set', function () {
    config(['services.brevo.templates.password_reset' => '12']);
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<1@brevo>'], 201)]);
    Notification::fake();
    $user = User::factory()->create(['email' => 'client@example.com', 'name' => 'Martin']);

    $this->post(route('password.email'), ['email' => 'client@example.com'])->assertSessionHasNoErrors();

    Notification::assertNothingSent();
    Http::assertSent(function (HttpRequest $request) use ($user) {
        return $request->url() === 'https://api.brevo.com/v3/smtp/email' && $request->hasHeader('api-key', 'xkeysib-test')
            && $request['templateId'] === 12 && $request['to'] === [['email' => $user->email, 'name' => 'Martin']]
            && $request['sender'] === ['email' => 'contact@sithinem.test', 'name' => 'Sithinem']
            && str_contains($request['params']['reset_url'], '/reset-password/') && str_contains($request['params']['reset_url'], 'email=client%40example.com')
            && $request['params']['name'] === 'Martin' && $request['params']['expire_minutes'] === 60;
    });
});

test('without a template the usual Laravel reset e-mail is sent', function () {
    Http::fake();
    Notification::fake();
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class);
    Http::assertNothingSent();
});

test('a Brevo failure shows a generic message and logs nothing personal', function () {
    config(['services.brevo.templates.password_reset' => '12']);
    Http::fake(['*' => Http::response(['code' => 'unauthorized', 'message' => 'Key not found'], 401)]);
    Log::spy();
    $user = User::factory()->create(['email' => 'client@example.com']);

    $this->post(route('password.email'), ['email' => $user->email])
        ->assertSessionHasErrors(['email' => 'L’e-mail n’a pas pu être envoyé. Réessayez dans quelques minutes.']);
    Log::shouldHaveReceived('warning')->with('Brevo request refused', ['endpoint' => '/smtp/email', 'status' => 401, 'code' => 'unauthorized']);
    Log::shouldNotHaveReceived('warning', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), 'client@example.com') || str_contains(json_encode($context), 'xkeysib'));
});

test('the e-mail change notice uses its Brevo template, or the Mailable without one', function (?string $template) {
    config(['services.brevo.templates.email_changed' => $template]);
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<1@brevo>'], 201)]);
    Mail::fake();
    $user = User::factory()->create(['email' => 'avant@example.com']);

    Livewire::actingAs($user)->test('pages::settings.profile')->set('email', 'apres@example.com')->set('current_password', 'password')
        ->call('updateProfileInformation')->assertHasNoErrors();

    if ($template) {
        Mail::assertNothingSent();
        Http::assertSent(fn (HttpRequest $request) => $request['templateId'] === 7 && $request['to'][0]['email'] === 'avant@example.com' && $request['params']['new_email'] === 'apres@example.com');
    } else {
        Mail::assertSent(EmailAddressChanged::class);
        Http::assertNothingSent();
    }
})->with(['template' => '7', 'none' => null]);

test('the brevo mailer sends Laravel e-mails through the Brevo API', function () {
    config(['mail.default' => 'brevo']);
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<1@brevo>'], 201)]);

    Mail::to('client@example.com', 'Client')->send(new EmailAddressChanged('Client', 'nouveau@example.com'));

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.brevo.com/v3/smtp/email'
        && $request['to'] === [['email' => 'client@example.com', 'name' => 'Client']]
        && $request['subject'] === 'L’adresse e-mail de votre compte Sithinem a été modifiée'
        && str_contains($request['htmlContent'], 'nouveau@example.com') && ! isset($request['templateId']));
});

test('the SMS sender must respect Brevo limits', function (string $sender, bool $valid) {
    config(['services.brevo.sms_sender' => $sender]);
    expect(app(BrevoService::class)->smsConfigured())->toBe($valid);
})->with([
    ['Sithinem', true],
    ['Sithinem123', true],
    ['SithinemResto', false],
    ['Sithi nem', false],
    ['33612345678', true],
    ['', false],
]);
