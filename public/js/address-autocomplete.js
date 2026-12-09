/**
 * Saisie automatique des destinataires depuis le carnet d'adresses.
 *
 * Chaque champ marqué data-contacts (À, Cc, Cci) devient une « combobox »
 * avec une liste de suggestions, selon le motif WAI-ARIA :
 * - ↓ / ↑ parcourent les suggestions, Entrée ou Tab choisit, Échap ferme ;
 * - la suggestion active est annoncée par aria-activedescendant ;
 * - les suggestions complètent le dernier destinataire (après la dernière virgule).
 *
 * Les textes reçus sont insérés avec textContent, jamais innerHTML (XSS).
 *
 * @see https://www.w3.org/WAI/ARIA/apg/patterns/combobox/examples/combobox-autocomplete-list/
 * @see https://developer.mozilla.org/fr/docs/Web/API/Fetch_API
 */
(function () {
    'use strict';

    /** Délai avant d'interroger le serveur, pour ne pas envoyer une requête par touche. */
    const DEBOUNCE_MS = 150;

    /** Nombre minimal de caractères avant de chercher (aligné sur AddressBook::suggest()). */
    const MIN_CHARS = 2;

    /**
     * Dernier destinataire en cours de saisie.
     *
     * @param {string} value Valeur complète du champ (adresses séparées par des virgules).
     * @returns {string} Texte après la dernière virgule, sans espaces autour.
     */
    function currentToken(value) {
        return value.slice(value.lastIndexOf(',') + 1).trim();
    }

    /**
     * Remplace le dernier destinataire par l'adresse choisie et prépare le suivant.
     *
     * @param {string} value Valeur complète du champ.
     * @param {string} email Adresse choisie.
     * @returns {string} Nouvelle valeur, terminée par « , ».
     */
    function replaceToken(value, email) {
        const head = value.slice(0, value.lastIndexOf(',') + 1);
        return (head ? head.trimEnd() + ' ' : '') + email + ', ';
    }

    /**
     * Interroge l'API du carnet.
     *
     * @param {string} query Début du nom ou de l'adresse.
     * @returns {Promise<Array<{name: string, email: string}>>}
     */
    async function fetchSuggestions(query) {
        const response = await fetch('/api/contacts?q=' + encodeURIComponent(query), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!response.ok) {
            return [];
        }
        const data = await response.json();
        return Array.isArray(data.contacts) ? data.contacts : [];
    }

    /**
     * Transforme un champ texte en combobox reliée au carnet.
     *
     * @param {HTMLInputElement} input Champ de destinataires.
     * @param {number} index Rang du champ, pour des identifiants uniques.
     */
    function attach(input, index) {
        const list = document.createElement('ul');
        list.id = 'contactSuggestions' + index;
        list.className = 'contact-suggestions';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'Contacts suggérés');
        list.hidden = true;
        input.insertAdjacentElement('afterend', list);

        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('autocomplete', 'off');

        let suggestions = [];
        let active = -1;
        let timer = 0;
        let lastQuery = '';

        /** Ferme la liste et oublie la suggestion active. */
        function close() {
            list.hidden = true;
            list.replaceChildren();
            suggestions = [];
            active = -1;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }

        /**
         * Met en évidence une suggestion et l'annonce aux lecteurs d'écran.
         *
         * @param {number} position Rang de la suggestion, ou -1 pour aucune.
         */
        function highlight(position) {
            active = position;
            [...list.children].forEach((item, i) => item.setAttribute('aria-selected', String(i === active)));
            if (active >= 0) {
                input.setAttribute('aria-activedescendant', list.children[active].id);
                list.children[active].scrollIntoView({ block: 'nearest' });
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }

        /**
         * Insère la suggestion choisie dans le champ.
         *
         * @param {number} position Rang de la suggestion.
         */
        function choose(position) {
            const contact = suggestions[position];
            if (!contact) {
                return;
            }
            input.value = replaceToken(input.value, contact.email);
            close();
            input.focus();
        }

        /**
         * Affiche les suggestions reçues.
         *
         * @param {Array<{name: string, email: string}>} contacts
         */
        function render(contacts) {
            suggestions = contacts;
            list.replaceChildren(...contacts.map((contact, i) => {
                const item = document.createElement('li');
                item.id = list.id + '-' + i;
                item.className = 'contact-suggestion';
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', 'false');
                const name = document.createElement('span');
                name.className = 'contact-suggestion-name';
                name.textContent = contact.name || contact.email;
                item.append(name);
                if (contact.name) {
                    const email = document.createElement('span');
                    email.className = 'contact-suggestion-email';
                    email.textContent = contact.email;
                    item.append(email);
                }
                // mousedown plutôt que click : le choix a lieu avant la perte du focus.
                item.addEventListener('mousedown', (event) => {
                    event.preventDefault();
                    choose(i);
                });
                return item;
            }));
            list.hidden = contacts.length === 0;
            input.setAttribute('aria-expanded', String(contacts.length > 0));
            highlight(-1);
        }

        input.addEventListener('input', () => {
            const query = currentToken(input.value);
            window.clearTimeout(timer);
            if (query.length < MIN_CHARS) {
                lastQuery = '';
                close();
                return;
            }
            timer = window.setTimeout(async () => {
                lastQuery = query;
                const contacts = await fetchSuggestions(query).catch(() => []);
                // Ignorer une réponse arrivée après une saisie plus récente.
                if (query === lastQuery && query === currentToken(input.value)) {
                    render(contacts);
                }
            }, DEBOUNCE_MS);
        });

        input.addEventListener('keydown', (event) => {
            if (list.hidden) {
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                highlight((active + step + suggestions.length) % suggestions.length);
            } else if ((event.key === 'Enter' || event.key === 'Tab') && active >= 0) {
                event.preventDefault();
                choose(active);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                close();
            }
        });

        input.addEventListener('blur', close);
    }

    document.querySelectorAll('input[data-contacts]').forEach(attach);
})();
