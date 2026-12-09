/**
 * Comportements communs aux pages connectées, sans gestionnaire intégré au HTML.
 *
 * La politique de sécurité (CSP) interdit les attributs onclick et les scripts
 * intégrés. Les éléments déclarent donc leur action par attribut :
 * - data-action="nom" : action lancée au clic ;
 * - data-change-action="nom" : action lancée au changement (case, fichier) ;
 * - data-keyup-action="nom" : action lancée au relâchement d'une touche.
 * Chaque page enregistre ses actions avec WebMail.on(nom, fonction).
 *
 * Ce fichier gère aussi la déconnexion, le tiroir des dossiers et la liste des
 * dossiers personnels.
 *
 * @see https://developer.mozilla.org/fr/docs/Web/HTTP/CSP Content Security Policy
 * @see https://developer.mozilla.org/fr/docs/Learn/JavaScript/Building_blocks/Events#délégation_dévénement Délégation d'événement
 */
(function () {
    'use strict';

    /** @type {Record<string, function(HTMLElement, Event): void>} */
    const actions = {};

    /**
     * API partagée par les scripts de page.
     */
    const WebMail = {
        /**
         * Jeton CSRF de la page (balise <meta name="csrf-token">).
         *
         * @returns {string}
         */
        csrf() {
            return document.querySelector('meta[name="csrf-token"]')?.content || '';
        },

        /**
         * Enregistre une action déclenchable depuis le HTML.
         *
         * @param {string} name Nom utilisé dans data-action.
         * @param {function(HTMLElement, Event): void} handler Reçoit l'élément et l'événement.
         */
        on(name, handler) {
            actions[name] = handler;
        },

        /**
         * Échappe un texte pour l'insérer dans un gabarit HTML.
         *
         * @param {*} value Valeur quelconque.
         * @returns {string}
         * @see https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html
         */
        escape(value) {
            const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
            return String(value ?? '').replace(/[&<>"']/g, (character) => map[character]);
        },
    };
    window.WebMail = WebMail;

    /**
     * Relie un type d'événement à l'attribut d'action correspondant.
     *
     * Seules les actions enregistrées s'exécutent : un attribut inconnu (ou venu
     * d'un contenu inattendu) n'a aucun effet.
     *
     * @param {string} type Type d'événement DOM.
     * @param {string} attribute Attribut data-* portant le nom de l'action.
     */
    function delegate(type, attribute) {
        document.addEventListener(type, (event) => {
            const element = event.target.closest('[' + attribute + ']');
            const handler = element && actions[element.getAttribute(attribute)];
            if (handler) {
                handler(element, event);
            }
        });
    }
    delegate('click', 'data-action');
    delegate('change', 'data-change-action');
    delegate('keyup', 'data-keyup-action');

    /**
     * Ouvre ou ferme le tiroir des dossiers (écrans de moins de 992 px).
     *
     * @param {boolean} [open] Force l'état ; bascule si absent.
     */
    function toggleDrawer(open) {
        const show = typeof open === 'boolean' ? open : !document.body.classList.contains('drawer-open');
        document.body.classList.toggle('drawer-open', show);
        const button = document.getElementById('menuButton');
        if (button) {
            button.setAttribute('aria-expanded', show ? 'true' : 'false');
        }
        if (show) {
            document.querySelector('#foldersSidebar .drawer-close')?.focus();
        } else if (button && getComputedStyle(button).display !== 'none') {
            button.focus();
        }
    }

    WebMail.on('toggleDrawer', () => toggleDrawer());
    WebMail.on('closeDrawer', () => toggleDrawer(false));
    WebMail.on('reload', () => window.location.reload());
    WebMail.on('historyBack', () => window.history.back());
    WebMail.on('navigate', (element) => {
        // Seuls les chemins locaux sont suivis (pas de « //autre-site »).
        const href = element.dataset.href || '';
        if (href.startsWith('/') && !href.startsWith('//')) {
            window.location.href = href;
        }
    });
    WebMail.on('logout', () => {
        if (!window.confirm('Êtes-vous sûr de vouloir vous déconnecter ?')) {
            return;
        }
        fetch('/logout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': WebMail.csrf() },
        }).then(() => {
            window.location.href = '/';
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && document.body.classList.contains('drawer-open')) {
            toggleDrawer(false);
        }
    });

    // Une ligne focalisable (tabindex="0") portant data-action n'est pas un bouton natif :
    // Entrée et Espace doivent l'activer comme un clic, sinon elle reste inutilisable au clavier.
    // https://www.w3.org/WAI/ARIA/apg/practices/keyboard-interface/
    document.addEventListener('keydown', (event) => {
        const element = event.target;
        if ((event.key === 'Enter' || event.key === ' ') && element.matches('[data-action][tabindex="0"]')) {
            event.preventDefault();
            element.click();
        }
    });

    /**
     * Ajoute au tiroir les dossiers personnels du compte (hors dossiers fixes).
     */
    function loadCustomFolders() {
        const list = document.getElementById('customFolders');
        if (!list) {
            return;
        }
        const fixed = new Set(JSON.parse(list.dataset.fixed || '[]'));
        fetch('/api/folders', { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : []))
            .then((folders) => {
                (Array.isArray(folders) ? folders : []).filter((name) => !fixed.has(name)).forEach((name) => {
                    const item = document.createElement('li');
                    const link = document.createElement('a');
                    link.className = 'folder-item';
                    link.href = '/mailbox/folder/' + encodeURIComponent(name);
                    const icon = document.createElement('span');
                    icon.className = 'folder-icon';
                    const glyph = document.createElement('i');
                    glyph.className = 'fas fa-folder';
                    glyph.setAttribute('aria-hidden', 'true');
                    icon.append(glyph);
                    const label = document.createElement('span');
                    label.className = 'folder-name';
                    label.textContent = name;
                    link.append(icon, label);
                    item.append(link);
                    list.append(item);
                });
                if (list.children.length) {
                    document.getElementById('customFoldersHeading').hidden = false;
                }
            })
            .catch(() => {});
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', loadCustomFolders);
    } else {
        loadCustomFolders();
    }
})();
