# Paiement en ligne SumUp

Paiement par carte sur la **page de paiement hébergée par SumUp** (Hosted Checkout) : aucune donnée de carte ne passe par le site. Le paiement sur place reste possible, selon les règles ci-dessous.

## 1. Variables d’environnement

Dans le `.env` du serveur (jamais dans Git, jamais côté navigateur) :

```dotenv
# Compte de production
SUMUP_API_KEY=sup_sk_...
SUMUP_MERCHANT_CODE=M...
# Compte de test SumUp (facultatif, recommandé pour les essais)
SUMUP_TEST_API_KEY=sup_sk_...
SUMUP_TEST_MERCHANT_CODE=M...
```

Puis `php artisan config:cache` (ou `config:clear`) et `php artisan migrate --force`.

- La **clé publique** (`sup_pk_…`) fournie par la cliente n’est **pas utilisée** : elle ne sert qu’au formulaire de carte intégré (Card Widget), pas à la page hébergée.
- La clé API doit avoir les droits de **création de paiements** et de **remboursement** (bouton « Annuler » d’une commande payée en ligne).
- Le choix test / production se fait dans l’administration, onglet **Encaissement** (`/admin/paiements`). Le site refuse d’activer le paiement en ligne dans un mode dont les identifiants manquent.

## 2. Webhook à déclarer

Chaque paiement transmet à SumUp l’adresse de notification (`return_url`) :

```
https://<domaine-public>/api/payments/sumup
```

Elle est affichée dans l’onglet Encaissement. Elle doit être en **HTTPS public** (`APP_URL` en `https://…`) : sinon elle n’est pas envoyée à SumUp, et les paiements sont confirmés par la page de retour du client et par la vérification automatique (toutes les 2 minutes via `restaurant:cancel-unpaid-orders`, qui tourne chaque minute). **Le planificateur Laravel doit donc tourner** (`php artisan schedule:run` chaque minute en cron).

Le contenu du webhook n’est jamais cru : seul l’identifiant du checkout est lu, puis le vrai statut est relu chez SumUp (`GET /v0.1/checkouts/{id}`). Réponse 204 ; 503 si SumUp n’a pas pu être lu (SumUp renvoie alors la notification). Le traitement est idempotent.

## 3. Fonctionnement

1. Le client choisit « Payer en ligne » : la commande est créée en `awaiting_payment` (créneau réservé, invisible en cuisine), un checkout SumUp est créé avec le montant **recalculé côté serveur**, et le client est redirigé vers la page SumUp.
2. SumUp confirme (webhook, page de retour ou vérification automatique) → la commande passe en « Reçue », la cuisine est notifiée.
3. Page de retour (`/commandes/{id}/paiement/retour`) : « paiement en cours de vérification », puis le statut lu côté serveur. La redirection seule ne valide rien.
4. Échec : la commande reste en attente, le client peut réessayer (nouveau checkout). Double clic : le checkout en attente encore valide est réutilisé.
5. Sans paiement dans le délai réglé (15 min par défaut) : SumUp est relu, puis les checkouts sont fermés et la commande annulée (créneau libéré). Un paiement arrivé après est **remboursé automatiquement**.
6. Le restaurant annule une commande payée en ligne → **remboursement total** automatique. Une commande annulée ne peut plus être rétablie.
7. Articles retirés après paiement → la différence est remboursée. Articles ajoutés → le complément se paie **sur place** (indiqué sur le ticket).
8. Un remboursement en échec reste affiché sur la commande avec « Réessayer le remboursement », et un e-mail part aux adresses d’alerte.

Le ticket imprimé indique le règlement : « PAIEMENT EN LIGNE EFFECTUÉ : 13,00 EUR », « RESTE À RÉGLER SUR PLACE : … », « PAIEMENT SUR PLACE À EFFECTUER : … », « REMBOURSÉ : … ».

## 4. Qui peut payer comment

Toute la règle est dans `PaymentService::allowedPaymentMethods()` :

| Client | Carte | Sur place |
|---|---|---|
| Compte, téléphone vérifié | oui | oui |
| Compte, téléphone non vérifié | oui | non (vérifier son numéro) |
| Invité | oui | seulement avec numéro vérifié (vérification invité à venir) |

- « Exiger un numéro vérifié pour payer sur place » est réglable dans l’admin (activé par défaut).
- Pas d’impasse : la vérification n’est exigée que si le client a une autre solution (payer en ligne, ou vérifier son numéro quand la vérification SMS est active). Si le paiement en ligne est coupé et que la vérification SMS est inactive, le paiement sur place reste ouvert à tous.
- **Vérification des invités (à venir)** : le futur parcours SMS n’aura qu’à enregistrer le numéro vérifié en session (`verified_guest_phones` → `[numéro normalisé => date ISO]`) ; `PaymentService::guestPhoneVerifiedAt()` le lit déjà et la date est copiée dans `orders.phone_verified_at`.
- Les commandes saisies par le personnel (téléphone, comptoir, application Windows) sont toujours payées sur place.

## 5. Tester

Tests automatiques (SumUp simulé, aucun appel réel) :

```sh
php artisan test --filter=OnlinePayment
```

Ils couvrent : succès, échec à 11 €, webhook reçu deux fois, paiement en ligne désactivé, double clic, expiration, paiement tardif remboursé, annulation remboursée, modification d’articles, tickets, paramètres incohérents, historique des modifications.

Essai réel avec le compte de test SumUp :

1. Renseigner `SUMUP_TEST_API_KEY` / `SUMUP_TEST_MERCHANT_CODE`, mode **Test** dans l’onglet Encaissement, cliquer « Tester la connexion », cocher « Paiement en ligne ».
2. Commander un panier à 13 € : payer avec une carte de test → la commande arrive en « Reçue ».
3. Commander un panier à **11,00 €** : SumUp refuse volontairement le paiement → « Le paiement n’a pas abouti », bouton « Réessayer ».
4. Annuler la commande payée depuis l’admin → vérifier le remboursement dans le tableau de bord SumUp.
5. Sur le serveur de démonstration, vérifier que le webhook arrive (journal `storage/logs/sumup-AAAA-MM-JJ.log`).

## 6. Journal et données

- `storage/logs/sumup-*.log` (30 jours) : méthode, chemin, code HTTP, durée, référence et statut du checkout. Ni clé API ni donnée de carte.
- Table `payments` : une ligne par checkout (référence `SN-…-1`, `-2` après un nouvel essai), statut, montant, identifiants SumUp, réponse épurée (`raw_last_response` sans carte ni payeur).
- Table `payment_refunds` : un remboursement par cause (annulation, retrait d’articles, paiement tardif), jamais deux fois.
- Tables `payment_settings` / `payment_setting_changes` : paramètres et historique (qui, quoi, quand).

## 7. Points à vérifier sur le compte SumUp réel

La documentation de SumUp n’était pas accessible lors du développement. L’intégration suit l’API publique (`POST /v0.1/checkouts` avec `hosted_checkout.enabled`, `GET` et `DELETE /v0.1/checkouts/{id}`, `POST /v0.1/me/refund/{transaction_id}`, `GET /v0.1/me`). Lors du premier essai en test, vérifier :

- que la réponse de création contient bien `hosted_checkout_url` (sinon le client voit « paiement momentanément indisponible ») ;
- que le statut lu passe à `PAID` / `FAILED` / `EXPIRED` et que `transactions[].id` est l’identifiant attendu par le remboursement ;
- que le champ `valid_until` est accepté (sinon le retirer dans `SumUpService::createCheckout`) ;
- que la page SumUp redirige bien vers la page de retour (`redirect_url`).

Tous ces noms de champs sont isolés dans `App\Services\SumUpService`.
