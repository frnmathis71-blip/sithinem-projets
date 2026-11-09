@php
    $retry = (int) (isset($exception) && method_exists($exception, 'getHeaders') ? ($exception->getHeaders()['Retry-After'] ?? 60) : 60);
    $wait = $retry >= 60 ? (int) ceil($retry / 60).' minute'.($retry >= 120 ? 's' : '') : $retry.' secondes';
@endphp
@include('errors.page', ['code' => 429, 'title' => 'Trop de tentatives', 'message' => "Par sécurité, les essais sont temporairement bloqués. Patientez environ {$wait} avant de réessayer. Mot de passe oublié ? Utilisez le lien de réinitialisation.", 'back' => '/forgot-password', 'backLabel' => 'Mot de passe oublié'])
