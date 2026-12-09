# Sécurité

## Versions prises en charge

| Version | Correctifs de sécurité |
|---|---|
| 1.0.x | Oui |
| < 1.0 | Non |

## Signaler une vulnérabilité

Ne publiez pas de ticket public. Utilisez le signalement privé de GitHub : onglet **Security › Report a vulnerability** du dépôt. Indiquez la version, les étapes de reproduction et l’impact. Une première réponse est donnée sous 7 jours ; le correctif et sa publication sont coordonnés avec vous.

## Bonnes pratiques de déploiement

- Servir le webmail uniquement en **HTTPS**, avec `public/` comme seul dossier exposé.
- Garder `.env`, `storage/` (clé de session, préférences), `uploads/` et `cache/` hors de la racine web, lisibles par le seul compte PHP.
- Ne jamais désactiver la vérification TLS vers IMAP/SMTP ; utiliser `MAIL_TLS_CA_FILE` pour une CA privée.
- Laisser `APP_DEMO=false` et `PASSWORD_DRIVER=none` hors démo, sauf utilisateurs virtuels Dovecot correctement configurés.
- Lancer `composer audit --locked` régulièrement et mettre à jour les dépendances.

## Limites connues

- **Relais Postfix** : un `mynetworks` trop large (plusieurs sous-réseaux locaux) permet un relais sans authentification depuis ces réseaux. Le limiter à `127.0.0.0/8` et vérifier le refus du relais depuis un autre poste (voir `docs/serveur-mail.md`).
- La politique CSP autorise encore `unsafe-inline` et `unsafe-eval` (scripts intégrés, éditeur Quill).
- Quill, Bootstrap et Font Awesome sont chargés par CDN.
- Pas d’authentification à deux facteurs ; la limitation des tentatives se fait par adresse IP.
- Le pilote `dovecot-passwdfile` impose que PHP puisse écrire le fichier des comptes : réserver ce dossier au webmail.
