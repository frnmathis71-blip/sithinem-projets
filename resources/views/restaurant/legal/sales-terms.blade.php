<x-restaurant-layout title="Conditions générales de vente">
@php($phone = $settings?->contactPhoneLabel())
@php($onsite = $payment === null || $payment->onsite_enabled)
@php($online = $payment !== null && $payment->online_enabled)
<article class="panel legal-page"><h1>Conditions générales de vente</h1>
@include('restaurant.legal.operator')
@if(config('site.siret'))<p>SIRET : {{ config('site.siret') }}@if($phone)<br>Téléphone : {{ $phone }}@endif</p>@elseif($phone)<p>Téléphone : {{ $phone }}</p>@endif

<h2>1. Objet</h2>
<p>Les présentes conditions générales de vente (CGV) s’appliquent à toute commande de plats à emporter passée sur ce site, avec ou sans compte client, pour un retrait au restaurant. Elles sont accessibles à tout moment depuis le pied de page et doivent être acceptées avant de confirmer une commande. La version applicable est celle en ligne au moment de la commande.</p>

<h2>2. Produits</h2>
<p>Les plats, menus et formules proposés sont décrits sur la carte. Les photographies sont des suggestions de présentation et peuvent différer légèrement du plat servi. Les produits sont proposés dans la limite des disponibilités : un article épuisé ou indisponible pour l’heure de retrait choisie ne peut pas être commandé.</p>
<p>Les allergènes à déclaration obligatoire sont indiqués dans le <a href="{{ route('allergens') }}">tableau des allergènes</a>. En cas d’allergie ou d’intolérance, signalez-la dans le message de votre commande et contactez le restaurant avant de commander.</p>
<p>Les plats sont préparés pour être consommés rapidement après le retrait. Conservez-les au réfrigérateur si vous ne les consommez pas immédiatement.</p>

<h2>3. Prix</h2>
<p>Les prix sont indiqués en euros, toutes taxes comprises. Ils sont ceux affichés le jour du retrait choisi, offres promotionnelles comprises lorsqu’elles s’appliquent à ce jour. Le prix total est récapitulé avant la confirmation et ne change plus une fois la commande confirmée, sauf modification décrite à l’article 7.</p>

<h2>4. Commande</h2>
<p>Pour commander, vous composez votre panier, choisissez le jour et l’heure de retrait parmi les créneaux proposés, renseignez vos coordonnées (prénom, nom et téléphone) et le mode de règlement, puis vérifiez le récapitulatif avant de cliquer sur « Confirmer ma commande ». La commande est enregistrée lorsque le site affiche sa confirmation et sa référence.</p>
<p>Le panier ne réserve ni les articles ni le créneau : prix, disponibilités et capacité du créneau sont vérifiés au moment de la confirmation. Le restaurant peut refuser ou annuler une commande manifestement anormale ou frauduleuse, ou qu’il ne peut pas honorer (rupture, incident en cuisine, fermeture exceptionnelle) ; vous en êtes alors informé et toute somme déjà réglée vous est remboursée.</p>

<h2>5. Règlement</h2>
@if($onsite)<p><strong>Paiement sur place :</strong> la commande est réglée au restaurant lors du retrait, par les moyens de paiement acceptés au comptoir.</p>@endif
@if($online)<p><strong>Paiement en ligne :</strong> vous êtes redirigé vers la page de paiement sécurisée de notre prestataire SumUp ; ce site ne reçoit ni ne conserve vos coordonnées bancaires. La commande n’est transmise au restaurant qu’une fois le paiement confirmé par SumUp. Sans confirmation dans un délai de {{ $payment->payment_timeout_minutes }} minutes, elle est annulée automatiquement et le créneau libéré.</p>@endif
<p>Les moyens de règlement disponibles pour votre commande sont affichés sur la page de commande. Le ticket remis au retrait indique le règlement de la commande.</p>

<h2>6. Retrait</h2>
<p>La commande est à retirer au restaurant{{ config('site.address') ? ', '.config('site.address').',' : '' }} à l’heure choisie. En cas de retard, prévenez-nous{{ $phone ? ' au '.$phone : '' }}. Les plats sont préparés pour l’heure de retrait : le restaurant ne peut pas garantir leur qualité au-delà, ni les conserver après la fermeture.</p>

<h2>7. Modification et annulation</h2>
<p><strong>Par le client :</strong> pour modifier ou annuler une commande, contactez le restaurant par téléphone le plus tôt possible. Une demande est acceptée tant que la préparation n’a pas commencé ; une fois la commande en préparation, elle ne peut plus être annulée.</p>
<p><strong>Par le restaurant :</strong> le restaurant peut, avec votre accord ou en cas d’indisponibilité d’un article, retirer ou ajouter des articles : un article retiré n’est pas facturé (et remboursé s’il a été payé en ligne), un article ajouté se règle sur place. Il peut aussi déplacer l’heure de retrait ; vous en êtes prévenu par e-mail ou par SMS. Une commande annulée par le restaurant est intégralement remboursée lorsqu’elle a été payée en ligne. Les remboursements sont effectués sur la carte utilisée, dans un délai qui dépend de votre banque.</p>

<h2>8. Droit de rétractation</h2>
<p>Conformément à l’article L221-28 du Code de la consommation, le droit de rétractation ne s’applique pas à la fourniture de denrées susceptibles de se détériorer ou de se périmer rapidement, ni aux prestations de restauration fournies à une date ou selon une période déterminée. Les commandes passées sur ce site ne peuvent donc pas faire l’objet d’une rétractation ; elles restent modifiables ou annulables dans les conditions de l’article 7.</p>

<h2>9. Réclamations et garanties</h2>
<p>Vérifiez votre commande au moment du retrait et signalez immédiatement toute erreur ou tout article manquant. Pour toute autre réclamation, contactez-nous{{ $phone ? ' au '.$phone : '' }}{{ config('site.privacy_email') ? ' ou à '.config('site.privacy_email') : '' }} en indiquant la référence de la commande. Ces conditions ne limitent pas les garanties légales dont vous bénéficiez, notamment la garantie légale de conformité (articles L217-3 et suivants du Code de la consommation) et la garantie des vices cachés (articles 1641 et suivants du Code civil).</p>

<h2>10. Médiation de la consommation</h2>
@if(config('site.mediator'))
<p>En cas de litige non résolu après une réclamation écrite auprès du restaurant, vous pouvez recourir gratuitement au médiateur de la consommation : {{ config('site.mediator') }}@if(config('site.mediator_url')) — <a href="{{ config('site.mediator_url') }}" rel="noopener">{{ config('site.mediator_url') }}</a>@endif.</p>
@else
<p class="notice">Coordonnées du médiateur de la consommation à renseigner.</p>
<p>En cas de litige non résolu après une réclamation écrite auprès du restaurant, vous pouvez recourir gratuitement à un médiateur de la consommation.</p>
@endif

<h2>11. Données personnelles</h2>
<p>Les informations recueillies servent à traiter votre commande et à vous contacter pour son retrait. Leur utilisation et vos droits sont décrits dans la <a href="{{ route('privacy') }}">politique de confidentialité</a>.</p>

<h2>12. Droit applicable</h2>
<p>Les présentes CGV sont soumises au droit français. À défaut de résolution amiable, le litige relève des tribunaux compétents dans les conditions prévues par la loi.</p>
</article>
</x-restaurant-layout>
