# Installation et configuration détaillées

[Retour au README](../README.md) · [Architecture](architecture.md) · [Recette et dépannage](maintenance.md) · [Serveur mail](serveur-mail.md)

Ce guide reprend pas à pas l’installation de WebMail Freddy : prérequis, configuration `.env`, lancement local ou Docker, publication Apache HTTPS et vérification du serveur mail. Le webmail n’installe pas les services mail et ne crée pas de comptes ; si aucun serveur n’existe, suivre d’abord le [guide du serveur mail](serveur-mail.md).

## Architecture générale

```mermaid
flowchart LR
    Browser["Navigateur"] -->|"HTTPS 443"| Apache["Apache + PHP"]
    Apache --> App["WebMail Freddy"]
    App -->|"IMAPS 993 : lecture et dossiers"| Dovecot["Dovecot"]
    App -->|"SMTP 587 + STARTTLS : envoi"| Postfix["Postfix"]
    Postfix -.->|"Authentification SASL"| Dovecot
    Dovecot --> PAM["PAM et comptes Linux"]
    Postfix -->|"Livraison locale"| Maildir["Boîtes Maildir"]
    Maildir -->|"Messages"| Dovecot
    App -.->|"Résolution du nom mail"| DNS["DNS / BIND9"]
```

Les mails restent sur le serveur IMAP. Le webmail les relit lors des requêtes ; il ne copie pas toute la boîte dans une base locale. Le dossier `uploads/temp/` contient des fichiers temporaires d’envoi, pas les boîtes Maildir. Seule une petite base SQLite locale (`storage/preferences.sqlite`, hors Git) garde les préférences de chaque adresse (nom affiché, signature, thème, apparence, pagination, aperçu, conversations) et son carnet d’adresses (table `contacts` : nom, adresse, notes, dates) ; jamais de mot de passe. Les tables sont créées au premier accès, sans commande de migration.

## Versions et prérequis

Ces versions sont celles du laboratoire de développement et de `composer.lock`. Elles ne garantissent pas la sécurité : installer les correctifs de la distribution et relancer `composer audit --locked` avant toute exposition.

| Outil | Référence observée | Rôle |
|---|---|---|
| Debian | 12 | Système du laboratoire |
| PHP | 8.2 (CI : 8.2 et 8.3) | Exécution de l’application |
| Composer | 2.8 | Installation depuis `composer.lock` |
| Apache | 2.4.68 | Publication HTTP/HTTPS |
| Dovecot | 2.3.19.1 | IMAP et authentification |
| Postfix | 3.7.11 | SMTP et livraison |
| BIND9 | 9.18.49 | DNS local |
| Twig | 3.31.1 verrouillé | Vues HTML |
| FastRoute | 1.3.1 verrouillé | Routage |
| PHPMailer | 7.5.0 verrouillé | SMTP et MIME à l’envoi |
| phpdotenv | 5.7.0 verrouillé | Chargement de `.env` |
| Symfony Mime | 6.4.51 verrouillé | Construction MIME des brouillons |
| Egulias Email Validator | 4.0.4 verrouillé | Validation des adresses dans Symfony Mime |
| PHPUnit / PHP_CodeSniffer | 10.5.66 / 3.13.6 | Outils de développement |
| Bootstrap / Font Awesome / Quill | 5.3.9 / 6.7.2 / 2.0.3 | Servis depuis `public/assets` (aucun CDN, fonctionne hors ligne) ; l’éditeur dispose d’un mode de saisie de secours |

`composer.json` déclare PHP >= 8.1, mais le parcours vérifié ici utilise PHP 8.2. Les extensions obligatoires sont `imap`, `mbstring`, `openssl`, `fileinfo` et `pdo_sqlite` (préférences). Les versions ultérieures de PHP nécessitent une validation propre. À partir de PHP 8.4, IMAP est distribué via PECL plutôt qu’inclus dans PHP : voir le [manuel PHP](https://www.php.net/manual/en/imap.installation.php). Vérifier aussi l’extension dans le PHP d’Apache, pas seulement dans le PHP en ligne de commande.

Pour Windows ou macOS, utiliser une VM Linux pour suivre exactement ce guide ; le navigateur peut rester sur le système hôte. Le domaine de test doit être résolu depuis la VM qui exécute PHP et depuis le poste client.

## Structure du dépôt

```mermaid
flowchart TD
    Root["web-mail-freddy/"] --> Readme["README.md : présentation ; docs/installation.md : installation"]
    Root --> Public["public/ : index.php et css/"]
    Root --> Src["src/ : routeur, session et clients mail"]
    Src --> Controllers["Controllers/ : actions HTTP"]
    Root --> Templates["templates/ : vues Twig"]
    Root --> Bin["bin/ : contrôle et routeur de développement"]
    Root --> Deploy["deploy/ : exemples Apache et PHP"]
    Root --> Docker["docker/, compose*.yaml : développement et démo"]
    Root --> Docs["docs/ : architecture, serveur mail, maintenance"]
    Root --> Tests["tests/ : unitaires, laboratoire isolé, contrôle visuel"]
    Root --> CI[".github/workflows/ : contrôles CI"]
    Root --> Roadmap["PERSPECTIVES.md, CHANGELOG.md, SECURITY.md, CONTRIBUTING.md, LICENSE"]
    Root --> Composer["composer.json et composer.lock"]
    Root --> Env[".env.example : modèle partagé"]
    Root -.-> Private[".env, vendor/, cache/, uploads/, storage/, logs/ : hors Git"]
```

| Emplacement | Fonction |
|---|---|
| `public/index.php` | Point d’entrée conservé : charge Composer, `.env`, la session et les routes |
| `src/Controllers/` | Authentification, boîte, message, composition, paramètres et API |
| `src/Preferences.php` | Préférences par adresse dans SQLite (PDO, requêtes préparées) et palette de thèmes |
| `src/Password/` | Pilotes de changement de mot de passe (`none`, `dovecot-passwdfile`) et règles de robustesse |
| `src/IMAPClient.php`, `src/SMTPClient.php` | Connexions mail et opérations sur le serveur |
| `src/Router.php`, `src/Session.php` | Aiguillage HTTP, contrôle CSRF et session chiffrée |
| `src/HtmlSanitizer.php`, `src/LoginThrottle.php` | Nettoyage HTML reçu et limitation des connexions |
| `tests/`, `.github/workflows/ci.yml` | Tests unitaires, recette mail isolée (`tests/integration/`), contrôle visuel Chrome (`tests/ui/`) et CI |
| `templates/mailbox/inbox.html.twig` | Interface principale de lecture |
| `templates/mailbox/fallback.html.twig` | Vue de secours encore utilisée en cas d’erreur |
| `templates/compose/form.html.twig` | Formulaire actif de composition |
| `templates/settings/index.html.twig` | Page Paramètres : profil, préférences, sécurité |
| `templates/contacts/index.html.twig` | Page Contacts : ajout, import, recherche, modification, suppression |
| `templates/partials/` | En-tête et tiroir des dossiers partagés (boîte, composition, Paramètres) |
| `templates/base.html.twig`, `login.html.twig`, `error.html.twig`, `message/show.html.twig` | Autres vues réellement utilisées |
| `public/js/` | Scripts des pages, sans dépendance : `app.js` (actions `data-action`, déconnexion, tiroir), `inbox.js`, `compose.js` (Quill 2), `settings.js`, `login.js`, saisie automatique, contacts, conversations |
| `public/assets/`, `assets.lock.json` | Bootstrap, Font Awesome et Quill servis en local, avec leurs licences ; versions, intégrité npm et empreintes de chaque fichier |
| `src/SecurityHeaders.php`, `src/Controllers/ThemeController.php` | CSP stricte et en-têtes de sécurité ; feuille `/theme/{nom}.css` des couleurs du thème |
| `public/css/theme.css`, `common.css`, `webmail.css`, `settings.css`, `contacts.css` | Palette centrale (apparences claire et sombre par `light-dark()`, couleurs unies), styles communs, interface mail responsive et page Paramètres |
| `docker/php/`, `compose.yaml` | Image PHP 8.2 de développement (cible `dev`) et de démo (cible `demo`) |
| `docker/mail-demo/`, `compose.demo.yaml` | Serveur mail jetable de la démo et assemblage en une commande |
| `bin/check.php` | Vérifie extensions, syntaxe PHP et chargement Twig |
| `bin/check-mail.php` | Vérifie DNS IPv4, TLS strict et dialogue IMAP/SMTP à partir de `.env`, sans mot de passe |
| `bin/seed-demo-contacts.php` | Contacts fictifs de la démo, ajoutés au démarrage (sans effet hors `APP_DEMO`) |
| `bin/dev-router.php` | Routeur du serveur PHP local ; sert aussi les CSS |
| `deploy/apache-webmail.conf`, `php-webmail.ini` | Modèles à adapter, sans secrets |
| `vendor/` | Dépendances installées par Composer, hors Git |
| `uploads/temp/`, `cache/twig/`, `storage/` | Données temporaires, cache, clé de session, préférences et carnets d’adresses, hors racine HTTP et hors Git |

Le fichier `public/index.php` est indispensable : Apache ou le serveur PHP local doit publier uniquement le dossier `public/`.

## 1. Installer PHP et les dépendances

Sur Debian 12, pour un essai local :

```bash
sudo apt update
sudo apt install php-cli php-imap php-mbstring php-sqlite3 php-xml php-curl php-zip composer git unzip openssl
git clone https://github.com/FreddyMahery/web-mail-freddy.git web-mail-freddy
cd web-mail-freddy
php -v
composer --version
composer install --no-dev --prefer-dist
composer check-platform-reqs --no-dev
```

Composer réinstalle les versions de `composer.lock` ; ne pas remplacer cette étape par `composer update`, qui change les versions. Pour une première installation, prévoir un accès réseau à Packagist et aux archives des paquets (notamment GitHub), ou un cache/mirroir Composer déjà complet. Le seul fichier `composer.lock` ne fournit pas les archives hors ligne. Le fonctionnement du verrou est décrit dans la [documentation Composer](https://getcomposer.org/doc/01-basic-usage.md).

Pour développer avec les outils supplémentaires déclarés, utiliser `composer install` sans `--no-dev`. PHPUnit et PHP_CodeSniffer sont déclarés en développement. Lancer `composer check` et `composer test`; la recette bout en bout utilise Docker et `python3 tests/integration/run.py`.

## 2. Préparer le serveur IMAP/SMTP

Si le serveur existe déjà, relever les informations suivantes auprès de son administrateur. Sinon, suivre [la procédure complète du laboratoire](serveur-mail.md).

| Paramètre | Exemple de laboratoire |
|---|---|
| Domaine des comptes | `lab.test` |
| Serveur mail | `mail.lab.test` |
| Adresse du serveur | `192.0.2.10` |
| Webmail | `webmail.lab.test` |
| Lecture | IMAPS, TCP 993, TLS implicite |
| Envoi utilisateur | SMTP, TCP 587, STARTTLS, authentification obligatoire |
| Identité de connexion | `alice@lab.test`, mot de passe du compte mail |
| Dossiers | `INBOX` et dossiers marqués `\Sent`, `\Drafts`, `\Trash` par IMAP, ou noms définis dans `.env` |

L’identité saisie sert aussi d’adresse d’expéditeur. Un identifiant court (`alice`) est complété par `MAIL_DEFAULT_DOMAIN` ; si cette clé est vide, l’adresse complète est exigée à la connexion. Pour des comptes système Dovecot, le guide explique comment associer `alice@lab.test` au compte Linux `alice`, pour **un seul domaine**. Pour que les utilisateurs changent eux-mêmes leur mot de passe dans Paramètres, le serveur doit utiliser des [utilisateurs virtuels Dovecot](serveur-mail.md#option--comptes-virtuels-dovecot-mot-de-passe-modifiable-depuis-le-webmail) et `PASSWORD_DRIVER=dovecot-passwdfile`.

Les noms `mail.lab.test` et `webmail.lab.test` doivent pointer vers les bons serveurs. Le MX concerne la réception SMTP entre serveurs ; il ne remplace pas les noms IMAP/SMTP renseignés dans `.env`. Installer la confiance dans la CA locale sur le serveur PHP et les postes clients. Le certificat doit couvrir le nom utilisé. Le serveur mail et le webmail peuvent être sur deux machines différentes.

```mermaid
flowchart TD
    A["Serveur IMAP/SMTP disponible"] --> B["Noms résolus depuis PHP"]
    B --> C["Certificats valides et CA reconnue"]
    C --> D["Compte mail et dossiers existants"]
    D --> E["Configurer .env"]
    E --> F["Contrôle local puis connexion avec un compte de test"]
    F --> G["Lecture et échange Alice/Bob"]
```

## 3. Configurer `.env`

```bash
# Conserver le fichier existant s’il est déjà configuré.
test -f .env || cp .env.example .env
chmod 600 .env
```

Éditer `.env` sans le publier. Exemple pour le serveur du laboratoire :

```dotenv
MAIL_IMAP_HOST=mail.lab.test
MAIL_IMAP_PORT=993
MAIL_IMAP_SECURITY=ssl
MAIL_SMTP_HOST=mail.lab.test
MAIL_SMTP_PORT=587
MAIL_SMTP_SECURITY=starttls
MAIL_SMTP_AUTH=true
APP_NAME="WebMail Freddy"
APP_ENV=development
APP_DEBUG=false
APP_URL=http://127.0.0.1:8080
SESSION_LIFETIME=3600
SESSION_SECURE=false
UPLOAD_MAX_SIZE=10485760
UPLOAD_ALLOWED_TYPES=jpg,jpeg,png,gif,pdf,doc,docx,txt,zip
```

| Clé | Signification et comportement actuel |
|---|---|
| `MAIL_IMAP_HOST`, `MAIL_IMAP_PORT` | Nom et port du serveur Dovecot |
| `MAIL_IMAP_SECURITY` | `ssl` recommandé pour 993 ; `tls`/`starttls` pour un service STARTTLS compatible |
| `MAIL_SMTP_HOST`, `MAIL_SMTP_PORT` | Nom et port de soumission Postfix |
| `MAIL_SMTP_SECURITY` | `starttls` ou `tls` pour 587 ; `ssl` pour 465 si le serveur l’active |
| `MAIL_SMTP_AUTH` | `true` pour utiliser les identifiants de la session |
| `MAIL_DEFAULT_DOMAIN` | Domaine ajouté aux identifiants courts pour former l’adresse d’expédition ; vide = adresse complète exigée à la connexion |
| `MAIL_TLS_CA_FILE` | Chemin absolu facultatif d’une CA privée lisible par PHP ; la chaîne et le nom restent vérifiés |
| `MAIL_FOLDER_SENT`, `MAIL_FOLDER_DRAFTS`, `MAIL_FOLDER_TRASH` | Laisser vides pour IMAP SPECIAL-USE ; remplir si le serveur utilise d’autres noms sans les annoncer |
| `APP_ENV` | `production` active le cache Twig et un en-tête HSTS ; ne l’utiliser qu’avec HTTPS configuré |
| `APP_DEBUG` | `true` expose des détails d’erreur et active le debug SMTP ; laisser `false` normalement |
| `APP_URL`, `APP_NAME` | Variables des vues ; certains libellés sont encore écrits directement dans le code |
| `SESSION_SECURE` | `false` pour HTTP local, `true` pour HTTPS uniquement |
| `SESSION_LIFETIME` | Expiration après inactivité, en secondes ; l’ID de session est renouvelé |
| `UPLOAD_MAX_SIZE` | Limite applicative par pièce jointe en octets |
| `UPLOAD_ALLOWED_TYPES` | Extensions permises, vérifiées aussi contre le type MIME détecté |
| `PASSWORD_DRIVER` | Changement de mot de passe dans Paramètres : `none` (défaut, comptes système PAM gérés par l’administrateur) ou `dovecot-passwdfile` (utilisateurs virtuels Dovecot) |
| `PASSWORD_PASSWDFILE_PATH` | Pour `dovecot-passwdfile` : chemin du fichier `passwd-file` ; PHP doit pouvoir écrire dans son dossier (remplacement atomique) |
| `APP_DEMO` | `true` affiche les comptes de démonstration sur la page de connexion ; réservé à `compose.demo.yaml` |

Le routeur vérifie les jetons CSRF sur les mutations authentifiées. Les identifiants mail saisis à la connexion sont chiffrés dans la session PHP avec une clé locale `storage/session.key` de droits `0600`. Ce fichier est propre à l'installation et ne doit jamais être publié. Les préférences sont dans `storage/preferences.sqlite` (droits `0600`). IMAP et SMTP valident la chaîne TLS et le nom du serveur ; `MAIL_TLS_CA_FILE` permet d'indiquer une CA privée **approuvée** si nécessaire. Laisser `MAIL_FOLDER_SENT`, `MAIL_FOLDER_DRAFTS` et `MAIL_FOLDER_TRASH` vides pour découvrir les attributs IMAP SPECIAL-USE ; les renseigner si le serveur ne les annonce pas.

## 4. Lancer en local

```bash
mkdir -p uploads/temp cache/twig storage cache/login
composer check
php -S 127.0.0.1:8080 -t public bin/dev-router.php
```

Ouvrir `http://127.0.0.1:8080`. Arrêter avec `Ctrl+C`. L’écoute sur `127.0.0.1` limite cet outil de développement à la machine locale. L’interface ne charge rien depuis Internet : Bootstrap, Font Awesome et Quill sont dans `public/assets`.

Le login doit s’afficher même si aucun serveur mail n’est joignable. Une connexion réussie demande ensuite un vrai compte Dovecot. Les contrôles de syntaxe ne se connectent pas à ce compte.

### Démo complète en une commande

Sans serveur mail existant, `compose.demo.yaml` lance un Postfix/Dovecot jetable (utilisateurs virtuels, certificat généré au démarrage) et le webmail sur le port 8001 :

```bash
docker compose -f compose.demo.yaml up --build
```

Ouvrir `http://127.0.0.1:8001` et se connecter avec `alice@demo.test` ou `bob@demo.test`, mot de passe `demo` (**mot de passe de démonstration uniquement**, affiché sur la page de connexion grâce à `APP_DEMO=true`). Le changement de mot de passe y utilise le pilote `dovecot-passwdfile`. Redémarrer le service `mail` remet les mots de passe à `demo` ; `docker compose -f compose.demo.yaml down -v` efface tout (messages, comptes, certificats, préférences). La démo est un projet Docker distinct (`webmail-demo`) : elle ne lit ni `.env` ni `compose.override.yaml` et ne touche pas au conteneur de développement. Port modifiable : `DEMO_PORT=8002`.

### Variante Docker

`compose.yaml` fournit PHP 8.2 avec les extensions requises et Composer ; seul Docker est nécessaire sur l’hôte.

```bash
test -f .env || cp .env.example .env
docker compose up -d --build
docker compose run --rm app composer install
docker compose run --rm app composer check
```

Ouvrir `http://127.0.0.1:8000` (port modifiable : `APP_PORT=8081 docker compose up -d`). Les commandes Composer (`composer test`, `composer audit`, `composer check-mail`…) se lancent de la même façon. Arrêter avec `docker compose down`.

Si le serveur mail tourne sur l’hôte lui-même avec une CA privée, copier `compose.override.example.yaml` en `compose.override.yaml` (ignoré par Git), y remplacer le nom du serveur et le chemin du certificat, puis mettre `MAIL_TLS_CA_FILE=/certs/mail-ca.crt` dans `.env`. Docker charge ce fichier automatiquement ; vérifier avec `docker compose exec app composer check-mail`.

Style du code : `docker compose run --rm app composer cs` (PSR-12 sur `src/`, voir `phpcs.xml`). Les captures de l’interface sont dans [docs/screenshots](screenshots/).

## 5. Publier dans Apache sur un réseau de laboratoire

Le modèle fourni utilise `/var/www/web-mail-freddy`. Adapter `DocumentRoot` et le bloc `Directory` au chemin choisi pour le clone. Si le projet est placé sous un dossier personnel, vérifier les droits de traversée avec `namei -l /chemin/du/projet/public/index.php` sans ouvrir globalement les permissions de ce dossier.

Installer le moteur PHP d’Apache pour Debian 12 :

```bash
sudo apt install apache2 libapache2-mod-php8.2 php8.2-imap php8.2-mbstring
sudo a2enmod ssl
```

Le modèle `deploy/apache-webmail.conf` publie seulement `public/`, redirige HTTP vers HTTPS et utilise `FallbackResource /index.php` pour les routes. Sur une machine utilisant PHP-FPM, adapter la liaison PHP et le SAPI ; ne pas activer mod_php et FPM sans examiner la configuration existante.

Avant d’activer le site :

1. Adapter le nom `webmail.lab.test`, les deux chemins du projet et les chemins des certificats dans le modèle.
2. Obtenir un certificat dont le SAN contient `webmail.lab.test` ; pour le TP, utiliser la CA et les commandes du guide serveur.
3. Depuis le dossier du projet, préparer les droits des fichiers privés et des répertoires écrits par PHP :

```bash
sudo chgrp www-data .env
chmod 640 .env
sudo install -d -o www-data -g www-data -m 0700 storage cache/login uploads/temp
sudo install -d -o www-data -g www-data -m 0750 cache cache/twig uploads
```

Apache doit pouvoir lire le code et `vendor/`. Il doit pouvoir écrire dans le cache et les fichiers temporaires, pas dans tout le dépôt. Les sessions utilisent le chemin défini par PHP ; vérifier qu’il est accessible au compte du serveur web.

4. Dans `.env`, mettre `APP_URL=https://webmail.lab.test`, `SESSION_SECURE=true`, `APP_DEBUG=false`. Mettre `APP_ENV=production` seulement après mise en place du certificat et du cache. La session utilise alors un cookie Secure ; tester l’URL HTTPS réelle.
5. Ajuster les limites PHP depuis `deploy/php-webmail.ini` dans le `conf.d` du SAPI choisi, par exemple `/etc/php/8.2/apache2/conf.d/99-webmail.ini`. La somme des pièces jointes doit tenir dans `post_max_size` et dans la limite SMTP ; le codage MIME augmente leur taille.
6. Installer puis valider le VirtualHost, après avoir vérifié qu’aucun autre site n’utilise le même nom :

```bash
sudo cp deploy/apache-webmail.conf /etc/apache2/sites-available/webmail-freddy.conf
sudo a2ensite webmail-freddy.conf
sudo apache2ctl configtest
# Recharger uniquement si la vérification précédente indique Syntax OK.
sudo systemctl reload apache2
```

La configuration du frontal est décrite dans la [documentation Apache](https://httpd.apache.org/docs/2.4/mod/mod_dir.html#fallbackresource). Valider ensuite Apache/HTTPS, le serveur mail cible et les permissions sur cette machine avant une mise en service.

## 6. Vérifier la connexion au serveur mail

Exécuter `composer check-mail`, puis suivre la [validation obligatoire du serveur](serveur-mail.md#validation-obligatoire-avant-de-brancher-le-webmail). Le relevé réel et les tests DNS, TLS, comptes, dossiers, livraison et refus de relais y sont détaillés. Chaque nouveau serveur doit être validé avec ses propres noms DNS, certificats et comptes de test.

Depuis la machine qui exécute PHP :

```bash
getent hosts mail.lab.test
openssl s_client -connect mail.lab.test:993 -servername mail.lab.test -verify_hostname mail.lab.test -verify_return_error -CApath /etc/ssl/certs </dev/null
openssl s_client -starttls smtp -connect mail.lab.test:587 -servername mail.lab.test -verify_hostname mail.lab.test -verify_return_error -CApath /etc/ssl/certs </dev/null
```

Ces commandes vérifient DNS et TLS, pas les mots de passe. Si la CA n’est pas installée dans le magasin système et que `MAIL_TLS_CA_FILE` est renseigné, remplacer `-CApath /etc/ssl/certs` par `-CAfile /chemin/absolu/ca.crt` dans les commandes OpenSSL. Puis se connecter dans le navigateur avec un compte de test complet, envoyer à un second compte local, vérifier la réception et la copie dans le dossier spécial des messages envoyés. Une acceptation SMTP ne garantit pas que la copie IMAP dans `Sent` a réussi. La recette détaillée figure dans [maintenance.md](maintenance.md).

## 7. Vérifier et poursuivre le développement

```bash
composer install # inclut PHPUnit et PHP_CodeSniffer ; sans --no-dev
composer check
composer cs
composer validate --strict --no-check-publish
composer audit --locked
composer test
python3 tests/integration/run.py # Docker, comptes fictifs, nettoyage automatique
python3 tests/ui/check_ui.py     # démo lancée, Chrome : débordement et contraste à 360/768/1280 px
```

`composer audit --locked` consulte les avis en ligne. Pour rejouer la recette isolée sur Debian, installer au besoin `python3` et `docker.io`, démarrer le service Docker et vérifier que `docker info` fonctionne avec le compte qui lance le test. Si Docker est déjà installé, conserver son installation existante. `tests/integration/run.py` utilise aussi OpenSSL ; il exécute le webmail dans l’image PHP du projet (`docker/php/Dockerfile`, cible `dev`), installe les dépendances dans ce conteneur et nettoie ses comptes, conteneurs et images temporaires. PHP n’est donc pas nécessaire sur l’hôte pour cette recette. Le groupe donnant accès au démon Docker possède des privilèges élevés : appliquer la politique d’accès de la machine avant de l’utiliser. Refaire `composer audit --locked` régulièrement : de nouveaux avis peuvent paraître sur des versions déjà installées. La recette Docker ne contacte pas les boîtes personnelles.

### Ressources locales (Bootstrap, Font Awesome, Quill)

Les bibliothèques de l’interface sont copiées dans `public/assets/` et suivies par Git : aucune installation ni accès Internet n’est nécessaire pour les servir. `assets.lock.json` note pour chacune la version, l’archive npm d’origine, son intégrité `sha512` et l’empreinte `sha384` de chaque fichier copié ; `composer test` (`FrontendSecurityTest`) échoue si un fichier a changé ou si un modèle référence un CDN, un script ou un style intégré.

Pour mettre à jour une bibliothèque :

1. récupérer l’archive avec `npm pack <paquet>@<version>` dans un dossier vide (npm vérifie l’intégrité publiée par le registre) ;
2. comparer `sha512-…` affiché avec `npm view <paquet>@<version> dist.integrity` ;
3. copier les mêmes fichiers (CSS, JS, polices, licence) dans un nouveau dossier `public/assets/<nom>-<version>/`, mettre à jour les chemins des modèles et les empreintes de `assets.lock.json` ;
4. relancer `composer test`, la recette et le contrôle visuel.

Le dépôt suit le code, les modèles et la documentation. `.env`, `vendor/`, `cache/`, `uploads/`, `storage/`, `logs/` et `compose.override.yaml` sont exclus. Git ne sauvegarde pas les boîtes Maildir, les clés privées TLS ou les comptes du serveur.

Après un nouveau clonage, reprendre les étapes 1 à 4 de ce guide : installer les dépendances depuis `composer.lock`, créer un `.env` propre à la machine, renseigner les serveurs IMAP/SMTP, puis lancer les contrôles. Pour modifier le code, consulter l’[architecture](architecture.md), la [maintenance](maintenance.md) et les [travaux restants](../PERSPECTIVES.md).

Le dépôt ne contient ni `.env`, ni mots de passe, ni clés TLS, ni comptes et boîtes Maildir, ni configuration active de BIND9, Postfix, Dovecot ou Apache. Avant de supprimer une ancienne installation, conserver séparément les données et paramètres du serveur mail nécessaires à sa restauration ; les guides du dépôt décrivent une nouvelle mise en place, mais ne sauvegardent pas son état réel.
