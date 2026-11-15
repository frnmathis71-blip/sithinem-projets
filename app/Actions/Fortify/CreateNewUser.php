<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'first_name' => 'required|string|max:255',
        ], [
            'first_name.required' => 'Indiquez votre prénom.',
            'name.required' => 'Indiquez votre nom.',
        ], ['first_name' => 'prénom', 'name' => 'nom'])->validate();

        $user = User::create([
            'name' => trim($input['name']),
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
        $user->forceFill(['first_name' => trim($input['first_name'])])->save();

        return $user;
    }
}
