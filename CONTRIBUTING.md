# Contribuer

## Installer

```bash
docker compose -f compose.demo.yaml up --build   # démo autonome : http://127.0.0.1:8001

cp .env.example .env                              # avec votre serveur mail
docker compose up -d --build
docker compose run --rm app composer install      # http://127.0.0.1:8000
```

Sans Docker : PHP 8.2 ou 8.3 avec `imap`, `mbstring`, `openssl` et `pdo_sqlite`, puis `composer install`. Détails : [docs/installation.md](docs/installation.md).

## Vérifier avant de proposer un changement

```bash
composer validate --strict --no-check-publish
composer check
composer cs                       # PSR-12 sur src/
composer test
composer audit --locked
python3 tests/integration/run.py  # recette Postfix/Dovecot (Docker)
python3 tests/ui/check_ui.py      # démo lancée : débordement et contraste
```

## Style

- PHP : **PSR-12** (`composer cs`, correction automatique avec `vendor/bin/phpcbf`).
- Interface : couleurs unies de `public/css/theme.css`, contraste AA, pas de dégradé.
- Aucune donnée réelle dans le dépôt : noms en `.test`, adresses `192.0.2.x`, jamais de mot de passe.

## Commits

Format [Conventional Commits](https://www.conventionalcommits.org/fr/) en français, sujet à l’impératif de 72 caractères au plus :

```text
fix(imap): créer la corbeille absente avant de la sélectionner
```

Types : `feat`, `fix`, `docs`, `test`, `ci`, `build`, `refactor`, `style`, `chore`. Un sujet par commit ; le corps explique le pourquoi.
