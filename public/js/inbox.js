/**
 * Boîte de réception : liste, volet de lecture, actions, recherche et sélection.
 *
 * Aucun gestionnaire n'est écrit dans le HTML (CSP stricte) : les boutons
 * portent data-action et, si besoin, data-uid ; les actions sont enregistrées
 * auprès de WebMail (app.js). Le dossier courant et le dossier des brouillons
 * sont lus sur <body data-folder data-drafts-folder>.
 *
 * Le corps HTML des messages arrive déjà assaini par le serveur (HtmlSanitizer,
 * sans attribut) ; tous les autres textes passent par WebMail.escape().
 *
 * @see https://developer.mozilla.org/fr/docs/Web/API/Fetch_API Fetch API
 */
(function () {
    'use strict';

    const escape = WebMail.escape;
    const currentFolder = document.body.dataset.folder || 'INBOX';
    const draftsFolder = document.body.dataset.draftsFolder || 'Drafts';
    const preview = document.getElementById('messagePreview');
    const container = document.querySelector('.app-container');
    const EMPTY_PREVIEW = '<div class="empty-state"><i class="fas fa-envelope-open"></i><p>Sélectionnez un message pour le lire</p></div>';

    /** UID du message affiché dans le volet de lecture. */
    let selectedUid = null;

    /**
     * Paramètre de requête du dossier courant.
     *
     * @returns {string} « folder=… » encodé.
     */
    function folderQuery() {
        return 'folder=' + encodeURIComponent(currentFolder);
    }

    /**
     * En-têtes d'une requête qui modifie l'état (jeton CSRF obligatoire).
     *
     * @param {Object<string, string>} [extra] En-têtes supplémentaires.
     * @returns {Object<string, string>}
     */
    function mutationHeaders(extra) {
        return Object.assign({ 'X-CSRF-Token': WebMail.csrf() }, extra || {});
    }

    /**
     * Ligne de la liste pour un UID.
     *
     * @param {number} uid
     * @returns {HTMLElement|null}
     */
    function rowOf(uid) {
        return document.querySelector('.email-item[data-uid="' + Number(uid) + '"]');
    }

    /**
     * Retire des lignes de la liste et vide le volet si le message lu en faisait partie.
     *
     * @param {number[]} uids
     */
    function removeRows(uids) {
        uids.forEach((uid) => rowOf(uid)?.remove());
        if (uids.includes(selectedUid)) {
            preview.innerHTML = EMPTY_PREVIEW;
            selectedUid = null;
        }
    }

    /* Lecture ---------------------------------------------------------------- */

    /**
     * Barre d'actions du volet de lecture.
     *
     * @param {number} uid
     * @returns {string} HTML (aucune donnée du message).
     */
    function toolbar(uid) {
        const button = (action, icon, label, extra) =>
            '<button type="button" class="btn' + (extra || '') + '" data-action="' + action + '" data-uid="' + uid + '">'
            + (icon ? '<i class="fas ' + icon + '" aria-hidden="true"></i> ' : '') + label + '</button>';
        return '<div class="message-toolbar">'
            + button('replyMessage', 'fa-reply', 'Répondre')
            + button('replyAllMessage', 'fa-reply-all', 'Répondre à tous')
            + button('forwardMessage', 'fa-share', 'Transférer')
            + (currentFolder === draftsFolder ? button('editDraft', '', 'Modifier le brouillon') : '')
            + button('printMessage', 'fa-print', 'Imprimer')
            + button('toggleUnread', 'fa-envelope', 'Non lu')
            + button('deleteMessage', 'fa-trash', 'Supprimer', ' danger')
            + '</div>';
    }

    /**
     * HTML du message lu.
     *
     * @param {number} uid
     * @param {Object} msg Réponse de /api/message/{uid}.
     * @returns {string}
     */
    function messageHtml(uid, msg) {
        const addContact = msg.from
            ? '<button type="button" class="add-contact" data-add-contact data-email="' + escape(msg.from) + '" data-name="' + escape(msg.from_name || '') + '">'
              + '<i class="fas fa-user-plus" aria-hidden="true"></i> <span class="add-contact-label" aria-live="polite">Ajouter aux contacts</span></button>'
            : '';
        const attachments = (msg.attachments || []).map((attachment) =>
            '<p><a href="/message/' + encodeURIComponent(uid) + '/attachment/' + encodeURIComponent(attachment.part) + '?' + folderQuery() + '">Télécharger '
            + escape(attachment.filename) + '</a></p>').join('');
        return '<div class="message-header">' + toolbar(uid)
            + '<div class="message-subject">' + escape(msg.subject || 'Sans sujet') + '</div>'
            + '<div class="message-meta">'
            + '<div class="meta-item"><span class="meta-label">De:</span><span class="meta-value">' + escape(msg.from_name || msg.from || 'Inconnu') + '</span>' + addContact + '</div>'
            + '<div class="meta-item"><span class="meta-label">À:</span><span class="meta-value">' + escape(msg.to || 'Non spécifié') + '</span></div>'
            + '<div class="meta-item"><span class="meta-label">Date:</span><span class="meta-value">' + escape(msg.date_formatted || msg.date) + '</span></div>'
            + (msg.has_attachments ? '<div class="meta-item"><i class="fas fa-paperclip" aria-hidden="true"></i> Pièces jointes</div>' : '')
            + '</div></div>'
            // Corps déjà assaini côté serveur (HtmlSanitizer).
            + '<div class="message-body">' + (msg.body || '<p><em>Message vide</em></p>') + attachments + '</div>';
    }

    /**
     * Affiche une erreur dans le volet de lecture.
     *
     * @param {string} text
     */
    function previewError(text) {
        preview.innerHTML = '<div class="empty-state"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i><p>' + escape(text) + '</p></div>';
    }

    /**
     * Charge un message dans le volet de lecture (le serveur le marque lu).
     *
     * Exposée sur window pour conversations.js (fil de la conversation).
     *
     * @param {number} uid
     */
    function loadMessage(uid) {
        selectedUid = Number(uid);
        preview.innerHTML = '<div class="empty-state"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i><p>Chargement...</p></div>';
        fetch('/api/message/' + encodeURIComponent(uid) + '?' + folderQuery())
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Erreur HTTP : ' + response.status);
                }
                return response.json();
            })
            .then((data) => {
                if (!data.success || !data.message) {
                    previewError('Erreur : ' + (data.error || 'données invalides'));
                    return;
                }
                preview.innerHTML = messageHtml(Number(uid), data.message);
                if (window.showConversation) {
                    window.showConversation(Number(uid), preview);
                }
                rowOf(uid)?.classList.remove('unread');
            })
            .catch(() => previewError('Erreur de chargement du message'));
    }
    window.loadMessage = loadMessage;

    WebMail.on('selectEmail', (row, event) => {
        // La case à cocher sélectionne la ligne sans ouvrir le message.
        if (event.target.closest('.checkbox')) {
            return;
        }
        document.querySelectorAll('.email-item.active').forEach((item) => item.classList.remove('active'));
        row.classList.add('active');
        container.classList.add('message-open');
        loadMessage(Number(row.dataset.uid));
    });

    WebMail.on('closeMobileMessage', () => container.classList.remove('message-open'));

    /* Actions sur un message ------------------------------------------------- */

    /**
     * Ouvre la rédaction (réponse, transfert, brouillon).
     *
     * @param {string} query Paramètres de /compose.
     */
    function compose(query) {
        window.location.href = '/compose?' + query;
    }

    WebMail.on('replyMessage', (button) => compose('reply=' + Number(button.dataset.uid) + '&' + folderQuery()));
    WebMail.on('quickReply', (button) => compose('reply=' + Number(button.dataset.uid) + '&' + folderQuery()));
    WebMail.on('replyAllMessage', (button) => compose('replyAll=' + Number(button.dataset.uid) + '&' + folderQuery()));
    WebMail.on('forwardMessage', (button) => compose('forward=' + Number(button.dataset.uid) + '&' + folderQuery()));
    WebMail.on('editDraft', (button) => compose('draft=' + Number(button.dataset.uid)));
    WebMail.on('printMessage', () => window.print());

    WebMail.on('toggleUnread', (button) => {
        const uid = Number(button.dataset.uid);
        fetch('/api/message/' + uid + '/unread?' + folderQuery(), {
            method: 'POST',
            headers: mutationHeaders({ 'Content-Type': 'application/json' }),
        })
            .then((response) => response.json())
            .then((data) => {
                if (data.success) {
                    rowOf(uid)?.classList.add('unread');
                    window.alert('Message marqué comme non lu');
                } else {
                    window.alert('Erreur : ' + (data.error || 'erreur inconnue'));
                }
            })
            .catch(() => window.alert('Erreur lors du marquage'));
    });

    /**
     * Supprime un message (corbeille) puis le retire de la liste.
     *
     * @param {number} uid
     * @param {boolean} notify Affiche une confirmation après succès.
     */
    function deleteOne(uid, notify) {
        if (!window.confirm('Supprimer ce message ?')) {
            return;
        }
        fetch('/message/' + uid + '?' + folderQuery(), { method: 'DELETE', headers: mutationHeaders() })
            .then((response) => response.json())
            .then((data) => {
                if (!data.success) {
                    window.alert('Erreur : ' + (data.error || 'erreur inconnue'));
                    return;
                }
                removeRows([uid]);
                if (notify) {
                    window.alert('Message supprimé avec succès');
                }
            })
            .catch(() => window.alert('Erreur lors de la suppression'));
    }

    WebMail.on('deleteMessage', (button) => deleteOne(Number(button.dataset.uid), true));

    WebMail.on('quickDelete', (button) => {
        const uid = Number(button.dataset.uid);
        const threadUids = rowOf(uid)?.dataset.threadUids;
        if (!threadUids) {
            deleteOne(uid, false);
            return;
        }
        // Ligne de conversation : tout le fil présent sur la page.
        const uids = threadUids.split(',').map(Number);
        if (window.confirm('Supprimer les ' + uids.length + ' messages de cette conversation ?')) {
            performBatchAction('delete', uids);
        }
    });

    /* Sélection et actions groupées ------------------------------------------ */

    /** Affiche la barre d'actions groupées selon le nombre de cases cochées. */
    function updateSelectionToolbar() {
        const checked = document.querySelectorAll('.email-item .checkbox:checked').length;
        document.getElementById('batchToolbar').style.display = checked > 0 ? 'block' : 'none';
        document.getElementById('selectedCount').textContent = checked + ' sélectionné(s)';
    }

    /**
     * UID des lignes cochées ; une ligne de conversation apporte tout son fil.
     *
     * @returns {number[]}
     */
    function selectedUids() {
        const uids = [];
        document.querySelectorAll('.email-item .checkbox:checked').forEach((box) => {
            const row = box.closest('.email-item');
            (row.dataset.threadUids || row.dataset.uid).split(',').forEach((uid) => uids.push(Number(uid)));
        });
        return uids;
    }

    /**
     * Action groupée via /api/batch.
     *
     * @param {'delete'|'markRead'|'markUnread'} action
     * @param {number[]} uids
     */
    function performBatchAction(action, uids) {
        fetch('/api/batch', {
            method: 'POST',
            headers: mutationHeaders({ 'Content-Type': 'application/json' }),
            body: JSON.stringify({ action, uids, folder: currentFolder }),
        })
            .then((response) => response.json())
            .then((data) => {
                if (!data.success) {
                    window.alert('Action terminée avec erreurs : ' + (data.error || 'erreur inconnue'));
                    window.location.reload();
                    return;
                }
                if (action !== 'delete') {
                    window.location.reload();
                    return;
                }
                removeRows(uids);
                document.getElementById('batchToolbar').style.display = 'none';
                window.alert(uids.length + ' message(s) supprimé(s)');
            })
            .catch(() => window.alert("Erreur lors de l'action groupée"));
    }

    /**
     * Lance une action groupée sur la sélection, si elle n'est pas vide.
     *
     * @param {'delete'|'markRead'|'markUnread'} action
     */
    function batch(action) {
        const uids = selectedUids();
        if (uids.length === 0) {
            window.alert('Aucun message sélectionné');
            return;
        }
        if (action === 'delete' && !window.confirm('Supprimer ' + uids.length + ' message(s) ?')) {
            return;
        }
        performBatchAction(action, uids);
    }

    WebMail.on('batchDelete', () => batch('delete'));
    WebMail.on('batchMarkRead', () => batch('markRead'));
    WebMail.on('batchMarkUnread', () => batch('markUnread'));
    WebMail.on('toggleSelectAll', () => {
        const boxes = [...document.querySelectorAll('.email-item .checkbox')];
        const allChecked = boxes.every((box) => box.checked);
        boxes.forEach((box) => { box.checked = !allChecked; });
        updateSelectionToolbar();
    });
    WebMail.on('clearSelection', () => {
        document.querySelectorAll('.email-item .checkbox').forEach((box) => { box.checked = false; });
        updateSelectionToolbar();
    });

    document.addEventListener('change', (event) => {
        if (event.target.classList.contains('checkbox')) {
            updateSelectionToolbar();
        }
    });

    /* Recherche --------------------------------------------------------------- */

    let searchTimeout = 0;

    /**
     * Filtre local des lignes affichées (moins de 3 caractères).
     *
     * @param {string} filter Texte en minuscules.
     */
    function filterRows(filter) {
        document.querySelectorAll('.email-item').forEach((row) => {
            row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
        });
    }

    /**
     * Ligne de résultat de recherche.
     *
     * @param {Object} msg Résumé renvoyé par /api/search.
     * @param {string} query Texte recherché.
     * @returns {string}
     */
    function resultRow(msg, query) {
        const sender = msg.from_name || msg.from || '';
        return '<div class="email-item' + (msg.seen ? '' : ' unread') + '" data-uid="' + Number(msg.uid) + '" data-action="selectEmail" tabindex="0">'
            + '<input type="checkbox" class="checkbox" aria-label="Sélectionner">'
            + '<div class="avatar">' + escape(sender.charAt(0).toUpperCase()) + '</div>'
            + '<div class="email-content"><div class="email-header"><span class="sender">' + escape(sender) + '</span>'
            + '<span class="date">' + escape(new Date(msg.date).toLocaleDateString('fr-FR')) + '</span></div>'
            + '<div class="subject">' + escape(msg.subject || 'Sans sujet') + '</div>'
            + '<div class="preview">Résultat de recherche pour « ' + escape(query) + ' »</div></div>'
            + (msg.size > 0 ? '<i class="fas fa-paperclip attachment-icon" aria-hidden="true"></i>' : '')
            + '</div>';
    }

    /**
     * Recherche côté serveur dans le dossier courant.
     *
     * @param {string} query Au moins 3 caractères.
     */
    function serverSearch(query) {
        const list = document.getElementById('emailsList');
        list.innerHTML = '<div class="empty-state"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i><p>Recherche en cours...</p></div>';
        fetch('/api/search?q=' + encodeURIComponent(query) + '&type=all&' + folderQuery())
            .then((response) => response.json())
            .then((data) => {
                list.innerHTML = data.success && data.messages.length > 0
                    ? data.messages.map((msg) => resultRow(msg, query)).join('')
                    : '<div class="empty-state"><i class="fas fa-search" aria-hidden="true"></i><p>Aucun résultat pour « ' + escape(query) + ' »</p></div>';
            })
            .catch(() => {
                list.innerHTML = '<div class="empty-state"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i><p>Erreur lors de la recherche</p></div>';
            });
    }

    WebMail.on('search', (input) => {
        window.clearTimeout(searchTimeout);
        const query = input.value.trim();
        if (query.length < 3) {
            filterRows(query.toLowerCase());
            return;
        }
        searchTimeout = window.setTimeout(() => serverSearch(query), 500);
    });
})();
