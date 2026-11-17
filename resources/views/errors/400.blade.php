{{-- Also shown for a request sent to an unknown host name: relative links only, never route() or url(). --}}
@include('errors.page', ['code' => 400, 'title' => 'Demande invalide', 'message' => 'Cette adresse n’est pas reconnue par le site. Vérifiez le lien ou repartez de l’accueil.'])
