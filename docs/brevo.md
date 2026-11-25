# Brevo : e-mails et SMS transactionnels

Brevo (API REST v3) envoie les e-mails transactionnels et les SMS (code de vérification du téléphone, changement d’heure de retrait).

## Architecture

- `App\Services\BrevoService` est **la seule classe qui connaît Brevo** (URL, en-tête `api-key`, format des requêtes, erreurs). Elle implémente `App\Contracts\EmailSender` et `App\Contracts\SmsSender`, liés dans `AppServiceProvider::register()`. Changer de fournisseur = écrire une autre implémentation et modifier ces deux liaisons.
- `App\Services\TransactionalMail` envoie un e-mail par **template Brevo** quand son identifiant est renseigné, sinon l’e-mail Laravel habituel (Mailable ou notification). Rien ne casse tant que les templates ne sont pas créés.
- `MAIL_MAILER=brevo` (transport `App\Mail\Transport\ApiMailTransport`) fait passer aussi les autres e-mails Laravel (alertes de paiement, e-mails sans template) par l’API Brevo, avec l’expéditeur vérifié `BREVO_SENDER_EMAIL`. Les pièces jointes ne sont pas prises en charge (aucun e-mail du site n’en a).
- Le code SMS de vérification est géré par le site : voir `docs/verification-telephone.md`.
- Erreurs : `App\Exceptions\MessagingException` ; les journaux (`Brevo request refused` / `Brevo unreachable`) ne contiennent que l’endpoint, le statut HTTP et le code d’erreur Brevo — jamais d’adresse, de numéro, de contenu ni la clé. Le client voit un message générique.

Endpoints utilisés : `POST https://api.brevo.com/v3/smtp/email` et `POST https://api.brevo.com/v3/transactionalSMS/sms` (numéro au format international sans « + », `type: transactional`).

## Variables d’environnement

| Variable | Rôle |
|---|---|
| `BREVO_API_KEY` | clé d’API v3 (`xkeysib-…`), côté serveur uniquement |
| `BREVO_SENDER_EMAIL` | adresse expéditrice, **vérifiée** dans Brevo (par défaut `MAIL_FROM_ADDRESS`) |
| `BREVO_SENDER_NAME` | nom affiché (par défaut `MAIL_FROM_NAME`) |
| `BREVO_SMS_SENDER` | expéditeur SMS : 11 lettres/chiffres au maximum, sans espace (ou un numéro de 15 chiffres au maximum) ; une valeur invalide désactive les SMS |
| `BREVO_TEMPLATE_PASSWORD_RESET` | template « mot de passe oublié » |
| `BREVO_TEMPLATE_VERIFY_EMAIL` | template « confirmation de l’adresse e-mail » (prêt, mais la vérification d’e-mail n’est pas active : `User` n’implémente pas `MustVerifyEmail`) |
| `BREVO_TEMPLATE_EMAIL_CHANGED` | template « adresse e-mail modifiée » (envoyé à l’ancienne adresse) |
| `BREVO_TEMPLATE_PICKUP_CHANGED` | template « nouvelle heure de retrait » |
| `BREVO_TEMPLATE_ORDER_CONFIRMED` | template « confirmation de commande » (commandes en ligne : adresse du compte, ou adresse saisie au panier sans compte ; pas pour les commandes saisies par le personnel ; payée en ligne : une fois le paiement confirmé par SumUp) |
| `MAIL_MAILER=brevo` | facultatif : tous les autres e-mails via l’API Brevo |
| `SMS_ENABLED` / `PHONE_VERIFICATION_ENABLED` | activent les SMS de changement d’heure / la vérification du téléphone |

Après modification : `php artisan config:clear`.

## Paramètres des templates

Dans l’éditeur Brevo, les paramètres s’écrivent `{{ params.nom }}`.

| Template | Paramètres |
|---|---|
| Mot de passe oublié | `name`, `reset_url`, `expire_minutes` |
| Confirmation de l’e-mail | `name`, `verification_url`, `expire_minutes` |
| Adresse modifiée | `name`, `new_email` |
| Heure de retrait modifiée | `name`, `order_number`, `pickup_date` (jj/mm/aaaa), `pickup_time`, `previous_time` (HH:MM), `tracking_url` (vide pour une commande sans compte) |
| Confirmation de commande | `name`, `order_number` (12-221126), `order_label` (N°12), `pickup_date`, `pickup_time`, `items` (liste de `{label, amount}`, à parcourir avec `{% for item in params.items %}`), `total`, `payment`, `customer_message`, `tracking_url` (vide pour une commande sans compte) |

## Tableau de bord Brevo

1. **Expéditeur et domaine** : Paramètres > Expéditeurs, domaines et IP dédiées — ajouter l’adresse de `BREVO_SENDER_EMAIL` et authentifier le domaine (enregistrements DKIM, DMARC, et code Brevo dans la zone DNS).
2. **Clé d’API** : Paramètres > SMTP & API > Clés API — créer une clé v3 ; si les IP autorisées sont restreintes, ajouter l’IP sortante du serveur.
3. **Templates** : Campagnes/Transactionnel > Templates — créer un template par ligne ci-dessus, l’activer, reporter son identifiant numérique dans le `.env`.
4. **SMS** : acheter des crédits SMS (facturés par destination, France + outre-mer) ; renseigner l’expéditeur `BREVO_SMS_SENDER` (les expéditeurs alphanumériques sont soumis aux règles des opérateurs). Activer les alertes de crédit bas.
5. Tester : mot de passe oublié, changement d’e-mail, code SMS sur un vrai mobile, changement d’heure de retrait, commande sans compte (e-mail de confirmation) ; consulter les journaux transactionnels Brevo.
