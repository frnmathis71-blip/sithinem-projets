# État actuel

La vérification est désactivée : `PHONE_VERIFICATION_ENABLED=false`. Le téléphone reste obligatoire pour commander. Pour réactiver le parcours SMS, passer cette valeur à `true` puis vider le cache de configuration (`php artisan config:clear`).

# Vérification du téléphone par SMS

Le panier reste accessible. La première commande nécessite un téléphone vérifié par un code reçu par SMS. Les comptes existants doivent également vérifier leur numéro. Un changement de numéro conserve l’ancien numéro vérifié jusqu’à la validation du nouveau.

Le SMS est envoyé par **Brevo** (SMS transactionnel). Brevo n’ayant pas d’équivalent à un service de vérification, le code est généré, stocké et contrôlé par le site (`App\Services\PhoneVerificationService`) ; Brevo ne fait que l’acheminer.

## Configuration

1. Configurer Brevo (clé d’API, expéditeur SMS, crédits SMS) : voir `docs/brevo.md`.
2. Renseigner côté serveur dans `.env` :

```
BREVO_API_KEY=xkeysib-...
BREVO_SMS_SENDER=Sithinem
PHONE_VERIFICATION_ENABLED=true
PHONE_VERIFICATION_SIMULATE=false
```

3. `php artisan config:clear`.
4. Tester avec un vrai mobile : réception, code incorrect, code expiré, succès, commande puis changement de numéro.

Sans configuration (clé absente ou expéditeur invalide) et hors simulation locale, les commandes nécessitant une vérification restent bloquées et un message d’indisponibilité apparaît. Aucun code de contournement n’est prévu. Les SMS réels consomment des crédits Brevo.

## Comportement

- Les formats français à 10 chiffres sont convertis en +33 ; les autres pays nécessitent un indicatif international. Seuls les numéros français (métropole et outre-mer) reçoivent un code (`SMS_COUNTRY_CODES`), contre la fraude aux SMS surtaxés.
- Code à **6 chiffres**, tiré par `random_int`, **stocké uniquement haché** (HMAC-SHA256 avec `APP_KEY`, lié au numéro) dans le cache de l’application (table `cache` en production).
- **Expiration : 10 minutes** (`PhoneVerificationService::CODE_TTL_MINUTES`).
- **5 essais au maximum par code** (`MAX_ATTEMPTS`) ; au-delà, le code est détruit et il faut en redemander un.
- Le code est **détruit dès qu’il a servi** ; un nouvel envoi remplace le précédent. Le contrôle est fait sous verrou, un même code ne peut donc pas valider deux fois.
- Le code n’est jamais conservé dans les anciennes saisies de formulaire, ni écrit dans les journaux (hors simulation locale).

Limites applicatives : un envoi par minute et dix par jour par compte, cinq par heure par numéro, vingt par heure par IP ; cinq contrôles par dix minutes par compte, dix par numéro et cinquante par IP. Les plafonds éventuels du compte Brevo s’y ajoutent.

Les tests automatisés simulent l’API Brevo et n’envoient aucun SMS : `php artisan test --compact --filter=PhoneVerification`.

## Simulation locale gratuite

Dans `.env`, utiliser `APP_ENV=local` et `PHONE_VERIFICATION_SIMULATE=true`, puis `php artisan config:clear`.
Demander un code depuis le site, puis lire la dernière entrée « Simulation SMS locale » dans `storage/logs/laravel.log` (le code est aussi affiché sur la page de vérification). Il suit les mêmes règles qu’en production : 10 minutes, usage unique, remplacé par un renvoi, limites de tentatives actives. Aucun appel à Brevo et aucun SMS facturé.

La simulation est refusée dans tout environnement autre que `local`, même si le drapeau est activé. En production, utiliser `APP_ENV=production` et `PHONE_VERIFICATION_SIMULATE=false` avec la configuration Brevo. Ne pas transférer la base de développement : ses téléphones validés par simulation ne prouvent pas la possession réelle d’un numéro.
