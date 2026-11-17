# Audit de sécurité — Sithinem (Sithi Nem)

- **Date** : 17 novembre 2026
- **Type** : audit en boîte blanche (revue de code statique + audits de dépendances). Aucun test dynamique n’a été joué contre un serveur réel : PHP 8.4 et `vendor/` ne sont pas installés dans l’environnement d’audit, et aucune requête n’a été envoyée vers `demo.codenyr.fr`.
- **Périmètre** : dépôt `sithinem-projets` au commit `ca561ab` (branche `main`) : application Laravel, vues Blade/Livewire, JS client, application Windows `desktop/` (Electron).
- **Référentiels** : OWASP Top 10 2021, OWASP ASVS 4.0.3 niveau 2, Laravel Security Checklist.

## Suivi des correctifs

| ID | État | Détail |
|---|---|---|
| V-01 | **Corrigé dans le code** (17/11/2026) | `trustHosts()` limité au domaine d’`APP_URL` et à sa forme `www.` (`bootstrap/app.php`, `AppServiceProvider::trustedHosts()`), `URL::forceRootUrl(APP_URL)` en production (`AppServiceProvider::configureUrls()`), page 400 en français, tests `tests/Feature/HostHeaderTest.php`. Reste à vérifier sur le serveur (P0, ligne 2). |
| V-03 | **Corrigé** (17/11/2026) | Laravel 13.43.0, Symfony 8.1.11, Livewire 4.4.8, Flux 2.21.0, CommonMark 2.10.7 ; `composer audit` : aucun avis. `public/vendor/livewire` et `public/flux` republiés. |
| Autres | À faire | Voir section E. |

## Contexte retenu

| Élément | Valeur constatée dans le code |
|---|---|
| Framework | Laravel **13.31.0** (`composer.lock`), PHP 8.4 requis |
| Stack | Blade + Livewire 4.4.4 + Flux 2.19, Vite ; PostgreSQL (prod), MySQL (démo OVH mutualisé, Apache), SQLite (dev/tests) |
| Authentification | Laravel Fortify 1.39 (inscription, reset, 2FA TOTP, passkeys, confirmation de mot de passe) ; jeton Bearer maison pour l’application Windows (`desktop_tokens`) ; jeton partagé pour l’agent d’impression |
| Fonctions sensibles | Commandes (avec et sans compte), back-office `/admin`, API `/api/desktop/*`, API `/api/printing/*`, upload d’images catalogue, données personnelles (nom, téléphone, e-mail), SMS Twilio, Web Push, mises à jour automatiques de l’application Windows |
| Paiement en ligne | Retiré (Stripe supprimé) : **N/A** pour les webhooks de paiement |

---

## A. Résumé exécutif

Le code est globalement **de bonne qualité du point de vue sécurité** : toutes les routes d’administration sont protégées, les montants sont recalculés côté serveur, les écritures sont sérialisées par un verrou, il n’y a ni injection SQL ni XSS exploitable trouvée, les uploads d’images sont ré-encodés et renommés, et l’application Windows suit les recommandations Electron.

Les risques principaux sont ailleurs :
1. **Prise de contrôle d’un compte administrateur via un lien de réinitialisation de mot de passe empoisonné** (en-tête `Host`) : l’application ne fixe ni les hôtes de confiance ni l’URL racine. L’exploitation dépend de la configuration du serveur web (à vérifier en priorité).
2. **Les mises à jour automatiques de l’application de caisse ne sont pas signées** : quiconque prend le contrôle de l’hébergement web (FTP OVH, par exemple) peut installer un programme arbitraire sur les PC du restaurant.
3. **Dépendances PHP en retard de correctifs de sécurité** (Laravel, Symfony, Livewire, CommonMark).
4. **Sessions et jetons non révoqués** après un changement de mot de passe, et **changement d’e-mail sans mot de passe**, ce qui transforme un vol de session en prise de contrôle durable.
5. **Commandes sans compte non vérifiées** : un robot peut remplir les créneaux avec de fausses commandes et bloquer les vraies.

**Niveau de risque global : MOYEN**, pouvant monter à **ÉLEVÉ** si l’en-tête `Host` (ou `X-Forwarded-Host`) est accepté tel quel par l’hébergeur. Aucune vulnérabilité critique exploitable sans condition n’a été confirmée.

---

## B. Tableau des vulnérabilités

| ID | Titre | Catégorie OWASP | Sévérité | CVSS 3.1 | Statut | Fichier:ligne |
|---|---|---|---|---|---|---|
| V-01 | Empoisonnement de l’en-tête `Host` dans les liens de réinitialisation de mot de passe | A07 / A05 | Haute | 6.8 (AV:N/AC:H/PR:N/UI:R/S:U/C:H/I:H/A:N) | À vérifier (faiblesse confirmée dans le code, exploitabilité selon le serveur) | `bootstrap/app.php:17-21`, `app/Providers/AppServiceProvider.php:59-62` |
| V-02 | Mises à jour automatiques de l’application Windows non signées | A08 | Haute | 8.0 (AV:N/AC:H/PR:H/UI:N/S:C/C:H/I:H/A:H) | À vérifier (aucune signature configurée dans le dépôt) | `desktop/package.json:44-69`, `desktop/main.cjs:149` |
| V-03 | Dépendances Composer avec avis de sécurité publiés | A06 | Moyenne | Variable selon l’avis | Confirmée (présence des versions) | `composer.lock` |
| V-04 | Sessions web et jetons Windows conservés après changement ou réinitialisation du mot de passe | A07 | Moyenne | 6.8 (AV:N/AC:H/PR:L/UI:N/S:U/C:H/I:H/A:N) | Confirmée | `app/Actions/Fortify/ResetUserPassword.php:20-22`, `resources/views/pages/settings/⚡security.blade.php:81-100` |
| V-05 | Changement d’adresse e-mail sans mot de passe ni vérification | A07 | Moyenne | 6.8 (AV:N/AC:H/PR:L/UI:N/S:U/C:H/I:H/A:N) | Confirmée | `resources/views/pages/settings/⚡profile.blade.php:31-48` |
| V-06 | Commandes invitées non vérifiées : saturation des créneaux et commandes fantômes | A04 | Moyenne | 6.5 (AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:L/A:L) | Confirmée (logique) | `routes/web.php:35`, `app/Http/Controllers/StoreController.php:247-271` |
| V-07 | `TRUSTED_PROXIES=*` documenté comme option et tous les en-têtes `X-Forwarded-*` acceptés | A05 | Moyenne | 5.3 (AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:L/A:N) | À vérifier (dépend du `.env` de production) | `config/trustedproxy.php:11`, `README.md:124` |
| V-08 | Double authentification non obligatoire pour les administrateurs | A07 | Moyenne | 5.9 (AV:N/AC:H/PR:N/UI:N/S:U/C:H/I:N/A:N) | Confirmée | `app/Http/Middleware/RequireAdmin.php:13`, `app/Http/Controllers/Desktop/SessionController.php:28-36` |
| V-09 | Clé d’idempotence non liée à la session pour les commandes invitées (lecture de la commande d’un autre invité si la clé est connue) | A01 | Faible | 3.7 (AV:N/AC:H/PR:N/UI:N/S:U/C:L/I:N/A:N) | Confirmée | `app/Services/OrderService.php:61-64`, `app/Http/Controllers/StoreController.php:261-268` |
| V-10 | Énumération de comptes par temps de réponse sur `/api/desktop/session` | A07 | Faible | 3.7 (AV:N/AC:H/PR:N/UI:N/S:U/C:L/I:N/A:N) | Confirmée (code) | `app/Http/Controllers/Desktop/SessionController.php:21-24` |
| V-11 | Fraude SMS (« SMS pumping ») possible si Twilio est activé | A04 | Faible | 4.3 (AV:N/AC:L/PR:L/UI:N/S:U/C:N/I:N/A:L) | À vérifier (Twilio désactivé par défaut) | `app/Services/PhoneVerificationService.php:36-62` |
| V-12 | Dépendances npm vulnérables (outillage de build, application et Electron) | A06 | Faible | Variable | Confirmée (présence) | `package-lock.json`, `desktop/package-lock.json` |
| V-13 | Politique CSP sans `script-src` : pas de défense en profondeur contre le XSS | A05 | Faible | 3.1 (AV:N/AC:H/PR:N/UI:R/S:U/C:L/I:N/A:N) | Confirmée | `app/Http/Middleware/SecureTransport.php:28` |
| V-14 | Image piège (« decompression bomb ») à l’upload, réservé aux admins | A04 | Faible | 2.7 (AV:N/AC:L/PR:H/UI:N/S:U/C:N/I:N/A:L) | Confirmée (code) | `app/Services/CatalogImageService.php:14-16` |
| V-15 | Journalisation de sécurité insuffisante (connexions admin, changements de prix/catalogue, jetons Windows) | A09 | Faible | — (absence de contrôle) | Confirmée | `app/Providers/AppServiceProvider.php:47-51` |
| V-16 | Sessions stockées en clair en base (`SESSION_ENCRYPT=false`) | A02 | Info | — | Confirmée | `config/session.php:50` |
| V-17 | `$guarded = []` sur la plupart des modèles | A05 | Info | — | Confirmée (non exploitable aujourd’hui) | `app/Models/Order.php:98`, `CatalogItem.php:22`, etc. |
| V-18 | Configuration du serveur de production non vérifiable depuis le dépôt (APP_DEBUG, php.ini, permissions, vhost) | A05 | Info | — | À vérifier | — |

---

## C. Détail des vulnérabilités

### V-01 — Empoisonnement de l’en-tête `Host` dans les liens de réinitialisation

**Description.** Laravel construit les URL absolues (`url()`, `route()`) à partir de l’hôte de la requête. La notification `ResetPassword` utilisée par Fortify produit donc un lien `https://<Host reçu>/reset-password/<jeton>?email=…`. Le projet :
- n’active pas le middleware `TrustHosts` (`bootstrap/app.php` ne l’appelle pas) ;
- n’appelle pas `URL::forceRootUrl()` (seul `URL::forceScheme('https')` est utilisé) ;
- `SecureTransport` utilise bien `APP_URL` pour sa redirection HTTP→HTTPS, mais cela ne concerne pas les URL générées.

En outre, la version installée de `symfony/http-foundation` (8.1.6) est concernée par l’avis « *Generated URLs Can Point to a Host Chosen by the Client* » (corrigé en 8.1.11).

Le même problème touche le lien de suivi envoyé par SMS lors d’un changement d’heure (`app/Services/CustomerNotifier.php:25`), généré pendant la requête de l’admin.

**Code vulnérable.**

```php
// bootstrap/app.php:17-21 — aucun trustHosts()
->withMiddleware(function (Middleware $middleware): void {
    $middleware->append(SecureTransport::class);
    $middleware->web(append: [PreventSpam::class]);
})

// app/Providers/AppServiceProvider.php:59-62 — schéma forcé, pas la racine
if (app()->isProduction() || config('site.force_https')) {
    URL::forceScheme('https');
    config(['session.secure' => true]);
}
```

**Scénario d’exploitation / PoC.**

```bash
# 1. Récupérer un jeton CSRF et le cookie de session
curl -s -c j.txt https://SITE/forgot-password -o f.html
TOKEN=$(grep -oP 'name="_token" value="\K[^"]+' f.html)
# 2. Demander la réinitialisation pour l'e-mail de l'admin avec un Host piégé
curl -s -b j.txt -c j.txt https://SITE/forgot-password \
  -H 'Host: attaquant.example' --resolve attaquant.example:443:<IP_DU_SITE> \
  --data-urlencode "_token=$TOKEN" --data-urlencode 'email=admin@restaurant.fr'
# Variante si un proxy de confiance est configuré (V-07) :
curl ... -H 'X-Forwarded-Host: attaquant.example' ...
```

Si le vhost Apache/Nginx répond pour un hôte inconnu (vhost par défaut) ou si `X-Forwarded-Host` est accepté, l’admin reçoit un e-mail légitime dont le lien pointe vers `attaquant.example`. Un simple clic transmet le jeton ; l’attaquant fixe un nouveau mot de passe. La 2FA, si elle est active, limite l’impact (voir V-08).

**Vérification.** Regarder dans `storage/logs` ou dans la boîte mail de test le lien reçu après la requête ci-dessus, ou passer temporairement `MAIL_MAILER=log`.

**Impact.** Prise de contrôle du back-office (catalogue, prix, commandes, données clients).

**Correctif.**

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware): void {
    // Refuse any Host other than the public domain (inactive in local/tests).
    $middleware->trustHosts(
        at: fn () => [preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST))],
        subdomains: false,
    );
    $middleware->append(SecureTransport::class);
    $middleware->web(append: [PreventSpam::class]);
})
```

```php
// app/Providers/AppServiceProvider.php, dans boot()
if (app()->isProduction() || config('site.force_https')) {
    $root = (string) preg_replace('#^http://#', 'https://', rtrim((string) config('app.url'), '/'));
    URL::forceRootUrl($root);   // every generated URL (mails, SMS, redirects) uses APP_URL
    URL::forceScheme('https');
    config(['session.secure' => true]);
}
```

Mettre aussi à jour `symfony/http-foundation` (V-03). Test Pest à ajouter :

```php
it('builds password reset links on APP_URL whatever the Host header', function () {
    Notification::fake();
    config(['app.url' => 'https://sithinem.test']);
    app()->detectEnvironment(fn () => 'production');
    $user = User::factory()->create();

    $this->withHeader('Host', 'evil.example')->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($n) use ($user) {
        return str_starts_with($n->toMail($user)->actionUrl, 'https://sithinem.test/');
    });
});
```

**Références.** OWASP WSTG-INPV-17 (Host Header Injection), CWE-640, CWE-20 ; documentation Laravel « Configuring Trusted Hosts ».

---

### V-02 — Mises à jour automatiques de l’application Windows non signées

**Description.** `electron-updater` télécharge `latest.yml` et l’installateur depuis `https://<site>/logiciel/mises-a-jour` (`desktop/main.cjs:149`). La somme SHA-512 vérifiée vient du même serveur. Aucune signature de code n’est configurée (`win.signtoolOptions`, `azureSignOptions`, `publisherName` absents de `desktop/package.json`). Sans signature, electron-updater ne vérifie pas l’éditeur de l’installateur.

**Code concerné.**

```json
// desktop/package.json:44-69
"win": { "target": "nsis", "artifactName": "Sithinem-Setup-${version}.${ext}", "icon": "build/icon.png" },
"publish": [{ "provider": "generic", "url": "https://mise-a-jour.invalid/logiciel/mises-a-jour" }]
```

```js
// desktop/main.cjs:149-153
updater.setFeedURL({ provider: 'generic', url: config.siteUrl + '/logiciel/mises-a-jour' });
updater.autoDownload = !updateCheck;
updater.autoInstallOnAppQuit = !updateCheck;
```

**Scénario.** Un attaquant obtient l’accès FTP/SSH de l’hébergement mutualisé (mot de passe réutilisé, fuite, faille d’un autre site du même compte) et dépose un `latest.yml` avec une version supérieure et un installateur piégé. Toutes les caisses l’installent à la fermeture suivante, avec les droits de l’utilisateur Windows (jeton de session, imprimantes, réseau local).

**Vérification.** `Get-AuthenticodeSignature "Sithinem-Setup-1.1.0.exe"` sous PowerShell : un statut `NotSigned` confirme la faille. Vérifier aussi `resources/app-update.yml` dans l’installation : absence de `publisherName`.

**Impact.** Exécution de code arbitraire sur les postes du restaurant (compromission latérale depuis le site web).

**Correctif.** Signer l’application (certificat OV/EV ou Azure Trusted Signing) et figer l’éditeur attendu :

```json
"win": {
  "target": "nsis",
  "artifactName": "Sithinem-Setup-${version}.${ext}",
  "icon": "build/icon.png",
  "verifyUpdateCodeSignature": true,
  "azureSignOptions": {
    "publisherName": "NOM EXACT DU CERTIFICAT",
    "endpoint": "https://weu.codesigning.azure.net",
    "certificateProfileName": "sithinem",
    "codeSigningAccountName": "sithinem"
  }
}
```

À défaut de certificat à court terme : désactiver `autoInstallOnAppQuit`, publier les mises à jour sur un hôte distinct de l’hébergement mutualisé, protéger l’accès FTP par une clé SSH et un mot de passe unique.

**Références.** OWASP A08:2021, CWE-494 (Download of Code Without Integrity Check), documentation electron-builder « Code Signing » et « Auto Update ».

---

### V-03 — Dépendances Composer avec avis de sécurité

**Description.** Résultat de `composer audit --locked` exécuté le 17/11/2026 :

| Paquet | Version installée | Avis (tel que rapporté par `composer audit`) | Corrigé dans | Pertinence pour l’application |
|---|---|---|---|---|
| laravel/framework | 13.31.0 | CVE-2026-128083 — *Task Output Injection – Concurrency Process* | 13.40.0 | Faible : la façade `Concurrency` n’est pas utilisée |
| symfony/http-foundation | 8.1.6 | *Generated URLs Can Point to a Host Chosen by the Client* ; CVE-2026-121619 (*private_ranges* trusted proxies) ; CVE-2026-118514 (HEAD) ; *Path Rules … Script Name* ; CVE-2026-108082 (ReDoS `Cache-Control`) | 8.1.11 | **Élevée** pour l’avis sur les URL générées (lié à V-01) ; ReDoS atteignable sans authentification |
| symfony/http-kernel | 8.1.6 | CVE-2026-123339 (fragments et en-têtes forwarded) | 8.1.11 | Faible (pas de fragments) |
| symfony/routing | 8.1.6 | CVE-2026-118516 (placeholders d’hôte) | 8.1.11 | Faible (pas de routes par hôte) |
| symfony/mime | — | CVE-2026-45070 (injection d’en-têtes e-mail) | 8.1.10 | Faible (pas de paramètres MIME utilisateur) |
| symfony/serializer | 8.1.6 | CVE-2026-121623, CVE-2026-122053, CVE-2026-118515 | 8.1.11 | Faible : tiré par `web-auth/webauthn-lib` (passkeys), pas d’usage direct |
| symfony/yaml (dev) | 8.1.6 | CVE-2026-123792 (ReDoS) | 8.1.11 | Nulle en production |
| livewire/livewire | 4.4.4 | Contournement d’autorisation via `#[Authorize]` / `#[Json]` | 4.4.8 | Nulle aujourd’hui (attribut non utilisé), à corriger par principe |
| league/commonmark | 2.10.1 | Contournement de `DisallowedRawHtml` ; DoS quadratique sur les tables GFM | > 2.10.1 | Faible (pas de Markdown utilisateur trouvé) |

Les identifiants CVE ci-dessus sont repris tels quels de la base d’avis interrogée par Composer ; je ne les ai pas recoupés avec une autre source.

**Correctif.**

```bash
composer update laravel/framework "symfony/*" livewire/livewire livewire/flux league/commonmark --with-all-dependencies
php artisan restaurant:publish-assets   # régénère public/vendor/livewire et public/flux (versionnés)
composer test
git add composer.lock public/vendor/livewire public/flux && git commit -m "Update dependencies with security fixes"
```

Ajouter `composer audit` à la CI (voir F).

**Références.** OWASP A06:2021, CWE-1104.

---

### V-04 — Sessions et jetons non révoqués après changement de mot de passe

**Description.** Après une réinitialisation (`ResetUserPassword`) ou un changement de mot de passe (page `settings/security`), les autres sessions web (table `sessions`) et les jetons de l’application Windows (`desktop_tokens`, valables 30 jours glissants) restent valides. Le middleware `AuthenticateSession` (`auth.session`) n’est pas utilisé.

**Code vulnérable.**

```php
// app/Actions/Fortify/ResetUserPassword.php:20-22
$user->forceFill([
    'password' => $input['password'],
])->save();
```

```php
// resources/views/pages/settings/⚡security.blade.php:94-96
Auth::user()->update([
    'password' => $validated['password'],
]);
```

**Scénario.** Un attaquant a volé une session ou un jeton Windows (poste partagé, PC de caisse dérobé, cookie volé). L’admin s’en aperçoit et change son mot de passe : l’attaquant garde l’accès jusqu’à 30 jours pour le jeton Windows.

**PoC.**

```bash
TOKEN=$(curl -s https://SITE/api/desktop/session -H 'Accept: application/json' \
  -d email=admin@x.fr -d password='AncienMDP' | jq -r .token)
# … l'admin change son mot de passe depuis /settings/security …
curl -s https://SITE/api/desktop/session -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
# Résultat actuel : 200 avec le profil admin (attendu : 401)
```

**Impact.** Persistance d’un accès volé, y compris administrateur.

**Correctif.** Révoquer de façon centralisée :

```php
// app/Models/User.php — à ajouter dans la classe
public function revokeOtherAccess(?string $keepSessionId = null): void
{
    \Illuminate\Support\Facades\DB::table('desktop_tokens')->where('user_id', $this->id)->delete();
    \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $this->id)
        ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))
        ->delete();
}
```

```php
// app/Actions/Fortify/ResetUserPassword.php
public function reset(User $user, array $input): void
{
    Validator::make($input, ['password' => $this->passwordRules()])->validate();

    $user->forceFill(['password' => $input['password']])->save();
    $user->revokeOtherAccess();
}
```

```php
// resources/views/pages/settings/⚡security.blade.php, dans updatePassword(), après update()
Auth::user()->revokeOtherAccess(session()->getId());
```

Option complémentaire : ajouter `'auth.session'` aux groupes `auth` de `routes/web.php` et `routes/settings.php`. Tests à ajouter : un jeton Windows renvoie 401 après reset ; une seconde session est déconnectée après changement de mot de passe.

**Références.** OWASP ASVS 3.3.3 et 3.3.4, CWE-613.

---

### V-05 — Changement d’e-mail sans mot de passe ni vérification

**Description.** `/settings/profile` (middleware `auth` seul) permet de changer l’adresse e-mail sans ressaisir le mot de passe. `User` n’implémente pas `MustVerifyEmail`, donc la nouvelle adresse n’est jamais vérifiée, et l’ancienne adresse n’est pas prévenue.

**Code vulnérable.**

```php
// resources/views/pages/settings/⚡profile.blade.php:31-46
public function updateProfileInformation(): void
{
    $user = Auth::user();
    $this->email = \App\Models\User::normalizeEmail($this->email);
    $validated = $this->validate($this->profileRules($user->id));
    $user->fill($validated);
    ...
    $user->save();
```

**Scénario.** Une session ouverte sur un poste partagé (ou volée) permet de remplacer l’e-mail par celui de l’attaquant, puis de lancer « mot de passe oublié » : prise de contrôle définitive. Sur un compte admin, cela ouvre le back-office.

**Vérification.** Connecté, ouvrir `/settings/profile`, changer l’e-mail : aucune demande de mot de passe, aucun e-mail envoyé à l’ancienne adresse.

**Correctif.**

```php
// resources/views/pages/settings/⚡profile.blade.php
public string $current_password = '';

public function updateProfileInformation(): void
{
    $user = Auth::user();
    $this->email = \App\Models\User::normalizeEmail($this->email);
    $rules = $this->profileRules($user->id);
    if ($this->email !== $user->email) {
        // Changing the sign-in address needs the password.
        $rules['current_password'] = ['required', 'string', 'current_password'];
    }
    $validated = $this->validate($rules);
    $previous = $user->email;
    $user->fill(\Illuminate\Support\Arr::only($validated, ['name', 'email']));
    if ($user->isDirty('email')) {
        $user->email_verified_at = null;
    }
    $user->save();
    $this->reset('current_password');
    if ($previous !== $user->email) {
        \Illuminate\Support\Facades\Mail::raw(
            'L’adresse de connexion de votre compte Sithinem vient d’être modifiée. Si ce n’est pas vous, contactez le restaurant.',
            fn ($m) => $m->to($previous)->subject('Adresse e-mail modifiée'),
        );
    }
    Flux::toast(variant: 'success', text: __('Profile updated.'));
}
```

Ajouter le champ mot de passe dans le formulaire (affiché seulement quand l’e-mail change). À moyen terme, implémenter `MustVerifyEmail` au moins pour les comptes admin.

**Références.** OWASP ASVS 3.7.1, CWE-620.

---

### V-06 — Commandes invitées non vérifiées : saturation des créneaux

**Description.** Sans compte, une commande n’exige qu’un prénom, un nom et un téléphone au bon format, non vérifié (`placeAsGuest`). La capacité d’un créneau est exprimée en euros : chaque fausse commande consomme de la capacité. Limites actuelles : `throttle:20,1` sur `/commandes` et 60 POST/min/IP dans `PreventSpam`. Avec quelques IP, un robot peut remplir tous les créneaux de la semaine (horizon `SlotService::HORIZON`).

**Code concerné.**

```php
// routes/web.php:35
Route::post('/commandes', [StoreController::class, 'place'])->block()->middleware('throttle:20,1')->name('orders.store');
```

```php
// app/Http/Controllers/StoreController.php:262
$order = $user ? $orders->place($user, ...$arguments) : $orders->placeAsGuest($data['first_name'], $data['last_name'], ...$arguments);
```

**PoC (à lancer uniquement sur un environnement de test).**

```bash
for i in $(seq 1 15); do
  curl -s -c c$i -b c$i https://TEST/panier -o /dev/null
  T=$(curl -s -b c$i https://TEST/panier | grep -oP 'name="_token" value="\K[^"]+' | head -1)
  curl -s -b c$i -c c$i https://TEST/panier -d _token=$T -d type=product -d id=<ID> -d quantity=50 -o /dev/null
  K=$(curl -s -b c$i https://TEST/panier | grep -oP 'name="idempotency_key" value="\K[^"]+')
  curl -s -b c$i https://TEST/commandes -d _token=$T -d slot_id=<SLOT> -d phone=0600000000 \
    -d first_name=Bot -d last_name=$i -d idempotency_key=$K -o /dev/null
done
# Puis : GET /creneaux?date=… → le créneau apparaît complet.
```

**Impact.** Déni de service métier (clients réels refusés), commandes préparées pour rien, pollution des statistiques.

**Correctif.**

```php
// app/Http/Controllers/StoreController.php, au début de place(), avant validate()
if (! $request->user()) {
    $phoneKey = 'guest-order-phone:'.hash('sha256', preg_replace('/\D/', '', (string) $request->input('phone')));
    $ipKey = 'guest-order-ip:'.hash('sha256', (string) $request->ip());
    foreach ([[$ipKey, 3, 3600], [$phoneKey, 3, 86400]] as [$key, $max, $decay]) {
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, $max)) {
            throw ValidationException::withMessages(['phone' => 'Trop de commandes sans compte depuis cette connexion ou ce numéro. Créez un compte ou appelez le restaurant.']);
        }
    }
    foreach ([[$ipKey, 3600], [$phoneKey, 86400]] as [$key, $decay]) {
        \Illuminate\Support\Facades\RateLimiter::hit($key, $decay);
    }
}
```

Compléter par un plafond métier : par exemple, une commande invitée au-delà d’un montant (`RestaurantSetting::guest_max_total`) ou au-delà d’une part de la capacité d’un créneau exige un compte ; et une action « Annuler toutes les commandes de ce numéro » dans le back-office. Lorsque Twilio est activé, le code actuel impose déjà un compte vérifié : c’est la protection la plus solide.

**Références.** OWASP A04:2021, OWASP Automated Threats OAT-021 (Denial of Inventory), CWE-799.

---

### V-07 — Proxies de confiance trop larges

**Description.** `config/trustedproxy.php` accepte `*`, et le README le propose (« ou `*` si PHP n’est joignable que par lui »). Le middleware `TrustProxies` du framework accepte alors **tous** les en-têtes `X-Forwarded-For/Host/Port/Proto/Prefix`. Si `*` est utilisé alors que PHP est joignable directement, un client peut choisir son IP apparente (contournement des limites par IP : connexion, inscription, commandes, SMS) et son hôte (V-01).

**Code concerné.**

```php
// config/trustedproxy.php:11
'proxies' => env('TRUSTED_PROXIES') ?: null,
```

**Vérification.**

```bash
for i in $(seq 1 8); do
  curl -s -o /dev/null -w '%{http_code}\n' -X POST https://SITE/login \
    -H "X-Forwarded-For: 203.0.113.$i" -d email=x@x.fr -d password=bad -d _token=…
done
# Si aucun 429 n'apparaît après 5 essais, l'IP est usurpable.
```

**Correctif.** Ne faire confiance qu’aux en-têtes utiles, jamais à `X-Forwarded-Host` :

```php
// bootstrap/app.php, dans withMiddleware()
$middleware->trustProxies(
    at: env('TRUSTED_PROXIES') ?: null,
    headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
        | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
        | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT,
);
```

Et dans le README : remplacer « ou `*` » par la liste des plages IP réelles (Cloudflare, répartiteur), en précisant que `*` n’est acceptable que si le pare-feu interdit tout accès direct à PHP.

**Références.** CWE-348, documentation Laravel « Configuring Trusted Proxies ».

---

### V-08 — 2FA non obligatoire pour les administrateurs

**Description.** La 2FA est disponible mais facultative. `RequireAdmin` vérifie seulement le rôle, et l’API Windows délivre un jeton de 30 jours avec le seul mot de passe si la 2FA n’est pas activée.

**Code concerné.**

```php
// app/Http/Middleware/RequireAdmin.php:13
abort_unless($request->user()?->role === 'admin', 403);
```

**Impact.** Un mot de passe admin divulgué (hameçonnage, réutilisation) suffit pour administrer le site et ouvrir un jeton Windows.

**Correctif.**

```php
// app/Http/Middleware/RequireAdmin.php
public function handle(Request $request, Closure $next): Response
{
    $user = $request->user();
    abort_unless($user?->role === 'admin', 403);
    if (app()->isProduction() && ! $user->two_factor_confirmed_at) {
        return redirect()->route('security.edit')
            ->with('error', 'Activez la double authentification pour accéder à l’administration.');
    }

    return $next($request);
}
```

```php
// app/Http/Controllers/Desktop/SessionController.php, après le contrôle du rôle
if (app()->isProduction() && ! ($user->two_factor_secret && $user->two_factor_confirmed_at)) {
    throw ValidationException::withMessages(['email' => 'Activez la double authentification sur le site avant d’utiliser l’application Windows.']);
}
```

**Références.** OWASP ASVS 2.2.1, CWE-308.

---

### V-09 — Clé d’idempotence non liée à la session (invités)

**Description.** `idempotency_key` vient du formulaire. Pour un invité, `OrderService::placeOrder` cherche `where('user_id', null)->where('idempotency_key', $key)` et **renvoie la commande existante**, que `StoreController::place` ajoute ensuite à `guest_orders` de la session courante, ce qui ouvre `/commande-confirmee/{id}` (nom, téléphone, contenu, message).

**Code vulnérable.**

```php
// app/Services/OrderService.php:61-64
$existing = Order::query()->where('user_id', $user?->id)->where('idempotency_key', $key)->first();
if ($existing) {
    return $existing;
}
```

```php
// app/Http/Controllers/StoreController.php:264-268
if ($order->isGuest()) {
    $ids = array_map('intval', (array) $request->session()->get('guest_orders', []));
    $request->session()->put('guest_orders', array_slice(array_values(array_unique([...$ids, $order->id])), -10));
}
```

**Scénario.** La clé est un UUID v4 aléatoire : l’exploitation suppose de la connaître (HTML d’un poste partagé, cache, historique de formulaire, journaux d’un proxy). L’attaquant rejoue un POST `/commandes` avec un panier quelconque et cette clé : il est redirigé vers la confirmation de la commande de la victime.

**Correctif.**

```php
// app/Http/Controllers/StoreController.php, dans place(), après l'appel au service
if ($order->isGuest() && ! $order->wasRecentlyCreated
    && ! in_array($order->id, array_map('intval', (array) $request->session()->get('guest_orders', [])), true)) {
    // A replayed key belongs to another browser: never hand its order over.
    abort(409, 'Cette commande a déjà été envoyée depuis un autre appareil.');
}
```

Test Pest : deux sessions invitées, la seconde rejoue la clé de la première → 409 et aucune donnée de la première commande dans la réponse.

**Références.** OWASP A01:2021, CWE-639.

---

### V-10 — Énumération de comptes par temps de réponse (API Windows)

**Description.** Si l’e-mail n’existe pas, `Hash::check` n’est pas exécuté : la réponse est ~200 ms plus rapide (bcrypt coût 12).

```php
// app/Http/Controllers/Desktop/SessionController.php:21-24
$user = User::query()->where('email', User::normalizeEmail($data['email']))->first();
if (! $user || ! Hash::check($data['password'], $user->password)) {
```

**Vérification.** Mesurer `time_total` de `curl -w` sur 5 essais avec un e-mail existant et un e-mail inconnu (dans la limite de 5/min/e-mail).

**Correctif.**

```php
$user = User::query()->where('email', User::normalizeEmail($data['email']))->first();
// Same bcrypt cost whether the account exists or not.
$valid = Hash::check($data['password'], $user?->password ?? '$2y$12$'.str_repeat('a', 53));
if (! $user || ! $valid) {
    throw ValidationException::withMessages(['email' => 'Adresse e-mail ou mot de passe incorrect.']);
}
```

Remarque : l’inscription indique déjà « adresse déjà utilisée », ce qui est un compromis d’ergonomie accepté ; la limite `PreventSpam` (5 / 10 min / IP) en réduit l’usage.

**Références.** OWASP WSTG-IDNT-04, CWE-208.

---

### V-11 — Fraude SMS si Twilio est activé

**Description.** Tout compte (inscription libre, sans vérification d’e-mail) peut demander un code SMS vers n’importe quel numéro international (`normalize()` accepte `+[1-9]…`). Limites : 1/min et 10/jour par compte, 5/h par numéro, 20/h par IP. Avec des comptes jetables et plusieurs IP, des SMS vers des numéros surtaxés peuvent être déclenchés (fraude « SMS pumping »).

**Correctif.** Restreindre l’envoi aux indicatifs servis (France et DOM) et activer la protection Twilio :

```php
// app/Services/PhoneVerificationService.php, dans send(), avant l'appel Twilio
if (! preg_match('/^\+(33|262|590|594|596|269|687|689)[1-9][0-9]{7,9}$/D', $phone)) {
    throw ValidationException::withMessages(['phone' => 'La vérification par SMS n’est disponible que pour les numéros français.']);
}
```

Côté console Twilio : *Verify Fraud Guard* activé, *Geo Permissions* limitées à la France, alerte de consommation.

**Références.** OWASP Automated Threats OAT-009 / SMS pumping, CWE-799.

---

### V-12 — Dépendances npm vulnérables

**Racine** (`npm audit --package-lock-only`) : 16 alertes (5 critiques, 8 hautes, 3 moyennes), notamment `vite-plus` 0.3.0 → `tinypool` (pollution de prototype → RCE), `oxfmt`, `@vitest/mocker` ; `concurrently` / `shell-quote` (injection de commande) ; `vite` / `launch-editor` ; `laravel-vite-plugin` / `picomatch` (ReDoS) ; `source-map-js`.
**Application Windows** : 14 alertes (8 hautes, 6 moyennes), principalement `undici` (via `node-gyp` / `@electron/rebuild`, outillage `electron-builder`).

**Pertinence.** Ces paquets servent à **compiler** les assets et l’installateur : ils ne sont pas exécutés par le site en production (assets précompilés dans `public/build`). Le risque concerne le poste du développeur et la CI. `electron-updater` 6.8.9, embarqué dans l’application, n’apparaît pas dans les alertes.

**Correctif.**

```bash
npm install vite-plus@1.7.0 laravel-vite-plugin@latest concurrently@latest --save
npm audit fix
npm run build && git add package.json package-lock.json public/build
cd desktop && npm audit fix && npm test
```

Vérifier après la montée de `vite-plus` (changement majeur) que `npm run build` produit les mêmes fichiers attendus par les tests.

**Références.** OWASP A06:2021, CWE-1395.

---

### V-13 — CSP sans restriction de scripts

**Description.** La politique est `object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'`. Aucun `script-src` : un éventuel XSS futur ne serait pas limité. Aucun XSS n’a été trouvé (une seule sortie brute : le QR code SVG de la 2FA généré par Fortify).

**Correctif progressif.** Commencer en mode rapport, avec nonce Vite :

```php
// app/Http/Middleware/SecureTransport.php, avant $next($request)
\Illuminate\Support\Facades\Vite::useCspNonce();
// après la réponse :
$nonce = \Illuminate\Support\Facades\Vite::cspNonce();
$response->headers->set('Content-Security-Policy-Report-Only',
    "default-src 'self'; script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; img-src 'self' data: blob:; font-src 'self' https://fonts.bunny.net; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'");
```

(`'unsafe-eval'` reste nécessaire tant qu’Alpine/Livewire utilisent la version standard ; Livewire 4 propose une version compatible CSP à évaluer.) Passer en `Content-Security-Policy` une fois les rapports propres. Ajouter aussi `includeSubDomains` au HSTS si tous les sous-domaines sont en HTTPS.

**Références.** OWASP ASVS 14.4.3, CWE-1021 / CWE-79 (défense en profondeur).

---

### V-14 — Image piège à l’upload (admins)

**Description.** `imagecreatefromstring()` décode l’image entière avant tout contrôle de dimensions. Un PNG de 20 Mo peut représenter 30 000 × 30 000 pixels (~3,6 Go en mémoire) : erreur fatale ou saturation du processus PHP. Réservé aux admins, d’où la sévérité faible.

**Correctif.**

```php
// app/Services/CatalogImageService.php, au début de store()
$size = @getimagesize($file->getPathname());
if ($size === false || $size[0] * $size[1] > 40_000_000) {
    throw ValidationException::withMessages(['image' => 'Cette photo est trop grande : 40 mégapixels au maximum.']);
}
```

Et ajouter `dimensions:max_width=8000,max_height=8000` aux règles `image` de `AdminOperations::saveItem()` et de `MenuCategoryService`.

**Références.** CWE-409.

---

### V-15 — Journalisation de sécurité insuffisante

**Description.** Les changements de statut de commande sont historisés (`order_status_histories`), mais rien n’est journalisé pour : connexions admin (web et Windows), échecs de connexion, création/révocation de jetons Windows, modifications de prix, de promotions, d’horaires ou de capacité, attribution du rôle admin.

**Correctif (minimal).**

```php
// app/Providers/AppServiceProvider.php, dans boot()
Event::listen(\Illuminate\Auth\Events\Failed::class, fn ($e) => logger()->channel('daily')->warning('auth.failed', ['email_hash' => hash('sha256', (string) ($e->credentials['email'] ?? '')), 'ip' => request()->ip()]));
Event::listen(Login::class, fn ($e) => $e->user instanceof User && $e->user->role === 'admin'
    ? logger()->channel('daily')->info('auth.admin_login', ['user_id' => $e->user->id, 'ip' => request()->ip()]) : null);
```

Puis une table `admin_audit_logs` alimentée par `AdminOperations` et `CatalogManagementService` (acteur, action, avant/après). Ne jamais journaliser mot de passe, code SMS, jeton (la simulation SMS locale journalise le code, ce qui est acceptable uniquement parce qu’elle est bloquée hors `local`, `PhoneVerificationService.php:29-33`).

**Références.** OWASP A09:2021, ASVS 7.1-7.2, CWE-778.

---

### V-16 — Sessions non chiffrées en base (Info)

Les sessions (`database`) contiennent le panier, `guest_orders`, l’identifiant utilisateur. Une fuite de la base (sauvegarde, phpMyAdmin) permettrait de reconstruire des sessions valides avec leur identifiant. **Correctif** : `SESSION_ENCRYPT=true` dans le `.env` de production (coût négligeable). Références : ASVS 3.2.

### V-17 — `$guarded = []` (Info)

`Order`, `OrderItem`, `CatalogItem`, `Category`, `Promotion`, `TimeSlot`, `MenuRule`, `MenuCategory`, `RestaurantSetting` acceptent toutes les colonnes en affectation de masse. Aujourd’hui, chaque `fill()`/`create()` reçoit des données issues de `validate()` ou construites par le code : **non exploitable**. Risque de régression si un futur développeur écrit `->fill($request->all())`. **Correctif** : déclarer `#[Fillable([...])]` au moins sur `Order` et `RestaurantSetting`, ou ajouter une règle PHPStan/Semgrep interdisant `$request->all()`. Références : CWE-915.

### V-18 — Configuration de production à vérifier (Info)

Non vérifiable depuis le dépôt. Points à contrôler sur `demo.codenyr.fr` et sur la production :

```bash
curl -sI https://SITE/ | grep -iE 'x-powered-by|server|strict-transport|content-security'
curl -s -o /dev/null -w '%{http_code}\n' https://SITE/.env           # attendu 404
curl -s -o /dev/null -w '%{http_code}\n' https://SITE/.git/HEAD      # attendu 404
curl -s -o /dev/null -w '%{http_code}\n' https://SITE/composer.lock  # attendu 404
curl -s -o /dev/null -w '%{http_code}\n' https://SITE/storage/logs/laravel.log  # attendu 404
curl -s https://SITE/route-inexistante-xyz | grep -i 'whoops\|stack trace'      # attendu vide (APP_DEBUG=false)
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: evil.example' https://SITE/  # attendu 400/404 (V-01)
```

Vérifier aussi : racine web = `public/` (sur OVH mutualisé, le dossier `www` doit pointer vers `public/`, pas vers la racine du projet) ; `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning` ; `php.ini` : `expose_php=Off`, `display_errors=Off`, `session.cookie_secure=1` ; pas d’exécution PHP dans `public/storage` (ajouter un `.htaccess` `php_flag engine off` ou `<FilesMatch "\.php$"> Require all denied </FilesMatch>` dans `storage/app/public`) ; `RESTAURANT_PRINT_TOKEN` d’au moins 32 caractères aléatoires ; le jeton Twilio évoqué dans `docs/securite-et-publication.md` (« partagé dans la conversation ») a bien été révoqué.

---

## D. Bonnes pratiques déjà en place

**Contrôle d’accès**
- Toutes les routes `/admin/*` sont dans un groupe `auth` + `RequireAdmin` (`routes/web.php:49`) ; les services refont le contrôle (`abort_unless($actor->role === 'admin', 403)` dans `OrderService`).
- Routes client protégées contre l’IDOR : `StoreController::show()` et `tracking()` comparent `user_id` ; la confirmation invitée exige l’identifiant dans la session (`authorizeGuest`).
- Rôle non affectable en masse (`User` : `#[Fillable(['name','email','password'])]`), aucun admin créé automatiquement, commande Artisan dédiée.
- API Windows : jeton de 64 caractères (`Str::random`), stocké haché SHA-256, expiration après 30 jours d’inactivité, réservé aux admins, 2FA et codes de secours pris en charge, limites dédiées (`desktop-login` 5/min/e-mail, 10/min/IP).
- API d’impression : jeton partagé ≥ 32 caractères comparé avec `hash_equals`, jeton de réclamation UUID par tâche.

**Intégrité métier**
- Prix recalculés côté serveur, montants en centimes, total attendu comparé (« Le tarif a changé »), quantités bornées (1-50, 50 références max).
- Écritures sérialisées par `RestaurantLock` + `lockForUpdate` : pas de course sur la capacité des créneaux.
- Transitions de statut contrôlées (`Order::TRANSITIONS`), lignes de commande figées.
- Clés de menus composés validées strictement (`DynamicMenuService::decode`), types de catalogue en liste blanche (`CatalogService::model`, `whereIn` sur les routes).

**Injections et XSS**
- Aucune requête SQL construite avec une entrée utilisateur (`orderByRaw`/`DB::raw` uniquement sur des chaînes constantes ; noms de tables `{kind}_items` issus de listes blanches).
- Aucune sortie `{!! !!}` sur une donnée utilisateur ; `@json` (encodage `JSON_HEX_*`) pour les données injectées en JS ; le JS client utilise `textContent`.
- Pas d’`exec`, `unserialize`, `eval` ni de lecture de fichier dérivée d’une entrée.
- Sitemap échappé (`htmlspecialchars` ENT_XML1).

**Uploads**
- Images décodées par GD puis **ré-encodées en WebP**, renommées en UUID, stockées sous `catalog/` : élimine polyglottes, SVG/HTML et path traversal.

**SSRF**
- Abonnements Web Push limités à une liste blanche d’hôtes (FCM, Mozilla, Apple, WNS), sans port ni identifiants (`PushController::store`).
- Seuls appels HTTP sortants : Twilio (URL fixe) et `api.pwnedpasswords.com` (délai 3 s).

**Authentification et sessions**
- Fortify : limitation 5/min e-mail+IP, 2FA (limite 5/min), passkeys liés à `APP_URL`, confirmation du mot de passe avant la page sécurité, mot de passe actuel requis pour changer de mot de passe et supprimer le compte.
- Production : 12 caractères min., majuscules/minuscules, chiffres, symboles, vérification « Have I Been Pwned ».
- Bcrypt coût 12, e-mails normalisés en minuscules, logout qui invalide la session et régénère le jeton CSRF.
- Pot de miel `website_url` et limites par IP sur inscription, mot de passe oublié, panier, commande, SMS (avec mise à jour conditionnelle anti-course pour la vérification du téléphone).
- CSRF actif sur tout le groupe `web`, aucune exception déclarée.

**Transport et en-têtes**
- Redirection 308 vers `APP_URL` en HTTPS (sans réutiliser l’en-tête Host), HSTS, `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`, `Permissions-Policy`, `X-Robots-Tag` et `Cache-Control: no-store` sur les pages privées, suppression de `X-Powered-By`, cookie de session `Secure` forcé en production.
- `.htaccess` : `-Indexes`, `-MultiViews`.

**Données personnelles (RGPD)**
- Suppression de compte avec anonymisation des commandes, purge automatique (36 mois), suppression des sessions, passkeys, abonnements push et jetons Windows à l’effacement.
- Aucune donnée personnelle ni secret trouvé dans l’historique git (86 commits analysés) ; `.env` ignoré.

**Application Windows (Electron)**
- `nodeIntegration: false`, `contextIsolation: true`, `sandbox: true`, navigation et nouvelles fenêtres bloquées, permissions et téléchargements refusés, jeton chiffré par `safeStorage` (DPAPI) et jamais exposé au rendu, URL du site forcée en HTTPS sans chemin ni identifiants, redirections refusées pour ne pas envoyer le jeton ailleurs.

**Outillage**
- Pint, PHPStan (Larastan) et Pest en CI ; tests dédiés à la protection du site, à l’API Windows, aux commandes invitées et aux données personnelles.

---

## E. LISTE DES MODIFICATIONS À FAIRE

### P0 — immédiat (avant toute mise en ligne réelle)
- [x] **V-01** `bootstrap/app.php`, `app/Providers/AppServiceProvider.php` : activer `trustHosts()` sur le domaine d’`APP_URL` et `URL::forceRootUrl()` en production ; ajouter le test Pest du lien de réinitialisation. — Effort **S**
- [ ] **V-01 / V-18** Serveur : envoyer `curl -H 'Host: evil.example' https://SITE/` et une demande « mot de passe oublié » avec Host modifié ; vérifier que le lien reçu pointe sur le vrai domaine. — **S**
- [x] **V-03** `composer.lock` : mettre à jour `laravel/framework` (≥ 13.40), `symfony/*` (≥ 8.1.11), `livewire/livewire` (≥ 4.4.8), `league/commonmark` ; relancer `restaurant:publish-assets` et commiter `public/vendor/livewire`, `public/flux`. — **S**
- [ ] **V-18** Serveur : contrôler `APP_DEBUG=false`, `APP_ENV=production`, racine web = `public/`, 404 sur `/.env`, `/.git/HEAD`, `/composer.lock`, `/storage/logs/laravel.log` ; vérifier la révocation du jeton Twilio mentionné dans la documentation. — **S**

### P1 — sous 7 jours
- [ ] **V-02** `desktop/package.json` : signer l’installateur (Azure Trusted Signing ou certificat OV), fixer `publisherName` ; en attendant, désactiver `autoInstallOnAppQuit` et sécuriser l’accès FTP/SSH de l’hébergement. — **M**
- [ ] **V-04** `app/Models/User.php`, `app/Actions/Fortify/ResetUserPassword.php`, `⚡security.blade.php` : révoquer jetons Windows et autres sessions après changement/réinitialisation ; tests associés. — **S**
- [ ] **V-05** `⚡profile.blade.php` : exiger le mot de passe pour changer d’e-mail et prévenir l’ancienne adresse. — **S**
- [ ] **V-07** `bootstrap/app.php`, `README.md` : limiter les en-têtes de proxy de confiance (pas de `X-Forwarded-Host`), retirer la recommandation `*` ; vérifier la valeur de `TRUSTED_PROXIES` sur chaque serveur. — **S**
- [ ] **V-08** `RequireAdmin.php`, `Desktop/SessionController.php` : imposer la 2FA aux admins en production. — **S**
- [ ] **V-06** `StoreController::place()` : limites par IP et par téléphone pour les commandes invitées. — **S**

### P2 — sous 30 jours
- [ ] **V-06** Plafond métier pour les commandes invitées (montant ou part de capacité) et action d’annulation groupée par numéro dans le back-office. — **M**
- [ ] **V-09** `StoreController::place()` : refuser (409) une clé d’idempotence invitée rejouée depuis une autre session ; test. — **S**
- [ ] **V-10** `Desktop/SessionController.php` : `Hash::check` factice si l’e-mail est inconnu. — **S**
- [ ] **V-11** `PhoneVerificationService::send()` : restreindre aux indicatifs français ; activer Fraud Guard et Geo Permissions chez Twilio avant d’activer les SMS. — **S**
- [ ] **V-12** `package.json` / `desktop/package.json` : monter `vite-plus` 1.7.0, `concurrently`, `laravel-vite-plugin`, `npm audit fix`, reconstruire `public/build`. — **M**
- [ ] **V-15** `AppServiceProvider` + nouvelle table `admin_audit_logs` : journaliser connexions admin, échecs, jetons Windows, changements de prix/promotions/horaires/capacité. — **M**
- [ ] **V-16** `.env` de production : `SESSION_ENCRYPT=true`. — **S**
- [ ] **V-18** `storage/app/public/.htaccess` : interdire l’exécution PHP ; `php.ini` : `expose_php=Off`, `display_errors=Off`. — **S**

### P3 — amélioration continue
- [ ] **V-13** `SecureTransport.php` : CSP avec `script-src` à nonce, d’abord en `Report-Only` ; HSTS `includeSubDomains`. — **M**
- [ ] **V-14** `CatalogImageService.php` : borne de 40 mégapixels avant décodage ; règle `dimensions`. — **S**
- [ ] **V-17** Modèles : remplacer `$guarded = []` par des listes `Fillable` explicites (au moins `Order`, `RestaurantSetting`). — **M**
- [ ] **V-05** Implémenter `MustVerifyEmail` (au minimum pour les admins). — **M**
- [ ] RGPD : documenter la procédure d’effacement d’une commande invitée sur demande (pas de compte = pas d’auto-service), et la durée de conservation dans `/confidentialite`. — **S**
- [ ] CI : ajouter `composer audit`, `npm audit --omit=dev --audit-level=high`, Semgrep (voir F). — **S**

---

## F. Durcissement recommandé

### Middleware d’en-têtes (complément à `SecureTransport`)

```php
// app/Http/Middleware/SecureTransport.php — en-têtes supplémentaires, après $next($request)
$response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
$response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
$response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');
if ($enforced && $request->isSecure()) {
    $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
}
```

### Apache (OVH mutualisé) — `public/.htaccess`, à ajouter

```apache
# Never serve dotfiles or backups
<FilesMatch "^\.|\.(bak|old|orig|sql|log|sh|env)$">
    Require all denied
</FilesMatch>
Header always unset X-Powered-By
```

Et `storage/app/public/.htaccess` (servi via le lien `public/storage`) :

```apache
<FilesMatch "\.(php|phtml|phar|php\d)$">
    Require all denied
</FilesMatch>
Options -ExecCGI -Indexes
```

### Nginx (production PostgreSQL)

```nginx
server {
    listen 443 ssl http2;
    server_name restaurant.fr;            # pas de server_name "_" sur ce bloc
    root /var/www/sithinem/public;
    index index.php;

    # Default vhost elsewhere returns 444 for unknown hosts (V-01)
    location ~ /\.(?!well-known) { deny all; }
    location ~* ^/storage/.*\.(php|phtml|phar)$ { deny all; }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
    client_max_body_size 25m;
    server_tokens off;
}
server { listen 443 ssl default_server; ssl_reject_handshake on; }
```

PHP-FPM : pool dédié, utilisateur sans droit d’écriture hors `storage/` et `bootstrap/cache/`, `disable_functions = exec,passthru,shell_exec,system,proc_open,popen`, `open_basedir = /var/www/sithinem:/tmp`, `expose_php = Off`, `display_errors = Off`, `session.cookie_secure = 1`.

### CI (GitHub Actions) — étapes à ajouter

```yaml
- name: Composer audit
  run: composer audit --locked --abandoned=report
- name: npm audit (production deps)
  run: npm audit --omit=dev --audit-level=high
- name: Semgrep
  run: pipx run semgrep scan --config p/php --config p/owasp-top-ten --error
```

Larastan est déjà en place ; envisager le niveau 8 et une règle personnalisée interdisant `$request->all()` et `{!! !!}`. `.github/dependabot.yml` ne couvre aujourd’hui que `github-actions` : ajouter `composer` (`/`), `npm` (`/`) et `npm` (`/desktop`).

### Supervision
- Alerte sur les pics de 429, de 419 et d’échecs de connexion admin.
- Surveiller la file `notification_outbox` (échecs) et la table `desktop_tokens` (nouveaux postes).
- Sauvegardes chiffrées de la base, test de restauration trimestriel.
- Revue annuelle des comptes admin et des jetons Windows actifs.

---

## Fichiers ou informations manquants pour conclure

- `.env` de production et de démonstration (au moins : `APP_ENV`, `APP_DEBUG`, `APP_URL`, `TRUSTED_PROXIES`, `SESSION_*`, `LOG_LEVEL`, `MAIL_*`).
- Configuration du vhost (OVH : dossier racine du multisite ; production : bloc Nginx ou Apache) et `php.ini` effectif (`php -i`).
- Installateur Windows publié (pour vérifier la signature Authenticode) et contenu de `/logiciel/mises-a-jour`.
- Configuration Twilio (Geo Permissions, Fraud Guard) si les SMS doivent être activés.
- Accès à un environnement de recette pour jouer les PoC dynamiques (V-01, V-04, V-06, V-07).
