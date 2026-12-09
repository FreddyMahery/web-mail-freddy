# WebMail Freddy

[Français](README.md) · **English**

[![CI](https://github.com/FreddyMahery/web-mail-freddy/actions/workflows/ci.yml/badge.svg)](https://github.com/FreddyMahery/web-mail-freddy/actions/workflows/ci.yml)
[![MIT License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)
[![PHP 8.2 | 8.3](https://img.shields.io/badge/PHP-8.2%20%7C%208.3-777BB4.svg?logo=php&logoColor=white)](composer.json)

> A complete PHP webmail for a Postfix/Dovecot server: read, send, drafts and attachments, with strict TLS and an automated integration test suite.

The interface and the detailed documentation are in French.

![Reading a message in WebMail Freddy](docs/screenshots/03-lecture-message.png)

| Sign-in (demo) | Inbox | Forward with attachments | Settings |
|---|---|---|---|
| [![Sign-in](docs/screenshots/01-connexion.png)](docs/screenshots/01-connexion.png) | [![Inbox](docs/screenshots/02-boite-de-reception.png)](docs/screenshots/02-boite-de-reception.png) | [![Forward](docs/screenshots/06-transfert-pieces-jointes.png)](docs/screenshots/06-transfert-pieces-jointes.png) | [![Settings](docs/screenshots/07-parametres.png)](docs/screenshots/07-parametres.png) |

[![On mobile: list, folder menu, reading and Settings](docs/screenshots/08-mobile.png)](docs/screenshots/08-mobile.png)

[![Light and dark appearance](docs/screenshots/09-clair-sombre.png)](docs/screenshots/09-clair-sombre.png)

| Address book | Recipient autocomplete |
|---|---|
| [![Contacts page](docs/screenshots/10-contacts.png)](docs/screenshots/10-contacts.png) | [![Autocomplete in the To field](docs/screenshots/11-saisie-auto.png)](docs/screenshots/11-saisie-auto.png) |

[![Grouped conversations and expandable thread](docs/screenshots/12-conversations.png)](docs/screenshots/12-conversations.png)

## Features

- **IMAP sign-in** (IMAPS 993 or STARTTLS) with the server's own accounts; a short login is completed with a default domain.
- **Three-column inbox**: folders and counters, message list with a text preview, reading pane.
- **Responsive** from 360 px to wide screens: folders in a drawer below 992 px, separate list and reading views on mobile, 44 px touch targets.
- **Light, dark or automatic appearance** (following the device setting), applied server-side with no flash on load; AA contrast checked in both appearances for all 6 colours.
- **Special folders** Sent, Drafts and Trash discovered through IMAP SPECIAL-USE, and created at sign-in when missing.
- **Reading** nested MIME messages, sanitised HTML, attachment download.
- **Compose** with a rich-text editor, Cc/Bcc and attachments; a copy is saved to Sent.
- **Drafts** stored on the IMAP server, resumed and updated without duplicates.
- **Reply, Reply all, Forward**: `In-Reply-To`/`References` headers; when forwarding, the original attachments are re-read from the server.
- **Search** in subject, sender, recipient and body.
- **Conversations** on demand (list button or Settings): a message and its replies on one row with their count, grouped by `References`/`In-Reply-To` then by subject; expandable thread while reading, bulk actions apply to the whole conversation.
- **Address book** per account: add, edit, search, delete, import recipients of sent messages without duplicates, an “Add to contacts” button while reading, and keyboard-accessible autocomplete in To, Cc and Bcc.
- **Read / unread, trash, permanent delete** targeted by UID, plus bulk actions.
- **Settings**: display name and signature, appearance, accent colour (6 solid colours with AA contrast), 25/50/100 messages per page, preview on or off, password change when the server allows it.

## Tech stack

| Area | Tools |
|---|---|
| Back end | PHP 8.2 / 8.3, IMAP extension, FastRoute, Twig 3, PHPMailer 7, Symfony Mime 6.4, phpdotenv, SQLite (PDO) for preferences |
| Front end | Twig, Bootstrap 5.3, Font Awesome 6, Quill 2 editor (served locally), dependency-free JavaScript in `public/js`, central CSS palette (`public/css/theme.css`) |
| Mail server | Postfix (SMTP 587 + STARTTLS), Dovecot (IMAPS 993), Linux accounts and Maildir |
| Quality | PHPUnit 10, PHP_CodeSniffer (PSR-12), Python + Docker integration suite, GitHub Actions |
| Development | Docker Compose (PHP 8.2 CLI + Composer), disposable Postfix/Dovecot demo |

## Security

- **CSRF**: a token is checked on every authenticated action that changes data.
- **Strict CSP** (`script-src 'self'`, `style-src 'self'`, no `unsafe-inline` or `unsafe-eval`): no inline script, style or event handler in the pages, and a test fails if a template brings one back; `Referrer-Policy`, `Permissions-Policy`, `X-Content-Type-Options` and `Cross-Origin-Opener-Policy` headers.
- **Works offline**: Bootstrap 5.3.9, Font Awesome 6.7.2 and Quill 2.0.3 served from `public/assets`, with licences and checked hashes (`assets.lock.json`); Quill 2 replaces Quill 1.3.6, which has an XSS advisory.
- **Encrypted session**: the IMAP password is encrypted (AES-256-GCM) with a local `0600` key; the session is regenerated at sign-in and expires when idle.
- **Strict TLS**: certificate chain and server name are verified for IMAP and SMTP; a private CA can be declared explicitly.
- **HTML sanitising** of incoming mail with an allowlist: scripts, styles, iframes, forms and images removed, links limited to `http(s)` and `mailto`.
- **Sign-in throttling**: five failures per IP address within fifteen minutes, wrong current passwords included.
- **Password change through drivers**: disabled by default (system accounts managed by the administrator); for Dovecot virtual users, current password checked, SHA512-CRYPT, atomic write under a lock.
- **Checked attachments**: size, extension and detected MIME type, stored outside `public/`, deleted after sending.
- **Safe headers**: addresses, subject and message IDs validated, no header injection.
- **Dependencies**: `composer audit` reports no advisory on the current lock file; CI runs it on every push.

## Try it with one command (demo)

```bash
docker compose -f compose.demo.yaml up --build
```

Open <http://127.0.0.1:8001> and sign in with one of the accounts below. The demo ships a throwaway Postfix/Dovecot (virtual accounts, certificate generated at start-up, a few sample messages); `docker compose -f compose.demo.yaml down -v` wipes everything.

### Test accounts

| Account | Password | Contents |
|---|---|---|
| `alice@demo.test` (or `alice`) | `demo` | Sample messages, a conversation thread in Sent, 3 contacts |
| `bob@demo.test` (or `bob`) | `demo` | Sample messages, 3 contacts; exchanges with alice to try sending and replying |

> These accounts are **throwaway and specific to the Docker demo**: they only exist in the Postfix/Dovecot of `compose.demo.yaml` and are recreated on every `down -v`. The `demo` password protects nothing else; never reuse it. With a real server, the webmail uses that server's own accounts, configured in `.env` (and `compose.override.yaml` for a private CA): see below and the [installation guide](docs/installation.md) (French).

## Quick start with your own mail server (Docker)

```bash
git clone https://github.com/FreddyMahery/web-mail-freddy.git
cd web-mail-freddy
cp .env.example .env          # set MAIL_IMAP_HOST, MAIL_SMTP_HOST…
docker compose up -d --build
docker compose run --rm app composer install
```

Open <http://127.0.0.1:8000> (change the port with `APP_PORT=8081 docker compose up -d`).

Is the mail server running on the host with a private CA? Copy [`compose.override.example.yaml`](compose.override.example.yaml) to `compose.override.yaml` (ignored by Git), set the server name and certificate path, then put `MAIL_TLS_CA_FILE=/certs/mail-ca.crt` in `.env`. Check with `docker compose exec app composer check-mail`.

Installation without Docker, Apache HTTPS deployment and `.env` options: see the [installation guide](docs/installation.md) (French).

## Tests

```bash
docker compose run --rm app composer test    # PHPUnit unit tests
docker compose run --rm app composer cs      # PSR-12 style (src/)
docker compose run --rm app composer audit --locked
python3 tests/integration/run.py             # disposable Postfix/Dovecot suite (Docker only)
python3 tests/ui/check_ui.py                  # with the demo running: overflow and AA contrast, light and dark, 360/768/1280 px
```

The integration suite starts a throwaway Postfix/Dovecot and the webmail in the project's PHP image, with fictitious accounts and a temporary CA, and runs **51 checks**: TLS and rejected CA, sign-in and throttling, HTML mail and attachments, copy to Sent, drafts, reply threading headers, forward with attachments, preview without marking as read, UIDs and folders, trash and targeted delete, CSRF, hostile HTML, no PHP notice, settings, dark appearance, address book (CSRF, escaping, import, API, isolation between accounts), conversations, CSP and security headers, and password change. Everything is cleaned up afterwards. It does not validate another mail server, Apache HTTPS in production or Internet deliverability.

## Architecture

```mermaid
flowchart LR
    Browser["Browser"] -->|"HTTPS"| App["WebMail Freddy<br/>PHP · Twig"]
    App -->|"IMAPS 993"| Dovecot["Dovecot"]
    App -->|"SMTP 587 + STARTTLS"| Postfix["Postfix"]
    App -.->|"Preferences"| SQLite[("SQLite")]
    Postfix -->|"Delivery"| Maildir["Maildir"]
    Dovecot --> Maildir
```

Messages stay on the IMAP server: no local copy of the mailboxes. A small SQLite database only keeps preferences (never a password).

## Documentation (French)

- [Detailed installation and configuration](docs/installation.md): requirements, `.env`, Apache HTTPS, checks.
- [Building the lab mail server](docs/serveur-mail.md): DNS, certificates, Postfix, Dovecot, Linux or virtual accounts.
- [Code architecture](docs/architecture.md)
- [Test plan and troubleshooting](docs/maintenance.md)
- [Roadmap and limitations](PERSPECTIVES.md)
- [Official references](docs/references.md): PHP, IMAP, SMTP, Dovecot, Postfix, Twig, SQLite, WCAG, OWASP, RFCs.
- [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [Contributing](CONTRIBUTING.md)

## Roadmap

**Already shipped**: dark appearance (1.1), address book (1.2), grouped conversations (1.3), local assets and strict CSP (1.4); see the [changelog](CHANGELOG.md) (French) for details.

What is still being considered: ideas and priorities, **not available features**, and they may change.

| Item | Status |
|---|---|
| Two-factor authentication (TOTP) | Under consideration |
| User interface in French and English | Under consideration |
| Replace PHP's `imap` extension (removed from PHP 8.4 core) with a pure-PHP IMAP library | Under consideration |
| End-to-end tests (Docker demo and visual check) in CI | Under consideration |
| Message filters and rules (Sieve), advanced search | Under consideration |
| Conversations through IMAP `THREAD=REFERENCES`, including replies stored in Sent | Under consideration |
| Contact groups, vCard import and export | Under consideration |
| Preview cache, filtering of forwarded attachments | Under consideration |
| Automated updates of the files in `public/assets` (script or Dependabot) | Under consideration |
| Dark appearance on the sign-in page (before any saved preference) | Under consideration |
| Invitation-only sign-up: single-use codes, only with virtual accounts (`dovecot-passwdfile` driver) | Low priority |

Details and known limitations are in [PERSPECTIVES.md](PERSPECTIVES.md) (French). Have an idea or a need? [Open an issue](https://github.com/FreddyMahery/web-mail-freddy/issues).

## Author and license

Designed and built by **Freddy Mahery Nomena**. Released under the [MIT License](LICENSE).
