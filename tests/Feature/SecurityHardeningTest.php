<?php

use App\Http\Middleware\SecureTransport;
use App\Models\User;
use App\Services\CatalogImageService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

// Hardening that followed the security audit of 28/11/2026.

/** Sends the security channel to a temporary file and returns its path. */
function captureSecurityLog(): string
{
    $path = tempnam(sys_get_temp_dir(), 'security-log-');
    config(['logging.channels.security' => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    Log::forgetChannel('security');

    return $path;
}

test('sign-in attempts on one account are limited whatever the IP address', function () {
    User::factory()->create(['email' => 'patron@example.com']);
    for ($i = 1; $i <= 30; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.'.intdiv($i, 250).'.'.($i % 250 + 1)])
            ->post('/login', ['email' => 'patron@example.com', 'password' => 'mauvais-mot-de-passe'])->assertStatus(302);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->post('/login', ['email' => 'PATRON@example.com', 'password' => 'mauvais-mot-de-passe'])->assertStatus(429);
});

test('one IP address cannot try many accounts in a row', function () {
    for ($i = 1; $i <= 20; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])
            ->post('/login', ['email' => "client{$i}@example.com", 'password' => 'mauvais-mot-de-passe'])->assertStatus(302);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])
        ->post('/login', ['email' => 'client99@example.com', 'password' => 'mauvais-mot-de-passe'])->assertStatus(429);
    // Another connection is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '10.2.2.2'])
        ->post('/login', ['email' => 'client99@example.com', 'password' => 'mauvais-mot-de-passe'])->assertStatus(302);
});

test('the forgotten password form does not tell whether an account exists', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'cliente@example.com']);

    $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'cliente@example.com']);
    $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'personne@example.com']);

    $known->assertRedirect('/forgot-password')->assertSessionHasNoErrors();
    $unknown->assertRedirect('/forgot-password')->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Si un compte correspond à cette adresse, un lien de réinitialisation vient de lui être envoyé.');
    $this->postJson('/forgot-password', ['email' => 'personne2@example.com'])->assertOk();
    Notification::assertSentTo($user, ResetPassword::class);
    Notification::assertSentTimes(ResetPassword::class, 1);
});

test('failed sign-ins and administrator sign-ins are written to the security log, never the password', function () {
    $log = captureSecurityLog();
    $admin = User::factory()->create(['email' => 'admin@example.com', 'role' => 'admin']);

    $this->post('/login', ['email' => 'Admin@example.com', 'password' => 'secret-tres-confidentiel']);
    $this->post('/login', ['email' => 'admin@example.com', 'password' => 'password']);

    $content = file_get_contents($log);
    expect($content)->toContain('login_failed')->toContain('admin@example.com')->toContain('"known_account":true')
        ->toContain('admin_login')->toContain('"user_id":'.$admin->id)
        ->not->toContain('secret-tres-confidentiel');
});

test('granting the administrator role is written to the security log', function () {
    $log = captureSecurityLog();
    $user = User::factory()->create(['email' => 'equipe@example.com']);

    $this->artisan('restaurant:admin', ['email' => 'equipe@example.com'])->assertSuccessful();

    expect(file_get_contents($log))->toContain('role_granted')->toContain('"user_id":'.$user->id);
});

test('a photo describing a huge image is refused before being decoded', function () {
    Storage::fake('public');
    // A valid PNG header announcing 10 000 × 5 000 pixels in a few bytes (decompression bomb).
    $ihdr = 'IHDR'.pack('NNCCCCC', 10000, 5000, 8, 2, 0, 0, 0);
    $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

    expect(fn () => app(CatalogImageService::class)->store(UploadedFile::fake()->createWithContent('bombe.png', $png)))
        ->toThrow(ValidationException::class, '40 mégapixels');
    expect(fn () => app(CatalogImageService::class)->store(UploadedFile::fake()->createWithContent('photo.png', 'pas une image')))
        ->toThrow(ValidationException::class);
    expect(app(CatalogImageService::class)->store(UploadedFile::fake()->image('plat.png', 800, 600)))->toStartWith('catalog/');
});

test('pages report scripts without the response nonce, and Vite and inline scripts carry it', function () {
    $response = $this->get(route('home'))->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    expect($policy)->toContain("script-src 'self' 'nonce-")->toContain("script-src-attr 'none'")->toContain('report-uri /api/csp-report');
    preg_match("/'nonce-([^']+)'/", $policy, $match);
    expect($match[1] ?? '')->not->toBe('');
    $response->assertSee('nonce="'.$match[1].'"', false);
    // The enforced policy is unchanged (scripts are only reported for now).
    expect((string) $response->headers->get('Content-Security-Policy'))->not->toContain('script-src');

    // Each response gets its own nonce.
    $other = (string) $this->get(route('home'))->headers->get('Content-Security-Policy-Report-Only');
    expect($other)->not->toBe($policy);
});

test('no view uses inline event handlers, which the script policy forbids', function () {
    $offending = collect(File::allFiles(resource_path('views')))
        ->filter(fn ($file) => preg_match('/\son(click|change|submit|load|input)=/i', $file->getContents()) === 1)
        ->map(fn ($file) => $file->getRelativePathname())->values()->all();

    expect($offending)->toBe([]);
});

test('browsers can report policy violations, written briefly to the security log', function () {
    $log = captureSecurityLog();
    $report = ['csp-report' => ['document-uri' => 'https://www.sithinem.test/panier', 'violated-directive' => 'script-src', 'blocked-uri' => 'inline', 'script-sample' => str_repeat('x', 5000)]];

    $this->call('POST', '/api/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode($report))->assertNoContent();
    $this->call('POST', '/api/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], 'pas du json')->assertNoContent();

    $content = file_get_contents($log);
    expect($content)->toContain('csp_violation')->toContain('/panier')->not->toContain(str_repeat('x', 400));
    expect(substr_count($content, 'csp_violation'))->toBe(1);
});

test('HSTS covers subdomains, also on the redirect of the domain without www', function () {
    config(['site.force_https' => true, 'app.url' => 'https://www.sithinem.test']);

    $this->get('https://sithinem.test/menu')->assertStatus(308)->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    $this->get('https://www.sithinem.test/cgu')->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    // Plain HTTP never receives it (browsers ignore it there anyway).
    $this->get('http://www.sithinem.test/cgu')->assertStatus(308)->assertHeaderMissing('Strict-Transport-Security');

    config(['site.hsts_include_subdomains' => false]);
    expect(SecureTransport::hsts())->toBe('max-age=31536000');
});
