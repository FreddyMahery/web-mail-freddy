# Architecture du webmail

[Retour au README](../README.md) · [Validation](maintenance.md) · [Serveur mail](serveur-mail.md) · [Références](references.md)

L'application PHP lit le courrier sur Dovecot par IMAP chiffré et l'envoie à Postfix par SMTP authentifié. Les boîtes Maildir restent sur le serveur mail : aucun courriel n'est stocké localement. Seules les préférences d'affichage (nom affiché, signature, apparence, couleur, pagination) sont gardées dans une petite base SQLite locale, sans aucun mot de passe.

```mermaid
flowchart LR
    B["Navigateur / HTTPS"] --> A["Apache + public/index.php"]
    A --> R["Router : session et CSRF"]
    R --> C["Contrôleurs et Twig"]
    C --> I["IMAPClient / TLS"]
    C --> S["SMTPClient / PHPMailer / TLS"]
    I --> D["Dovecot et Maildir"]
    S --> P["Postfix"]
    P --> D
    C --> K["Session chiffrée, cache et fichiers temporaires hors public/"]
    C --> Q["Préférences et contacts SQLite (storage/)"]
    C --> W["Pilote de mot de passe : none ou passwd-file Dovecot"]
```

| Élément | Responsabilité |
|---|---|
| `public/index.php`, `src/Router.php` | Routes, contrôle de session, CSRF sur toutes les mutations authentifiées |
| `src/Session.php`, `src/LoginThrottle.php` | Cookie sécurisé, expiration d'inactivité, secret IMAP chiffré et limitation des essais |
| `src/Controllers/` | Login, boîte, lecture, composition, recherche, Contacts, Paramètres et actions API |
| `src/Database.php` | Ouverture unique de la base SQLite (`0600`, exceptions PDO, attente sur verrou) partagée par les préférences et le carnet |
| `src/ThreadGrouper.php` | Regroupement en conversations (union-find sur `Message-ID`, `References`, `In-Reply-To`, repli sur le sujet de base) |
| `src/AddressBook.php` | Carnet d'adresses par compte : validation stricte, recherche `LIKE` échappée, suggestions, import sans doublon, limites de taille |
| `src/Preferences.php` | Préférences par utilisateur en SQLite (PDO, requêtes préparées), validation et 6 thèmes de couleur au contraste AA |
| `src/Password/` | Interface `PasswordChanger`, pilotes `none` et `dovecot-passwdfile` (SHA512-CRYPT, écriture atomique sous verrou), politique de mot de passe |
| `src/IMAPClient.php` | UID réels avec contexte de dossier, lecture MIME, dossiers SPECIAL-USE, brouillons, copies Sent et suppression UIDPLUS ciblée |
| `src/SMTPClient.php` | TLS strict, envoi multipart/alternative, pièces jointes et conservation du MIME envoyé |
| `src/HtmlSanitizer.php`, `templates/` | Nettoyage du HTML reçu et rendu des vues Twig ; en-tête et tiroir des dossiers partagés dans `templates/partials/` |
| `src/SecurityHeaders.php` | CSP stricte (`'self'` seulement) et en-têtes de sécurité envoyés avec chaque réponse |
| `public/js/` | Actions par `data-action` (`app.js`), boîte, rédaction Quill 2, Paramètres, saisie automatique des destinataires (combobox WAI-ARIA) et bouton « Ajouter aux contacts », sans `innerHTML` |
| `public/css/` | Palette unique en couleurs unies (`theme.css`, apparences claire et sombre), interface responsive (`webmail.css`, `settings.css`) |
| `docker/`, `compose*.yaml` | Image PHP (cibles `dev` et `demo`) et démo autonome avec Postfix/Dovecot jetable |
| `tests/`, `.github/workflows/ci.yml` | Tests unitaires, laboratoire Postfix/Dovecot éphémère, contrôle visuel Chrome (`tests/ui/`) et CI PHP 8.2/8.3 |

```mermaid
sequenceDiagram
    participant N as Navigateur
    participant W as Webmail PHP
    participant D as Dovecot
    participant P as Postfix
    N->>W: POST /login + CSRF
    W->>D: IMAPS, certificat vérifié
    D-->>W: Authentification
    W-->>N: Cookie HttpOnly et SameSite
    N->>W: GET /mailbox/folder/{dossier}
    W->>D: LIST SPECIAL-USE, SELECT, FETCH UID
    D-->>W: Messages et UID
    W-->>N: HTML assaini, liens dossier + UID
    N->>W: POST /compose + CSRF
    W->>P: SMTP STARTTLS + AUTH, MIME HTML et texte
    P-->>W: Message accepté
    W->>D: APPEND du MIME envoyé vers dossier \Sent
    W-->>N: Confirmation ou avertissement si copie échouée
```

Les identifiants SMTP/IMAP saisis au login sont chiffrés dans la session à l'aide de `storage/session.key` (permissions `0600`). Une installation neuve crée cette clé localement ; elle n'est pas dans Git. `uploads/temp/` contient les pièces jointes pendant l'envoi, puis elles sont supprimées. Les appels à la suppression IMAP requièrent UIDPLUS pour `UID EXPUNGE` ; si le serveur ne l'annonce pas, l'application refuse la suppression ciblée. La configuration du DNS, des utilisateurs et du serveur mail est indépendante de l'interface : suivre [le guide serveur](serveur-mail.md).

Le HTML reçu passe par une liste d'éléments et attributs autorisés. Les images distantes et les liens `javascript:` sont retirés ; la CSP n'autorise que des fichiers du site (voir « Ressources locales et CSP stricte »).

## Apparence claire, sombre ou automatique

La préférence `appearance` (`light`, `dark`, `auto`) est posée par le serveur sur `<html data-theme="…">` : la page arrive déjà dans la bonne apparence, sans JavaScript ni clignotement.

```mermaid
flowchart LR
    P["Preferences::get()"] --> H["&lt;html data-theme&gt;"]
    H --> S["color-scheme : light, dark ou light dark"]
    S --> V["light-dark(clair, sombre) dans theme.css"]
    T["Preferences::themeCss()"] --> V
```

- `theme.css` déclare chaque couleur de surface, de texte et d'alerte en paire [`light-dark()`](https://developer.mozilla.org/fr/docs/Web/CSS/color_value/light-dark) ; [`color-scheme`](https://developer.mozilla.org/fr/docs/Web/CSS/color-scheme) choisit la valeur (`light dark` suit `prefers-color-scheme` pour « Automatique »).
- Les variables Bootstrap (`--bs-body-bg`, `--bs-body-color`, `--bs-border-color`…) sont reliées à la palette, ce qui couvre champs, menus et modales.
- Chaque couleur d'accent a une variante pour le sombre (`accent_dark`, `soft_dark`), injectée par `Preferences::themeCss()`.
- Un navigateur sans `light-dark()` ignore le bloc `@supports` et garde un thème clair complet.
- Le HTML des messages reçus est assaini sans attribut `style` : il hérite des couleurs de l'apparence et reste lisible.
- `ThemeContrastTest` lit les paires de `theme.css` et vérifie le contraste AA dans les deux apparences ; `tests/ui/check_ui.py` le vérifie sur les pages rendues.
- La page de connexion reste claire : l'apparence est une préférence du compte, connue seulement après la connexion.

Références : [docs/references.md](references.md).



## Ressources locales et CSP stricte

Depuis la 1.4, le navigateur ne charge que des fichiers du site : la politique `Content-Security-Policy` est `default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`, sans `unsafe-inline`, `unsafe-eval` ni nonce.

```mermaid
flowchart LR
    T["Modèles Twig : HTML seul"] -->|"data-action, data-uid"| A["app.js : délégation d'événements"]
    A --> P["inbox.js, compose.js, settings.js…"]
    T --> C["/css/*.css et /theme/{nom}.css"]
    T --> V["/assets : Bootstrap, Font Awesome, Quill 2"]
    H["SecurityHeaders"] -->|"CSP, Referrer-Policy, Permissions-Policy"| N["Navigateur"]
```

- Plus de `onclick` : chaque bouton déclare `data-action="nom"` ; `app.js` écoute les clics une seule fois et n'exécute que les actions enregistrées par les scripts de page (`WebMail.on()`).
- Plus de `<style>` : les couleurs du thème viennent de `/theme/{nom}.css` (`ThemeController`), qui ne dépend que du nom de thème et se met en cache ; les styles de la rédaction sont dans `compose.css`.
- Les données dont un script a besoin passent par des attributs `data-*` ou par un bloc `<script type="application/json">`, jamais exécuté.
- Les styles posés par JavaScript via le CSSOM (`element.style.width = …`) restent permis ; un attribut `style="…"` ne l'est pas.
- [Quill 2](https://quilljs.com/docs/upgrading-to-2-0) remplace Quill 1.3.6 (alerte [CVE-2021-3163](https://nvd.nist.gov/vuln/detail/CVE-2021-3163)) ; le HTML envoyé vient de `getSemanticHTML()`.
- `FrontendSecurityTest` échoue si un modèle référence un CDN, un script ou un style intégré, un gestionnaire `on…` ou un lien `javascript:`, et vérifie les empreintes des fichiers de `public/assets`.
## Conversations

Avec la préférence `conversations` (bouton de la liste ou Paramètres › Préférences), la liste affiche une ligne par conversation : le message le plus récent, le nombre de messages et l'état non lu du fil.

```mermaid
flowchart LR
    L["IMAPClient::getMessages()"] -->|"Message-ID, In-Reply-To, References"| G["ThreadGrouper::group()"]
    G --> R["Une ligne par fil (data-thread-uids)"]
    G --> J["Bloc JSON #threadData"]
    J --> V["conversations.js : fil dépliable à la lecture"]
```

- Regroupement : deux messages sont liés s'ils partagent un identifiant (`Message-ID` de l'un cité dans `References` ou `In-Reply-To` de l'autre, ou un ancêtre commun absent de la page) ; c'est une version simplifiée de l'[algorithme de Jamie Zawinski](https://www.jwz.org/doc/threading.html), sans arbre parent/enfant puisque le fil est affiché à plat.
- Repli : à défaut d'en-têtes, le [sujet de base](https://www.rfc-editor.org/rfc/rfc5256#section-2.1) (sans `Re:`, `TR:`, `Fwd:`…) regroupe les messages, seulement si l'un d'eux est une réponse ; deux messages « Réunion » sans lien restent séparés.
- Coût : les en-têtes de fil sont déjà lus par `imap_headerinfo()` ; aucune requête IMAP supplémentaire, calcul négligeable pour 25 à 100 messages (test à moins de 50 ms pour 100).
- Actions : la sélection et la suppression rapide d'une ligne s'appliquent à tous les messages du fil présents sur la page.
- Limites : le regroupement porte sur la page affichée et le dossier courant ; un fil coupé entre deux pages apparaît sur chacune, et une réponse rangée dans Envoyés n'apparaît pas dans le fil de la boîte de réception.
## Carnet d'adresses

Chaque compte a ses contacts dans la table `contacts` de `storage/preferences.sqlite` ; toutes les requêtes filtrent sur le propriétaire (l'adresse de session), donc un compte ne lit ni ne modifie le carnet d'un autre.

```mermaid
flowchart LR
    F["Page /contacts (formulaires)"] --> C["ContactsController"]
    J["address-autocomplete.js"] -->|"GET /api/contacts?q="| C
    B["add-contact.js"] -->|"POST /api/contacts + X-CSRF-Token"| C
    C --> A["AddressBook (PDO préparé)"]
    C -->|"import"| I["IMAPClient::getRecipientAddresses('Sent')"]
    A --> D["contacts : owner, name, email, notes, dates"]
```

| Route | Rôle |
|---|---|
| `GET /contacts` | Liste et recherche (`?q=`) |
| `POST /contacts`, `POST /contacts/{id}`, `POST /contacts/{id}/delete` | Ajout, modification, suppression (formulaires, jeton CSRF) |
| `POST /contacts/import` | Destinataires À et Cc des 200 derniers messages envoyés, sans doublon |
| `GET /api/contacts?q=` | Au plus 8 suggestions JSON (début du nom, du nom de famille ou de l'adresse, 2 caractères minimum) |
| `POST /api/contacts` | Ajout depuis la lecture : 201 créé, 409 déjà présent, 422 invalide |

- Validation : adresse par `FILTER_VALIDATE_EMAIL` puis en minuscules (unicité par compte), nom sans caractère de contrôle ni `<>"` pour qu'il ne puisse pas fabriquer un en-tête, limites de 100, 254 et 1000 caractères, 2000 contacts par compte.
- La recherche échappe `%` et `_` (`LIKE … ESCAPE`) ; tout affichage passe par l'échappement Twig ou `textContent`.
- La saisie automatique suit le motif [combobox WAI-ARIA](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/) : flèches, Entrée, Tab, Échap ; elle complète le destinataire après la dernière virgule.
- Limites : pas de groupes ni d'import/export vCard ; l'import lit les 200 derniers messages envoyés pour borner le temps de réponse.
