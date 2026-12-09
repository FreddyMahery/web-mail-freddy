# Références officielles

[README](../README.md) · [Architecture](architecture.md) · [Installation](installation.md) · [Serveur mail](serveur-mail.md)

Documentation de référence utilisée pour concevoir et vérifier WebMail Freddy. Les liens pointent vers les sources officielles (manuels, normes, RFC).

## PHP et bibliothèques

| Sujet | Référence |
|---|---|
| Manuel PHP | <https://www.php.net/manual/fr/> |
| Extension IMAP (c-client) | <https://www.php.net/manual/fr/book.imap.php> |
| PDO et SQLite | <https://www.php.net/manual/fr/book.pdo.php> · <https://www.php.net/manual/fr/ref.pdo-sqlite.php> |
| Typage strict | <https://www.php.net/manual/fr/language.types.declarations.php#language.types.declarations.strict> |
| PHPDoc | <https://docs.phpdoc.org/guide/references/phpdoc/index.html> |
| PSR-4 (chargement) et PSR-12 (style) | <https://www.php-fig.org/psr/psr-4/> · <https://www.php-fig.org/psr/psr-12/> |
| Composer | <https://getcomposer.org/doc/> |
| Twig 3 | <https://twig.symfony.com/doc/3.x/> |
| FastRoute | <https://github.com/nikic/FastRoute> |
| PHPMailer | <https://github.com/PHPMailer/PHPMailer/wiki> |
| PHPUnit | <https://docs.phpunit.de/> |
| PHP_CodeSniffer | <https://github.com/PHPCSStandards/PHP_CodeSniffer/wiki> |

## Courrier électronique

| Sujet | Référence |
|---|---|
| Format des messages | [RFC 5322](https://www.rfc-editor.org/rfc/rfc5322) (remplace la RFC 2822) |
| MIME | [RFC 2045](https://www.rfc-editor.org/rfc/rfc2045) · [RFC 2046](https://www.rfc-editor.org/rfc/rfc2046) · [RFC 2047](https://www.rfc-editor.org/rfc/rfc2047) (en-têtes encodés) |
| IMAP4rev1 | [RFC 3501](https://www.rfc-editor.org/rfc/rfc3501) |
| Dossiers spéciaux (SPECIAL-USE) | [RFC 6154](https://www.rfc-editor.org/rfc/rfc6154) |
| UIDPLUS (`UID EXPUNGE`) | [RFC 4315](https://www.rfc-editor.org/rfc/rfc4315) |
| Soumission SMTP (port 587) | [RFC 6409](https://www.rfc-editor.org/rfc/rfc6409) · [RFC 5321](https://www.rfc-editor.org/rfc/rfc5321) |
| STARTTLS et TLS implicite | [RFC 3207](https://www.rfc-editor.org/rfc/rfc3207) · [RFC 8314](https://www.rfc-editor.org/rfc/rfc8314) |
| Fils de discussion (`In-Reply-To`, `References`) | [RFC 5322, section 3.6.4](https://www.rfc-editor.org/rfc/rfc5322#section-3.6.4) |
| Sujet de base et `THREAD=REFERENCES` (IMAP) | [RFC 5256](https://www.rfc-editor.org/rfc/rfc5256) |
| Algorithme de regroupement des messages | <https://www.jwz.org/doc/threading.html> |

## Serveur mail

| Sujet | Référence |
|---|---|
| Dovecot 2.3 | <https://doc.dovecot.org/2.3/> |
| Dovecot : base `passwd-file` | <https://doc.dovecot.org/2.3/configuration_manual/authentication/passwd_file/> |
| Dovecot : schémas de mot de passe | <https://doc.dovecot.org/2.3/configuration_manual/authentication/password_schemes/> |
| Postfix | <https://www.postfix.org/documentation.html> |
| Postfix : SASL et TLS | <https://www.postfix.org/SASL_README.html> · <https://www.postfix.org/TLS_README.html> |
| Postfix : domaines virtuels | <https://www.postfix.org/VIRTUAL_README.html> |
| OpenSSL (`req`, `x509`, `verify`) | <https://docs.openssl.org/master/man1/> |
| Apache HTTP Server | <https://httpd.apache.org/docs/2.4/fr/> |

## Base de données

| Sujet | Référence |
|---|---|
| SQLite : SQL | <https://www.sqlite.org/lang.html> |
| SQLite : UPSERT | <https://www.sqlite.org/lang_upsert.html> |
| SQLite : `ALTER TABLE`, `PRAGMA table_info` | <https://www.sqlite.org/lang_altertable.html> · <https://www.sqlite.org/pragma.html#pragma_table_info> |

## Interface, accessibilité et CSS

| Sujet | Référence |
|---|---|
| WCAG 2.2 : contraste minimal | <https://www.w3.org/TR/WCAG22/#contrast-minimum> |
| WCAG 2.2 : taille des cibles | <https://www.w3.org/TR/WCAG22/#target-size-minimum> |
| WAI-ARIA Authoring Practices | <https://www.w3.org/WAI/ARIA/apg/> |
| Motif combobox (saisie automatique) | <https://www.w3.org/WAI/ARIA/apg/patterns/combobox/> |
| Fetch API | <https://developer.mozilla.org/fr/docs/Web/API/Fetch_API> |
| Élément `<details>` | <https://developer.mozilla.org/fr/docs/Web/HTML/Element/details> |
| `color-scheme` | <https://developer.mozilla.org/fr/docs/Web/CSS/color-scheme> |
| `light-dark()` | <https://developer.mozilla.org/fr/docs/Web/CSS/color_value/light-dark> |
| `prefers-color-scheme` | <https://developer.mozilla.org/fr/docs/Web/CSS/@media/prefers-color-scheme> |
| Variables CSS | <https://developer.mozilla.org/fr/docs/Web/CSS/Using_CSS_custom_properties> |
| Bootstrap 5.3 : variables CSS | <https://getbootstrap.com/docs/5.3/customize/css-variables/> |
| Quill : thèmes | <https://quilljs.com/docs/customization/themes> |
| Quill 2 : API et migration | <https://quilljs.com/docs/api> · <https://quilljs.com/docs/upgrading-to-2-0> |
| npm : `pack` et intégrité | <https://docs.npmjs.com/cli/commands/npm-pack> · <https://docs.npmjs.com/cli/configuring-npm/package-lock-json#packages> |
| Chrome DevTools Protocol (contrôle visuel) | <https://chromedevtools.github.io/devtools-protocol/> |

## Sécurité

| Sujet | Référence |
|---|---|
| OWASP Cheat Sheet Series | <https://cheatsheetseries.owasp.org/> |
| Prévention CSRF | <https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html> |
| Requêtes préparées (injection SQL) | <https://cheatsheetseries.owasp.org/cheatsheets/Query_Parameterization_Cheat_Sheet.html> |
| Redirections non validées | <https://cheatsheetseries.owasp.org/cheatsheets/Unvalidated_Redirects_and_Forwards_Cheat_Sheet.html> |
| Prévention XSS | <https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html> |
| Gestion des sessions | <https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html> |
| Stockage des mots de passe | <https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html> |
| Content Security Policy | <https://cheatsheetseries.owasp.org/cheatsheets/Content_Security_Policy_Cheat_Sheet.html> · <https://developer.mozilla.org/fr/docs/Web/HTTP/CSP> |
| `Referrer-Policy` | <https://developer.mozilla.org/fr/docs/Web/HTTP/Headers/Referrer-Policy> |
| `Permissions-Policy` | <https://developer.mozilla.org/fr/docs/Web/HTTP/Headers/Permissions-Policy> |
| Quill 1.x : alerte XSS CVE-2021-3163 | <https://nvd.nist.gov/vuln/detail/CVE-2021-3163> |
| En-têtes HTTP de sécurité | <https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html> |
