# WebMail Freddy

**Français** · [English](README.en.md)

[![CI](https://github.com/FreddyMahery/web-mail-freddy/actions/workflows/ci.yml/badge.svg)](https://github.com/FreddyMahery/web-mail-freddy/actions/workflows/ci.yml)
[![Licence MIT](https://img.shields.io/badge/licence-MIT-green.svg)](LICENSE)
[![PHP 8.2 | 8.3](https://img.shields.io/badge/PHP-8.2%20%7C%208.3-777BB4.svg?logo=php&logoColor=white)](composer.json)

> Un webmail complet en PHP pour un serveur Postfix/Dovecot : lecture, envoi, brouillons et pièces jointes, avec TLS strict et une recette d’intégration automatisée.

![Lecture d’un message dans WebMail Freddy](docs/screenshots/03-lecture-message.png)

| Connexion (démo) | Boîte de réception | Transfert avec pièces jointes | Paramètres |
|---|---|---|---|
| [![Connexion](docs/screenshots/01-connexion.png)](docs/screenshots/01-connexion.png) | [![Boîte de réception](docs/screenshots/02-boite-de-reception.png)](docs/screenshots/02-boite-de-reception.png) | [![Transfert](docs/screenshots/06-transfert-pieces-jointes.png)](docs/screenshots/06-transfert-pieces-jointes.png) | [![Paramètres](docs/screenshots/07-parametres.png)](docs/screenshots/07-parametres.png) |

[![Sur mobile : liste, menu des dossiers, lecture et Paramètres](docs/screenshots/08-mobile.png)](docs/screenshots/08-mobile.png)

[![Apparence claire et sombre](docs/screenshots/09-clair-sombre.png)](docs/screenshots/09-clair-sombre.png)

| Carnet d’adresses | Saisie automatique des destinataires |
|---|---|
| [![Page Contacts](docs/screenshots/10-contacts.png)](docs/screenshots/10-contacts.png) | [![Saisie automatique dans le champ À](docs/screenshots/11-saisie-auto.png)](docs/screenshots/11-saisie-auto.png) |

[![Conversations groupées et fil dépliable](docs/screenshots/12-conversations.png)](docs/screenshots/12-conversations.png)

## Fonctionnalités

- **Connexion IMAP** (IMAPS 993 ou STARTTLS) avec les comptes du serveur ; identifiant court complété par un domaine par défaut.
- **Boîte de réception** en trois colonnes : dossiers et compteurs, liste avec aperçu du texte, lecture à droite.
- **Responsive** de 360 px au grand écran : dossiers dans un tiroir sous 992 px, liste et lecture en vues séparées sur mobile, zones tactiles de 44 px.
- **Apparence claire, sombre ou automatique** (selon le réglage de l’appareil), appliquée par le serveur sans flash au chargement ; contraste AA vérifié dans les deux apparences pour les 6 couleurs.
- **Dossiers spéciaux** Envoyés, Brouillons et Corbeille découverts par IMAP SPECIAL-USE, et créés à la connexion s’ils manquent.
- **Lecture** des messages MIME imbriqués, HTML assaini, téléchargement des pièces jointes.
- **Composition** avec éditeur riche, Cc/Cci et pièces jointes ; copie automatique dans Envoyés.
- **Brouillons** enregistrés sur le serveur IMAP, repris et mis à jour sans doublon.
- **Répondre, Répondre à tous, Transférer** : en-têtes `In-Reply-To`/`References`, pièces jointes d’origine relues sur le serveur lors d’un transfert.
- **Recherche** dans le sujet, l’expéditeur, le destinataire et le corps.
- **Conversations** au choix (bouton de la liste ou Paramètres) : un message et ses réponses sur une ligne avec leur nombre, regroupés par `References`/`In-Reply-To` puis par sujet ; fil dépliable à la lecture, actions groupées sur toute la conversation.
- **Carnet d’adresses** par compte : ajout, modification, recherche, suppression, import des destinataires des messages envoyés sans doublon, bouton « Ajouter aux contacts » à la lecture et saisie automatique accessible au clavier dans À, Cc et Cci.
- **Lu / non lu, corbeille, suppression définitive** ciblée par UID, et actions groupées.
- **Paramètres** : nom affiché et signature, apparence, couleur principale (6 couleurs unies au contraste AA), 25/50/100 messages par page, aperçu affiché ou masqué, changement de mot de passe quand le serveur le permet.

## Stack technique

| Domaine | Outils |
|---|---|
| Back-end | PHP 8.2 / 8.3, extension IMAP, FastRoute, Twig 3, PHPMailer 7, Symfony Mime 6.4, phpdotenv, SQLite (PDO) pour les préférences |
| Interface | Twig, Bootstrap 5.3, Font Awesome 6, éditeur Quill 2 (servis en local), JavaScript sans dépendance dans `public/js`, palette CSS centralisée (`public/css/theme.css`) |
| Serveur mail | Postfix (SMTP 587 + STARTTLS), Dovecot (IMAPS 993), comptes Linux et Maildir |
| Qualité | PHPUnit 10, PHP_CodeSniffer (PSR-12), recette Python + Docker, GitHub Actions |
| Développement | Docker Compose (PHP 8.2 CLI + Composer), démo Postfix/Dovecot jetable |

## Sécurité

- **CSRF** : jeton vérifié sur toutes les actions authentifiées qui modifient des données.
- **CSP stricte** (`script-src 'self'`, `style-src 'self'`, sans `unsafe-inline` ni `unsafe-eval`) : aucun script, style ou gestionnaire intégré aux pages, test qui échoue si un modèle en réintroduit un ; en-têtes `Referrer-Policy`, `Permissions-Policy`, `X-Content-Type-Options`, `Cross-Origin-Opener-Policy`.
- **Fonctionne hors ligne** : Bootstrap 5.3.9, Font Awesome 6.7.2 et Quill 2.0.3 servis depuis `public/assets`, avec licences et empreintes vérifiées (`assets.lock.json`) ; Quill 2 remplace Quill 1.3.6, visé par une alerte XSS.
- **Session chiffrée** : le mot de passe IMAP est chiffré (AES-256-GCM) avec une clé locale en `0600` ; session régénérée à la connexion et expirée après inactivité.
- **TLS strict** : chaîne de certificats et nom du serveur vérifiés pour IMAP et SMTP ; une CA privée peut être déclarée explicitement.
- **Nettoyage HTML** des messages reçus par liste blanche : scripts, styles, iframes, formulaires et images retirés, liens limités à `http(s)` et `mailto`.
- **Limitation des connexions** : cinq échecs par adresse IP sur quinze minutes, aussi pour les erreurs d’ancien mot de passe.
- **Changement de mot de passe par pilote** : désactivé par défaut (comptes système gérés par l’administrateur) ; pour Dovecot à utilisateurs virtuels, ancien mot de passe vérifié, SHA512-CRYPT, écriture atomique sous verrou.
- **Pièces jointes contrôlées** : taille, extension et type MIME réel, stockage hors de `public/`, suppression après envoi.
- **En-têtes sûrs** : adresses, sujet et identifiants de message validés, sans injection possible.
- **Dépendances** : `composer audit` ne signale aucune faille sur le verrou actuel ; la CI le relance à chaque push.

## Essayer en une commande (démo)

```bash
docker compose -f compose.demo.yaml up --build
```

Ouvrir <http://127.0.0.1:8001> et se connecter avec un des comptes ci-dessous. La démo embarque un Postfix/Dovecot jetable (comptes virtuels, certificat généré au démarrage, quelques échanges d’exemple) ; `docker compose -f compose.demo.yaml down -v` efface tout.

### Comptes de test

| Compte | Mot de passe | Contenu |
|---|---|---|
| `alice@demo.test` (ou `alice`) | `demo` | Messages d’exemple, fil de conversation dans Envoyés, 3 contacts |
| `bob@demo.test` (ou `bob`) | `demo` | Messages d’exemple, 3 contacts ; échange avec alice pour tester l’envoi et la réponse |

> Ces comptes sont **jetables et propres à la démo Docker** : ils n’existent que dans le Postfix/Dovecot de `compose.demo.yaml` et sont recréés à chaque `down -v`. Le mot de passe `demo` ne protège rien d’autre ; ne le réutilisez nulle part. Pour un vrai serveur, le webmail utilise les comptes de ce serveur, configurés dans `.env` (et `compose.override.yaml` pour une CA privée) : voir ci-dessous et le [guide d’installation](docs/installation.md).

## Démarrage avec votre serveur mail (Docker)

```bash
git clone https://github.com/FreddyMahery/web-mail-freddy.git
cd web-mail-freddy
cp .env.example .env          # renseigner MAIL_IMAP_HOST, MAIL_SMTP_HOST…
docker compose up -d --build
docker compose run --rm app composer install
```

Ouvrir <http://127.0.0.1:8000> (port modifiable : `APP_PORT=8081 docker compose up -d`).

Le serveur mail tourne sur la machine hôte avec une CA privée ? Copier [`compose.override.example.yaml`](compose.override.example.yaml) en `compose.override.yaml` (ignoré par Git), y mettre le nom du serveur et le chemin du certificat, puis `MAIL_TLS_CA_FILE=/certs/mail-ca.crt` dans `.env`. Vérifier avec `docker compose exec app composer check-mail`.

Installation sans Docker, publication Apache HTTPS et options de `.env` : voir le [guide d’installation](docs/installation.md).

## Tests

```bash
docker compose run --rm app composer test    # tests unitaires PHPUnit
docker compose run --rm app composer cs      # style PSR-12 (src/)
docker compose run --rm app composer audit --locked
python3 tests/integration/run.py             # recette Postfix/Dovecot jetable (Docker seul)
python3 tests/ui/check_ui.py                  # démo lancée : débordement et contraste AA, clair et sombre, 360/768/1280 px
```

La recette d’intégration démarre un Postfix/Dovecot éphémère et le webmail dans l’image PHP du projet, avec des comptes fictifs et une CA temporaire, puis exécute **51 contrôles** : TLS et CA refusée, connexion et limitation, envoi HTML et pièces jointes, copie dans Envoyés, brouillons, réponse avec en-têtes de fil, transfert avec pièces jointes, aperçu sans marquage lu, UID et dossiers, corbeille et suppression ciblée, CSRF, HTML hostile, aucune notice PHP, paramètres, apparence sombre, carnet d’adresses (CSRF, échappement, import, API, isolement entre comptes), conversations, CSP et en-têtes de sécurité, et changement de mot de passe. Tout est nettoyé à la fin. Elle ne valide ni un autre serveur mail, ni Apache HTTPS en production, ni la délivrabilité sur Internet.

## Architecture

```mermaid
flowchart LR
    Browser["Navigateur"] -->|"HTTPS"| App["WebMail Freddy<br/>PHP · Twig"]
    App -->|"IMAPS 993"| Dovecot["Dovecot"]
    App -->|"SMTP 587 + STARTTLS"| Postfix["Postfix"]
    App -.->|"Préférences"| SQLite[("SQLite")]
    Postfix -->|"Livraison"| Maildir["Maildir"]
    Dovecot --> Maildir
```

Les messages restent sur le serveur IMAP : pas de copie locale des boîtes. Une petite base SQLite garde seulement les préférences (jamais de mot de passe).

## Documentation

- [Installation et configuration détaillées](docs/installation.md) : prérequis, `.env`, Apache HTTPS, vérifications.
- [Construire le serveur mail du laboratoire](docs/serveur-mail.md) : DNS, certificats, Postfix, Dovecot, comptes Linux ou virtuels.
- [Architecture du code](docs/architecture.md)
- [Recette et dépannage](docs/maintenance.md)
- [Perspectives et limites](PERSPECTIVES.md)
- [Références officielles](docs/references.md) : PHP, IMAP, SMTP, Dovecot, Postfix, Twig, SQLite, WCAG, OWASP, RFC.
- [Journal des modifications](CHANGELOG.md) · [Sécurité](SECURITY.md) · [Contribuer](CONTRIBUTING.md)

## Perspectives

**Déjà livré** : apparence sombre (1.1), carnet d’adresses (1.2), conversations groupées (1.3), ressources locales et CSP stricte (1.4) ; le détail est dans le [journal des modifications](CHANGELOG.md).

Ce qui reste envisagé : des idées et des priorités, **pas des fonctionnalités disponibles**, qui peuvent changer.

| Piste | Statut |
|---|---|
| Authentification à deux facteurs (TOTP) | À l’étude |
| Interface en français et en anglais | À l’étude |
| Remplacer l’extension `imap` de PHP (retirée du cœur de PHP 8.4) par une bibliothèque IMAP en PHP | À l’étude |
| Tests de bout en bout (démo Docker et contrôle visuel) dans la CI | À l’étude |
| Filtres et règles de messages (Sieve), recherche avancée | À l’étude |
| Conversations par IMAP `THREAD=REFERENCES`, avec les réponses rangées dans Envoyés | À l’étude |
| Groupes de contacts, import et export vCard | À l’étude |
| Cache des aperçus, filtrage des pièces jointes transférées | À l’étude |
| Mise à jour automatisée des ressources de `public/assets` (script ou Dependabot) | À l’étude |
| Apparence sombre sur la page de connexion (avant toute préférence enregistrée) | À l’étude |
| Inscription sur invitation : codes à usage unique, seulement avec des comptes virtuels (pilote `dovecot-passwdfile`) | Basse priorité |

Le détail, avec les limites connues, se trouve dans [PERSPECTIVES.md](PERSPECTIVES.md). Une idée ou un besoin ? [Ouvrez une issue](https://github.com/FreddyMahery/web-mail-freddy/issues).

## Auteur et licence

Conçu et développé par **Freddy Mahery Nomena**. Distribué sous [licence MIT](LICENSE).
