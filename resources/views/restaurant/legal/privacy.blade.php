<x-restaurant-layout title="Confidentialité et données personnelles">
<article class="panel legal-page"><h1>Confidentialité et données personnelles</h1><p>Cette page décrit les traitements de données du service de commande Sithinem.</p>
@include('restaurant.legal.operator')
<h2>Données et utilisation</h2>
<p>Nous utilisons votre nom, prénom, adresse e-mail et numéro de téléphone pour gérer votre compte, enregistrer vos commandes et vous contacter pour le retrait. Les commandes comprennent les articles, montants, horaires, statuts et éventuelles instructions que vous renseignez. Ces traitements sont nécessaires à la préparation et à l’exécution de votre commande.</p>
<p>Les mots de passe sont enregistrés sous une forme hachée. Les informations techniques de session, adresses IP et journaux de sécurité servent à protéger le service contre les abus, sur la base de l’intérêt légitime de l’exploitant. Les données comptables requises sont conservées au titre des obligations légales applicables.</p>
@if(app(\App\Services\PaymentService::class)->onlineAvailable())
<p>Le paiement en ligne est traité par SumUp : vos coordonnées bancaires sont saisies sur la page de paiement de SumUp et ne sont ni reçues ni conservées par ce site. Le site conserve seulement la référence, le montant et le statut du paiement. Selon les conditions affichées, vous pouvez aussi payer sur place.</p>
@else
<p>Le paiement est effectué sur place : ce site ne collecte pas de coordonnées de carte bancaire.</p>
@endif
<p>Évitez d’inscrire des données sensibles dans le message libre ; contactez le restaurant pour toute question concernant une allergie.</p>
<h2>Destinataires et prestataires</h2>
<p>Les personnes habilitées du restaurant accèdent aux informations nécessaires à la préparation et au retrait. L’hébergeur assure le fonctionnement technique. Le prestataire d’e-mail configuré traite les messages de connexion, de récupération de compte et de changement d’heure de retrait.</p>
@if(app(\App\Services\PaymentService::class)->onlineAvailable())
<p>SumUp (SumUp Payments Limited, Irlande) traite les paiements par carte en ligne, les remboursements et les informations nécessaires à la lutte contre la fraude.</p>
@endif
@php($brevoSms = config('services.phone_verification.enabled') || config('services.sms.enabled'))
@php($brevoMail = config('mail.default') === 'brevo' || collect(config('services.brevo.templates'))->filter()->isNotEmpty())
@if($brevoSms || $brevoMail)
<p>Brevo (Sendinblue SAS, France) envoie {{ $brevoMail ? 'les e-mails liés à votre compte et à vos commandes' : '' }}{{ $brevoMail && $brevoSms ? ' et ' : '' }}{{ $brevoSms ? 'les SMS' : '' }}@if($brevoSms) : votre numéro de téléphone lui est transmis pour {{ config('services.phone_verification.enabled') ? 'la vérification par SMS' : '' }}{{ config('services.phone_verification.enabled') && config('services.sms.enabled') ? ' et ' : '' }}{{ config('services.sms.enabled') ? 'vous prévenir par SMS d’un changement d’heure de retrait' : '' }}@endif. Les données sont hébergées dans l’Union européenne.</p>
@endif
<h2>Conservation</h2>
<p>Le nom, le téléphone et le message des commandes sont anonymisés automatiquement {{ config('site.retention_orders_months') }} mois après la commande ; les montants et articles restent conservés pour les obligations comptables. Un compte client sans connexion ni commande pendant {{ config('site.retention_accounts_months') }} mois est supprimé automatiquement. Lorsque vous supprimez votre compte, vos données de compte et les coordonnées figurant sur vos commandes sont effacées immédiatement.</p>
@if(config('site.retention'))<p>{{ config('site.retention') }}</p>@endif
<h2>Vos droits</h2><p>Vous pouvez demander l’accès, la rectification, l’effacement, la limitation et, lorsque les conditions sont réunies, la portabilité de vos données ou vous opposer à certains traitements. Vous pouvez supprimer vous-même votre compte depuis ses paramètres, ou adresser votre demande au contact indiqué ci-dessus. Certaines données peuvent être conservées pour satisfaire une obligation légale. Vous pouvez introduire une réclamation auprès de la <a href="https://www.cnil.fr/fr/plaintes" rel="noopener noreferrer">CNIL</a>.</p>
<h2>Cookies</h2><p>Les cookies de session et de sécurité assurent la connexion et le panier. Aucun outil publicitaire ou de mesure d’audience n’est actuellement activé. <a href="{{ route('cookies') }}">Consulter et modifier mes choix</a>.</p></article>
</x-restaurant-layout>
