# WebMail Freddy

Webmail personnel en PHP, développé pour consulter un serveur Dovecot et envoyer des messages par Postfix. Le navigateur affiche une interface Twig ; PHP communique avec IMAP et SMTP. Le projet n’installe pas les services mail et ne crée pas de comptes. LDAP n’intervient pas dans cette architecture.

**État du projet : en développement.** La recette isolée Postfix/Dovecot du 17 octobre 2026 a réussi **28 contrôles sur 28** (33 sur 33 depuis le 9 décembre 2026 : création des dossiers spéciaux absents, aperçu sans marquage lu, transfert des pièces jointes, en-têtes de réponse), dont UID et dossiers, MIME, brouillons, CSRF, TLS et suppression ciblée. Cette recette ne valide pas automatiquement un autre serveur mail, Apache/HTTPS en production ou la délivrabilité Internet. Voir la [validation](docs/maintenance.md#validation-après-corrections--17-octobre-2026) et les [travaux restants](PERSPECTIVES.md).

## Parcours de lecture

1. Lire ci-dessous les versions, la structure et les étapes d’installation de l’application.
2. Si aucun serveur mail n’existe, suivre le [guide du serveur mail](docs/serveur-mail.md), puis revenir à la configuration `.env`.
3. Consulter l’[architecture](docs/architecture.md) pour modifier le code.
4. Suivre la [recette de validation et le dépannage](docs/maintenance.md) pour vérifier les échanges avec deux comptes de laboratoire.
5. Consulter [PERSPECTIVES.md](PERSPECTIVES.md) pour les corrections essentielles, les critères de validation et les améliorations futures.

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

Les mails restent sur le serveur IMAP. Le webmail les relit lors des requêtes ; il ne copie pas toute la boîte dans une base locale. Le dossier `uploads/temp/` contient des fichiers temporaires d’envoi, pas les boîtes Maildir. Le projet n’a pas de base SQL active ni de carnet d’adresses persistant.

## Versions et prérequis

Ces versions décrivent l’environnement et le verrou Composer retrouvés. Elles ne désignent pas les dernières versions disponibles ni une garantie de sécurité. Installer les correctifs de la distribution et vérifier les dépendances avant une future exposition.

| Outil | Référence observée | Rôle |
|---|---|---|
| Debian | 12.15 dans l’audit du 14 octobre | Système du laboratoire |
| PHP | 8.2.34 vérifié localement | Exécution de l’application |
| Composer | 2.8.11 vérifié localement | Installation depuis `composer.lock` |
| Apache | 2.4.68 dans l’audit | Publication HTTP/HTTPS |
| Dovecot | 2.3.19.1 dans l’audit | IMAP et authentification |
| Postfix | 3.7.11 dans l’audit | SMTP et livraison |
| BIND9 | 9.18.49 dans l’audit | DNS local |
| Twig | 3.31.1 verrouillé | Vues HTML |
| FastRoute | 1.3.1 verrouillé | Routage |
| PHPMailer | 7.5.0 verrouillé | SMTP et MIME à l’envoi |
| phpdotenv | 5.7.0 verrouillé | Chargement de `.env` |
| Symfony Mime | 6.4.51 verrouillé | Construction MIME des brouillons |
| Egulias Email Validator | 4.0.4 verrouillé | Validation des adresses dans Symfony Mime |
| PHPUnit / PHP_CodeSniffer | 10.5.66 / 3.13.6 | Outils de développement |
| Bootstrap / Font Awesome / Quill | 5.3.0 / 6.4.0 / 1.3.6 | Ressources chargées par CDN ; l’éditeur dispose d’un mode de saisie de secours |

`composer.json` déclare PHP >= 8.1, mais le parcours vérifié ici utilise PHP 8.2. Les extensions obligatoires sont `imap`, `mbstring`, `openssl`, `fileinfo`. Les versions ultérieures de PHP nécessitent une validation propre. À partir de PHP 8.4, IMAP est distribué via PECL plutôt qu’inclus dans PHP : voir le [manuel PHP](https://www.php.net/manual/en/imap.installation.php). Vérifier aussi l’extension dans le PHP d’Apache, pas seulement dans le PHP en ligne de commande.

Pour Windows ou macOS, utiliser une VM Linux pour suivre exactement ce guide ; le navigateur peut rester sur le système hôte. Le domaine de test doit être résolu depuis la VM qui exécute PHP et depuis le poste client.

## Structure du dépôt

```mermaid
flowchart TD
    Root["web-mail-freddy/"] --> Readme["README.md : installation et configuration"]
    Root --> Public["public/ : index.php et css/"]
    Root --> Src["src/ : routeur, session et clients mail"]
    Src --> Controllers["Controllers/ : actions HTTP"]
    Root --> Templates["templates/ : vues Twig"]
    Root --> Bin["bin/ : contrôle et routeur de développement"]
    Root --> Deploy["deploy/ : exemples Apache et PHP"]
    Root --> Docs["docs/ : architecture, serveur mail, maintenance"]
    Root --> Tests["tests/ : sécurité HTML et laboratoire isolé"]
    Root --> CI[".github/workflows/ : contrôles CI"]
    Root --> Roadmap["PERSPECTIVES.md et LICENSE"]
    Root --> Composer["composer.json et composer.lock"]
    Root --> Env[".env.example : modèle partagé"]
    Root -.-> Private[".env, vendor/, cache/, uploads/, logs/ : hors Git"]
```

| Emplacement | Fonction |
|---|---|
| `public/index.php` | Point d’entrée conservé : charge Composer, `.env`, la session et les routes |
| `src/Controllers/` | Authentification, boîte, message, composition et API |
| `src/IMAPClient.php`, `src/SMTPClient.php` | Connexions mail et opérations sur le serveur |
| `src/Router.php`, `src/Session.php` | Aiguillage HTTP, contrôle CSRF et session chiffrée |
| `src/HtmlSanitizer.php`, `src/LoginThrottle.php` | Nettoyage HTML reçu et limitation des connexions |
| `tests/`, `.github/workflows/ci.yml` | Tests unitaires, recette mail isolée et contrôles CI |
| `templates/mailbox/inbox.html.twig` | Interface principale de lecture |
| `templates/mailbox/fallback.html.twig` | Vue de secours encore utilisée en cas d’erreur |
| `templates/compose/form.html.twig` | Formulaire actif de composition |
| `templates/base.html.twig`, `login.html.twig`, `error.html.twig`, `message/show.html.twig` | Autres vues réellement utilisées |
| `public/css/common.css`, `webmail.css` | Styles communs et interface mail |
| `bin/check.php` | Vérifie extensions, syntaxe PHP et chargement Twig |
| `bin/check-mail.php` | Vérifie DNS IPv4, TLS strict et dialogue IMAP/SMTP à partir de `.env`, sans mot de passe |
| `bin/dev-router.php` | Routeur du serveur PHP local ; sert aussi les CSS |
| `deploy/apache-webmail.conf`, `php-webmail.ini` | Modèles à adapter, sans secrets |
| `vendor/` | Dépendances installées par Composer, hors Git |
| `uploads/temp/`, `cache/twig/` | Données temporaires et cache, hors racine HTTP et hors Git |

Le fichier `public/index.php` est indispensable : Apache ou le serveur PHP local doit publier uniquement le dossier `public/`.

## 1. Installer PHP et les dépendances

Sur Debian 12, pour un essai local :

```bash
sudo apt update
sudo apt install php-cli php-imap php-mbstring php-xml php-curl php-zip composer git unzip openssl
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

Si le serveur existe déjà, relever les informations suivantes auprès de son administrateur. Sinon, suivre [la procédure complète du laboratoire](docs/serveur-mail.md).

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

L’identité saisie est également utilisée comme adresse d’expéditeur. Avec le code actuel, utiliser une adresse complète ; un simple identifiant `alice` peut être accepté par IMAP puis refusé comme expéditeur SMTP. Pour des comptes système Dovecot, le guide explique comment associer `alice@lab.test` au compte Linux `alice`, pour **un seul domaine**.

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

Le routeur vérifie les jetons CSRF sur les mutations authentifiées. Les identifiants mail saisis à la connexion sont chiffrés dans la session PHP avec une clé locale `storage/session.key` de droits `0600`. Ce fichier est propre à l'installation et ne doit jamais être publié. IMAP et SMTP valident la chaîne TLS et le nom du serveur ; `MAIL_TLS_CA_FILE` permet d'indiquer une CA privée **approuvée** si nécessaire. Laisser `MAIL_FOLDER_SENT`, `MAIL_FOLDER_DRAFTS` et `MAIL_FOLDER_TRASH` vides pour découvrir les attributs IMAP SPECIAL-USE ; les renseigner si le serveur ne les annonce pas.

## 4. Lancer en local

```bash
mkdir -p uploads/temp cache/twig storage cache/login
composer check
php -S 127.0.0.1:8080 -t public bin/dev-router.php
```

Ouvrir `http://127.0.0.1:8080`. Arrêter avec `Ctrl+C`. L’écoute sur `127.0.0.1` limite cet outil de développement à la machine locale. Les CDN de l’interface demandent un accès Internet ; sans cet accès, les icônes, certains styles ou l’éditeur peuvent manquer.

Le login doit s’afficher même si aucun serveur mail n’est joignable. Une connexion réussie demande ensuite un vrai compte Dovecot. Les contrôles de syntaxe ne se connectent pas à ce compte.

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

Style du code : `docker compose run --rm app composer cs` (PSR-12 sur `src/`, voir `phpcs.xml`). Les captures de l’interface sont dans [docs/screenshots](docs/screenshots/).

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

Exécuter `composer check-mail`, puis suivre la [validation obligatoire du serveur](docs/serveur-mail.md#validation-obligatoire-avant-de-brancher-le-webmail). Le relevé réel et les tests DNS, TLS, comptes, dossiers, livraison et refus de relais y sont détaillés. Chaque nouveau serveur doit être validé avec ses propres noms DNS, certificats et comptes de test.

Depuis la machine qui exécute PHP :

```bash
getent hosts mail.lab.test
openssl s_client -connect mail.lab.test:993 -servername mail.lab.test -verify_hostname mail.lab.test -verify_return_error -CApath /etc/ssl/certs </dev/null
openssl s_client -starttls smtp -connect mail.lab.test:587 -servername mail.lab.test -verify_hostname mail.lab.test -verify_return_error -CApath /etc/ssl/certs </dev/null
```

Ces commandes vérifient DNS et TLS, pas les mots de passe. Si la CA n’est pas installée dans le magasin système et que `MAIL_TLS_CA_FILE` est renseigné, remplacer `-CApath /etc/ssl/certs` par `-CAfile /chemin/absolu/ca.crt` dans les commandes OpenSSL. Puis se connecter dans le navigateur avec un compte de test complet, envoyer à un second compte local, vérifier la réception et la copie dans le dossier spécial des messages envoyés. Une acceptation SMTP ne garantit pas que la copie IMAP dans `Sent` a réussi. La recette détaillée figure dans [maintenance.md](docs/maintenance.md).

## 7. Vérifier et poursuivre le développement

```bash
composer install # inclut PHPUnit pour les tests ; sans --no-dev
composer check
composer validate --strict --no-check-publish
composer audit --locked
composer test
python3 tests/integration/run.py # Docker, comptes fictifs, nettoyage automatique
```

`composer audit --locked` consulte les avis en ligne. Pour rejouer la recette isolée sur Debian, installer au besoin `python3` et `docker.io`, démarrer le service Docker et vérifier que `docker info` fonctionne avec le compte qui lance le test. Si Docker est déjà installé, conserver son installation existante. `tests/integration/run.py` utilise aussi OpenSSL et Composer ; il nettoie ses comptes et conteneurs temporaires. Le groupe donnant accès au démon Docker possède des privilèges élevés : appliquer la politique d’accès de la machine avant de l’utiliser. Le verrou Composer a été mis à jour ; l’audit du 17 octobre 2026 ne signale aucun avis, mais il faut le refaire régulièrement. La recette Docker ne contacte pas les boîtes personnelles.

Le dépôt suit le code, les modèles et la documentation. `.env`, `vendor/`, `cache/`, `uploads/` et `logs/` sont exclus. Git ne sauvegarde pas les boîtes Maildir, les clés privées TLS ou les comptes du serveur.

Après un nouveau clonage, reprendre les étapes 1 à 4 : installer les dépendances depuis `composer.lock`, créer un `.env` propre à la machine, renseigner les serveurs IMAP/SMTP, puis lancer les contrôles. Pour modifier le code, consulter l’[architecture](docs/architecture.md), la [maintenance](docs/maintenance.md) et les [travaux restants](PERSPECTIVES.md).

Le dépôt ne contient ni `.env`, ni mots de passe, ni clés TLS, ni comptes et boîtes Maildir, ni configuration active de BIND9, Postfix, Dovecot ou Apache. Avant de supprimer une ancienne installation, conserver séparément les données et paramètres du serveur mail nécessaires à sa restauration ; les guides du dépôt décrivent une nouvelle mise en place, mais ne sauvegardent pas son état réel.
