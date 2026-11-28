# CLAUDE.md — Sithinem (Sithi Nem)

Site de commande à emporter d’un traiteur asiatique (restaurant unique), avec back-office et impression automatique des tickets (agent PowerShell `scripts/`).
L’utilisateur et l’interface sont **en français** ; le code, les noms et les commentaires sont en anglais.

## Pile technique

- **Laravel 13**, PHP **8.4 obligatoire** (le `composer.lock` refuse 8.3), Livewire 4, Flux, Blade, Tailwind 4, Vite (via `vite-plus` 1.7, commande `vp` ; `vite` y est un alias de `@voidzero-dev/vite-plus-core`, posé par `vp migrate` dans `package.json`, à garder).
- Auth : **Laravel Fortify** (inscription, connexion, mot de passe oublié, 2FA TOTP, passkeys, confirmation de mot de passe).
- Base : SQLite en développement/tests, **PostgreSQL en production**. Sessions, cache et file d’attente en base (`database`).
- Web Push (`minishlink/web-push`). **E-mails et SMS : Brevo** (API v3, seule classe concernée : `BrevoService`, derrière `App\Contracts\EmailSender`/`SmsSender` ; templates `BREVO_TEMPLATE_*`, repli sur les e-mails Laravel sans template ; `MAIL_MAILER=brevo` facultatif ; voir `docs/brevo.md`). Le code de vérification SMS (6 chiffres, haché, 10 min, 5 essais, usage unique) est géré par `PhoneVerificationService` (désactivé par défaut). **Paiement en ligne : SumUp** (page de paiement hébergée, `SumUpService` + `PaymentService`, voir `docs/paiement-sumup.md`). Identifiants dans `.env` (`SUMUP_API_KEY`, `SUMUP_MERCHANT_CODE`, `SUMUP_TEST_*`), réglages dans l’onglet admin « Encaissement » (`/admin/paiements`, table `payment_settings`, désactivé par défaut). `stripe_session_id` ne sert plus (anciennes commandes Stripe).
- L’ancienne application Windows (Electron, `desktop/`, `/api/desktop/*`) a été **supprimée** (table `desktop_tokens` supprimée par migration). Seul reste l’agent d’impression PowerShell (`scripts/Start-OrderPrinter.ps1`, voir `docs/impression-commandes.md`) ; les tickets s’impriment automatiquement 30 min avant le retrait (`restaurant_settings.print_lead_minutes`, réglable dans « Créneaux & capacité »).

## Commandes utiles

```sh
composer test                 # config:clear + Pint (test) + PHPStan + Pest — la CI lance la même chose
php artisan test --filter=Nom # un test précis
vendor/bin/pint               # formatage (preset laravel)
npm run build                 # assets → public/build (versionné ! reconstruire après toute modif JS/CSS)
php tests/Integration/CapacityConcurrency.php   # concurrence réelle, nécessite PostgreSQL
php artisan restaurant:admin email@exemple.fr   # donner le rôle admin à un compte existant
php artisan db:seed --class=RestaurantDemoSeeder # carte de démonstration (local uniquement)
```

- `npm run build` télécharge la police depuis `fonts.bunny.net` (plugin `laravel:fonts`) : il faut un accès réseau à ce domaine.
- `public/build/` est **commité** : un JS modifié sans rebuild part en production avec l’ancienne version.
- `public/vendor/livewire` et `public/flux` sont **versionnés** (comme `public/build`) et régénérés par `php artisan restaurant:publish-assets`, lancé automatiquement après chaque `composer install/update` : commiter le résultat après une mise à jour de Livewire/Flux (un test vérifie qu’ils correspondent aux versions installées). La version gratuite de Flux sert `flux-lite.min.js` sous les noms `flux.js` et `flux.min.js` : ne pas copier `flux.min.js` (il ne contient pas `fluxInputViewable`, le bouton « œil » des mots de passe casse).

## Hébergement de démonstration

- `https://demo.codenyr.fr` : **OVH mutualisé, Apache, MySQL** (pas PostgreSQL). Le code doit donc rester compatible MySQL. La suite passe aussi sur MySQL 8 : `DB_CONNECTION=mysql DB_DATABASE=<base de test dédiée> … php artisan test` (ne pas supposer d’identifiants auto-incrémentés à 1 ni de guillemets `"` dans le SQL généré).
- Apache y compresse les réponses PHP en gardant le `Content-Length` d’origine : tout fichier envoyé par PHP avec sa taille (scripts Livewire/Flux) casse en `ERR_HTTP2_PROTOCOL_ERROR`. D’où les copies statiques et la règle `no-gzip` de `public/.htaccess`.
- **Ne jamais mettre de `.htaccess` restrictif à la racine du projet** (`Require all denied`) : Apache applique aussi les `.htaccess` des dossiers parents de la racine web, le site entier répond alors 403 (incident du 18/11/2026). La protection de `.env` passe par le réglage OVH « dossier racine » = `public/`.

## Architecture

- `routes/web.php` : parcours client (carte, panier, commande, suivi) et `/admin/*` (middleware `auth` + `RequireAdmin`).
- `routes/settings.php` : pages Livewire du starter kit (`/settings/profile`, `/settings/security`, `/settings/appearance`), composants dans `resources/views/pages/settings/⚡*.blade.php`.
- `routes/api.php` : webhook SumUp `/api/payments/sumup`, `/api/printing/*` (agent d’impression, jeton partagé).
- `app/Services` : toute la logique métier. `OrderService` (création/modification de commandes), `SlotService` (créneaux), `CatalogService` (prix, paniers), `DynamicMenuService` (formules), `MenuCategoryService` (catégories de menus : tuiles de l’onglet Menus ; les formules sans catégorie y apparaissent directement, en tuiles, après les catégories), `PersonalDataService` (RGPD : effacement/anonymisation/purge), `RestaurantLock` (verrou global).
- `app/Support/OrderPresenter.php` : format JSON des commandes du « mode commande » du tableau admin.
- Vues client : `resources/views/restaurant/*` avec le composant `x-restaurant-layout` (`:admin="true"` pour le back-office). Les pages d’auth Fortify (`resources/views/pages/auth/*`) utilisent `layouts/auth.blade.php`, qui s’appuie aussi sur `x-restaurant-layout`.
- Parcours client (refonte de novembre 2026) : état d’ouverture de l’accueil par `SlotService::openingStatus()` (calculé sur les horaires, sans la capacité), « Tout voir » de la carte en sections par catégorie (pastilles collantes qui défilent jusqu’à la section, `#rubrique-{id}`), fiche plat (`dialog[data-product-sheet]`, `bindCatalogCards`), badge « Populaire » (3 plats les plus vendus, 5 au moins), panier avec boutons − / +, jours en pastilles (liens `?date=`), premier créneau présélectionné, suggestions desserts/boissons (`StoreController::suggestions`, catégories `dessert`/`drink`), barre panier mobile avec sous-total (`CatalogService::summary()`), bandeau cookies réduit (seuls des cookies nécessaires). Le choix « Payer en ligne » reste affiché grisé quand il est coupé (voulu, message réglable dans « Encaissement »).
- Pages d’erreur françaises : `resources/views/errors/{403,404,419,429,500,503}.blade.php` (gabarit commun `errors/page.blade.php`, autonome, sans base de données).
- Tâches planifiées (`routes/console.php`) : notifications push (10 s), relecture des paiements SumUp en attente puis annulation des commandes impayées (1 min, délai réglable), purge RGPD (04:00), nettoyage des jetons de réinitialisation.

## Performances

- `Product::categoryCode()` lit les codes via `App\Support\CategoryCodes` (instance *scoped*, une requête SQL par requête HTTP, vidée à chaque enregistrement de catégorie). Ne pas réintroduire de requête par produit.
- Les ventes par plat de l’accueil (`FeaturedProductService::unitsSold()`) sont en cache 15 min, oubliées à chaque enregistrement de `Order`/`OrderItem`.
- `tests/Feature/ResponsivenessTest.php` borne le nombre de requêtes de l’accueil.

## Règles métier à respecter

- **Montants en centimes** (entiers) partout. Les lignes de commande figent nom, composition et prix.
- **Toute écriture métier passe par les services et `RestaurantLock`** (capacité des créneaux en euros, horaires, catalogue). Ne jamais écrire directement dans `orders`/`time_slots` depuis un contrôleur, un import ou un nouvel endpoint.
- Rôles : `users.role` = `client` (défaut) ou `admin`. Aucun admin créé automatiquement.
- Commandes : statuts dans `Order::STATUSES`, transitions dans `Order::TRANSITIONS`, origine `online`/`phone`/`counter`. Pour une commande saisie par le personnel, `user_id` = l’admin et les coordonnées client sont sur la commande.
- **Commande sans compte** (invité) : prénom, nom, **adresse e-mail** (`orders.customer_email`, en minuscules, effacée par la purge RGPD) et téléphone obligatoires (`OrderService::placeAsGuest`), `user_id` = `null` (`Order::isGuest()`). E-mail de confirmation `CustomerNotifier::orderConfirmed()` (`App\Mail\OrderConfirmed` ou template Brevo `order_confirmed`), envoyé après commit quand la commande arrive en cuisine (payée en ligne : à la confirmation SumUp, `OrderService::confirmOnlinePayment`), à tous les clients en ligne (compte : adresse du compte, avec lien de suivi ; invité : adresse saisie, sans lien ; rien pour les commandes du personnel) ; le changement d’heure de retrait leur est aussi envoyé par e-mail. **Pas de suivi en ligne, volontairement** : ni lien de suivi, ni bandeau d’accueil, ni lien dans le SMS ; seulement la page de confirmation `/commande-confirmee/{order}`, ouverte uniquement à la session navigateur qui a passé la commande (`guest_orders` en session). Avec la vérification SMS active, l’invité qui paie sur place vérifie son numéro par SMS sans créer de compte (seul ce numéro est accepté à la commande). L’historique d’une action du client invité a `user_id` = `null`.
- Fuseau métier : Europe/Paris ; dates stockées en UTC.
- **Paiement** : qui peut payer comment est décidé **uniquement** par `PaymentService::allowedPaymentMethods()` (carte pour tous ; sur place avec un téléphone vérifié, compte ou invité — le client, connecté ou invité, vérifie son numéro par SMS dans le formulaire du panier quand il choisit « sur place » (`CheckoutPhoneVerificationController`, routes `checkout-phone.send`/`checkout-phone.check` ; compte : `pending_phone` → `phone` vérifié, comme dans la carte « Mon téléphone » de `/mon-compte` (`PhoneVerificationController`, routes `phone.send`/`phone.check` ; `/verifier-telephone` redirige vers `/mon-compte#telephone` ; avec la vérification active, le formulaire « Mes informations » ne modifie plus le numéro), boutons `formaction` qui renvoient les champs saisis ; numéros vérifiés en session `verified_guest_phones`) — sauf si l’admin ne l’exige plus, et jamais d’impasse). Commande payée en ligne : `awaiting_payment` (créneau réservé, hors cuisine) → `received` quand SumUp confirme (`PaymentService::sync()`, idempotent : webhook `/api/payments/sumup`, page de retour, planificateur, bouton admin). Ne jamais valider sur la seule redirection ni sur le contenu du webhook. Annulation par le restaurant = remboursement total ; une commande annulée ne se rétablit plus ; articles retirés = différence remboursée, ajoutés = complément sur place. Les appels HTTP SumUp ne se font jamais dans `RestaurantLock` (remboursements envoyés après commit). Le ticket affiche le règlement (`PaymentService::summary()`).
- **Offres promotionnelles** (`promotions`, `PromotionService`, onglet « Offres promotionnelles » de la carte) : remise sur des articles (prix barré), « X acheté(s) = Y offert(s) / remisé(s) », remise sur la commande dès un montant. Appliquées par `CatalogService::quote()` sur les seuls plats à la carte (menus, formules et offres groupées exclus), jugées sur le **jour de retrait**. Le panier et la commande doivent calculer avec la même date, sinon « Le tarif a changé ». Chaque remise hors prix barré devient une ligne `item_type = promotion` à prix négatif. Quand le restaurant retire un article, `OrderService::reprice()` recalcule ces lignes sur ce qui reste (les prix des articles restent figés) ; une ligne de remise ne se retire pas à la main et le total ne descend jamais sous zéro.

- **Produits réservés aux menus** : une catégorie `menu_only` (« Réservée aux menus » ; « Plat enfant », « Accompagnement enfant », « Dessert enfant », « Boisson enfant » créées par migration) rend ses produits invendables seuls (`Product::menuOnly()`, hérité de la catégorie, scope `soldAlone()`, `CatalogService::productAvailable(..., insideMenu: true)`). Ils ne se vendent que dans une **formule à étapes** (`menu_rules.uses_steps`, table `menu_rule_steps` : catégorie, obligatoire, min/max, `depends_on` = rang de l’étape « plat » dont les `compatible_side_ids` filtrent les choix). Prix = prix de la formule + `products.menu_supplement`. Clé panier `composed:` avec `steps`, validée par `DynamicMenuService::quote()`. **Types de menus** (`menu_types`, `MenuTypeService`, section « Types de menus » de la page Formules ; « Menu enfant » et « Menu étudiant » créés par migration avec leurs 4 catégories) : chaque catégorie réservée peut appartenir à un type (`categories.menu_type_id`). Le type se choisit **sur la formule** (« Type de formule » : Classique / Menu enfant / Menu étudiant / Étapes personnalisées ; `menu_rules.menu_type_id`) : rien à régler, une étape obligatoire à 1 choix par catégorie du type, dans l’ordre, l’accompagnement suivant le plat (`DynamicMenuService::defaultSteps`, appliqué à l’enregistrement en réutilisant les étapes existantes). Un plat réservé sans accompagnement coché les propose tous (de son type uniquement). Une étape peut être **incluse** (`menu_rule_steps.included`, « Au choix / Inclus » par catégorie dans le formulaire) : pas d’écran de choix, tous les articles disponibles de la catégorie (autorisés par le plat s’il y a dépendance) sont ajoutés à la composition par `quoteSteps()`, sans supplément ; les choix envoyés pour une étape incluse sont ignorés. Le formulaire des étapes personnalisées est volontairement simple (catégorie, « Le client… choisit / choisit s’il le souhaite / reçoit tout », nombre d’articles 1 à 3, ↑ ↓) : `steps.*.choice` ; la dépendance accompagnement → plat est calculée à l’enregistrement (une catégorie `side` suit l’étape `main`/`chef_main` précédente). L’ancien format (`required`, `min_choices`, `depends_on`) reste accepté.

## Authentification — points d’attention

- Les e-mails sont **toujours stockés en minuscules** (mutateur `User::email()`, helper `User::normalizeEmail()`). Fortify met en minuscules ce qui est saisi à la connexion / réinitialisation : toute recherche `where('email', …)` hors Fortify doit passer par `User::normalizeEmail()`.
- **Double authentification facultative pour les admins** (depuis le 22/11/2026, la cliente ne pouvait pas l’activer seule), activable dans le back-office : page « Sécurité » `/admin/securite` (`AdminSecurityController`, actions Fortify, toutes les routes derrière `password.confirm`). Ceux qui l’ont activée la gardent (elle est demandée à la connexion). Si `site.admin_two_factor` est vrai, elle redevient obligatoire : `RequireAdmin` renvoie alors un admin sans 2FA confirmée vers cette page (403 en JSON). Pour un admin, `/settings/security` renvoie vers cette page (les clients y gèrent toujours leur 2FA). Réglage `site.admin_two_factor` (`ADMIN_REQUIRE_TWO_FACTOR`, **faux par défaut**, faux dans `phpunit.xml` : les tests qui en dépendent l’activent eux-mêmes).
- Changer d’adresse e-mail (`settings/profile`) exige le mot de passe actuel et prévient l’ancienne adresse (`App\Mail\EmailAddressChanged`).
- La vérification par SMS n’accepte que les numéros français, métropole et outre-mer (`PhoneVerificationService::SMS_COUNTRY_CODES`), contre la fraude aux SMS surtaxés.
- Une commande d’invité déjà passée avec une clé d’idempotence n’est rendue qu’à la session qui l’a passée (`StoreController::place`).
- Redirection après connexion : `/dashboard` → `StoreController::dashboard` (admin → `/admin`, client avec panier → `/commande`, sinon « Mes commandes ») ; l’URL demandée initialement est prioritaire.
- Limitation : 5 essais de connexion/minute par e-mail+IP (Fortify), puis page 429 en français. `PreventSpam` limite inscription et mot de passe oublié à 5 envois / 10 min **par IP** (attention aux IP partagées 4G/Wi-Fi) et contient un champ piège `website_url`.
- La vérification d’e-mail est active côté Fortify mais `User` n’implémente pas `MustVerifyEmail` : le middleware `verified` laisse donc passer tout le monde.
- HTTPS : `SecureTransport` (ajouté **après** `TrustProxies`) redirige vers `APP_URL` en HTTPS en production ou avec `FORCE_HTTPS`. Derrière un proxy qui termine le TLS, définir `TRUSTED_PROXIES` (config `config/trustedproxy.php`), sinon boucle de redirection.
- En production, la règle de mot de passe interroge `api.pwnedpasswords.com` ; le délai est réduit à 3 s (`AppServiceProvider::PWNED_TIMEOUT`, 30 s par défaut chez Laravel) pour ne pas dépasser la limite du serveur web (503 alors que le compte est créé).
- `config/hashing.php` : `HASH_VERIFY=false` par défaut. Un mot de passe haché hors Laravel (`$2a$`/`$2b$`, argon, MD5 ou texte clair via phpMyAdmin) provoquait une erreur 500 à **chaque** tentative de connexion sur ce compte ; il est maintenant vérifié par `password_verify()` puis réécrit en `$2y$`, ou simplement refusé.
- Passkeys : l’identifiant de la partie de confiance vient de `APP_URL` — il doit correspondre exactement au domaine public.
- Connexion limitée aussi à 30 essais/heure par compte (toutes IP) et 20/minute par IP (`FortifyServiceProvider::LOGIN_*`). « Mot de passe oublié » répond pareil que le compte existe ou non (liaison de `FailedPasswordResetLinkRequestResponse`).
- Journal de sécurité : canal `security` (`storage/logs/security-*.log`, 180 jours, `SECURITY_LOG_DAYS`) — échecs de connexion, connexions admin, réinitialisations, rôle admin accordé, rapports CSP. Jamais de mot de passe.
- CSP des scripts **en mode rapport** (`Content-Security-Policy-Report-Only`, `SecureTransport::scriptPolicy()`, rapports sur `/api/csp-report`) : tout `<script>` en ligne doit porter `nonce="{{ Vite::cspNonce() }}"`, aucun attribut `onclick`/`onchange` (utiliser `data-print` / `data-autosubmit`, un test le vérifie). Quand le journal ne montre plus de violation légitime, renommer l’en-tête en `Content-Security-Policy`.
- HSTS avec `includeSubDomains` (`HSTS_INCLUDE_SUBDOMAINS`, vrai par défaut), envoyé aussi sur la redirection de `https://sithinem.fr`. Photos : 40 mégapixels au plus (`CatalogImageService::MAX_PIXELS`).

## Conventions

- Textes visibles en français soigné (apostrophes typographiques ’, espaces avant « : »), messages d’erreur explicites pour le client.
- Tests Pest dans `tests/Feature` (base SQLite en mémoire, `RefreshDatabase`). Ajouter un test pour chaque correction de bug.
- Pint + PHPStan (larastan) doivent rester verts.
- Ne pas versionner `.env`, clés VAPID, clé d’API Brevo, jeton d’impression.
- Fichier de reprise de session historique : `CONTEXTE-CLAUDE.md` (environnement Windows/Herd de l’utilisateur). Documentation détaillée dans `docs/`.

## Environnement cloud (sessions Claude)

PHP 8.4 n’est pas installé par défaut sur l’image Ubuntu 24.04 et les dépôts PPA/Debian sont bloqués. Méthode qui a fonctionné :
image Docker `mirror.gcr.io/library/ubuntu:25.10` + paquets `php8.4-*` (dépôt Ubuntu en HTTP direct), `composer install --prefer-source --ignore-platform-reqs` côté hôte (les archives `api.github.com` sont refusées, `git clone` fonctionne ; `phpstan/phpstan` doit être fourni en zip local), puis exécution de `php artisan …` dans le conteneur.
