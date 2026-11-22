{{-- Conditions the new password must meet, read from the rule actually used to validate it (stricter in production). --}}
@php
    $rules = \Illuminate\Validation\Rules\Password::default()->appliedRules();
    $requirements = array_values(array_filter([
        'Au moins '.$rules['min'].' caractères'.($rules['max'] ? ' (et au plus '.$rules['max'].')' : ''),
        $rules['mixedCase'] ? 'Au moins une lettre majuscule et une lettre minuscule' : ($rules['letters'] ? 'Au moins une lettre' : null),
        $rules['numbers'] ? 'Au moins un chiffre' : null,
        $rules['symbols'] ? 'Au moins un caractère spécial (par exemple ! ? @ # $ % & *)' : null,
        $rules['uncompromised'] ? 'Ne pas figurer dans une fuite de données connue (évitez les mots de passe courants)' : null,
    ]));
@endphp
<div {{ $attributes->merge(['class' => 'text-sm text-zinc-600 dark:text-zinc-400', 'data-password-requirements' => true]) }}>
    <p class="font-medium">Votre mot de passe doit contenir :</p>
    <ul class="space-y-1">
        @foreach($requirements as $requirement)
            <li>• {{ $requirement }}</li>
        @endforeach
    </ul>
</div>
