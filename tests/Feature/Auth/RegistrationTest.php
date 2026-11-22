<?php

use App\Models\User;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'first_name' => 'John',
        'name' => 'Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
});

test('first name and last name are required to register', function () {
    $this->post(route('register.store'), [
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasErrors(['first_name', 'name']);

    $this->assertGuest();
});

test('first name and last name are saved on registration', function () {
    $this->post(route('register.store'), [
        'first_name' => ' Marie ',
        'name' => ' Dupont ',
        'email' => 'marie@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'marie@example.com')->firstOrFail();
    expect($user->first_name)->toBe('Marie')->and($user->name)->toBe('Dupont');
});

test('the registration page lists the conditions the password must meet', function () {
    $this->get(route('register'))->assertOk()
        ->assertSee('data-password-requirements', false)
        ->assertSee('Votre mot de passe doit contenir')
        ->assertSee('Au moins 8 caractères');
});

test('the listed password conditions follow the production rule', function () {
    Password::defaults(fn () => Password::min(12)->mixedCase()->letters()->numbers()->symbols()->uncompromised());
    $this->get(route('register'))->assertOk()
        ->assertSee('Au moins 12 caractères')
        ->assertSee('une lettre majuscule et une lettre minuscule')
        ->assertSee('Au moins un chiffre')
        ->assertSee('Au moins un caractère spécial')
        ->assertSee('fuite de données connue');
});
