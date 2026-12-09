/**
 * Fil de conversation dans le volet de lecture (mode « Afficher en conversations »).
 *
 * Le serveur regroupe les messages (ThreadGrouper) et place les fils dans un
 * bloc <script type="application/json" id="threadData"> : des données, jamais
 * exécutées. Ce script ajoute au-dessus du message lu un bloc <details>
 * dépliable qui liste les messages du fil ; chacun s'ouvre au clic ou au clavier.
 *
 * Textes insérés avec textContent uniquement (pas d'innerHTML : XSS).
 *
 * @see https://developer.mozilla.org/fr/docs/Web/HTML/Element/details <details>
 * @see https://developer.mozilla.org/fr/docs/Web/HTML/Element/script#embarquer_des_données_dans_le_html Bloc de données JSON
 */
(function () {
    'use strict';

    const source = document.getElementById('threadData');
    if (!source) {
        return;
    }

    /**
     * Fil de chaque UID : toutes les entrées d'un même fil partagent la même liste.
     *
     * @type {Map<number, Array<{uid: number, from: string, date: string, subject: string, preview: string, seen: boolean}>>}
     */
    const threadOf = new Map();
    Object.values(JSON.parse(source.textContent || '{}')).forEach((messages) => {
        messages.forEach((message) => threadOf.set(Number(message.uid), messages));
    });

    /**
     * Crée un élément avec une classe et un texte.
     *
     * @param {string} tag Nom de balise.
     * @param {string} className Classe CSS.
     * @param {string} text Texte (inséré par textContent).
     * @returns {HTMLElement}
     */
    function element(tag, className, text) {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    }

    /**
     * Ligne du fil : bouton qui ouvre le message, ou repère du message affiché.
     *
     * @param {{uid: number, from: string, date: string, preview: string, seen: boolean}} message
     * @param {number} currentUid UID du message affiché.
     * @returns {HTMLLIElement}
     */
    function entry(message, currentUid) {
        const item = document.createElement('li');
        const isCurrent = Number(message.uid) === currentUid;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'conversation-entry' + (message.seen ? '' : ' unread');
        if (isCurrent) {
            button.setAttribute('aria-current', 'true');
        }
        const head = element('span', 'conversation-head', '');
        head.append(element('span', 'conversation-from', message.from), element('span', 'conversation-date', message.date));
        button.append(head, element('span', 'conversation-preview', message.preview || '(Message sans texte)'));
        button.addEventListener('click', () => {
            if (!isCurrent && typeof window.loadMessage === 'function') {
                window.loadMessage(Number(message.uid));
            }
        });
        item.append(button);
        return item;
    }

    /**
     * Ajoute le fil au message affiché, s'il appartient à une conversation.
     *
     * @param {number} uid UID du message affiché.
     * @param {HTMLElement} preview Volet de lecture déjà rempli.
     */
    window.showConversation = function (uid, preview) {
        const messages = threadOf.get(Number(uid));
        const body = preview.querySelector('.message-body');
        if (!messages || messages.length < 2 || !body) {
            return;
        }
        const details = document.createElement('details');
        details.className = 'conversation';
        details.append(element('summary', 'conversation-summary', messages.length + ' messages dans cette conversation'));
        const list = document.createElement('ol');
        list.className = 'conversation-list';
        messages.forEach((message) => list.append(entry(message, Number(uid))));
        details.append(list);
        body.before(details);
    };
})();
