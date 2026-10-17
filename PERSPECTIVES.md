# Feuille de route

[README](README.md) · [Architecture](docs/architecture.md) · [Recette](docs/maintenance.md) · [Serveur mail](docs/serveur-mail.md)

État au **17 octobre 2026**. La recette isolée Postfix/Dovecot réussit **28/28 contrôles**. Ce résultat ne valide pas un autre serveur mail ni une exploitation publique.

## 1. Reprise depuis le dépôt

- [x] Vérifier `.env.example` : noms fictifs uniquement ; `.env`, clés, sessions, cache, uploads, journaux et `vendor/` exclus par Git.
- [x] Mettre à jour `composer.lock`, ajouter la licence MIT et une CI sans secret personnel ; `composer audit --locked` ne signale aucun avis le 17 octobre.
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
| P0 sécurité | Dépendances actualisées | Audit du verrou : zéro avis au 17 octobre ; surveillance à répéter |
| P0 sécurité | Session régénérée/expirée, secret chiffré, clé locale `0600`, limitation de cinq échecs par IP sur quinze minutes | Contrôle de session sans mot de passe en clair, déconnexion et limitation dans le laboratoire |
| P0 sécurité | Pièces jointes temporaires contrôlées, stockées hors `public/` et effacées | Taille, extension/type MIME, nom aléatoire et nettoyage en `finally` ; limites serveur PHP à aligner |
| P0 sécurité | En-têtes MIME via PHPMailer/Symfony Mime, destinataires et sujet validés | Envoi et brouillon testés ; fuzzing des entrées à compléter |
| P1 fonctionnel | HTML avec alternative texte et UTF-8 | Bob reçoit les deux parties dans le laboratoire |
| P1 fonctionnel | Copie Sent du MIME réellement envoyé | Pièce jointe reçue et présente dans Sent ; échec IMAP après SMTP injecté : message livré une fois, copie absente et avertissement affiché |
| P1 fonctionnel | Lecture MIME imbriquée et métadonnées des pièces jointes | Mail multipart et téléchargement reçus dans la recette |
| P1 fonctionnel | Réponse à tous, listes de destinataires et dossier source | Réponse à tous depuis Sent vérifiée sans s’adresser à soi-même ; transfert et parcours navigateur connecté à compléter |
| P1 exploitation | Logs ordinaires sans corps ni identifiants et erreurs publiques sobres | Revue statique ; activer `APP_DEBUG` seulement avec des comptes fictifs |

## 3. Améliorations demandées après le minimum

- [x] Téléchargement des pièces jointes reçues contrôlé par session, dossier, UID et numéro de partie.
- [x] Reprise et remplacement des brouillons sans doublon, avec état de sauvegarde dans l'interface.
- [x] Découverte des dossiers `\\Sent`, `\\Drafts`, `\\Trash` via IMAP SPECIAL-USE, avec noms explicites dans `.env` si nécessaire ; recette avec `Outgoing`, `Unfinished`, `Bin`.
- [x] Interface mobile et mode de saisie de secours si Quill manque ; affichage d'erreurs et d'état d'envoi. Vérification visuelle ponctuelle sous Chrome.
- [x] Tests automatisés avec Postfix/Dovecot jetables et CI PHP 8.2/8.3 ; **résultat PHP 8.3 de GitHub encore inconnu**.
- [x] Documentation de reprise, versions et limites.

## 4. Validation qui dépend encore du serveur cible

```mermaid
flowchart TD
    A["Code corrigé et recette 28/28 sur comptes fictifs"] --> B["Clone neuf et contrôles locaux"]
    B --> C["Serveur cible : DNS, TLS, Dovecot, Postfix, UIDPLUS"]
    C --> D["Apache HTTPS et droits de stockage"]
    D --> E["Parcours navigateur Alice/Bob et pannes contrôlées"]
    E --> F["Mise en service si les contrôles passent"]
```

Avant de connecter des boîtes personnelles, renouveler côté serveur les anciens identifiants documentés s’ils sont encore utilisés : leur retrait de Git ne les invalide pas. Ensuite, faire la [recette serveur](docs/serveur-mail.md#validation-obligatoire-avant-de-brancher-le-webmail), notamment DNS, certificats, AUTH, livraison locale, refus de relais, attributs SPECIAL-USE ou noms `.env`, UIDPLUS, permissions Maildir et quotas. Tester ensuite avec deux comptes jetables dans Apache HTTPS : login, lecture, recherche, réponse à tous, transfert, brouillon, envoi, téléchargement, corbeille et déconnexion. Simuler une panne IMAP APPEND **après** acceptation SMTP pour vérifier l'avertissement sans envoyer deux fois. Rejouer la CI GitHub avant de déclarer PHP 8.3 compatible.

Aucune commande de cette liste ne valide à elle seule le serveur historique, RainLoop, Outlook, SPF/DKIM/DMARC, la délivrabilité Internet ou les autres systèmes d'exploitation.
