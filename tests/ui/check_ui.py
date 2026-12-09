#!/usr/bin/env python3
"""Contrôle visuel automatique du webmail dans Chrome sans interface.

Pour chaque page (connexion, boîte de réception, lecture, composition, les
trois onglets des Paramètres, message en pleine page et page d’erreur)
et chaque largeur (360, 768, 1280 px) :
  - aucun débordement horizontal (scrollWidth <= innerWidth) ;
  - tout texte visible a un contraste WCAG AA (4,5:1, ou 3:1 pour les grands
    textes), et sur les Paramètres avec chacun des 6 thèmes.
Les captures sont enregistrées si --screenshots DIR est donné.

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

    def overflow(name, width):
        m = json.loads(browser.js("JSON.stringify({sw: document.documentElement.scrollWidth, iw: window.innerWidth})"))
        record(f"{name} {width}px sans débordement", m["sw"] <= m["iw"], f"({m['sw']}/{m['iw']})")
        if args.screenshots:
            browser.screenshot(os.path.join(args.screenshots, f"{name}-{width}.png"))
        failures = json.loads(browser.js(CONTRAST_JS))
        record(f"{name} {width}px contraste AA", not failures, "; ".join(failures))

    def submit_login():
        browser.js("(() => { const f = document.querySelector('form[action=\"/login\"]');"
                   f" f.username.value = {json.dumps(user)}; f.password.value = {json.dumps(password)}; f.submit(); }})()")
        browser.wait_load(1.5)

    def set_theme(theme):
        browser.goto(args.base + "/settings?section=preferences")
        browser.js(f"(() => {{ const r = document.querySelector('input[name=theme][value={theme}]'); r.checked = true; r.form.submit(); }})()")
        browser.wait_load()

    try:
        for width in WIDTHS:
            browser.size(width)
            browser.goto(args.base + "/")
            overflow("connexion", width)
        submit_login()
        browser.goto(args.base + "/mailbox")
        logged = browser.js("location.pathname") == "/mailbox"
        record("connexion du compte de démonstration", logged)
        if not logged:
            print("Connexion impossible : vérifier DEMO_USER / DEMO_PASSWORD (la démo se réinitialise avec"
                  " docker compose -f compose.demo.yaml restart mail).")
            return 1
        pages = {"boite": "/mailbox", "composition": "/compose"}
        for width in WIDTHS:
            browser.size(width)
            for name, path in pages.items():
                browser.goto(args.base + path, settle=1.2)
                overflow(name, width)
            browser.goto(args.base + "/mailbox", settle=1.2)
            browser.js("(() => { const e = document.querySelector('.email-item'); if (e) e.click(); })()")
            time.sleep(2)
            overflow("lecture", width)
            # Tiroir des dossiers : visible après le bouton menu sous 992 px
            if width < 992:
                browser.js("document.getElementById('menuButton').click()")
                time.sleep(0.4)
                visible = browser.js("getComputedStyle(document.getElementById('foldersSidebar')).visibility")
                record(f"tiroir des dossiers {width}px", visible == "visible")
                browser.js("toggleDrawer(false)")
            for section in SETTINGS:
                browser.goto(args.base + f"/settings?section={section}")
                overflow(f"parametres-{section}", width)
            uid = browser.js("(document.querySelector('.email-item[data-uid]') || {dataset: {}}).dataset.uid || ''")
            browser.goto(args.base + "/mailbox", settle=0.5)
            uid = uid or browser.js("(document.querySelector('.email-item[data-uid]') || {dataset: {}}).dataset.uid || ''")
            if uid:
                browser.goto(args.base + f"/message/{uid}?folder=INBOX")
                overflow("message-pleine-page", width)
            else:
                record(f"message-pleine-page {width}px", False, "(aucun message dans la boîte)")
            browser.goto(args.base + "/page-inexistante")
            overflow("page-erreur", width)

        browser.size(1280)
        for theme in THEMES:
            set_theme(theme)
            for width in (360, 1280):
                browser.size(width)
                for section in SETTINGS:
                    browser.goto(args.base + f"/settings?section={section}")
                    failures = json.loads(browser.js(CONTRAST_JS))
                    record(f"contraste AA {theme} {section} {width}px", not failures, "; ".join(failures))
            browser.size(1280)
        set_theme("indigo")
    finally:
        browser.close()

    passed = sum(results)
    print(f"Résultat : {passed}/{len(results)}")
    return 0 if passed == len(results) else 1


if __name__ == "__main__":
    sys.exit(main())
