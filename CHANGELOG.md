# Journal des modifications

Toutes les évolutions notables de WebMail Freddy sont notées ici.
Format : [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) ; versions : [SemVer](https://semver.org/lang/fr/).

## [Non publié]

### Documentation

- Encadré des comptes de démonstration dans les README (alice et bob, mot de passe `demo`, propres à la démo Docker).

## [1.4.1] - 2026-12-09

Version de clôture : vérification complète sur un clone neuf, correctifs d’accessibilité et de connexion.

### Corrigé

- **Connexion par identifiant court** : le champ `type="email"` faisait refuser « alice » par le navigateur alors que `MAIL_DEFAULT_DOMAIN` complète l’adresse ; avec un domaine par défaut, le champ accepte l’identifiant et son libellé l’indique.
- **Liste au clavier** : chaque ligne de message reçoit le focus, affiche un contour et s’ouvre avec Entrée ou Espace (auparavant, seules les cases à cocher étaient atteignables).
- **Rédaction au clavier** : Tab ne reste plus piégé dans l’éditeur Quill (WCAG 2.1.2) ; un nouveau message s’ouvre avec le focus sur « À » ; contour visible au focus sur À, Sujet et la zone de texte.
- Icône de site SVG locale : le navigateur ne demande plus `/favicon.ico` (404 à chaque visite).

### Documentation

- PHPDoc sur chaque classe et méthode publique de `src/`, avec liens vers la documentation officielle.
- Perspectives : seules les pistes restantes sont listées ; capture des Paramètres rafraîchie (interrupteur des conversations).

### Tests

- `DocumentationTest` exige un PHPDoc sur les classes et méthodes publiques ; test de l’icône de site (114 tests unitaires).
- Contrôle visuel : identifiant court, ouverture d’un message au clavier, sortie de l’éditeur avec Tab (266 contrôles).

## [1.4.0] - 2026-12-09

### Sécurité

- **CSP stricte** : `script-src 'self'` et `style-src 'self'`, sans `unsafe-inline`, `unsafe-eval` ni origine externe ; `object-src 'none'`, `base-uri`, `form-action` et `frame-ancestors` limités au site.
- En-têtes `Referrer-Policy: no-referrer`, `Permissions-Policy` (caméra, micro, géolocalisation… refusés), `Cross-Origin-Opener-Policy: same-origin` ; `X-XSS-Protection: 0` comme le recommande l’OWASP (`SecurityHeaders`).
- **Quill 2.0.3** remplace Quill 1.3.6, visé par l’alerte XSS CVE-2021-3163.
- Retour de la page d’erreur sans lien `javascript:`.

### Modifié

- Bootstrap 5.3.9, Font Awesome 6.7.2 et Quill 2.0.3 servis depuis `public/assets`, avec licences ; intégrité npm et empreinte de chaque fichier dans `assets.lock.json`. L’interface fonctionne hors ligne (police Inter de Google Fonts retirée au profit des polices du système).
- Scripts et styles intégrés déplacés dans `public/js` (`app.js`, `inbox.js`, `compose.js`, `settings.js`, `login.js`, `message-page.js`) et `public/css/compose.css` ; gestionnaires `onclick` remplacés par `data-action`.
- Couleurs du thème servies par `/theme/{nom}.css` au lieu d’un bloc `<style>`.

### Corrigé

- Rédaction : plusieurs destinataires séparés par des virgules sont acceptés ; les fichiers déposés par glisser-déposer sont bien joints à l’envoi.
- La page message plein écran avait un bloc de script non fermé.

### Tests

- `FrontendSecurityTest` : aucun CDN, script, style ou gestionnaire intégré dans les modèles, aucun `eval` dans les scripts, CSP et en-têtes, empreintes des ressources locales (112 tests) ; recette à 51 contrôles (CSP, en-têtes, ressources servies).

## [1.3.0] - 2026-12-09

### Ajouté

- **Conversations** : préférence « Afficher en conversations » (Paramètres et bouton de la liste). Une ligne par fil avec le nombre de messages, regroupement par `References`/`In-Reply-To` puis par sujet de base (`ThreadGrouper`), sans requête IMAP supplémentaire.
- Fil dépliable dans le volet de lecture (`conversations.js`), accessible au clavier ; actions groupées et suppression rapide appliquées à toute la conversation.
- Deux fils d’exemple dans la démo (Budget, Réunion).
- Tests : `ThreadGrouperTest` (en-têtes, ancêtre absent, repli sur le sujet, sujets de base, 100 messages en moins de 50 ms), migration de la préférence ; recette à 50 contrôles (dont l’échappement des données du fil et le refus d’un retour externe) ; contrôle visuel à 263 contrôles.

## [1.2.0] - 2026-12-09

### Ajouté

- **Carnet d’adresses** par compte (page Contacts) : ajout, modification, recherche, suppression et import des destinataires des 200 derniers messages envoyés, sans doublon. Table `contacts` dans la base SQLite existante, créée au premier accès.
- **Saisie automatique** des destinataires dans À, Cc et Cci, accessible au clavier (motif combobox WAI-ARIA) ; bouton **« Ajouter aux contacts »** à côté de l’expéditeur, dans le volet de lecture et la page message.
- API JSON `GET/POST /api/contacts` protégée par la session et le jeton CSRF ; lien « Écrire » qui préremplit le destinataire (`/compose?to=`).
- Contacts fictifs dans la démo Docker (`bin/seed-demo-contacts.php`, idempotent).
- Tests : `AddressBookTest` (isolement entre comptes, doublons, validation, échappement `LIKE`, suggestions, import) ; recette à 48 contrôles ; contrôle visuel de la page Contacts et de la saisie au clavier (261 contrôles).

### Modifié

- Ouverture de la base SQLite regroupée dans `Database::open()` (fichier `0600`, exceptions PDO, attente sur verrou), partagée par les préférences et le carnet.

## [1.1.0] - 2026-12-09

### Ajouté

- **Apparence claire, sombre ou automatique** dans Paramètres › Préférences, enregistrée par utilisateur et posée par le serveur sur `<html data-theme>` (aucun flash au chargement). L’apparence automatique suit `prefers-color-scheme`.
- Palette sombre complète en paires `light-dark()` dans `theme.css` (surfaces, texte, bordures, alertes, champs Bootstrap, éditeur Quill), en aplats ; variantes sombres des 6 couleurs d’accent.
- Tests : contraste AA des 6 couleurs et de la palette de base dans les deux apparences, migration d’une base de préférences 1.0 ; contrôle visuel étendu au sombre et à l’automatique (246 contrôles) ; recette à 43 contrôles.
- Documentation : feuille de route (section Perspectives du README et PERSPECTIVES.md), références officielles (`docs/references.md`), capture claire et sombre.

### Modifié

- Couleurs écrites en dur remplacées par les variables de la palette (liste, lecture, composition, Paramètres, connexion).
- Gris secondaire (`--color-text-muted`) assombri à `#68707c` : 4,6:1 sur le fond de page au lieu de 4,48:1.
- Les boutons secondaires de la composition utilisent une couleur neutre fixe (texte blanc 6,1:1).

## [1.0.1] - 2026-12-09

### Corrigé

- Recette et démo : la CA jetable et le certificat serveur déclarent leurs extensions X.509 (`basicConstraints`, `keyUsage`, `extendedKeyUsage`, SAN) ; ils sont acceptés par les clients TLS stricts comme Python 3.13 (`VERIFY_X509_STRICT`), ce qui rétablit la CI.

## [1.0.0] - 2026-12-09

Première version publiée, issue de la reprise complète du projet.

### Ajouté

- Page **Paramètres** : nom affiché, signature, couleur principale (6 couleurs unies au contraste AA), 25/50/100 messages par page, aperçu affiché ou masqué.
- Changement de mot de passe par **pilotes** : `none` (comptes PAM, par défaut) et `dovecot-passwdfile` (utilisateurs virtuels, SHA512-CRYPT, écriture atomique), avec politique de mot de passe et limitation des tentatives.
- Préférences par utilisateur stockées en **SQLite** (`storage/`), sans mot de passe.
- **Démo Docker** en une commande (`compose.demo.yaml`) avec Postfix/Dovecot jetable et comptes `alice@demo.test` / `bob@demo.test`.
- Interface **responsive** de 360 px au grand écran : dossiers en tiroir, liste et lecture séparées sur mobile, zones tactiles de 44 px.
- Transfert avec pièces jointes d’origine, réponse à tous, fils de réponse (`In-Reply-To`/`References`), aperçu sans marquage lu.
- Découverte et création des dossiers spéciaux (SPECIAL-USE), brouillons IMAP sans doublon.
- Environnement Docker de développement, CI GitHub Actions (PHP 8.2 et 8.3).
- Tests : 38 tests unitaires, recette Postfix/Dovecot de 42 contrôles, contrôle visuel automatique (débordement et contraste, 93 contrôles).
- Documentation : installation, architecture, serveur mail (comptes PAM et virtuels), maintenance, README français et anglais.

### Modifié

- Thème clair unique en couleurs unies, sans dégradé ; plus de bascule automatique en mode sombre.
- PHPMailer 7, dépendances à jour, `composer audit` sans faille connue.
- Validation TLS stricte vers IMAP et SMTP, CA privée possible par `MAIL_TLS_CA_FILE`.

### Corrigé

- Notices c-client « Mailbox doesn’t exist » en fin de requête.
- UID IMAP réels avec contexte de dossier ; suppression ciblée par `UID EXPUNGE`.
- Copie dans Envoyés : avertissement visible si elle échoue après l’envoi, sans double livraison.

### Sécurité

- Jetons CSRF sur toutes les mutations, session chiffrée, cookie `HttpOnly`/`SameSite`, limitation des connexions (5 échecs par IP sur 15 minutes), HTML reçu assaini.

[Non publié]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.4.1...main
[1.4.1]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.0.0...v1.1.0
[1.0.1]: https://github.com/FreddyMahery/web-mail-freddy/compare/v1.0.0...main
[1.0.0]: https://github.com/FreddyMahery/web-mail-freddy/releases/tag/v1.0.0
