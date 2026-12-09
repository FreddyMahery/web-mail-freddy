#!/usr/bin/env python3
"""Isolated Postfix/Dovecot + PHP webmail integration test; fake accounts only.

Le webmail tourne dans l'image PHP du projet (docker/php/Dockerfile, cible dev)
pour disposer des mêmes extensions qu'en développement (imap, pdo_sqlite…)."""
from __future__ import annotations
import email
import email.utils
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
APP_IMAGE = "webmail-freddy-integration-app:" + SUFFIX
NETWORK = "webmail-test-" + SUFFIX
CONTAINER = NETWORK
APP_CONTAINER = NETWORK + "-app"
USER = f"{os.getuid()}:{os.getgid()}"
RESULTS: list[tuple[str, bool, str]] = []


def command(*args: str, cwd: Path | None = None, env=None, input_text: str | None = None) -> str:
    return subprocess.check_output(args, cwd=cwd, env=env, text=True, input=input_text,
                                   stderr=subprocess.STDOUT if input_text is None else subprocess.DEVNULL).strip()


def app_logs() -> str:
    """Sortie du serveur PHP du webmail (journaux d'erreurs compris)."""
    logs = subprocess.run(["docker", "logs", APP_CONTAINER], capture_output=True, text=True)
    return logs.stdout + logs.stderr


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
    command("docker", "build", "-q", "--target", "dev", "-f", "docker/php/Dockerfile", "-t", APP_IMAGE, ".", cwd=ROOT)
    with tempfile.TemporaryDirectory(prefix="webmail-integration-") as directory:
        temp = Path(directory)
        certs = temp / "secrets"
        certs.mkdir(mode=0o700)
        passwords = {name: secrets.token_urlsafe(24) for name in ("alice", "bob")}
        (certs / "passwords").write_text("".join(f"{name}:{password}\n" for name, password in passwords.items()))
        (certs / "passwords").chmod(0o600)
        # Compte virtuel carol@lab.test (passwd-file) : mot de passe aléatoire haché SHA512-CRYPT.
        passwords["carol"] = secrets.token_urlsafe(18)
        auth = temp / "auth"
        auth.mkdir(mode=0o700)
        carol_hash = command("openssl", "passwd", "-6", "-stdin", input_text=passwords["carol"])
        (auth / "users").write_text(f"carol:{{SHA512-CRYPT}}{carol_hash}:5000:5000::/home/carol::\n")
        (auth / "users").chmod(0o600)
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
            # Extensions X.509 explicites : Python 3.13+ vérifie en mode strict (VERIFY_X509_STRICT).
            command("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "2", "-subj", "/CN=Webmail Lab CA",
                    "-addext", "basicConstraints=critical,CA:TRUE", "-addext", "keyUsage=critical,keyCertSign,cRLSign", "-keyout", str(certs / "ca.key"), "-out", str(certs / "ca.crt"))
            command("openssl", "req", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=" + address, "-keyout", str(certs / "server.key"), "-out", str(certs / "server.csr"))
            ext = certs / "san.ext"
            ext.write_text("basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\n"
                           f"extendedKeyUsage=serverAuth\nsubjectAltName=DNS:localhost,DNS:{CONTAINER},IP:127.0.0.1\n"
                           "subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n")
            command("openssl", "x509", "-req", "-in", str(certs / "server.csr"), "-CA", str(certs / "ca.crt"), "-CAkey", str(certs / "ca.key"), "-CAcreateserial", "-out", str(certs / "server.crt"), "-days", "2", "-extfile", str(ext))
            (certs / "server.key").chmod(0o600)
            command("docker", "run", "-d", "--name", CONTAINER, "--network", NETWORK, "-p", f"127.0.0.1:{imap_port}:993", "-p", f"127.0.0.1:{smtp_port}:587", "-v", f"{certs}:/lab-secrets:ro", "-v", f"{auth}:/lab-auth", IMAGE)
            wait_for(address, imap_port)
            wait_for(address, smtp_port)
            time.sleep(2)
            context = ssl.create_default_context(cafile=str(certs / "ca.crt"))

            def imap(user: str, password: str | None = None):
                client = imaplib.IMAP4_SSL(address, imap_port, ssl_context=context, timeout=8)
                client.login(user + "@lab.test", password or passwords[user])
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
            command("docker", "run", "--rm", "-u", USER, "-v", f"{app}:/app", "-w", "/app", APP_IMAGE,
                    "composer", "install", "--no-dev", "--prefer-dist", "--no-interaction", "--no-progress")
            # Le webmail joint le serveur fictif par son nom de conteneur, sur le réseau Docker.
            config = (app / ".env.example").read_text().replace("mail.example.test", CONTAINER)
            config = config.replace("MAIL_TLS_CA_FILE=", "MAIL_TLS_CA_FILE=/lab-secrets/ca.crt")
            config = config.replace("PASSWORD_DRIVER=none", "PASSWORD_DRIVER=dovecot-passwdfile")
            config = config.replace("PASSWORD_PASSWDFILE_PATH=", "PASSWORD_PASSWDFILE_PATH=/lab-auth/users")
            (app / ".env").write_text(config)
            for part in ("sessions", "uploads/temp", "cache/twig", "storage"):
                (app / part).mkdir(parents=True, exist_ok=True)
            sock = socket.socket()
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
            sock.close()
            base = f"http://127.0.0.1:{port}"
            server = command("docker", "run", "-d", "--name", APP_CONTAINER, "--network", NETWORK, "-u", USER,
                             "-p", f"127.0.0.1:{port}:8080", "-v", f"{app}:/app", "-v", f"{certs}:/lab-secrets:ro",
                             "-v", f"{auth}:/lab-auth", "-w", "/app", APP_IMAGE,
                             "php", "-d", "session.save_path=/app/sessions", "-S", "0.0.0.0:8080", "-t", "public", "bin/dev-router.php")
            wait_for("127.0.0.1", port)
            for _ in range(50):
                try:
                    if request(browser(), base, "/")[0] == 200:
                        break
                except OSError:
                    pass
                time.sleep(.2)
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
                print("Diagnostic suppression fictive :\n" + "\n".join(app_logs().splitlines()[-8:]), file=sys.stderr)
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
            php_output = app_logs()
            check("Aucune notice PHP dans les pages ni les journaux",
                  all(b"Notice" not in page and b"Request Shutdown" not in page for page in pages)
                  and "Request Shutdown" not in php_output and "PHP Notice" not in php_output and "PHP Warning" not in php_output,
                  "; ".join(line for line in php_output.splitlines() if "Notice" in line or "Warning" in line)[:300])
            check("Accueil rendu une seule fois", pages[0].count(b"<html") == 1 and pages[0].count(b"</body>") == 1)
            # Paramètres : enregistrement avec CSRF, nom affiché à l'envoi, changement de mot de passe.
            carol, status, url, _ = login("carol")
            check("Connexion d'un compte virtuel (passwd-file)", url.endswith("/mailbox"), str(status))
            status, _, settings = request(carol, base, "/settings")
            status_no_csrf, _, _ = request(carol, base, "/settings", {"section": "profil", "display_name": "Pirate"})
            _, _, saved = request(carol, base, "/settings", {"csrf_token": token(settings), "section": "profil",
                                                              "display_name": "Carol Lab", "signature": "Carol\nLaboratoire"})
            _, _, prefs_page = request(carol, base, "/settings", {"csrf_token": token(settings), "section": "preferences",
                                                                   "theme": "framboise", "per_page": "50", "show_preview": "1"})
            check("Paramètres refusés sans CSRF", status == 200 and status_no_csrf == 403, str(status_no_csrf))
            check("Paramètres enregistrés", 'value="Carol Lab"' in saved.decode() and 'value="framboise" checked' in prefs_page.decode()
                  and b"/theme/framboise.css" in request(carol, base, "/mailbox")[2]
                  and b"#be123c" in request(carol, base, "/theme/framboise.css")[2] and b"Laboratoire" in request(carol, base, "/compose")[2])
            # Apparence : posée par le serveur sur <html data-theme>, refusée si inconnue.
            _, _, dark_page = request(carol, base, "/settings", {"csrf_token": token(settings), "section": "preferences",
                                                                  "theme": "framboise", "appearance": "dark", "per_page": "50",
                                                                  "show_preview": "1"})
            _, _, bad_page = request(carol, base, "/settings", {"csrf_token": token(settings), "section": "preferences",
                                                                 "theme": "framboise", "appearance": "fluo", "per_page": "50"})
            check("Apparence sombre enregistrée et appliquée à toutes les pages",
                  'value="dark" checked' in dark_page.decode() and b'data-theme="dark"' in request(carol, base, "/mailbox")[2]
                  and b'data-theme="dark"' in request(carol, base, "/compose")[2] and "Apparence inconnue".encode() in bad_page)
            _, _, compose = request(carol, base, "/compose")
            settings_subject = "Parametres-" + SUFFIX
            post_form(carol, [("csrf_token", token(compose)), ("to", "bob@lab.test"), ("subject", settings_subject), ("body", "<p>Nom affiché</p>")])
            named = await_mail("bob", "INBOX", settings_subject)
            check("Nom affiché utilisé comme expéditeur", bool(named) and named[0][1]["From"].addresses[0].display_name == "Carol Lab",
                  str(named[0][1]["From"]) if named else "non reçu")
            new_password = "Nv-" + secrets.token_urlsafe(12) + "9"
            _, _, refused = request(carol, base, "/settings", {"csrf_token": token(compose), "section": "securite",
                                                                "current_password": "faux", "new_password": new_password,
                                                                "confirm_password": new_password})
            _, _, changed = request(carol, base, "/settings", {"csrf_token": token(compose), "section": "securite",
                                                                "current_password": passwords["carol"], "new_password": new_password,
                                                                "confirm_password": new_password})
            try:
                imap("carol", passwords["carol"]).logout()
                old_rejected = False
            except imaplib.IMAP4.error:
                old_rejected = True
            try:
                imap("carol", new_password).logout()
                new_accepted = True
            except imaplib.IMAP4.error:
                new_accepted = False
            status, _, still = request(carol, base, "/mailbox")
            check("Mot de passe : ancien faux refusé", "Ancien mot de passe incorrect".encode() in refused)
            check("Mot de passe changé via le pilote passwd-file", "Mot de passe modifié".encode() in changed and old_rejected and new_accepted,
                  f"ancien refusé={old_rejected}, nouveau accepté={new_accepted}")
            check("Session conservée après changement", status == 200 and b"Carol Lab" in still)
            passwords["carol"] = new_password
            # Carnet d'adresses : formulaire, import depuis Envoyés, API de saisie automatique, isolement.
            _, _, contacts_page = request(carol, base, "/contacts")
            contacts_token = token(contacts_page)
            status_no_csrf, _, _ = request(carol, base, "/contacts", {"name": "Pirate", "email": "pirate@lab.test"})
            _, _, added_page = request(carol, base, "/contacts", {"csrf_token": contacts_token, "name": "O'Brien & Co",
                                                                  "email": "obrien@lab.test", "notes": "Note <b>brute</b>"})
            _, _, duplicate_page = request(carol, base, "/contacts", {"csrf_token": contacts_token, "email": "OBRIEN@lab.test"})
            check("Contacts : ajout avec CSRF, refus sans jeton, texte échappé",
                  status_no_csrf == 403 and "Contact ajouté".encode() in added_page
                  and b"O&#039;Brien &amp; Co" in added_page and b"Note &lt;b&gt;brute&lt;/b&gt;" in added_page)
            check("Contacts : adresse en double refusée", "Ce contact existe déjà".encode() in duplicate_page)
            _, _, imported_page = request(carol, base, "/contacts/import", {"csrf_token": contacts_token})
            check("Contacts : import des destinataires des messages envoyés",
                  "importé".encode() in imported_page and b"bob@lab.test" in imported_page)
            ajax = {"X-CSRF-Token": contacts_token, "Accept": "application/json"}
            status, _, suggestions = request(carol, base, "/api/contacts?q=ob", headers={"Accept": "application/json"})
            api_status, _, _ = request(carol, base, "/api/contacts", {"name": "Dan", "email": "dan@lab.test"}, ajax)
            api_again, _, _ = request(carol, base, "/api/contacts", {"name": "Dan", "email": "dan@lab.test"}, ajax)
            api_invalid, _, _ = request(carol, base, "/api/contacts", {"name": "<script>", "email": "x@lab.test"}, ajax)
            api_no_csrf, _, _ = request(carol, base, "/api/contacts", {"email": "eve@lab.test"}, {"Accept": "application/json"})
            check("Contacts : suggestions JSON et ajout depuis la lecture (201, 409, 422, 403 sans jeton)",
                  status == 200 and [c["email"] for c in json.loads(suggestions)["contacts"]] == ["obrien@lab.test"]
                  and (api_status, api_again, api_invalid, api_no_csrf) == (201, 409, 422, 403),
                  f"{status} {api_status} {api_again} {api_invalid} {api_no_csrf}")
            _, _, other = request(alice, base, "/api/contacts?q=ob", headers={"Accept": "application/json"})
            contact_id = re.search(rb'action="/contacts/(\d+)/delete"', added_page).group(1).decode()
            alice_contacts_token = token(request(alice, base, "/contacts")[2])
            request(alice, base, f"/contacts/{contact_id}/delete", {"csrf_token": alice_contacts_token})
            _, _, after_attack = request(carol, base, "/contacts")
            _, _, deleted_page = request(carol, base, f"/contacts/{contact_id}/delete", {"csrf_token": contacts_token})
            check("Contacts : carnets isolés entre comptes, suppression par le propriétaire",
                  json.loads(other)["contacts"] == [] and b"obrien@lab.test" in after_attack
                  and "Contact supprimé".encode() in deleted_page and b"obrien@lab.test" not in deleted_page)
            # Conversations : réponse reliée par References, sujet hostile, retour de redirection contrôlé.
            thread_subject = "Fil-" + SUFFIX + " </script><b>x"
            store = imap("carol")
            for number, extra in ((1, ""), (2, f"In-Reply-To: <fil1-{SUFFIX}@lab.test>\r\nReferences: <fil1-{SUFFIX}@lab.test>\r\n")):
                raw = (f"From: Alice <alice@lab.test>\r\nTo: carol@lab.test\r\nSubject: {'Re: ' if number == 2 else ''}{thread_subject}\r\n"
                       f"Message-ID: <fil{number}-{SUFFIX}@lab.test>\r\n{extra}Date: {email.utils.formatdate()}\r\n\r\nMessage {number}\r\n")
                store.append("INBOX", None, None, raw.encode())
            store.logout()
            toggle_token = token(request(carol, base, "/mailbox")[2])
            _, landed, grouped = request(carol, base, "/settings/conversations", {"csrf_token": toggle_token, "return": "//evil.test/x"})
            data = re.search(rb'id="threadData">(.*?)</script>', grouped, re.S)
            threads = json.loads(data.group(1)) if data else {}
            members = [m for t in threads.values() for m in t if thread_subject in m["subject"]]
            check("Conversations : réponse regroupée avec son message, compteur et données échappées",
                  landed.endswith("/mailbox") and b'aria-pressed="true"' in grouped and len(members) == 2
                  and b"</script><b>x" not in grouped, f"{landed} {len(members)}")
            request(carol, base, "/settings/conversations", {"csrf_token": toggle_token, "return": "/mailbox"})
            _, _, flat = request(carol, base, "/mailbox")
            # CSP stricte : aucune source externe ni 'unsafe-inline', ressources locales servies.
            csp_page = urllib.request.urlopen(base + "/", timeout=30)
            csp_value = csp_page.headers.get("Content-Security-Policy", "")
            assets_ok = all(request(carol, base, path)[0] == 200 for path in (
                "/assets/bootstrap-5.3.9/css/bootstrap.min.css", "/assets/fontawesome-6.7.2/webfonts/fa-solid-900.woff2",
                "/assets/quill-2.0.3/quill.js", "/js/app.js", "/js/compose.js"))
            check("CSP stricte, en-têtes de sécurité et ressources locales",
                  "script-src 'self';" in csp_value and "unsafe" not in csp_value and "http" not in csp_value
                  and csp_page.headers.get("Referrer-Policy") == "no-referrer"
                  and "camera=()" in csp_page.headers.get("Permissions-Policy", "") and assets_ok, csp_value[:120])
            check("Conversations : retour à la liste message par message", b'id="threadData"' not in flat and b'aria-pressed="false"' in flat)
            # The network/TLS diagnostic must accept the explicitly trusted lab CA.
            diagnostic = subprocess.run(["docker", "exec", APP_CONTAINER, "php", "bin/check-mail.php"], capture_output=True, text=True)
            check("Diagnostic TLS IMAP/SMTP validé", diagnostic.returncode == 0, diagnostic.stderr[-200:])
            untrusted = subprocess.run(["docker", "exec", "-e", "MAIL_TLS_CA_FILE=", APP_CONTAINER, "php", "bin/check-mail.php"], capture_output=True, text=True)
            check("CA non approuvée rejetée", untrusted.returncode != 0)
            # SMTP success followed by IMAP failure must warn, without inviting a duplicate send.
            config_path = app / ".env"
            original_config = config_path.read_text()
            failure_subject = "Append-fail-" + SUFFIX
            try:
                config_path.write_text(original_config.replace("MAIL_IMAP_PORT=993", "MAIL_IMAP_PORT=1"))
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
            # Cinq échecs réels (l'adresse vue par PHP est celle de la passerelle Docker).
            for _ in range(5):
                attempt = browser()
                _, _, login_page = request(attempt, base, "/")
                request(attempt, base, "/login", {"username": "bob@lab.test", "password": "mauvais-" + SUFFIX, "csrf_token": token(login_page)})
            wrong = browser()
            _, _, login_page = request(wrong, base, "/")
            _, _, denied = request(wrong, base, "/login", {"username": "alice@lab.test", "password": passwords["alice"], "csrf_token": token(login_page)})
            check("Tentatives de connexion limitées", b"Trop de tentatives" in denied)
        except Exception as exc:
            check("Exécution de la recette", False, type(exc).__name__ + ": " + str(exc)[:160])
            server_logs = subprocess.run(["docker", "logs", "--tail", "20", CONTAINER], capture_output=True, text=True)
            print("Journaux du serveur fictif :\n" + server_logs.stderr[-1800:], file=sys.stderr)
            if server is not None:
                print("Dernières lignes PHP du laboratoire :\n" + "\n".join(app_logs().splitlines()[-12:]), file=sys.stderr)
        finally:
            subprocess.run(["docker", "rm", "-f", APP_CONTAINER], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            subprocess.run(["docker", "rm", "-f", CONTAINER], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            subprocess.run(["docker", "network", "rm", NETWORK], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            subprocess.run(["docker", "image", "rm", IMAGE, APP_IMAGE], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    passed = sum(ok for _, ok, _ in RESULTS)
    print(f"Résultat : {passed}/{len(RESULTS)} contrôles réussis.")
    return 0 if RESULTS and passed == len(RESULTS) else 1


if __name__ == "__main__":
    sys.exit(main())
