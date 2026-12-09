# Maintenance, validation et prochaines améliorations

[Retour au README](../README.md). Cette page présente la recette reproductible, les limites de validation et le dépannage. La [feuille de route](../PERSPECTIVES.md) décrit les travaux restants.

## Validation reproductible

La recette reproductible `python3 tests/integration/run.py` exécute **51 contrôles**, dont la création des dossiers spéciaux absents, l’absence de notice PHP, la page Paramètres (CSRF, préférences, nom affiché, changement de mot de passe par le pilote `dovecot-passwdfile` sur un compte virtuel), l’aperçu sans marquage lu, le transfert des pièces jointes et les en-têtes de réponse. Elle réussit entièrement sous PHP 8.2 avec Postfix 3.7.11 et Dovecot 2.3.19.1. Le script construit un conteneur temporaire, exécute le webmail dans l’image PHP du projet, des comptes Alice/Bob fictifs, un certificat/CA temporaires et une copie de l'application. Les noms des dossiers IMAP sont `Outgoing` et `Unfinished`, annoncés comme `\Sent` et `\Drafts` ; la corbeille `Trash` (`\Trash`) n'est pas créée par Dovecot, comme dans la configuration Debian par défaut, et le webmail doit la créer à la connexion. Le relais externe est désactivé et le test vérifie le refus SMTP sans AUTH. Tous les conteneurs, données et secrets de test sont nettoyés.

```mermaid
flowchart LR
    H["Client HTTP / navigateur"] --> P["Copie PHP du webmail"]
    P -->|"IMAPS 993, CA temporaire"| D["Dovecot / Maildir fictif"]
    P -->|"SMTP 587, STARTTLS + AUTH"| S["Postfix"]
    S --> D
    I["Client IMAP/SMTP indépendant"] --> D
    I --> S
```

Contrôles clés : authentification et limitation de cinq échecs par IP sur quinze minutes ; session sans mot de passe en clair ; envoi HTML+texte+pièce jointe et copie MIME fidèle ; réception IMAP ; découverte des dossiers spéciaux ; réponse à tous depuis Sent ; brouillon créé puis remplacé sans doublon ; jeton CSRF obligatoire ; vrai UID après changement de numérotation ; marquage et action groupée dans le bon dossier ; téléchargement autorisé/refusé ; HTML hostile neutralisé ; suppression UID ciblée conservant un autre message déjà marqué `\Deleted` ; CA de laboratoire acceptée et CA non approuvée rejetée ; déconnexion ; envoi SMTP accepté suivi d’une panne IMAP, avec avertissement visible et sans double livraison. Les tests unitaires `composer test` réussissent (48 tests, dont le contraste AA des 6 couleurs et de la palette de base en apparence claire et sombre) et `composer cs` vérifie le style PSR-12. `composer check`, `composer validate --strict --no-check-publish`, `composer check-platform-reqs --no-dev` et `composer audit --locked` passent  ; relancer l'audit régulièrement.

Le contrôle visuel `python3 tests/ui/check_ui.py` (démo lancée, Chrome requis) ouvre la connexion, la boîte, la lecture, la composition, les Contacts et les trois onglets des Paramètres à 360, 768 et 1280 px. Il vérifie l’absence de débordement horizontal, l’ouverture du tiroir des dossiers et le contraste AA de chaque texte visible, en apparence claire puis sombre ; ensuite la boîte, la lecture et les Paramètres avec les 6 couleurs dans les deux apparences, et l’apparence automatique avec un système simulé en sombre, puis la saisie automatique des destinataires au clavier, le fil d’une conversation, l’identifiant court accepté à la connexion, l’ouverture d’un message au clavier et la sortie de l’éditeur avec Tab : **266 contrôles**. La recette de la démo (connexion alice/bob, envoi, Paramètres, changement de mot de passe) est décrite dans le README. La CI GitHub passe sous PHP 8.2 et 8.3. Le serveur historique, ses DNS/certificats, Apache HTTPS, RainLoop/Outlook, la délivrabilité externe et les autres OS restent à valider séparément. Une panne de la copie IMAP après acceptation SMTP a été injectée dans la recette : Bob reçoit un seul message et l'interface affiche l'avertissement. D'autres pannes réseau et le transfert restent à tester sur le serveur cible.

### Rejouer la vérification

```bash
composer install
composer validate --strict --no-check-publish
composer check
composer test
composer audit --locked
python3 tests/integration/run.py
```

La dernière commande requiert Docker, Python 3, OpenSSL et Composer ; elle crée puis supprime son laboratoire. Elle ne lit ni le `.env` réel ni les boîtes personnelles. Pour le serveur cible, suivre la [validation obligatoire](serveur-mail.md#validation-obligatoire-avant-de-brancher-le-webmail) avec des comptes jetables avant toute utilisation personnelle.

## Contrôles locaux disponibles

Depuis le projet :

```bash
composer validate --strict --no-check-publish
composer check
composer check-platform-reqs --no-dev
```

`composer check` contrôle les extensions nécessaires, la syntaxe PHP dans `src/`, `public/` et `bin/`, puis charge toutes les vues Twig. Il ne lit pas `.env`, n’ouvre aucune boîte et n’envoie rien. Un code de sortie non nul signifie qu’un contrôle a échoué.

Pour lancer le site en local :

```bash
php -S 127.0.0.1:8080 -t public bin/dev-router.php
```

Dans un autre terminal :

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/css/webmail.css
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/mailbox
```

Attendus sans cookie : `200`, `200`, puis `302` vers le login. Une page qui s’affiche ne prouve pas que Dovecot et Postfix fonctionnent.

## Dépannage

```mermaid
flowchart TD
    A["Le webmail ne fonctionne pas"] --> B{"La page de login s’affiche ?"}
    B -->|"Non"| C["PHP, vendor, .env, droits, VirtualHost et journaux"]
    B -->|"Oui"| D{"Le compte se connecte ?"}
    D -->|"Non"| E["DNS, port 993, TLS, identité et Dovecot"]
    D -->|"Oui"| F{"Les mails partent ?"}
    F -->|"Non"| G["Port 587, STARTTLS, AUTH et expéditeur complet"]
    F -->|"Oui"| H{"La copie Sent existe ?"}
    H -->|"Non"| I["Dossier Sent, droits IMAP et erreur APPEND"]
    H -->|"Oui"| J["Vérifier rendu, pièces jointes et correspondance des UID"]
```

| Symptôme | Vérification concrète |
|---|---|
| Erreur `vendor/autoload.php` | Exécuter `composer install` depuis la racine |
| Erreur `.env` absent | Créer son fichier depuis `.env.example` |
| Fonction `imap_open` absente | Extension IMAP installée dans le bon PHP/SAPI |
| Login revient sans session | Cookie Secure activé sur HTTP, droits du stockage de sessions |
| Erreur Twig uniquement en mode production | `cache/twig` existe et est accessible au compte PHP |
| Routes 404 avec Apache | `DocumentRoot` sur `public/`, `FallbackResource /index.php`, bon VirtualHost |
| Envoi échoue malgré login réussi | Identité complète valide comme adresse, AUTH SMTP activée, port et chiffrement cohérents |
| Éditeur/icônes absents | Présence de `public/assets` (copié dans l’image ?), `composer test` (empreintes de `assets.lock.json`), console du navigateur : une violation CSP signale un script ou style intégré |
| Message incorrect après suppression | Vérifier le dossier et l’UID IMAP transmis ; reproduire le cas avec des comptes jetables |
| Connexion refusée « Identifiants incorrects » | `sudo doveadm auth test alice@lab.test` sur le serveur ; avec PAM, vérifier `auth_username_format = %Ln` et le shell du compte ; avec des comptes virtuels, la ligne du fichier `passwd-file` et `auth_default_realm` ; après 5 échecs, attendre 15 minutes (limitation par IP) |
| Certificat refusé (`certificate verify failed`, nom incorrect) | `composer check-mail` ; le nom de `MAIL_IMAP_HOST`/`MAIL_SMTP_HOST` doit figurer dans le certificat ; CA privée installée sur la machine PHP ou indiquée par `MAIL_TLS_CA_FILE` (chemin lisible dans le conteneur) ; ne jamais désactiver la vérification |
| Notice « Mailbox doesn't exist: Sent » ou dossier spécial absent | Se reconnecter : le webmail crée Envoyés, Brouillons et Corbeille absents ; sinon déclarer les dossiers avec `special_use` et `auto = subscribe` côté Dovecot (`sudo doveadm reload`) ou renseigner `MAIL_FOLDER_SENT`, `MAIL_FOLDER_DRAFTS`, `MAIL_FOLDER_TRASH` |
| Suppression définitive refusée | Le serveur doit annoncer UIDPLUS (`a CAPABILITY` après connexion IMAP) ; Dovecot l’annonce par défaut |
| Changement de mot de passe grisé | Normal avec `PASSWORD_DRIVER=none` (comptes PAM) ; voir les comptes virtuels dans le guide serveur |
| Changement de mot de passe en erreur avec `dovecot-passwdfile` | Le compte PHP doit pouvoir écrire le fichier **et** son dossier ; chemin exact dans `PASSWORD_PASSWDFILE_PATH` |
| Démo : mot de passe « demo » refusé | Un mot de passe a été changé : `docker compose -f compose.demo.yaml restart mail` remet « demo » |

Sur l’installation utilisant le modèle fourni :

```bash
sudo tail -n 80 /var/log/apache2/webmail-freddy-error.log
sudo journalctl -u postfix -u dovecot --since '10 minutes ago'
```

Sur une autre installation, lire le chemin du journal dans le VirtualHost actif. En mode PHP intégré, les erreurs apparaissent dans le terminal. Les journaux peuvent contenir des données de courrier ; ne pas les publier dans GitHub.

## Routine d’administration

Avant une mise en ligne : `mynetworks` limité à `127.0.0.0/8`, refus du relais vérifié depuis un autre poste, `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE=true` derrière HTTPS, `APP_DEMO=false`, `composer audit --locked` sans avis, droits `0600` sur `.env` et `storage/`.

**Sauvegarde** : le webmail ne contient pas les courriels. Sauvegarder côté serveur les Maildir (`/home/*/Maildir` ou `/var/mail/vhosts`), le fichier `passwd-file` éventuel, `/etc/postfix`, `/etc/dovecot`, les zones BIND et les clés TLS ; côté webmail, `.env` et `storage/` (clé de session, préférences et carnets d’adresses). Ces sauvegardes contiennent des secrets : les chiffrer et ne jamais les mettre dans Git.

Contrôler l’espace disque, les dates de certificats, la taille de `uploads/temp`, le cache et les journaux. Vérifier que les fichiers temporaires sont supprimés après traitement ; ne pas supprimer un fichier utilisé par un envoi en cours. Les dossiers de messages sont administrés côté Dovecot/Postfix.

Pour les dépendances : lancer `composer audit --locked`, lire les avis, créer une branche d’amélioration, mettre à jour les paquets concernés puis refaire la recette. Aucun audit en ligne n’est assimilé ici à un test applicatif.
