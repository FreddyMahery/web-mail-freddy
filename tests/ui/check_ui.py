#!/usr/bin/env python3
"""Contrôle visuel automatique du webmail dans Chrome sans interface.

Pour chaque page (connexion, boîte de réception, lecture, composition,
contacts, les trois onglets des Paramètres, message en pleine page et page
d’erreur),
chaque largeur (360, 768, 1280 px) et chaque apparence (claire, sombre) :
  - aucun débordement horizontal (scrollWidth <= innerWidth) ;
  - tout texte visible a un contraste WCAG AA (4,5:1, ou 3:1 pour les grands
    textes).
Puis, pour chacun des 6 thèmes dans les deux apparences, le contraste de la
boîte de réception, de la lecture et des Paramètres à 360 et 1280 px, et
l’apparence « automatique » avec un système réglé en sombre, la saisie
automatique des destinataires au clavier (motif combobox WAI-ARIA) et le fil
d’une conversation dans le volet de lecture.
Les captures sont enregistrées si --screenshots DIR est donné.

Contraste : https://www.w3.org/TR/WCAG22/#contrast-minimum
Protocole Chrome DevTools : https://chromedevtools.github.io/devtools-protocol/

Prévu pour la démo : docker compose -f compose.demo.yaml up --build
    python3 tests/ui/check_ui.py [--base http://127.0.0.1:8001] [--screenshots DIR]
Dépendances : Google Chrome ou Chromium, et le module Python websocket-client.
Le compte et le mot de passe de démonstration se changent par DEMO_USER / DEMO_PASSWORD.
"""
import argparse
import base64
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.request

import websocket

WIDTHS = (360, 768, 1280)
THEMES = ("indigo", "bleu", "sarcelle", "vert", "framboise", "ardoise")
SETTINGS = ("profil", "preferences", "securite")
APPEARANCES = ("light", "dark")

CONTRAST_JS = r"""
(() => {
  const parse = (c) => { const m = c.match(/rgba?\(([^)]+)\)/); if (!m) return [0,0,0,0];
    const p = m[1].split(/[ ,\/]+/).filter(Boolean).map(Number); return [p[0],p[1],p[2],p.length>3?p[3]:1]; };
  const over = (top, bottom) => { const a = top[3]; return [0,1,2].map(i => top[i]*a + bottom[i]*(1-a)).concat([1]); };
  const lum = (c) => { const f = (v) => { v/=255; return v<=0.03928 ? v/12.92 : Math.pow((v+0.055)/1.055, 2.4); };
    return 0.2126*f(c[0]) + 0.7152*f(c[1]) + 0.0722*f(c[2]); };
  const background = (el) => { const layers = []; for (let n = el; n; n = n.parentElement) {
      const b = parse(getComputedStyle(n).backgroundColor); if (b[3] > 0) { layers.push(b); if (b[3] >= 1) break; } }
    let c = [255,255,255,1]; for (let i = layers.length - 1; i >= 0; i--) c = over(layers[i], c); return c; };
  const failures = [];
  for (const el of document.querySelectorAll('body *')) {
    if (!['SCRIPT','STYLE','OPTION'].includes(el.tagName) &&
        [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())) {
      const s = getComputedStyle(el); const r = el.getBoundingClientRect();
      if (s.visibility === 'hidden' || s.display === 'none' || r.width === 0 || r.height === 0 || +s.opacity === 0) continue;
      if (el.closest('[aria-hidden="true"], .drawer-backdrop') || el.closest('.folders-sidebar') && getComputedStyle(el.closest('.folders-sidebar')).visibility === 'hidden') continue;
      const bg = background(el); const fg = over(parse(s.color), bg);
      const L1 = lum(fg), L2 = lum(bg); const ratio = (Math.max(L1,L2)+0.05)/(Math.min(L1,L2)+0.05);
      const size = parseFloat(s.fontSize), bold = +s.fontWeight >= 700;
      const need = (size >= 24 || (bold && size >= 18.66)) ? 3 : 4.5;
      if (ratio < need) failures.push(`${el.tagName.toLowerCase()}.${[...el.classList].join('.')} « ${el.textContent.trim().slice(0,40)} » ${ratio.toFixed(2)}:1`);
    }
  }
  return JSON.stringify(failures.slice(0, 10));
})()
"""


class Browser:
    def __init__(self, port=9351):
        self.profile = tempfile.mkdtemp()
        binary = os.environ.get("CHROME") or shutil.which("google-chrome") or shutil.which("chromium") or "/opt/pw-browsers/chromium"
        self.proc = subprocess.Popen(
            [binary, "--headless=new", "--no-sandbox", "--hide-scrollbars", f"--remote-debugging-port={port}",
             f"--user-data-dir={self.profile}", "about:blank"],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(100):
            try:
                pages = json.load(urllib.request.urlopen(f"http://127.0.0.1:{port}/json"))
                page = next(p for p in pages if p["type"] == "page")
                break
            except Exception:
                time.sleep(0.1)
        self.ws = websocket.create_connection(page["webSocketDebuggerUrl"], timeout=60)
        self.n = 0
        self.cdp("Page.enable")
        self.cdp("Runtime.enable")

    def cdp(self, method, **params):
        self.n += 1
        self.ws.send(json.dumps({"id": self.n, "method": method, "params": params}))
        while True:
            reply = json.loads(self.ws.recv())
            if reply.get("id") == self.n:
                return reply.get("result", {})

    def js(self, expression):
        result = self.cdp("Runtime.evaluate", expression=expression, awaitPromise=True, returnByValue=True)
        return result.get("result", {}).get("value")

    def wait_load(self, settle=0.8):
        time.sleep(0.2)
        for _ in range(150):
            if self.js("document.readyState") == "complete":
                break
            time.sleep(0.1)
        time.sleep(settle)

    def goto(self, url, settle=0.8):
        self.cdp("Page.navigate", url=url)
        self.wait_load(settle)

    def size(self, width):
        mobile = width < 768
        self.cdp("Emulation.setDeviceMetricsOverride", width=width, height=800 if not mobile else 740,
                 deviceScaleFactor=1, mobile=mobile)
        self.cdp("Emulation.setTouchEmulationEnabled", enabled=mobile)

    def color_scheme(self, scheme):
        """Simule le réglage clair ou sombre du système (prefers-color-scheme)."""
        self.cdp("Emulation.setEmulatedMedia", features=[{"name": "prefers-color-scheme", "value": scheme}])

    def screenshot(self, path):
        data = self.cdp("Page.captureScreenshot", format="png")["data"]
        with open(path, "wb") as handle:
            handle.write(base64.b64decode(data))

    def close(self):
        self.proc.terminate()
        self.proc.wait()
        shutil.rmtree(self.profile, ignore_errors=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--base", default=os.environ.get("BASE", "http://127.0.0.1:8001"))
    parser.add_argument("--screenshots")
    args = parser.parse_args()
    user = os.environ.get("DEMO_USER", "alice@demo.test")
    password = os.environ.get("DEMO_PASSWORD", "demo")
    if args.screenshots:
        os.makedirs(args.screenshots, exist_ok=True)

    results = []
    browser = Browser()

    def record(name, ok, detail=""):
        results.append(ok)
        print(("PASS" if ok else "FAIL"), name, detail, flush=True)

    def contrast(name):
        failures = json.loads(browser.js(CONTRAST_JS))
        record(f"{name} contraste AA", not failures, "; ".join(failures))

    def overflow(name, width):
        m = json.loads(browser.js("JSON.stringify({sw: document.documentElement.scrollWidth, iw: window.innerWidth})"))
        record(f"{name} {width}px sans débordement", m["sw"] <= m["iw"], f"({m['sw']}/{m['iw']})")
        if args.screenshots:
            browser.screenshot(os.path.join(args.screenshots, f"{name}-{width}.png"))
        contrast(f"{name} {width}px")

    def submit_login():
        browser.js("(() => { const f = document.querySelector('form[action=\"/login\"]');"
                   f" f.username.value = {json.dumps(user)}; f.password.value = {json.dumps(password)}; f.submit(); }})()")
        browser.wait_load(1.5)

    def set_preferences(theme, appearance):
        """Enregistre la couleur et l'apparence par le formulaire, comme un utilisateur."""
        browser.goto(args.base + "/settings?section=preferences")
        browser.js("(() => { const f = document.querySelector('input[name=theme]').form;"
                   f" f.querySelector('input[name=theme][value={theme}]').checked = true;"
                   f" f.querySelector('input[name=appearance][value={appearance}]').checked = true; f.submit(); }})()")
        browser.wait_load()
        shown = browser.js("document.documentElement.dataset.theme")
        record(f"apparence {appearance} et couleur {theme} enregistrées", shown == appearance, f"(data-theme={shown})")

    def open_first_message():
        browser.goto(args.base + "/mailbox", settle=1.2)
        browser.js("(() => { const e = document.querySelector('.email-item'); if (e) e.click(); })()")
        time.sleep(2)

    try:
        for width in WIDTHS:
            browser.size(width)
            browser.goto(args.base + "/")
            overflow("connexion", width)
        # La démo définit MAIL_DEFAULT_DOMAIN : la validation du navigateur doit accepter « alice ».
        short_ok = browser.js("(() => { const f = document.querySelector('form[action=\"/login\"]');"
                              " f.username.value = 'alice'; f.password.value = 'x'; const ok = f.checkValidity();"
                              " f.reset(); return ok; })()")
        record("identifiant court accepté par le formulaire de connexion", short_ok is True)
        submit_login()
        browser.goto(args.base + "/mailbox")
        logged = browser.js("location.pathname") == "/mailbox"
        record("connexion du compte de démonstration", logged)
        if not logged:
            print("Connexion impossible : vérifier DEMO_USER / DEMO_PASSWORD (la démo se réinitialise avec"
                  " docker compose -f compose.demo.yaml restart mail).")
            return 1
        # Clavier : une ligne de message se focalise et s'ouvre avec Entrée, comme au clic.
        browser.size(1280)
        browser.goto(args.base + "/mailbox", settle=1.2)
        focused = browser.js("(() => { const e = document.querySelector('.email-item'); if (!e) return false;"
                             " e.focus(); return document.activeElement === e; })()")
        for kind in ("rawKeyDown", "char", "keyUp"):
            browser.cdp("Input.dispatchKeyEvent", type=kind, key="Enter", code="Enter",
                        windowsVirtualKeyCode=13, **({"text": "\r"} if kind == "char" else {}))
        time.sleep(2)
        opened = bool(browser.js("document.querySelector('.message-subject')?.textContent"))
        record("ligne de message focalisable et ouverte avec Entrée", focused is True and opened)
        # Rédaction : focus initial sur « À », et Tab ne reste pas piégé dans l'éditeur Quill.
        browser.goto(args.base + "/compose", settle=1.2)
        start = browser.js("document.activeElement && document.activeElement.id")
        browser.js("document.querySelector('.ql-editor') && document.querySelector('.ql-editor').focus()")
        for kind in ("rawKeyDown", "keyUp"):
            browser.cdp("Input.dispatchKeyEvent", type=kind, key="Tab", code="Tab", windowsVirtualKeyCode=9)
        time.sleep(0.2)
        left = browser.js("!document.activeElement.classList.contains('ql-editor')")
        typed = browser.js("document.querySelector('.ql-editor').textContent")
        record("rédaction : focus initial sur À, Tab quitte l'éditeur",
               start == "toField" and left is True and "\t" not in (typed or ""), f"(début={start}, sorti={left})")
        pages = {"boite": "/mailbox", "composition": "/compose", "contacts": "/contacts"}
        for appearance in APPEARANCES:
            set_preferences("indigo", appearance)
            suffix = "" if appearance == "light" else "-sombre"
            for width in WIDTHS:
                browser.size(width)
                for name, path in pages.items():
                    browser.goto(args.base + path, settle=1.2)
                    overflow(name + suffix, width)
                open_first_message()
                overflow("lecture" + suffix, width)
                # Tiroir des dossiers : visible après le bouton menu sous 992 px
                if width < 992:
                    browser.js("document.getElementById('menuButton').click()")
                    time.sleep(0.4)
                    visible = browser.js("getComputedStyle(document.getElementById('foldersSidebar')).visibility")
                    record(f"tiroir des dossiers{suffix} {width}px", visible == "visible")
                    browser.js("toggleDrawer(false)")
                for section in SETTINGS:
                    browser.goto(args.base + f"/settings?section={section}")
                    overflow(f"parametres-{section}{suffix}", width)
                browser.goto(args.base + "/mailbox", settle=0.5)
                uid = browser.js("(document.querySelector('.email-item[data-uid]') || {dataset: {}}).dataset.uid || ''")
                if uid:
                    browser.goto(args.base + f"/message/{uid}?folder=INBOX")
                    overflow("message-pleine-page" + suffix, width)
                else:
                    record(f"message-pleine-page{suffix} {width}px", False, "(aucun message dans la boîte)")
                browser.goto(args.base + "/page-inexistante")
                overflow("page-erreur" + suffix, width)
            browser.size(1280)

        for appearance in APPEARANCES:
            for theme in THEMES:
                set_preferences(theme, appearance)
                for width in (360, 1280):
                    browser.size(width)
                    browser.goto(args.base + "/mailbox", settle=1.2)
                    contrast(f"{theme} {appearance} boite {width}px")
                    open_first_message()
                    contrast(f"{theme} {appearance} lecture {width}px")
                    for section in SETTINGS:
                        browser.goto(args.base + f"/settings?section={section}")
                        contrast(f"{theme} {appearance} {section} {width}px")
                browser.size(1280)

        # Conversations : bascule depuis la liste, fil dépliable dans le volet de lecture.
        # Le dossier Envoyés d'alice contient deux fils de la démo (Budget, Réunion).
        browser.goto(args.base + "/mailbox/folder/Sent", settle=1.2)
        browser.js("document.querySelector('.conversations-toggle').submit()")
        browser.wait_load(1.5)
        browser.js("document.querySelector('.email-item[data-thread-uids]')?.click()")
        time.sleep(1.5)
        browser.js("(() => { const d = document.querySelector('details.conversation'); if (d) d.open = true; })()")
        state = json.loads(browser.js(
            "JSON.stringify({rows: document.querySelectorAll('.email-item[data-thread-uids]').length,"
            " entries: document.querySelectorAll('.conversation-entry').length,"
            " current: document.querySelectorAll('.conversation-entry[aria-current=true]').length})"))
        record("conversations : fil regroupé et dépliable à la lecture",
               state["rows"] > 0 and state["entries"] >= 2 and state["current"] == 1, str(state))
        failures = json.loads(browser.js(CONTRAST_JS))
        record("conversations : contraste AA", not failures, "; ".join(failures))
        browser.js("document.querySelector('.conversations-toggle').submit()")
        browser.wait_load(1.5)

        # Saisie automatique : « bo » propose un contact de la démo, ↓ puis Entrée l'insère.
        browser.goto(args.base + "/compose", settle=1.2)
        browser.js("(() => { const f = document.getElementById('toField'); f.focus(); f.value = 'bo';"
                   " f.dispatchEvent(new Event('input', {bubbles: true})); })()")
        time.sleep(0.8)
        state = json.loads(browser.js(
            "JSON.stringify({expanded: document.getElementById('toField').getAttribute('aria-expanded'),"
            " options: document.querySelectorAll('#contactSuggestions0 [role=option]').length})"))
        record("saisie automatique : suggestions du carnet", state["expanded"] == "true" and state["options"] > 0, str(state))
        failures = json.loads(browser.js(CONTRAST_JS))
        record("saisie automatique : contraste AA de la liste", not failures, "; ".join(failures))
        for key in ("ArrowDown", "Enter"):
            browser.cdp("Input.dispatchKeyEvent", type="keyDown", key=key, code=key,
                        windowsVirtualKeyCode=40 if key == "ArrowDown" else 13)
            browser.cdp("Input.dispatchKeyEvent", type="keyUp", key=key, code=key,
                        windowsVirtualKeyCode=40 if key == "ArrowDown" else 13)
        value = browser.js("document.getElementById('toField').value")
        record("saisie automatique : choix au clavier", "@" in (value or "") and not value.startswith("bo,"), f"({value})")

        # « Automatique » : le système simulé en sombre doit donner des surfaces sombres.
        set_preferences("indigo", "auto")
        browser.color_scheme("dark")
        browser.goto(args.base + "/mailbox", settle=1.2)
        surface = browser.js("getComputedStyle(document.body).backgroundColor")
        record("apparence automatique suit le système sombre", surface == "rgb(30, 41, 59)", f"({surface})")
        contrast("automatique sombre boite 1280px")
        browser.color_scheme("light")
        browser.goto(args.base + "/mailbox", settle=1.2)
        surface = browser.js("getComputedStyle(document.body).backgroundColor")
        record("apparence automatique suit le système clair", surface == "rgb(255, 255, 255)", f"({surface})")
        set_preferences("indigo", "light")
    finally:
        browser.close()

    passed = sum(results)
    print(f"Résultat : {passed}/{len(results)}")
    return 0 if passed == len(results) else 1


if __name__ == "__main__":
    sys.exit(main())
