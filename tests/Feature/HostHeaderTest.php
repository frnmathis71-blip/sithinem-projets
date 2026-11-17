<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Support\Facades\Notification;

// A forged Host header must never reach the links e-mailed to customers or to the restaurant.

test('password reset links are built on APP_URL whatever Host the request carries', function () {
    Notification::fake();
    config(['site.force_https' => true, 'app.url' => 'https://sithinem.test']);
    AppServiceProvider::configureUrls();
    $user = User::factory()->create();

    $this->post('https://evil.example/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $url = $notification->toMail($user)->actionUrl;

        return str_starts_with($url, 'https://sithinem.test/reset-password/') && ! str_contains($url, 'evil.example');
    });
});

test('only the APP_URL domain and its www form are trusted hosts', function () {
    config(['app.url' => 'https://sithinem.test']);
    expect(app(TrustHosts::class)->hosts())->toBe(['^(www\.)?sithinem\.test$']);

    config(['app.url' => 'https://www.sithinem.test']);
    expect(app(TrustHosts::class)->hosts())->toBe(['^(www\.)?sithinem\.test$']);
});

test('requests for a foreign host are refused once trusted hosts are enforced', function () {
    config(['site.force_https' => true, 'app.url' => 'https://sithinem.test']);
    // Laravel skips TrustHosts during tests: enforce it as in production.
    app()->bind(TrustHosts::class, fn ($app) => new class($app) extends TrustHosts
    {
        protected function shouldSpecifyTrustedHosts()
        {
            return true;
        }
    });

    $this->get('https://sithinem.test/cgu')->assertOk();
    $this->get('https://www.sithinem.test/cgu')->assertOk();
    $this->get('https://evil.example/cgu')->assertStatus(400)->assertSee('Demande invalide')->assertDontSee('evil.example');
    $this->get('https://sithinem.test.evil.example/cgu')->assertStatus(400);
    $this->get('https://evilsithinem.test/cgu')->assertStatus(400);
});
