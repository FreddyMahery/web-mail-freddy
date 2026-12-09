# Architecture du webmail

[Retour au README](../README.md) · [Validation](maintenance.md) · [Serveur mail](serveur-mail.md)

L'application PHP lit le courrier sur Dovecot par IMAP chiffré et l'envoie à Postfix par SMTP authentifié. Les boîtes Maildir restent sur le serveur mail : aucun courriel n'est stocké localement. Seules les préférences d'affichage (nom affiché, signature, couleur, pagination) sont gardées dans une petite base SQLite locale, sans aucun mot de passe.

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
    C --> Q["Préférences SQLite (storage/)"]
    C --> W["Pilote de mot de passe : none ou passwd-file Dovecot"]
```

| Élément | Responsabilité |
|---|---|
| `public/index.php`, `src/Router.php` | Routes, contrôle de session, CSRF sur toutes les mutations authentifiées |
| `src/Session.php`, `src/LoginThrottle.php` | Cookie sécurisé, expiration d'inactivité, secret IMAP chiffré et limitation des essais |
| `src/Controllers/` | Login, boîte, lecture, composition, recherche, Paramètres et actions API |
| `src/Preferences.php` | Préférences par utilisateur en SQLite (PDO, requêtes préparées), validation et 6 thèmes de couleur au contraste AA |
| `src/Password/` | Interface `PasswordChanger`, pilotes `none` et `dovecot-passwdfile` (SHA512-CRYPT, écriture atomique sous verrou), politique de mot de passe |
| `src/IMAPClient.php` | UID réels avec contexte de dossier, lecture MIME, dossiers SPECIAL-USE, brouillons, copies Sent et suppression UIDPLUS ciblée |
| `src/SMTPClient.php` | TLS strict, envoi multipart/alternative, pièces jointes et conservation du MIME envoyé |
| `src/HtmlSanitizer.php`, `templates/` | Nettoyage du HTML reçu et rendu des vues Twig ; en-tête et tiroir des dossiers partagés dans `templates/partials/` |
| `public/css/` | Palette unique en couleurs unies (`theme.css`), interface responsive (`webmail.css`, `settings.css`) |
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

Le HTML reçu passe par une liste d'éléments et attributs autorisés. Les images distantes et les liens `javascript:` sont retirés ; la CSP actuelle autorise encore `unsafe-inline` et `unsafe-eval` pour les vues et Quill ; sa réduction demande une refonte des scripts intégrés. Les ressources Quill, Bootstrap et Font Awesome sont actuellement chargées par CDN : prévoir leur hébergement local pour un fonctionnement hors réseau.
