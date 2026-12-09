# Feuille de route

[README](README.md) · [Installation](docs/installation.md) · [Architecture](docs/architecture.md) · [Recette](docs/maintenance.md) · [Serveur mail](docs/serveur-mail.md)

La recette isolée Postfix/Dovecot réussit ses **51 contrôles**, les 114 tests unitaires, le contrôle visuel (263 contrôles : débordement et contraste à 360, 768 et 1280 px, en apparence claire et sombre) et le style PSR-12 passent, et `composer audit` ne signale aucune faille. Ces résultats ne valident pas un autre serveur mail ni une exploitation publique.

## 1. Reprise depuis le dépôt

- [x] Vérifier `.env.example` : noms fictifs uniquement ; `.env`, clés, sessions, cache, uploads, journaux et `vendor/` exclus par Git.
- [x] Mettre à jour `composer.lock`, ajouter la licence MIT et une CI sans secret personnel ; `composer audit --locked` est relancé par la CI.
- [x] Documenter l'installation, les versions, l'architecture, les tests et les limites dans les guides Markdown/Mermaid.
- [x] Tester la reprise depuis un clone neuf (`composer install --no-dev`, contrôles PHP/Twig et routes HTTP).

## 2. Corrections essentielles P0/P1 réalisées

| Priorité | Correction | Preuve / limite |
|---|---|---|
| P0 intégrité | UID IMAP réels et couple dossier + UID dans lecture, recherche, marquage, réponse et actions groupées | UID vérifié après changement de numérotation ; action Sent vérifiée dans le laboratoire |
| P0 intégrité | Corbeille et suppression définitive par `UID EXPUNGE` avec UIDPLUS | Un second message déjà `\\Deleted` reste en place ; la suppression est refusée sans UIDPLUS |
| P0 sécurité | CSRF centralisé pour les mutations authentifiées | Brouillon et suppression sans jeton rejetés par HTTP 403 dans la recette |
| P0 sécurité | HTML reçu assaini et métadonnées échappées | Mail hostile testé sur API et page ; le contrôle navigateur connecté reste à faire |
| P0 sécurité | Certificats IMAP/SMTP et nom de serveur vérifiés | CA temporaire acceptée, CA non approuvée rejetée ; vérifier aussi expiration/mauvais nom sur la cible |
| P0 sécurité | Dépendances actualisées | `composer audit --locked` sans avis sur le verrou actuel ; relancé par la CI à chaque push |
| P0 sécurité | Session régénérée/expirée, secret chiffré, clé locale `0600`, limitation de cinq échecs par IP sur quinze minutes | Contrôle de session sans mot de passe en clair, déconnexion et limitation dans le laboratoire |
| P0 sécurité | Pièces jointes temporaires contrôlées, stockées hors `public/` et effacées | Taille, extension/type MIME, nom aléatoire et nettoyage en `finally` ; limites serveur PHP à aligner |
| P0 sécurité | En-têtes MIME via PHPMailer/Symfony Mime, destinataires et sujet validés | Envoi et brouillon testés ; fuzzing des entrées à compléter |
| P1 fonctionnel | HTML avec alternative texte et UTF-8 | Bob reçoit les deux parties dans le laboratoire |
| P1 fonctionnel | Copie Sent du MIME réellement envoyé | Pièce jointe reçue et présente dans Sent ; échec IMAP après SMTP injecté : message livré une fois, copie absente et avertissement affiché |
| P1 fonctionnel | Lecture MIME imbriquée et métadonnées des pièces jointes | Mail multipart et téléchargement reçus dans la recette |
| P1 fonctionnel | Réponse à tous, listes de destinataires et dossier source | Réponse à tous depuis Sent vérifiée sans s’adresser à soi-même ; transfert et parcours navigateur connecté vérifiés avec deux comptes réels |
| P1 exploitation | Logs ordinaires sans corps ni identifiants et erreurs publiques sobres | Revue statique ; activer `APP_DEBUG` seulement avec des comptes fictifs |

## 3. Améliorations demandées après le minimum

- [x] Téléchargement des pièces jointes reçues contrôlé par session, dossier, UID et numéro de partie.
- [x] Reprise et remplacement des brouillons sans doublon, avec état de sauvegarde dans l'interface.
- [x] Découverte des dossiers `\\Sent`, `\\Drafts`, `\\Trash` via IMAP SPECIAL-USE, avec noms explicites dans `.env` si nécessaire ; recette avec `Outgoing`, `Unfinished`, `Bin`.
- [x] Interface mobile et mode de saisie de secours si Quill manque ; affichage d'erreurs et d'état d'envoi. Vérification visuelle ponctuelle sous Chrome.
- [x] Tests automatisés avec Postfix/Dovecot jetables et CI PHP 8.2/8.3, verte sur GitHub.
- [x] Documentation de reprise, versions et limites ; README de présentation français/anglais.
- [x] Environnement Docker reproductible (PHP 8.2, Composer, port 8000) et `compose.override.yaml` pour brancher un serveur mail local.
- [x] Création à la connexion des dossiers Envoyés, Brouillons et Corbeille absents ; erreurs IMAP journalisées au lieu d’être affichées.
- [x] Domaine par défaut (`MAIL_DEFAULT_DOMAIN`) pour se connecter avec un identifiant court.
- [x] Recherche dans le sujet, l’expéditeur, le destinataire et le corps.
- [x] Réponses avec `In-Reply-To`/`References`, conservés dans les brouillons ; icône de réponse dans la liste.
- [x] Transfert avec les pièces jointes d’origine, relues sur le serveur et décochables.
- [x] Aperçu du texte dans la liste sans marquer le message comme lu.
- [x] Palette de couleurs centralisée, sans dégradés ; champ mot de passe et barre latérale harmonisés.
- [x] Style PSR-12 sur `src/` vérifié par PHP_CodeSniffer en CI.
- [x] Page Paramètres : nom affiché, signature, couleur principale, pagination, aperçu ; préférences en SQLite.
- [x] Changement de mot de passe par pilotes : `none` par défaut, `dovecot-passwdfile` pour les utilisateurs virtuels.
- [x] Démo Docker en une commande (`compose.demo.yaml`) avec comptes de démonstration ; captures prises sur la démo.
- [x] Recette exécutée dans l’image PHP du projet ; aucune notice c-client en fin de requête.
- [x] Apparence claire, sombre ou automatique (1.1) et interface responsive (tiroir des dossiers, vues séparées sur mobile), contrôle visuel automatique du débordement et du contraste AA.
- [x] Carnet d’adresses (1.2) : contacts par compte en SQLite, import depuis Envoyés, API JSON protégée par session et CSRF, saisie automatique en combobox WAI-ARIA, bouton « Ajouter aux contacts ».
- [x] Conversations (1.3) : regroupement par `References`/`In-Reply-To` puis par sujet de base, préférence et bouton de bascule, compteur, fil dépliable à la lecture.
- [x] Sécurité du navigateur (1.4) : Bootstrap, Font Awesome et Quill 2 servis en local (hors ligne), scripts et styles en fichiers, CSP sans `unsafe-inline` ni `unsafe-eval`, en-têtes `Referrer-Policy` et `Permissions-Policy`, test anti-CDN et anti-script intégré.

## 4. Limites connues et pistes

| Limite | Piste |
|---|---|
| Conversations regroupées sur la page affichée et dans le dossier courant (une réponse rangée dans Envoyés n’apparaît pas dans le fil de la boîte de réception) | Utiliser IMAP `THREAD=REFERENCES` quand le serveur le propose, et chercher les messages liés dans Envoyés |
| Aperçus recalculés à chaque affichage, parties de plus de 256 Ko ignorées | Cache court par UID si les boîtes deviennent volumineuses |
| Pièces jointes transférées non filtrées par `UPLOAD_ALLOWED_TYPES` (elles viennent de la boîte de l’utilisateur) | Appliquer le même filtre si la politique l’exige |
| 34 avertissements PHP_CodeSniffer de lignes trop longues (aucune erreur) | Découper ces lignes progressivement |
| Pas de gestion des dossiers personnels ; carnet sans groupes ni import vCard | Fonctionnalités à concevoir |
| Page de connexion toujours en apparence claire | Suivre `prefers-color-scheme` avant la connexion |
| Ressources de `public/assets` mises à jour à la main ; `composer audit` ne les couvre pas | Procédure dans `docs/installation.md` ; automatisation envisagée |
| Le contrôle visuel `tests/ui/check_ui.py` demande Chrome et ne tourne pas en CI | L’ajouter à la CI avec la démo Docker |
| Mot de passe non modifiable depuis le webmail avec des comptes système PAM (pilote `none`) | Passer le serveur en utilisateurs virtuels, ou ajouter un pilote dédié (par exemple via un service d’administration) |
| Pas d’inscription publique (risque de spam sur un serveur mail) | Inscription sur invitation, seulement avec des utilisateurs virtuels |
| Préférences locales à l’instance (SQLite) : elles ne suivent pas l’utilisateur sur une autre installation | Stockage IMAP METADATA si le serveur le propose |
| La démo perd préférences et mots de passe modifiés à la reconstruction ou au redémarrage | Comportement voulu pour une démo jetable |

## 5. Prochaines étapes

Déjà livré, et donc retiré de cette liste : apparence sombre (1.1), carnet d’adresses (1.2), conversations groupées (1.3), ressources locales et CSP stricte (1.4) — voir la section 3 et le [CHANGELOG](CHANGELOG.md).

Ce qui suit n’est **pas encore disponible** ; les priorités peuvent évoluer. Même liste que la section [Perspectives du README](README.md#perspectives).

| Piste | Statut | Notes |
|---|---|---|
| Authentification à deux facteurs | À l’étude | TOTP, en plus du mot de passe IMAP |
| Interface en français et en anglais | À l’étude | Traductions Twig |
| Remplacer l’extension `imap` de PHP | À l’étude | Retirée du cœur de PHP 8.4 (PECL) ; bibliothèque IMAP en PHP |
| Tests de bout en bout dans la CI | À l’étude | Démo Docker + `tests/ui/check_ui.py` (Chrome) |
| Filtres, règles et recherche avancée | À l’étude | Côté serveur (Sieve) si disponible ; critères combinés, dates |
| Conversations par `THREAD=REFERENCES` | À l’étude | Fil complet, réponses rangées dans Envoyés comprises |
| Groupes de contacts et vCard | À l’étude | Import/export RFC 6350 |
| Cache des aperçus, filtrage des pièces jointes transférées | À l’étude | Voir les limites ci-dessus |
| Mise à jour automatisée de `public/assets` | À l’étude | Script `npm pack` + `assets.lock.json`, ou Dependabot |
| Apparence sombre sur la page de connexion | À l’étude | Aucune préférence n’est connue avant la connexion : suivre le réglage de l’appareil |
| Inscription sur invitation | Basse priorité | Codes à usage unique avec expiration ; seulement avec le pilote `dovecot-passwdfile` (comptes virtuels), désactivée avec PAM |

Pour proposer une idée : [ouvrir une issue](https://github.com/FreddyMahery/web-mail-freddy/issues).

## 6. Validation qui dépend encore du serveur cible

```mermaid
flowchart TD
    A["Code corrigé et recette 51/51 sur comptes fictifs"] --> B["Clone neuf et contrôles locaux"]
    B --> C["Serveur cible : DNS, TLS, Dovecot, Postfix, UIDPLUS"]
    C --> D["Apache HTTPS et droits de stockage"]
    D --> E["Parcours navigateur Alice/Bob et pannes contrôlées"]
    E --> F["Mise en service si les contrôles passent"]
```

Avant de connecter des boîtes personnelles, renouveler côté serveur les anciens identifiants documentés s’ils sont encore utilisés : leur retrait de Git ne les invalide pas. Ensuite, faire la [recette serveur](docs/serveur-mail.md#validation-obligatoire-avant-de-brancher-le-webmail), notamment DNS, certificats, AUTH, livraison locale, refus de relais, attributs SPECIAL-USE ou noms `.env`, UIDPLUS, permissions Maildir et quotas. Tester ensuite avec deux comptes jetables dans Apache HTTPS : login, lecture, recherche, réponse à tous, transfert, brouillon, envoi, téléchargement, corbeille et déconnexion. Simuler une panne IMAP APPEND **après** acceptation SMTP pour vérifier l'avertissement sans envoyer deux fois. La CI GitHub passe sous PHP 8.2 et 8.3.

Aucune commande de cette liste ne valide à elle seule le serveur historique, RainLoop, Outlook, SPF/DKIM/DMARC, la délivrabilité Internet ou les autres systèmes d'exploitation.
