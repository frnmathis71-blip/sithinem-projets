<?php

use App\Models\User;
use App\Services\OrderService;
use App\Services\PhoneVerificationService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    config(['services.phone_verification.enabled' => true]);
    config(['services.phone_verification.simulate' => false]);
    Cache::flush();
    Http::preventStrayRequests();
    config(['services.brevo.api_key' => 'xkeysib-test', 'services.brevo.sms_sender' => 'Sithinem']);
    $this->user = User::factory()->create();
});

test('phone verification requires authentication', function () {
    $this->get(route('phone.show'))->assertRedirect(route('login'));
    $this->post(route('phone.send'), ['phone' => '0612345678'])->assertRedirect(route('login'));
    Http::assertNothingSent();
});

/** The code of the last verification SMS faked through Brevo. */
function sentCode(): string
{
    $codes = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn ($request) => str_ends_with($request->url(), '/transactionalSMS/sms'))->map(fn ($request) => preg_match('/\b(\d{6})\b/', (string) $request['content'], $m) ? $m[1] : null)->filter();

    return (string) $codes->last();
}

test('a pending phone is normalized and approved only with the code sent by SMS', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $this->actingAs($this->user)->get(route('phone.show'))->assertRedirect(route('account').'#telephone');
    $this->withSession(['cart' => ['product:1' => 2]])->post(route('phone.send'), ['phone' => '06 12 34 56 78'])->assertSessionHasNoErrors();
    expect($this->user->fresh()->pending_phone)->toBe('+33612345678');
    expect($this->user->fresh()->phone_verified_at)->toBeNull();
    $code = sentCode();
    expect($code)->toMatch('/^\d{6}$/');
    Http::assertSent(fn ($request) => $request->url() === 'https://api.brevo.com/v3/transactionalSMS/sms' && $request->hasHeader('api-key', 'xkeysib-test')
        && $request['recipient'] === '33612345678' && $request['sender'] === 'Sithinem' && $request['type'] === 'transactional');
    $wrong = $code === '000000' ? '111111' : '000000';
    $this->post(route('phone.check'), ['code' => $wrong])->assertSessionHasErrors('code');
    $this->post(route('phone.check'), ['code' => $code, 'phone' => '+33799999999'])->assertRedirect(route('account').'#telephone')->assertSessionHas('cart', ['product:1' => 2]);
    $user = $this->user->fresh();
    expect($user->phone)->toBe('+33612345678')->and($user->phone_verified_at)->not->toBeNull()->and($user->pending_phone)->toBeNull();
    Http::assertSentCount(1);
});

test('wrong expired and exhausted codes never verify the phone', function ($mode) {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $this->actingAs($this->user)->post(route('phone.send'), ['phone' => '0612345678'])->assertSessionHasNoErrors();
    $code = sentCode();
    $wrong = $code === '000000' ? '111111' : '000000';
    if ($mode === 'expired') {
        $this->travel(PhoneVerificationService::CODE_TTL_MINUTES + 1)->minutes();
    }
    if ($mode === 'exhausted') {
        $service = app(PhoneVerificationService::class);
        for ($i = 0; $i < PhoneVerificationService::MAX_ATTEMPTS; $i++) {
            expect($service->check('+33612345678', $wrong))->toBeFalse();
        }
    }
    $this->post(route('phone.check'), ['code' => $mode === 'wrong' ? $wrong : $code])->assertSessionHasErrors('code');
    expect($this->user->fresh()->phone_verified_at)->toBeNull();
    expect(session()->getOldInput('code'))->toBeNull();
})->with(['wrong', 'expired', 'exhausted']);

test('codes are stored hashed and a new code replaces the previous one', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $service = app(PhoneVerificationService::class);
    $service->send('+33612345678');
    $first = sentCode();
    $stored = Cache::get('phone-otp-code-'.hash('sha256', '+33612345678'));
    expect($stored)->toBeString()->not->toContain($first)->and(strlen($stored))->toBe(64);
    $service->send('+33612345678');
    $second = sentCode();
    if ($first !== $second) {
        expect($service->check('+33612345678', $first))->toBeFalse();
    }
    expect($service->check('+33612345678', $second))->toBeTrue()
        ->and($service->check('+33612345678', $second))->toBeFalse();
});

test('missing configuration and provider failures cannot mark or replace a phone', function ($mode) {
    Log::spy();
    if ($mode === 'config') {
        config(['services.brevo.api_key' => null]);
    } elseif ($mode === 'sender') {
        config(['services.brevo.sms_sender' => 'Sithinem Restaurant']);
    } elseif ($mode === 'network') {
        Http::fake(['*' => Http::failedConnection()]);
    } else {
        Http::fake(['*' => Http::response(['code' => 'invalid_parameter', 'message' => 'Invalid phone +33612345678'], 400)]);
    }
    $this->actingAs($this->user)->post(route('phone.send'), ['phone' => '0612345678'])->assertSessionHasErrors('phone');
    expect($this->user->fresh()->pending_phone)->toBeNull()->and($this->user->fresh()->phone_verified_at)->toBeNull();
    expect(Cache::get('phone-otp-code-'.hash('sha256', '+33612345678')))->toBeNull();
    // Nothing personal reaches the logs: neither the number nor Brevo's message.
    Log::shouldNotHaveReceived('warning', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), '612345678'));
})->with(['config', 'sender', 'network', 'provider']);

test('resends are limited by account and number across accounts', function () {
    Http::fake(['*' => Http::response(['messageId' => 1], 201)]);
    $this->actingAs($this->user)->post(route('phone.send'), ['phone' => '0612345678'])->assertSessionHasNoErrors();
    $this->post(route('phone.send'), ['phone' => '0677777777'])->assertSessionHasErrors('phone');
    Http::assertSentCount(1);
    for ($i = 0; $i < 4; $i++) {
        $this->actingAs(User::factory()->create())->post(route('phone.send'), ['phone' => '+33612345678'])->assertSessionHasNoErrors();
    }
    $this->actingAs(User::factory()->create())->post(route('phone.send'), ['phone' => '06 12 34 56 78'])->assertSessionHasErrors('phone');
    Http::assertSentCount(5);
});

test('code attempts are limited by account', function () {
    Http::fake(['*' => Http::response(['messageId' => 1], 201)]);
    $this->actingAs($this->user)->post(route('phone.send'), ['phone' => '0612345678'])->assertSessionHasNoErrors();
    $code = sentCode();
    $wrong = $code === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 5; $i++) {
        $this->post(route('phone.check'), ['code' => $wrong])->assertSessionHasErrors('code');
    }
    $this->post(route('phone.check'), ['code' => $code])->assertSessionHasErrors('phone');
    expect($this->user->fresh()->phone_verified_at)->toBeNull();
});

test('an approved code cannot be replayed', function () {
    Http::fake(['*' => Http::response(['messageId' => 1], 201)]);
    $this->actingAs($this->user)->post(route('phone.send'), ['phone' => '0612345678'])->assertSessionHasNoErrors();
    $code = sentCode();
    $this->post(route('phone.check'), ['code' => $code])->assertSessionHasNoErrors();
    $this->post(route('phone.check'), ['code' => $code])->assertSessionHasErrors('phone');
    $this->user->forceFill(['pending_phone' => '+33612345678'])->save();
    $this->post(route('phone.check'), ['code' => $code])->assertSessionHasErrors('code');
});

test('order service rejects unverified or substituted phones even with a stale user model', function ($verified, $phone) {
    $this->user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => $verified ? now() : null])->save();
    expect(fn () => app(OrderService::class)->place($this->user, 999, $phone, (string) Str::uuid(), []))->toThrow(ValidationException::class);
})->with([[false, '0612345678'], [true, '0677777777']]);

test('phone normalization accepts local and international formats and rejects garbage', function () {
    $service = app(PhoneVerificationService::class);
    expect($service->normalize('06 12 34 56 78'))->toBe('+33612345678');
    expect($service->normalize('0032 471 12 34 56'))->toBe('+32471123456');
    expect(fn () => $service->normalize('hello0612345678'))->toThrow(ValidationException::class);
});

test('order verification uses persisted state instead of a stale authenticated model', function () {
    $this->user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => now()])->save();
    User::whereKey($this->user->id)->update(['phone_verified_at' => null]);
    expect(fn () => app(OrderService::class)->place($this->user, 999, '0612345678', (string) Str::uuid(), []))->toThrow(ValidationException::class);
});

test('send limits also apply to a shared IP with different accounts and numbers', function () {
    Http::fake(['*' => Http::response(['messageId' => 1], 201)]);
    for ($i = 0; $i < 20; $i++) {
        $this->actingAs(User::factory()->create())->post(route('phone.send'), ['phone' => '+336123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)])->assertSessionHasNoErrors();
    }
    $this->actingAs(User::factory()->create())->post(route('phone.send'), ['phone' => '+33612345699'])->assertSessionHasErrors('phone');
    Http::assertSentCount(20);
});

test('local simulation completes verification without sending SMS and rejects replay', function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    app()->instance('env', 'local');
    config(['services.phone_verification.simulate' => true]);
    $logger = Mockery::mock(LoggerInterface::class);
    $code = null;
    $logger->shouldReceive('info')->once()->withArgs(function ($message, $context) use (&$code) {
        $code = $context['code'];

        return $message === 'Simulation SMS locale';
    });
    Log::shouldReceive('channel')->with('single')->andReturn($logger);
    $this->actingAs($this->user)->post(route('phone.send'), ['phone' => '0612345678'])->assertSessionHasNoErrors();
    $this->user->refresh();
    $this->get(route('account'))->assertOk()->assertSee($code);
    config(['services.phone_verification.simulate' => false]);
    $this->get(route('account'))->assertOk()->assertDontSee('verification-preview', false);
    config(['services.phone_verification.simulate' => true]);
    $this->post(route('phone.check'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->post(route('phone.check'), ['code' => $code])->assertRedirect(route('account').'#telephone')->assertSessionHasNoErrors();
    expect($this->user->fresh()->phone_verified_at)->not->toBeNull();
    expect(app(PhoneVerificationService::class)->check('+33612345678', $code))->toBeFalse();
    Http::assertNothingSent();
});

test('simulation codes expire and are bound to their phone number', function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    app()->instance('env', 'local');
    config(['services.phone_verification.simulate' => true]);
    $codes = [];
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('info')->twice()->withArgs(function ($message, $context) use (&$codes) {
        $codes[] = $context['code'];

        return true;
    });
    Log::shouldReceive('channel')->with('single')->andReturn($logger);
    $service = app(PhoneVerificationService::class);
    $service->send('+33612345678');
    $this->travel(11)->minutes();
    expect($service->check('+33612345678', $codes[0]))->toBeFalse();
    $service->send('+33612345678');
    expect($service->check('+33699999999', $codes[1]))->toBeFalse();
    expect($service->check('+33612345678', $codes[1]))->toBeTrue();
    Http::assertNothingSent();
});

test('simulation is refused outside local even when explicitly enabled', function ($environment) {
    app()->instance('env', $environment);
    config(['services.phone_verification.simulate' => true]);
    $service = app(PhoneVerificationService::class);
    expect($service->simulated())->toBeFalse();
    Cache::put('local-phone-preview-'.hash('sha256', '+33612345678'), '123456', 600);
    expect($service->previewCode('+33612345678'))->toBeNull();
    expect(fn () => $service->send('+33612345678'))->toThrow(ValidationException::class);
    expect(fn () => $service->check('+33612345678', '123456'))->toThrow(ValidationException::class);
    Http::assertNothingSent();
})->with(['production', 'staging', 'testing']);

test('customers verify their phone on the account page', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 1], 201)]);
    $this->actingAs($this->user)->get(route('account'))->assertOk()
        ->assertSee('Mon téléphone')->assertSee('À vérifier')->assertSee('Recevoir un code par SMS')
        ->assertSee('action="'.route('phone.send').'"', false)->assertDontSee('action="'.route('phone.check').'"', false);

    $this->from(route('account'))->post(route('phone.send'), ['phone' => '06 12 34 56 78'])
        ->assertRedirect(route('account').'#telephone')->assertSessionHas('success');
    $this->get(route('account'))->assertSee('Code envoyé')->assertSee('Code reçu par SMS au 06 12 34 56 78')
        ->assertSee('action="'.route('phone.check').'"', false)->assertSee('Renvoyer un code');

    $this->post(route('phone.check'), ['code' => sentCode()])->assertRedirect(route('account').'#telephone')
        ->assertSessionHas('success', 'Votre téléphone est vérifié.');
    $this->get(route('account'))->assertSee('Vérifié')->assertSee('06 12 34 56 78')->assertSee('Changer de numéro')
        ->assertDontSee('action="'.route('phone.check').'"', false);
});

test('saving the account details never changes or unverifies a verified phone', function () {
    $this->user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => now()])->save();
    $this->actingAs($this->user)->patch(route('account.update'), ['first_name' => 'Léa', 'name' => 'Martin', 'phone' => '0677777777'])
        ->assertSessionHasNoErrors()->assertSessionHas('success');
    $user = $this->user->fresh();
    expect($user->first_name)->toBe('Léa')->and($user->phone)->toBe('+33612345678')
        ->and($user->phone_verified_at)->not->toBeNull()->and($user->pending_phone)->toBeNull();
    $this->patch(route('account.update'), ['name' => 'Martin'])->assertSessionHasNoErrors();
    expect($this->user->fresh()->phone)->toBe('+33612345678');
});
