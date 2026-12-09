#!/usr/bin/env python3
"""Isolated Postfix/Dovecot + PHP webmail integration test; fake accounts only."""
from __future__ import annotations
import email
import html
from email.message import EmailMessage
from email import policy
import http.cookiejar
import imaplib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import smtplib
import socket
import ssl
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
SUFFIX = secrets.token_hex(4)
IMAGE = "webmail-freddy-integration:" + SUFFIX
NETWORK = "webmail-test-" + SUFFIX
CONTAINER = NETWORK
RESULTS: list[tuple[str, bool, str]] = []


def command(*args: str, cwd: Path | None = None, env=None) -> str:
    return subprocess.check_output(args, cwd=cwd, env=env, text=True, stderr=subprocess.STDOUT).strip()


def check(name: str, condition: bool, detail: str = "") -> None:
    RESULTS.append((name, condition, detail))
    print(("PASS" if condition else "FAIL") + " " + name + (" — " + detail if detail else ""), flush=True)


def browser():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(client, base: str, path: str, data=None, headers=None, method=None):
    if isinstance(data, dict):
        data = urllib.parse.urlencode(data).encode()
    query = urllib.request.Request(base + path, data=data, headers=headers or {}, method=method)
    try:
        with client.open(query, timeout=90) as reply:
            return reply.status, reply.geturl(), reply.read()
    except urllib.error.HTTPError as reply:
        return reply.code, reply.geturl(), reply.read()


def token(html: bytes) -> str:
    return re.search(rb'name="csrf_token"\s+value="([^"]+)"', html).group(1).decode()


def wait_for(host: str, port: int):
    for _ in range(100):
        try:
            with socket.create_connection((host, port), timeout=1):
                return
        except OSError:
            if subprocess.run(["docker", "inspect", "-f", "{{.State.Running}}", CONTAINER], capture_output=True, text=True).stdout.strip() == "false":
                logs = subprocess.run(["docker", "logs", "--tail", "12", CONTAINER], capture_output=True, text=True)
                raise RuntimeError("Le serveur de laboratoire s'est arrêté : " + logs.stderr[-700:])
            time.sleep(.15)
    raise RuntimeError(f"Port {port} du laboratoire indisponible")


def main() -> int:
    command("docker", "build", "-q", "-t", IMAGE, "tests/integration", cwd=ROOT)
    with tempfile.TemporaryDirectory(prefix="webmail-integration-") as directory:
        temp = Path(directory)
        certs = temp / "secrets"
        certs.mkdir(mode=0o700)
        passwords = {name: secrets.token_urlsafe(24) for name in ("alice", "bob")}
        (certs / "passwords").write_text("".join(f"{name}:{password}\n" for name, password in passwords.items()))
        (certs / "passwords").chmod(0o600)
        command("docker", "network", "create", NETWORK)
        address = "localhost"
        def free_port():
            sock = socket.socket()
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
            sock.close()
            return port
        imap_port = free_port()
        smtp_port = free_port()
        while smtp_port == imap_port:
            smtp_port = free_port()
        server = None
        try:
            command("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "2", "-subj", "/CN=Webmail Lab CA", "-keyout", str(certs / "ca.key"), "-out", str(certs / "ca.crt"))
            command("openssl", "req", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=" + address, "-keyout", str(certs / "server.key"), "-out", str(certs / "server.csr"))
            ext = certs / "san.ext"
            ext.write_text("subjectAltName=DNS:localhost,IP:127.0.0.1\nextendedKeyUsage=serverAuth\n")
            command("openssl", "x509", "-req", "-in", str(certs / "server.csr"), "-CA", str(certs / "ca.crt"), "-CAkey", str(certs / "ca.key"), "-CAcreateserial", "-out", str(certs / "server.crt"), "-days", "2", "-extfile", str(ext))
            (certs / "server.key").chmod(0o600)
            command("docker", "run", "-d", "--name", CONTAINER, "--network", NETWORK, "-p", f"127.0.0.1:{imap_port}:993", "-p", f"127.0.0.1:{smtp_port}:587", "-v", f"{certs}:/lab-secrets:ro", IMAGE)
            wait_for(address, imap_port)
            wait_for(address, smtp_port)
            time.sleep(2)
            context = ssl.create_default_context(cafile=str(certs / "ca.crt"))

            def imap(user: str):
                client = imaplib.IMAP4_SSL(address, imap_port, ssl_context=context, timeout=8)
                client.login(user + "@lab.test", passwords[user])
                return client

            def search(user: str, folder: str, subject: str):
                client = imap(user)
                client.select(folder)
                kind, values = client.uid("search", None, "HEADER", "Subject", f'"{subject}"')
                found = []
                for uid in values[0].split() if kind == "OK" else []:
                    _, parts = client.uid("fetch", uid, "(BODY.PEEK[])")
                    raw = next(item[1] for item in parts if isinstance(item, tuple))
                    found.append((uid, email.message_from_bytes(raw, policy=policy.default)))
                client.logout()
                return found

            def await_mail(user: str, folder: str, subject: str):
                for _ in range(40):
                    found = search(user, folder, subject)
                    if found:
                        return found
                    time.sleep(.1)
                return []

            app = temp / "app"
            shutil.copytree(ROOT, app, ignore=shutil.ignore_patterns(".git", ".env", "vendor", "uploads", "cache", "storage", "logs", "coverage", ".phpunit.cache"))
            command("composer", "install", "--no-dev", "--prefer-dist", "--no-interaction", "--no-progress", cwd=app)
            config = (app / ".env.example").read_text().replace("mail.example.test", address).replace("MAIL_IMAP_PORT=993", f"MAIL_IMAP_PORT={imap_port}").replace("MAIL_SMTP_PORT=587", f"MAIL_SMTP_PORT={smtp_port}")
            config += f"\nMAIL_TLS_CA_FILE={certs / 'ca.crt'}\n"
            (app / ".env").write_text(config)
            for part in ("sessions", "uploads/temp", "cache/twig", "storage"):
                (app / part).mkdir(parents=True, exist_ok=True)
            sock = socket.socket()
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
            sock.close()
            base = f"http://127.0.0.1:{port}"
            php_env = os.environ.copy()
            php_env["SSL_CERT_FILE"] = str(certs / "ca.crt")
            php_env["SSL_CERT_DIR"] = str(certs)
            with (temp / "php.log").open("w") as php_log:
                server = subprocess.Popen(["php", "-d", "openssl.cafile=" + str(certs / "ca.crt"), "-d", "session.save_path=" + str(app / "sessions"), "-S", f"127.0.0.1:{port}", "-t", "public", "bin/dev-router.php"], cwd=app, env=php_env, stdout=php_log, stderr=php_log)
                wait_for("127.0.0.1", port)
                subject = "Base-" + SUFFIX
                baseline = EmailMessage()
                baseline["From"] = "alice@lab.test"
                baseline["To"] = "bob@lab.test"
                baseline["Subject"] = subject
                baseline.set_content("Bonjour Bob")
                with smtplib.SMTP(address, smtp_port, timeout=8) as smtp:
                    smtp.ehlo()
                    smtp.starttls(context=context)
                    smtp.ehlo()
                    smtp.login("alice@lab.test", passwords["alice"])
                    smtp.send_message(baseline)
                received = await_mail("bob", "INBOX", subject)
                check("SMTP AUTH et réception IMAP", bool(received))
                if not received:
                    detail = subprocess.run(["docker", "logs", "--tail", "25", CONTAINER], capture_output=True, text=True)
                    print("Journaux du serveur fictif :\n" + detail.stderr[-2500:], file=sys.stderr)
                    queue = subprocess.run(["docker", "exec", CONTAINER, "postqueue", "-p"], capture_output=True, text=True)
                    print("File de courrier fictive :\n" + queue.stdout[-1200:], file=sys.stderr)
                    mailbox = subprocess.run(["docker", "exec", CONTAINER, "find", "/home/bob/Maildir", "-type", "f"], capture_output=True, text=True)
                    print("Fichiers Maildir fictifs :\n" + mailbox.stdout[-1000:], file=sys.stderr)
                with smtplib.SMTP(address, smtp_port, timeout=8) as smtp:
                    smtp.ehlo()
                    smtp.starttls(context=context)
                    smtp.ehlo()
                    smtp.mail("alice@lab.test")
                    code, _ = smtp.rcpt("person@example.net")
                    check("Relais externe refusé sans AUTH", code >= 500, str(code))
                def login(user):
                    client = browser()
                    _, _, page = request(client, base, "/")
                    status, url, page = request(client, base, "/login", {"username": user + "@lab.test", "password": passwords[user], "csrf_token": token(page)})
                    return client, status, url, page
                listing = imap("alice")
                trash_before = any(b'"Trash"' in line or line.endswith(b" Trash") for line in listing.list()[1])
                listing.logout()
                alice, status, url, page = login("alice")
                check("Connexion webmail Alice", status == 200 and url.endswith("/mailbox"), str(status))
                listing = imap("alice")
                trash_lines = [line for line in listing.list()[1] if line.endswith(b'"Trash"') or line.endswith(b" Trash")]
                listing.logout()
                check("Corbeille absente créée à la connexion", not trash_before and bool(trash_lines) and b"\\Trash" in trash_lines[0], repr(trash_lines))
                check("Pas de notice PHP dans la boîte", b"Notice" not in page and b"Mailbox doesn" not in page)
                bob, status, url, page = login("bob")
                check("Connexion webmail Bob", status == 200 and subject.encode() in page, str(status))
                session_data = b"".join(path.read_bytes() for path in (app / "sessions").glob("sess_*"))
                key_path = app / "storage/session.key"
                check("Identifiants absents des sessions en clair", all(password.encode() not in session_data for password in passwords.values()) and key_path.is_file() and key_path.stat().st_mode & 0o077 == 0)
                if not (alice and bob):
                    raise RuntimeError("Connexion webmail impossible")
                _, _, compose = request(alice, base, "/compose")
                csrf = token(compose)
                subject2 = "Webmail-" + SUFFIX
                boundary = "Boundary" + SUFFIX
                form = []
                for key, value in {"csrf_token": csrf, "to": "bob@lab.test", "subject": subject2, "body": "<p>Bonjour Bob accentué</p>"}.items():
                    form.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n')
                form.append(f'--{boundary}\r\nContent-Disposition: form-data; name="attachments[]"; filename="test.txt"\r\nContent-Type: text/plain\r\n\r\nPièce jointe {SUFFIX}\r\n--{boundary}--\r\n')
                request(alice, base, "/compose", "".join(form).encode(), {"Content-Type": "multipart/form-data; boundary=" + boundary})
                bob_mail = await_mail("bob", "INBOX", subject2)
                sent_mail = await_mail("alice", "Outgoing", subject2)
                check("Envoi webmail puis livraison Bob", bool(bob_mail))
                check("HTML et texte MIME", bool(bob_mail) and bob_mail[0][1].get_body(preferencelist=("html",)) is not None and bob_mail[0][1].get_body(preferencelist=("plain",)) is not None)
                check("Pièce jointe reçue et copiée dans Sent", bool(bob_mail and sent_mail) and len(list(bob_mail[0][1].iter_attachments())) == 1 and len(list(sent_mail[0][1].iter_attachments())) == 1)
                def post_form(client, fields):
                    edge = "Form" + secrets.token_hex(6)
                    body = "".join(f'--{edge}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n' for key, value in fields) + f"--{edge}--\r\n"
                    return request(client, base, "/compose", body.encode(), {"Content-Type": "multipart/form-data; boundary=" + edge})

                def form_value(page, name):
                    found = re.search(rb'name="' + re.escape(name.encode()) + rb'"[^>]*value="([^"]*)"', page, re.S)
                    return html.unescape(found.group(1).decode()) if found else ""

                if bob_mail:
                    uid = int(bob_mail[0][0])
                    _, _, listing = request(bob, base, "/mailbox")
                    client = imap("bob")
                    client.select("INBOX")
                    _, flags = client.uid("fetch", str(uid), "(FLAGS)")
                    client.logout()
                    check("Aperçu dans la liste sans marquer lu", "Bonjour Bob accentué".encode() in listing and b"\\Seen" not in b" ".join(item for item in flags if isinstance(item, bytes)))
                    _, _, forward = request(bob, base, f"/compose?forward={uid}&folder=INBOX")
                    parts = re.findall(rb'name="forward_parts\[\]" value="([^"]+)"', forward)
                    forward_subject = "Fwd: " + subject2
                    post_form(bob, [("csrf_token", token(forward)), ("to", "alice@lab.test"), ("subject", forward_subject), ("body", "<p>Transfert</p>"),
                                    ("forward_uid", form_value(forward, "forward_uid")), ("forward_folder", form_value(forward, "forward_folder"))]
                              + [("forward_parts[]", part.decode()) for part in parts])
                    forwarded = await_mail("alice", "INBOX", forward_subject)
                    forwarded_files = list(forwarded[0][1].iter_attachments()) if forwarded else []
                    check("Transfert avec la pièce jointe d'origine", len(parts) == 1 and len(forwarded_files) == 1 and forwarded_files[0].get_payload(decode=True) == f"Pièce jointe {SUFFIX}".encode(), f"{len(parts)} proposée(s), {len(forwarded_files)} reçue(s)")
                    _, _, reply_form = request(bob, base, f"/compose?reply={uid}&folder=INBOX")
                    original_id = bob_mail[0][1]["Message-ID"]
                    reply_subject = "Re: " + subject2
                    post_form(bob, [("csrf_token", token(reply_form)), ("to", "alice@lab.test"), ("subject", reply_subject), ("body", "<p>Réponse</p>"),
                                    ("in_reply_to", form_value(reply_form, "in_reply_to")), ("references", form_value(reply_form, "references"))])
                    replied = await_mail("alice", "INBOX", reply_subject)
                    check("Réponse avec In-Reply-To et References", bool(replied) and replied[0][1]["In-Reply-To"] == original_id and original_id in (replied[0][1]["References"] or ""))
                    status, _, raw = request(bob, base, f"/api/message/{uid}?folder=INBOX")
                    info = json.loads(raw)
                    check("Lecture API du bon UID", status == 200 and info.get("message", {}).get("subject") == subject2)
                    part = info.get("message", {}).get("attachments", [{}])[0].get("part")
                    if part:
                        status, _, data = request(bob, base, f"/message/{uid}/attachment/{part}?folder=INBOX")
                        check("Téléchargement autorisé de la pièce jointe", status == 200 and data == f"Pièce jointe {SUFFIX}".encode())
                if sent_mail:
                    uid = int(sent_mail[0][0])
                    status, _, raw = request(alice, base, f"/api/message/{uid}?folder=Outgoing")
                    check("Lecture du dossier Sent", status == 200 and json.loads(raw).get("message", {}).get("subject") == subject2)
                    status, _, reply = request(alice, base, f"/compose?replyAll={uid}&folder=Outgoing")
                    to_field = re.search(rb'name="to"[^>]*value="([^"]*)"', reply, re.S)
                    cc_field = re.search(rb'name="cc"[^>]*value="([^"]*)"', reply, re.S)
                    check("Réponse à tous depuis Sent exclut son adresse", status == 200 and bool(to_field) and to_field.group(1) == b"bob@lab.test" and bool(cc_field) and b"alice@lab.test" not in cc_field.group(1))
                payload = {"to": "bob@lab.test", "subject": "Brouillon-" + SUFFIX, "body": "<p>Test</p>"}
                status, _, raw = request(alice, base, "/api/draft", json.dumps(payload).encode(), {"Content-Type": "application/json"})
                check("Brouillon sans CSRF refusé", status == 403, str(status))
                status, _, raw = request(alice, base, "/api/draft", json.dumps(payload).encode(), {"Content-Type": "application/json", "X-CSRF-Token": csrf})
                draft = json.loads(raw)
                check("Brouillon IMAP créé", status == 200 and bool(await_mail("alice", "Unfinished", payload["subject"])), f"HTTP {status}: {raw[:220]!r}")
                if draft.get("draft_uid"):
                    payload.update(draft_uid=draft["draft_uid"], draft_id=draft["draft_id"], body="<p>Modifié</p>")
                    status, _, raw = request(alice, base, "/api/draft", json.dumps(payload).encode(), {"Content-Type": "application/json", "X-CSRF-Token": csrf})
                    check("Brouillon mis à jour sans doublon", status == 200 and len(search("alice", "Unfinished", payload["subject"])) == 1, f"HTTP {status}: {raw[:180]!r}")
                mailbox = imap("alice")
                mailbox.select("INBOX")
                ids = []
                for number in (1, 2):
                    fixture = EmailMessage()
                    fixture["From"] = "bob@lab.test"
                    fixture["To"] = "alice@lab.test"
                    fixture["Subject"] = f"UID-{SUFFIX}-{number}"
                    fixture.set_content("UID fixture")
                    mailbox.append("INBOX", "\\Seen", None, fixture.as_bytes())
                    _, found = mailbox.uid("search", None, "HEADER", "Subject", f'"UID-{SUFFIX}-{number}"')
                    ids.append(found[0].split()[-1])
                mailbox.uid("store", ids[0], "+FLAGS", "(\\Deleted)")
                mailbox.expunge()
                mailbox.logout()
                status, _, raw = request(alice, base, "/api/messages/INBOX")
                listed = json.loads(raw)["messages"]
                chosen = next(item for item in listed if item["subject"] == f"UID-{SUFFIX}-2")
                check("La liste utilise le vrai UID IMAP", int(chosen["uid"]) == int(ids[1]))
                request(alice, base, f"/api/message/{ids[1].decode()}/unread?folder=INBOX", b"", {"X-CSRF-Token": csrf}, "POST")
                mailbox = imap("alice")
                mailbox.select("INBOX")
                _, flags = mailbox.uid("fetch", ids[1], "(FLAGS)")
                check("Marquage non lu sur le bon UID", b"\\Seen" not in b" ".join(item for item in flags if isinstance(item, bytes)))
                mailbox.logout()
                # A second browser cannot retrieve another user's attachment.
                if bob_mail:
                    outsider = browser()
                    status, _, data = request(outsider, base, f"/message/{int(bob_mail[0][0])}/attachment/3?folder=INBOX")
                    check("Pièce jointe interdite sans session", "Pièce jointe ".encode() + SUFFIX.encode() not in data)
                # A hostile HTML mail must be sanitized both in API and full page.
                hostile = EmailMessage()
                hostile["From"] = "alice@lab.test"
                hostile["To"] = "bob@lab.test"
                hostile["Subject"] = "Hostile-" + SUFFIX
                hostile.set_content("Texte sûr")
                hostile.add_alternative('<p>Texte sûr</p><script>alert(1)</script><a href="javascript:alert(2)">mal</a><img src="https://example.net/pixel" onerror="alert(3)">', subtype="html")
                mailbox = imap("bob")
                mailbox.append("INBOX", "", None, hostile.as_bytes())
                mailbox.logout()
                hostile_uid = int(await_mail("bob", "INBOX", hostile["Subject"])[0][0])
                _, _, raw = request(bob, base, f"/api/message/{hostile_uid}?folder=INBOX")
                body = json.loads(raw)["message"]["body"]
                _, _, full = request(bob, base, f"/message/{hostile_uid}?folder=INBOX")
                check("HTML hostile neutralisé", all(x not in body for x in ("<script", "javascript:", "onerror=", "<img")) and all(x not in full for x in (b"alert(1)", b"javascript:alert(2)", b"onerror=", b"https://example.net/pixel")) and "Texte sûr" in body, repr(body[:140]))
                # A missing CSRF token must not delete or mutate any message.
                status, _, _ = request(alice, base, f"/message/{ids[1].decode()}?folder=INBOX", b"", {}, "DELETE")
                check("Suppression sans CSRF refusée", status == 403 and bool(search("alice", "INBOX", f"UID-{SUFFIX}-2")))
                # UID EXPUNGE must leave a different pre-deleted message untouched.
                mailbox = imap("alice")
                mailbox.select("INBOX")
                held = EmailMessage()
                held["From"] = "bob@lab.test"
                held["To"] = "alice@lab.test"
                held["Subject"] = "Held-deleted-" + SUFFIX
                held.set_content("Do not expunge this one")
                mailbox.append("INBOX", "", None, held.as_bytes())
                _, found = mailbox.uid("search", None, "HEADER", "Subject", f'"Held-deleted-{SUFFIX}"')
                held_uid = found[0].split()[-1]
                mailbox.uid("store", held_uid, "+FLAGS", "(\\Deleted)")
                mailbox.logout()
                status, _, body = request(alice, base, f"/message/{ids[1].decode()}?folder=INBOX", b"", {"X-CSRF-Token": csrf}, "DELETE")
                check("Déplacement ciblé vers Trash", status == 200 and not search("alice", "INBOX", f"UID-{SUFFIX}-2") and bool(search("alice", "Trash", f"UID-{SUFFIX}-2")), str(status))
                if status != 200:
                    print("Diagnostic suppression fictive :\n" + "\n".join((temp / "php.log").read_text(errors="replace").splitlines()[-8:]), file=sys.stderr)
                mailbox = imap("alice")
                mailbox.select("INBOX")
                _, held_flags = mailbox.uid("fetch", held_uid, "(FLAGS)")
                check("Autre message marqué Deleted préservé", b"\\Deleted" in b" ".join(item for item in held_flags if isinstance(item, bytes)))
                mailbox.logout()
                # A batch flag operation must use the real UID and requested folder.
                if sent_mail:
                    sent_uid = int(sent_mail[0][0])
                    payload_batch = json.dumps({"action": "markUnread", "uids": [sent_uid], "folder": "Outgoing"}).encode()
                    status, _, raw = request(alice, base, "/api/batch", payload_batch, {"X-CSRF-Token": csrf, "Content-Type": "application/json"})
                    mailbox = imap("alice")
                    mailbox.select("Outgoing")
                    _, flags = mailbox.uid("fetch", str(sent_uid), "(FLAGS)")
                    check("Action groupée respecte Sent et UID", status == 200 and b"\\Seen" not in b" ".join(item for item in flags if isinstance(item, bytes)))
                    mailbox.logout()
                # Session ouverte avant la disparition d'un dossier spécial (cas d'une
                # session antérieure au correctif) : aucune notice c-client ni page en double.
                mailbox = imap("bob")
                mailbox.delete("Trash")
                mailbox.logout()
                pages = [request(bob, base, path)[2] for path in ("/mailbox", "/mailbox/folder/Trash", "/mailbox/folder/Sent", "/api/folders", "/api/messages/Trash", "/compose")]
                time.sleep(.3)
                php_output = (temp / "php.log").read_text(errors="replace")
                check("Aucune notice PHP dans les pages ni les journaux",
                      all(b"Notice" not in page and b"Request Shutdown" not in page for page in pages)
                      and "Request Shutdown" not in php_output and "PHP Notice" not in php_output and "PHP Warning" not in php_output,
                      "; ".join(line for line in php_output.splitlines() if "Notice" in line or "Warning" in line)[:300])
                check("Accueil rendu une seule fois", pages[0].count(b"<html") == 1 and pages[0].count(b"</body>") == 1)
                # The network/TLS diagnostic must accept the explicitly trusted lab CA.
                diagnostic = subprocess.run(["php", "bin/check-mail.php"], cwd=app, env=php_env, capture_output=True, text=True)
                check("Diagnostic TLS IMAP/SMTP validé", diagnostic.returncode == 0)
                untrusted_env = php_env.copy()
                untrusted_env.pop("SSL_CERT_FILE", None)
                untrusted_env.pop("SSL_CERT_DIR", None)
                untrusted_env["MAIL_TLS_CA_FILE"] = ""
                untrusted = subprocess.run(["php", "-d", "openssl.cafile=/etc/ssl/certs/ca-certificates.crt", "bin/check-mail.php"], cwd=app, env=untrusted_env, capture_output=True, text=True)
                check("CA non approuvée rejetée", untrusted.returncode != 0)
                # SMTP success followed by IMAP failure must warn, without inviting a duplicate send.
                config_path = app / ".env"
                original_config = config_path.read_text()
                failure_subject = "Append-fail-" + SUFFIX
                try:
                    config_path.write_text(original_config.replace(f"MAIL_IMAP_PORT={imap_port}", "MAIL_IMAP_PORT=1"))
                    status, _, failure_page = request(alice, base, "/compose", {"csrf_token": csrf, "to": "bob@lab.test", "subject": failure_subject, "body": "<p>Message envoyé</p>"})
                finally:
                    config_path.write_text(original_config)
                delivered_once = await_mail("bob", "INBOX", failure_subject)
                no_sent_copy = not search("alice", "Outgoing", failure_subject)
                warning_seen = b"Message envoy" in failure_page and b"copie" in failure_page
                check("SMTP accepté et copie Sent échouée signalée", status == 200 and len(delivered_once) == 1 and no_sent_copy and warning_seen,
                      f"HTTP={status}, livré={len(delivered_once)}, sans copie={no_sent_copy}, avertissement={warning_seen}")
                status, _, raw = request(alice, base, "/logout", b"", {"X-CSRF-Token": csrf}, "POST")
                _, url, _ = request(alice, base, "/mailbox")
                check("Déconnexion ferme la boîte", url.endswith("/"))
                command("php", "-r", 'require "vendor/autoload.php"; for ($i = 0; $i < 5; $i++) Freddy\Webmail\LoginThrottle::failure("127.0.0.1");', cwd=app)
                wrong = browser()
                _, _, login_page = request(wrong, base, "/")
                _, _, denied = request(wrong, base, "/login", {"username": "alice@lab.test", "password": passwords["alice"], "csrf_token": token(login_page)})
                check("Tentatives de connexion limitées", b"Trop de tentatives" in denied)
        except Exception as exc:
            check("Exécution de la recette", False, type(exc).__name__ + ": " + str(exc)[:160])
            server_logs = subprocess.run(["docker", "logs", "--tail", "20", CONTAINER], capture_output=True, text=True)
            print("Journaux du serveur fictif :\n" + server_logs.stderr[-1800:], file=sys.stderr)
            if (temp / "php.log").exists():
                lines = (temp / "php.log").read_text(errors="replace").splitlines()
                print("Dernières lignes PHP du laboratoire :\n" + "\n".join(lines[-12:]), file=sys.stderr)
        finally:
            if server is not None:
                server.terminate()
                try:
                    server.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    server.kill()
            subprocess.run(["docker", "rm", "-f", CONTAINER], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            subprocess.run(["docker", "network", "rm", NETWORK], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            subprocess.run(["docker", "image", "rm", IMAGE], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    passed = sum(ok for _, ok, _ in RESULTS)
    print(f"Résultat : {passed}/{len(RESULTS)} contrôles réussis.")
    return 0 if RESULTS and passed == len(RESULTS) else 1


if __name__ == "__main__":
    sys.exit(main())
